<?php
defined('ABSPATH') || exit;

/**
 * Moduł „próby włamania” (DEV-450): liczniki zachowań typowych dla skanera i zgadywania
 * haseł, godzina po godzinie, oddawane hubowi przy zwykłym odpytaniu (WTYCZKI.md, 2b).
 *
 * Co liczymy: nieudane logowania (także przez XML-RPC i hasła aplikacji), ile RÓŻNYCH kont
 * próbowano (odcisk loginu, nie login), udane logowanie na konto, na które chwilę wcześniej
 * szła seria nieudanych, wywołania XML-RPC, odpowiedzi 404 i żądania o pliki-przynęty
 * (`/.env`, `/.git/config`, kopie `wp-config.php`). XML-RPC liczymy jako żądania do xmlrpc.php.
 *
 * Czego NIE robimy: nie zapisujemy adresów IP, loginów ani ścieżek spoza listy przynęt,
 * nie blokujemy niczego (to robi Anti-Flood) i nie przesyłamy pojedynczych zdarzeń.
 *
 * Koszt: każde zdarzenie to odczyt i zapis jednej opcji, a przy cache obiektów (Redis,
 * Memcached) 404, XML-RPC i przynęty idą wyłącznie do cache i trafiają do opcji przy
 * odpytaniu przez hub. Bez cache obiektów zapis ustaje po LIMIT zdarzeniach danego rodzaju
 * w godzinie: zalew 404 nie zamieni się w zalew zapisów do bazy, a „1000+” wystarczy,
 * żeby powiedzieć, że coś się dzieje.
 *
 * Strony serwowane z cache serwera (LiteSpeed, Varnish, CDN) nie docierają do PHP
 * i nie są liczone. Ekran modułu mówi o tym wprost.
 */
final class Calmfox_Watch_Intrusion {

	const OPTION = 'calmfox_watch_intrusion';
	const MODULE = 'intrusion';

	const KEEP_HOURS    = 192;
	const WINDOW_HOURS  = 3;
	const BASELINE_DAYS = 3;
	const COMPARE_DAYS  = 7;

	/** Najwięcej zapisów jednego licznika w godzinie (bez cache obiektów). */
	const LIMIT = 1000;
	/** Najwięcej odcisków kont pamiętanych w godzinie. */
	const MAX_ACCOUNTS = 50;

	/** Progi: poniżej nich to zwykły szum, który ma każda strona w internecie. */
	const MIN_LOGIN_FAILED   = 50;
	const MIN_ACCOUNTS       = 10;
	const MIN_XMLRPC         = 100;
	const MIN_NOT_FOUND      = 300;
	const NO_BASELINE_404    = 1000;
	const BAIT_WITH_LOGINS   = 10;
	const FAILS_BEFORE_LOGIN = 5;
	const SURGE              = 5.0;

	const METRICS = array('login_failed', 'login_after_failures', 'xmlrpc', 'bait', 'not_found');
	/** Liczniki, które przy cache obiektów idą do cache (dużo zdarzeń, żadnego zbioru). */
	const CACHED = array('xmlrpc', 'bait', 'not_found');

	/**
	 * Przynęty: pliki, o które pyta skaner, a których na zdrowej stronie WordPress nie ma.
	 * Sprawdzamy KOŃCÓWKĘ ścieżki, bo WordPress bywa w podkatalogu.
	 */
	const BAITS = array(
		'/.env', '/.env.local', '/.env.production', '/.git/config', '/.git/head', '/.svn/entries',
		'/wp-config.php.bak', '/wp-config.php.old', '/wp-config.php.save', '/wp-config.php.orig',
		'/wp-config.php~', '/wp-config.bak', '/wp-config.old', '/wp-config.txt', '/.wp-config.php.swp',
		'/.aws/credentials', '/.ssh/id_rsa', '/.htpasswd', '/phpinfo.php', '/info.php',
		'/backup.zip', '/backup.sql', '/backup.tar.gz', '/db.sql', '/dump.sql', '/database.sql',
		'/.vscode/sftp.json', '/sftp-config.json', '/.ds_store', '/server-status',
	);

	/** @var callable|null Zegar podmieniany w testach. */
	public static $clock = null;

	public static function boot(): void {
		if (!in_array(self::MODULE, Calmfox_Watch_Modules::enabled(), true)) {
			return;
		}
		add_action('wp_login_failed', array(__CLASS__, 'on_login_failed'), 10, 1);
		add_action('application_password_failed_authentication', array(__CLASS__, 'on_app_password_failed'));
		add_action('wp_login', array(__CLASS__, 'on_login'), 10, 1);
		// Nie `xmlrpc_call`: ta akcja odpala dopiero PO udanym uwierzytelnieniu, więc przy
		// zgadywaniu haseł milczy. Liczymy każde żądanie do xmlrpc.php; nieudane logowania
		// w środku (także setki w jednym system.multicall) i tak trafiają do wp_login_failed.
		add_action('init', array(__CLASS__, 'on_init'), 0);
		add_action('template_redirect', array(__CLASS__, 'on_template_redirect'), 0);
		self::start();
	}

	// ── Zdarzenia ─────────────────────────────────────────────────────────

	/** @param mixed $username */
	public static function on_login_failed($username = ''): void {
		$state = self::state();
		$hour  = self::hour(self::now());
		$state = self::add($state, $hour, 'login_failed');
		$key   = self::account_key((string) $username);
		if ('' !== $key) {
			$accounts = (array) ($state['hours'][$hour]['accounts'] ?? array());
			if (isset($accounts[$key]) || count($accounts) < self::MAX_ACCOUNTS) {
				$accounts[$key] = (int) ($accounts[$key] ?? 0) + 1;
			}
			$state['hours'][$hour]['accounts'] = $accounts;
			// Po przekroczeniu sufitu liczymy już tylko, że kont było więcej.
			if (count($accounts) >= self::MAX_ACCOUNTS && !isset($accounts[$key])) {
				$state['hours'][$hour]['accounts_more'] = 1;
			}
		}
		self::save($state);
	}

	public static function on_app_password_failed(): void {
		self::save(self::add(self::state(), self::hour(self::now()), 'login_failed'));
	}

	/**
	 * Udane logowanie po serii nieudanych na TO SAMO konto w tej i poprzedniej godzinie.
	 * Jedna pomyłka w haśle to codzienność; pięć i potem sukces to zgadnięte hasło
	 * albo właściciel, który w końcu sobie przypomniał. Obie wersje warto zobaczyć.
	 *
	 * @param mixed $username
	 */
	public static function on_login($username = ''): void {
		$key = self::account_key((string) $username);
		if ('' === $key) {
			return;
		}
		$state = self::state();
		$hour  = self::hour(self::now());
		$fails = 0;
		foreach (array($hour, $hour - HOUR_IN_SECONDS) as $h) {
			$fails += (int) ($state['hours'][$h]['accounts'][$key] ?? 0);
		}
		if ($fails >= self::FAILS_BEFORE_LOGIN) {
			self::save(self::add($state, $hour, 'login_after_failures'));
		}
	}

	public static function on_init(): void {
		if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
			self::on_xmlrpc();
		}
	}

	public static function on_xmlrpc(): void {
		self::count_fast('xmlrpc');
	}

	public static function on_template_redirect(): void {
		if (!function_exists('is_404') || !is_404()) {
			return;
		}
		self::count_fast('not_found');
		$path = (string) wp_parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
		$bait = self::bait_of($path);
		if (null !== $bait) {
			self::count_fast('bait');
			$state = self::state();
			$hour  = self::hour(self::now());
			$baits = (array) ($state['hours'][$hour]['baits'] ?? array());
			if (!in_array($bait, $baits, true)) {
				$baits[] = $bait;
				$state['hours'][$hour]['baits'] = $baits;
				self::save($state);
			}
		}
	}

	/** Przynęta z listy, którą trafia ścieżka, albo null. */
	public static function bait_of(string $path): ?string {
		$path = strtolower(rtrim($path, '/'));
		foreach (self::BAITS as $bait) {
			if ($bait === substr($path, -strlen($bait))) {
				return $bait;
			}
		}

		return null;
	}

	// ── Zapis ─────────────────────────────────────────────────────────────

	private static function count_fast(string $metric): void {
		$hour = self::hour(self::now());
		if (self::object_cache()) {
			$key = self::cache_key($hour, $metric);
			wp_cache_add($key, 0, 'calmfox_watch', 2 * DAY_IN_SECONDS);
			wp_cache_incr($key, 1, 'calmfox_watch');

			return;
		}
		$state = self::state();
		if ((int) ($state['hours'][$hour][$metric] ?? 0) >= self::LIMIT) {
			return; // sufit: nie dokładamy zapisów do bazy w trakcie zalewu
		}
		self::save(self::add($state, $hour, $metric));
	}

	/** @param array<string, mixed> $state */
	private static function add(array $state, int $hour, string $metric): array {
		$current = (int) ($state['hours'][$hour][$metric] ?? 0);
		if ($current < self::LIMIT) {
			$state['hours'][$hour][$metric] = $current + 1;
		}

		return $state;
	}

	/** Liczniki z cache obiektów dopisane do opcji (wołane przy budowie payloadu). */
	public static function flush_cache(): void {
		if (!self::object_cache()) {
			return;
		}
		$state = self::state();
		$now   = self::hour(self::now());
		foreach (array($now, $now - HOUR_IN_SECONDS) as $hour) {
			foreach (self::CACHED as $metric) {
				$value = wp_cache_get(self::cache_key($hour, $metric), 'calmfox_watch');
				if (is_numeric($value) && (int) $value > (int) ($state['hours'][$hour][$metric] ?? 0)) {
					$state['hours'][$hour][$metric] = (int) $value;
				}
			}
		}
		self::save($state);
	}

	private static function cache_key(int $hour, string $metric): string {
		return 'intr:'.$hour.':'.$metric;
	}

	private static function object_cache(): bool {
		return function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache()
			&& function_exists('wp_cache_incr');
	}

	/** Odcisk loginu: HMAC z sekretu instalacji, 8 znaków. Login nie opuszcza tej strony. */
	public static function account_key(string $username): string {
		$username = strtolower(trim($username));

		return '' === $username ? '' : substr(hash_hmac('sha256', $username, (string) Calmfox_Watch_Settings::get('secret')), 0, 8);
	}

	public static function start(): void {
		$state = self::state();
		if (empty($state['since'])) {
			$state['since'] = self::now();
			self::save($state);
		}
	}

	/** Wyłączenie modułu kasuje zebrane liczby, jak przy koszyku i formularzach. */
	public static function forget(): void {
		delete_option(self::OPTION);
	}

	// ── Odczyt ────────────────────────────────────────────────────────────

	/**
	 * Suma liczników w ostatnich $hours godzinach, łącznie z bieżącą.
	 *
	 * @return array{login_failed: int, login_after_failures: int, xmlrpc: int, bait: int, not_found: int, accounts: int, accounts_more: bool, baits: array<int, string>}
	 */
	public static function totals(int $hours, ?int $until = null): array {
		$state = self::state();
		$end   = self::hour(null === $until ? self::now() : $until);
		$out   = array_fill_keys(self::METRICS, 0) + array('accounts' => 0, 'accounts_more' => false, 'baits' => array());
		$keys  = array();
		for ($h = $end - ($hours - 1) * HOUR_IN_SECONDS; $h <= $end; $h += HOUR_IN_SECONDS) {
			$bucket = $state['hours'][$h] ?? null;
			if (!is_array($bucket)) {
				continue;
			}
			foreach (self::METRICS as $metric) {
				$out[$metric] += (int) ($bucket[$metric] ?? 0);
			}
			foreach (array_keys((array) ($bucket['accounts'] ?? array())) as $key) {
				$keys[$key] = true;
			}
			$out['accounts_more'] = $out['accounts_more'] || !empty($bucket['accounts_more']);
			$out['baits'] = array_values(array_unique(array_merge($out['baits'], (array) ($bucket['baits'] ?? array()))));
		}
		$out['accounts'] = count($keys);
		sort($out['baits']);

		return $out;
	}

	/**
	 * Zwykły poziom: średnia z tego samego okna godzinowego w poprzednich dniach.
	 * Null, dopóki historia jest krótsza niż BASELINE_DAYS.
	 */
	public static function usual(string $metric): ?float {
		$since = (int) (self::state()['since'] ?? 0);
		$sum   = 0;
		$days  = 0;
		for ($d = 1; $d <= self::COMPARE_DAYS; $d++) {
			$end   = self::now() - $d * DAY_IN_SECONDS;
			$start = self::hour($end) - (self::WINDOW_HOURS - 1) * HOUR_IN_SECONDS;
			// Dzień liczy się tylko wtedy, gdy moduł liczył przez CAŁE jego okno:
			// okno sprzed włączenia dałoby zero i zaniżyło zwykły poziom.
			if (0 === $since || $start < self::hour($since)) {
				break;
			}
			$sum += self::totals(self::WINDOW_HOURS, $end)[$metric];
			$days++;
		}

		return $days >= self::BASELINE_DAYS ? $sum / $days : null;
	}

	/**
	 * Powody ostrzeżenia, od najgroźniejszego. Pusta lista to „nic ponad zwykły szum”.
	 *
	 * @return array<int, array{detail: string, fix: string}>
	 */
	public static function reasons(): array {
		$now     = self::totals(self::WINDOW_HOURS);
		$reasons = array();
		$hours   = self::WINDOW_HOURS;

		if ($now['login_after_failures'] > 0) {
			$reasons[] = array(
				/* translators: %d: liczba logowań */
				'detail' => sprintf(_n('%d udane logowanie na konto, na które chwilę wcześniej szła seria nieudanych prób. Hasło mogło zostać odgadnięte.', '%d udane logowania na konta, na które chwilę wcześniej szła seria nieudanych prób. Hasło mogło zostać odgadnięte.', $now['login_after_failures'], 'calmfox-watch'), $now['login_after_failures']),
				'fix'    => __('Sprawdź z zespołem, kto się logował. Jeśli nikt, zmień hasło tego konta, wyloguj wszystkie sesje w profilu i włącz logowanie dwuetapowe.', 'calmfox-watch'),
			);
		}
		if ($now['accounts'] >= self::MIN_ACCOUNTS) {
			$reasons[] = array(
				/* translators: 1: liczba kont, 2: okno w godzinach */
				'detail' => sprintf(__('Nieudane logowania na %1$d różnych kont w ciągu %2$d godzin. Tak wygląda sprawdzanie haseł z wycieków na wielu loginach naraz.', 'calmfox-watch'), $now['accounts'], $hours).($now['accounts_more'] ? ' '.__('Kont było więcej, liczymy do 50.', 'calmfox-watch') : ''),
				'fix'    => __('Upewnij się, że konta z dostępem do kokpitu mają silne, unikalne hasła i logowanie dwuetapowe. Zablokowanie XML-RPC odetnie najtańszą drogę takich prób.', 'calmfox-watch'),
			);
		}
		$usual = self::usual('login_failed');
		if ($now['login_failed'] >= max(self::MIN_LOGIN_FAILED, null === $usual ? 0 : self::SURGE * $usual)) {
			$reasons[] = array(
				/* translators: 1: liczba prób, 2: okno w godzinach */
				'detail' => sprintf(__('%1$d nieudanych logowań w ciągu %2$d godzin.', 'calmfox-watch'), $now['login_failed'], $hours).self::usual_note($usual),
				'fix'    => __('Włącz ograniczanie prób logowania (na przykład wtyczką Anti-Flood) i logowanie dwuetapowe dla administratorów.', 'calmfox-watch'),
			);
		}
		if ($now['bait'] > 0 && $now['login_failed'] >= self::BAIT_WITH_LOGINS) {
			$reasons[] = array(
				/* translators: 1: liczba żądań, 2: lista przynęt */
				'detail' => sprintf(__('Ktoś szukał plików z hasłami i kopiami konfiguracji (%1$d żądań: %2$s) i równolegle próbował się logować.', 'calmfox-watch'), $now['bait'], implode(', ', array_slice($now['baits'], 0, 4))),
				'fix'    => __('Sprawdź, czy takie pliki naprawdę nie leżą na serwerze. Kopie wp-config.php i plik .env usuń albo przenieś poza katalog strony.', 'calmfox-watch'),
			);
		}
		$usual = self::usual('xmlrpc');
		if ($now['xmlrpc'] >= max(self::MIN_XMLRPC, null === $usual ? 0 : self::SURGE * $usual)) {
			$reasons[] = array(
				/* translators: 1: liczba wywołań, 2: okno w godzinach */
				'detail' => sprintf(__('%1$d wywołań XML-RPC w ciągu %2$d godzin.', 'calmfox-watch'), $now['xmlrpc'], $hours).self::usual_note($usual),
				'fix'    => __('Jeśli nie korzystasz z aplikacji mobilnej WordPressa ani Jetpacka, wyłącz XML-RPC przyciskiem w sekcji bezpieczeństwa.', 'calmfox-watch'),
			);
		}
		$usual = self::usual('not_found');
		$limit = null === $usual ? self::NO_BASELINE_404 : max(self::MIN_NOT_FOUND, self::SURGE * $usual);
		if ($now['not_found'] >= $limit) {
			$reasons[] = array(
				/* translators: 1: liczba odpowiedzi, 2: okno w godzinach */
				'detail' => sprintf(__('%1$d odpowiedzi „nie znaleziono” w ciągu %2$d godzin. Tak wygląda automatyczne skanowanie strony.', 'calmfox-watch'), $now['not_found'], $hours).self::usual_note($usual),
				'fix'    => __('Samo skanowanie niczego nie psuje. Zadbaj o aktualne wtyczki, bo skaner szuka właśnie tych ze znanymi dziurami.', 'calmfox-watch'),
			);
		}

		return $reasons;
	}

	private static function usual_note(?float $usual): string {
		/* translators: %d: zwykła liczba */
		return null === $usual ? '' : ' '.sprintf(__('Zwykle o tej porze około %d.', 'calmfox-watch'), (int) round($usual));
	}

	/** @return array<string, mixed> check do sekcji health: wyłącznie ok albo warn */
	public static function check(): array {
		$reasons = self::reasons();
		$check   = array('id' => self::MODULE, 'label' => __('Próby włamania', 'calmfox-watch'));
		if (array() === $reasons) {
			$day = self::totals(24);

			return $check + array('status' => 'ok', 'detail' => sprintf(
				/* translators: 1: nieudane logowania, 2: odpowiedzi 404 */
				__('Ostatnia doba: %1$d nieudanych logowań, %2$d odpowiedzi „nie znaleziono”. Nic ponad zwykły szum.', 'calmfox-watch'),
				$day['login_failed'], $day['not_found']));
		}
		$detail = $reasons[0]['detail'];
		if (count($reasons) > 1) {
			/* translators: %d: liczba pozostałych powodów */
			$detail .= ' '.sprintf(_n('Widzimy też %d inny objaw.', 'Widzimy też %d inne objawy.', count($reasons) - 1, 'calmfox-watch'), count($reasons) - 1);
		}

		return $check + array('status' => 'warn', 'detail' => $detail, 'fix' => $reasons[0]['fix']);
	}

	/**
	 * Blok `intrusion` sekcji health: liczby z okna oceny, doby i tygodnia. Bez adresów,
	 * loginów i ścieżek spoza listy przynęt.
	 *
	 * @return array<string, mixed>
	 */
	public static function payload_block(): array {
		self::flush_cache();
		$shape = static function (array $t): array {
			return array(
				'loginFailed'        => $t['login_failed'],
				'accounts'           => $t['accounts'],
				'loginAfterFailures' => $t['login_after_failures'],
				'xmlrpc'             => $t['xmlrpc'],
				'bait'               => $t['bait'],
				'notFound'           => $t['not_found'],
			);
		};
		$usual = array();
		foreach (array('login_failed' => 'loginFailed', 'xmlrpc' => 'xmlrpc', 'not_found' => 'notFound') as $metric => $field) {
			$value = self::usual($metric);
			if (null !== $value) {
				$usual[$field] = (int) round($value);
			}
		}
		$since = (int) (self::state()['since'] ?? 0);
		$day   = self::totals(24);

		return array(
			'since'     => $since > 0 ? gmdate('c', $since) : null,
			'window'    => self::WINDOW_HOURS,
			'recent'    => $shape(self::totals(self::WINDOW_HOURS)),
			'day'       => $shape($day),
			'week'      => $shape(self::totals(24 * 7)),
			'usual'     => array() === $usual ? null : $usual,
			'baits'     => array_slice($day['baits'], 0, 10),
			'capped'    => !self::object_cache(),
			'antiFlood' => self::anti_flood(),
		);
	}

	/**
	 * Anti-Flood liczy to, na co sam zareagował: limity i blokady. Gdy działa, dokładamy
	 * jego liczby z ostatniej doby zamiast liczyć te same żądania drugi raz.
	 *
	 * @return array{blockedAddresses: int, events: array<string, int>}|null
	 */
	public static function anti_flood(): ?array {
		global $wpdb;
		$class = 'Calmfox\\WordPressAntiFlood\\Log';
		if (!class_exists($class) || !isset($wpdb) || !method_exists($class, 'countsFor') || !method_exists($class, 'blockedAddresses')) {
			return null;
		}
		try {
			$log  = new $class($wpdb);
			$to   = self::now();
			$from = $to - DAY_IN_SECONDS;
			// Incydent -1 nie istnieje: liczymy wyłącznie po czasie.
			$events = array();
			foreach ((array) $log->countsFor(-1, $from, $to) as $event => $count) {
				$event = (string) $event;
				if (preg_match('/^[a-z_]{1,20}$/', $event)) {
					$events[$event] = (int) $count;
				}
			}

			return array('blockedAddresses' => (int) $log->blockedAddresses($from, $to), 'events' => $events);
		} catch (\Throwable $e) {
			return null; // Anti-Flood w innej wersji: brak liczb, nie awaria endpointu
		}
	}

	// ── Stan ──────────────────────────────────────────────────────────────

	/** @return array<string, mixed> */
	private static function state(): array {
		$state = get_option(self::OPTION, array());
		$state = is_array($state) ? $state : array();
		if (!isset($state['hours']) || !is_array($state['hours'])) {
			$state['hours'] = array();
		}

		return $state;
	}

	/** @param array<string, mixed> $state */
	private static function save(array $state): void {
		$oldest = self::hour(self::now()) - self::KEEP_HOURS * HOUR_IN_SECONDS;
		foreach (array_keys($state['hours']) as $hour) {
			if ((int) $hour < $oldest) {
				unset($state['hours'][$hour]);
			}
		}
		update_option(self::OPTION, $state, false);
	}

	private static function hour(int $timestamp): int {
		return $timestamp - ($timestamp % HOUR_IN_SECONDS);
	}

	private static function now(): int {
		return null !== self::$clock ? (int) call_user_func(self::$clock) : time();
	}
}
