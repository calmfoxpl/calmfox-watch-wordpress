<?php
defined('ABSPATH') || exit;

/**
 * Strażnik frontu: błędy skryptów na stronach sklepu i formularzy, zgłaszane
 * przez przeglądarki odwiedzających.
 *
 * Model pull zostaje nienaruszony: przeglądarka melduje się WTYCZCE (endpoint
 * `POST /calmfox/v1/front`), wtyczka grupuje raporty po odcisku błędu, a hub
 * dostaje zestawienie przy zwykłym odpytaniu sekcji health (check `front_errors`
 * i blok `front`). Nic nie wychodzi do Calmfox wprost z przeglądarki.
 *
 * Kanał raportów jest z natury publiczny: wysyła do niego każdy odwiedzający.
 * Znacznik w stronie (HMAC tygodnia z sekretu instalacji) odsiewa przypadkowe
 * żądania, globalny limit na minutę chroni bazę, a twarde limity rozmiaru
 * trzymają opcję w ryzach. Kto uprze się podrobić raport, wywoła najwyżej
 * fałszywy alarm o błędzie na koszyku. Do sekretnego adresu health ten kanał
 * nie daje dostępu.
 */
final class Calmfox_Watch_Front {

	const OPTION     = 'calmfox_watch_front';
	const RATE       = 'calmfox_watch_front_rate';
	const MAX_BODY   = 8192;
	const MAX_ERRORS = 40;
	const MAX_PER_REPORT = 10;
	const MAX_SCRIPTS_PER_PAGE = 80;
	/** Raportów na minutę z całej strony. Resztę gubimy, zanim dotknie bazy. */
	const RATE_PER_MINUTE = 120;

	/** Ile wystąpień w bieżącej i poprzedniej godzinie wystarcza, żeby mówić o awarii. */
	const ALERT_HITS = 3;
	/** Skrypt „nowy" przez tyle dni od pierwszego zauważenia. */
	const NEW_SCRIPT_DAYS = 7;

	const PAGES     = array('cart', 'checkout', 'product', 'form', 'other');
	const KEY_PAGES = array('cart', 'checkout', 'product', 'form');
	const KINDS     = array('js', 'promise', 'request', 'load');

	public static function boot(): void {
		add_action('rest_api_init', array(__CLASS__, 'register_routes'));
		if (self::enabled()) {
			add_action('wp_head', array(__CLASS__, 'print_script'), 1);
		}
	}

	/** Strażnik działa na połączonej stronie, dopóki klient go nie wyłączy. */
	public static function enabled(): bool {
		return (bool) Calmfox_Watch_Settings::get('connected')
			&& false !== Calmfox_Watch_Settings::get('front_watch')
			&& (bool) apply_filters('calmfox_watch_front_watch', true);
	}

	public static function register_routes(): void {
		register_rest_route('calmfox/v1', '/front', array(
			'methods'             => 'POST',
			'callback'            => array(__CLASS__, 'handle_report'),
			'permission_callback' => '__return_true', // raportują anonimowi odwiedzający, patrz nagłówek klasy
		));
	}

	/**
	 * Skrypt idzie inline na początek <head>: plik ładowany z `defer` przegapiłby
	 * błąd rzucony przez skrypt, który wczytał się przed nim.
	 */
	public static function print_script(): void {
		if (is_admin() || is_feed() || is_embed()) {
			return;
		}
		$source = self::script_source();
		if ('' === $source) {
			return;
		}
		$config = array(
			'url'   => rest_url('calmfox/v1/front'),
			'token' => self::token(),
			'page'  => self::page_type(),
		);
		wp_print_inline_script_tag('window.calmfoxWatchFront='.wp_json_encode($config).";\n".$source, array('id' => 'calmfox-watch-front'));
	}

	private static function script_source(): string {
		$file = CALMFOX_WATCH_DIR.'assets/front-watch.js';

		return is_readable($file) ? (string) file_get_contents($file) : '';
	}

	/** Rodzaj strony wiemy po stronie serwera tylko dla WooCommerce; formularz rozpozna skrypt. */
	public static function page_type(): string {
		if (function_exists('is_cart') && is_cart()) {
			return 'cart';
		}
		if (function_exists('is_checkout') && is_checkout()) {
			return 'checkout';
		}
		if (function_exists('is_product') && is_product()) {
			return 'product';
		}

		return 'other';
	}

	/**
	 * Znacznik tygodnia. Strony z pamięci podręcznej potrafią leżeć kilka dni,
	 * więc przyjmujemy bieżący i poprzedni tydzień.
	 */
	public static function token(int $weeksAgo = 0): string {
		$week = (int) floor(Calmfox_Watch_Activity::now() / WEEK_IN_SECONDS) - $weeksAgo;

		return substr(hash_hmac('sha256', 'front|'.$week, (string) Calmfox_Watch_Settings::get('secret')), 0, 20);
	}

	public static function token_is_valid(string $token): bool {
		return '' !== $token && (hash_equals(self::token(), $token) || hash_equals(self::token(1), $token));
	}

	/**
	 * Zawsze 204, także przy odrzuceniu: odpowiedź nie mówi, czy znacznik był
	 * dobry ani czy trafiliśmy w limit.
	 *
	 * @param WP_REST_Request $request
	 */
	public static function handle_report($request) {
		$response = new WP_REST_Response(null, 204);
		$response->header('Cache-Control', 'no-store, max-age=0');
		$response->header('X-Robots-Tag', 'noindex, nofollow');

		if (!self::enabled()) {
			return $response;
		}
		$body = (string) $request->get_body();
		if ('' === $body || strlen($body) > self::MAX_BODY) {
			return $response;
		}
		$data = json_decode($body, true);
		if (!is_array($data) || !self::token_is_valid(is_string($data['t'] ?? null) ? $data['t'] : '')) {
			return $response;
		}
		if (!self::take_rate_slot()) {
			return $response;
		}

		self::record($data);

		return $response;
	}

	/** @param array<string, mixed> $data raport z przeglądarki, już po sprawdzeniu znacznika */
	public static function record(array $data): void {
		$page  = in_array($data['p'] ?? null, self::PAGES, true) ? (string) $data['p'] : 'other';
		$now   = Calmfox_Watch_Activity::now();
		$hour  = $now - ($now % HOUR_IN_SECONDS);
		$state = self::state();

		$errors = is_array($data['e'] ?? null) ? array_slice(array_values($data['e']), 0, self::MAX_PER_REPORT) : array();
		foreach ($errors as $error) {
			if (!is_array($error) || !in_array($error['k'] ?? null, self::KINDS, true)) {
				continue;
			}
			$kind    = (string) $error['k'];
			$message = self::text($error['m'] ?? '', 200);
			$source  = self::source($error['s'] ?? '');
			if ('' === $message) {
				continue;
			}
			$fp = substr(md5($page.'|'.$kind.'|'.$message.'|'.$source), 0, 16);
			if (!isset($state['errors'][$fp])) {
				$state['errors'][$fp] = array(
					'page' => $page, 'kind' => $kind, 'message' => $message, 'source' => $source,
					'count' => 0, 'first' => $now, 'last' => $now, 'hits' => array(),
				);
			}
			$entry          = &$state['errors'][$fp];
			$entry['count'] = (int) $entry['count'] + 1;
			$entry['last']  = $now;
			$entry['hits'][$hour] = (int) ($entry['hits'][$hour] ?? 0) + 1;
			foreach (array_keys($entry['hits']) as $h) {
				if ((int) $h < $hour - DAY_IN_SECONDS) {
					unset($entry['hits'][$h]);
				}
			}
			unset($entry);
		}

		if (in_array($page, self::KEY_PAGES, true) && is_array($data['s'] ?? null)) {
			self::record_scripts($state, $page, array_slice(array_values($data['s']), 0, 60), $now);
		}

		self::save($state, $now);
	}

	/**
	 * Pierwszy spis danej strony to punkt odniesienia (first = 0): skrypty, które
	 * były tu przed instalacją wtyczki, nie są „nowe".
	 *
	 * @param array<string, mixed> $state
	 * @param array<int, mixed>    $sources
	 */
	private static function record_scripts(array &$state, string $page, array $sources, int $now): void {
		$baseline = empty($state['scripts'][$page]);
		foreach ($sources as $src) {
			$src = self::source($src);
			if ('' === $src) {
				continue;
			}
			if (!isset($state['scripts'][$page][$src])) {
				$state['scripts'][$page][$src] = array('first' => $baseline ? 0 : $now, 'last' => $now);
			} else {
				$state['scripts'][$page][$src]['last'] = $now;
			}
		}
		if (count($state['scripts'][$page] ?? array()) > self::MAX_SCRIPTS_PER_PAGE) {
			uasort($state['scripts'][$page], static function (array $a, array $b): int {
				return $b['last'] <=> $a['last'];
			});
			$state['scripts'][$page] = array_slice($state['scripts'][$page], 0, self::MAX_SCRIPTS_PER_PAGE, true);
		}
	}

	// ── Ocena ────────────────────────────────────────────────────────────

	/** @return array<string, mixed>|null null = strażnik wyłączony, nie meldujemy „ok" o czymś, czego nie mierzymy */
	public static function check(): ?array {
		if (!self::enabled()) {
			return null;
		}
		$check = array('id' => 'front_errors', 'label' => __('Błędy skryptów w koszyku i formularzach', 'calmfox-watch'));
		$worst = self::worst_active_error();
		if (null === $worst) {
			return $check + array(
				'status' => 'ok',
				'detail' => __('Przeglądarki odwiedzających nie zgłaszają błędów na stronach produktu, koszyka, zamówienia ani formularzy.', 'calmfox-watch'),
			);
		}

		// Opis ma limit 300 znaków, a zdanie o nowym skrypcie jest w nim najcenniejsze:
		// długi komunikat błędu przycinamy, żeby się zmieściło.
		$detail = sprintf('%s: %s%s, %d× w ostatnich 2 godzinach.',
			self::page_label($worst['page']), mb_substr(self::describe($worst), 0, 90), '' !== $worst['source'] ? ' ('.$worst['source'].')' : '', $worst['recent']);
		$new = self::new_scripts($worst['page']);
		if (array() !== $new) {
			/* translators: 1: data, 2: skrypt */
			$detail .= ' '.sprintf(__('Nowy skrypt na tej stronie od %1$s: %2$s.', 'calmfox-watch'), wp_date('j.m', $new[0]['firstAt']), $new[0]['src']);
		}

		return $check + array(
			'status' => 'warn',
			'detail' => $detail,
			'fix'    => __('Otwórz tę stronę w oknie prywatnym. Jeśli błąd zaczął się po dodaniu skryptu lub wtyczki, wyłącz ją i sprawdź ponownie.', 'calmfox-watch'),
		);
	}

	/**
	 * Najczęstszy błąd na stronach sklepu i formularzy z bieżącej i poprzedniej godziny.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function worst_active_error(): ?array {
		$now   = Calmfox_Watch_Activity::now();
		$hour  = $now - ($now % HOUR_IN_SECONDS);
		$worst = null;
		foreach (self::state()['errors'] as $entry) {
			if (!in_array($entry['page'], self::KEY_PAGES, true)) {
				continue;
			}
			$recent = (int) ($entry['hits'][$hour] ?? 0) + (int) ($entry['hits'][$hour - HOUR_IN_SECONDS] ?? 0);
			if ($recent >= self::ALERT_HITS && (null === $worst || $recent > $worst['recent'])) {
				$worst = $entry + array('recent' => $recent);
			}
		}

		return $worst;
	}

	/**
	 * Blok `front` do payloadu health: szczegóły, z których hub składa opis zdarzenia.
	 *
	 * @return array<string, mixed>
	 */
	public static function payload_block(): array {
		$errors = array_values(array_filter(self::state()['errors'], static function (array $entry): bool {
			return (int) $entry['last'] >= Calmfox_Watch_Activity::now() - DAY_IN_SECONDS;
		}));
		usort($errors, static function (array $a, array $b): int {
			return $b['last'] <=> $a['last'];
		});

		$out = array();
		foreach (array_slice($errors, 0, 10) as $entry) {
			$out[] = array(
				'page'    => $entry['page'],
				'kind'    => $entry['kind'],
				'message' => $entry['message'],
				'source'  => '' !== $entry['source'] ? $entry['source'] : null,
				'count'   => (int) $entry['count'],
				'firstAt' => gmdate('c', (int) $entry['first']),
				'lastAt'  => gmdate('c', (int) $entry['last']),
			);
		}

		$scripts = array();
		foreach (self::KEY_PAGES as $page) {
			foreach (self::new_scripts($page) as $script) {
				$scripts[] = array('page' => $page, 'src' => $script['src'], 'firstAt' => gmdate('c', $script['firstAt']));
			}
		}

		return array(
			'watch'      => self::enabled(),
			'errors'     => $out,
			'newScripts' => array_slice($scripts, 0, 10),
			'activity'   => Calmfox_Watch_Activity::summary(),
		);
	}

	/** @return array<int, array{src: string, firstAt: int}> od najnowszego */
	public static function new_scripts(string $page): array {
		$since = Calmfox_Watch_Activity::now() - self::NEW_SCRIPT_DAYS * DAY_IN_SECONDS;
		$out   = array();
		foreach (self::state()['scripts'][$page] ?? array() as $src => $seen) {
			if ((int) $seen['first'] > 0 && (int) $seen['first'] >= $since) {
				$out[] = array('src' => (string) $src, 'firstAt' => (int) $seen['first']);
			}
		}
		usort($out, static function (array $a, array $b): int {
			return $b['firstAt'] <=> $a['firstAt'];
		});

		return $out;
	}

	public static function page_label(string $page): string {
		$labels = array(
			'cart'     => __('Koszyk', 'calmfox-watch'),
			'checkout' => __('Zamówienie', 'calmfox-watch'),
			'product'  => __('Karta produktu', 'calmfox-watch'),
			'form'     => __('Strona z formularzem', 'calmfox-watch'),
			'other'    => __('Inna strona', 'calmfox-watch'),
		);

		return $labels[$page] ?? $labels['other'];
	}

	/**
	 * „Script error." bez pliku to błąd w skrypcie z innej domeny: przeglądarka
	 * ukrywa szczegóły. Mówimy to wprost, bo sam komunikat nic klientowi nie powie.
	 *
	 * @param array<string, mixed> $entry
	 */
	public static function describe(array $entry): string {
		if ('js' === $entry['kind'] && 'Script error.' === $entry['message'] && '' === $entry['source']) {
			return __('błąd w skrypcie z innej domeny (przeglądarka ukrywa szczegóły)', 'calmfox-watch');
		}
		if ('request' === $entry['kind']) {
			/* translators: %s: kod i metoda */
			return sprintf(__('nieudane żądanie %s', 'calmfox-watch'), $entry['message']);
		}

		return (string) $entry['message'];
	}

	// ── Przechowywanie ──────────────────────────────────────────────────

	/** @return array{errors: array<string, array<string, mixed>>, scripts: array<string, array<string, array{first: int, last: int}>>} */
	public static function state(): array {
		$stored = get_option(self::OPTION, array());
		$stored = is_array($stored) ? $stored : array();

		return array(
			'errors'  => is_array($stored['errors'] ?? null) ? $stored['errors'] : array(),
			'scripts' => is_array($stored['scripts'] ?? null) ? $stored['scripts'] : array(),
		);
	}

	/** @param array<string, mixed> $state */
	private static function save(array $state, int $now): void {
		// Błąd, którego nikt nie widział od tygodnia, przestał być sprawą.
		$state['errors'] = array_filter($state['errors'], static function (array $entry) use ($now): bool {
			return (int) $entry['last'] >= $now - WEEK_IN_SECONDS;
		});
		if (count($state['errors']) > self::MAX_ERRORS) {
			uasort($state['errors'], static function (array $a, array $b): int {
				return $b['last'] <=> $a['last'];
			});
			$state['errors'] = array_slice($state['errors'], 0, self::MAX_ERRORS, true);
		}
		// Skrypt zniknął ze spisu na miesiąc: zdjęty ze strony. Wróci jako nowy.
		foreach ($state['scripts'] as $page => $list) {
			$state['scripts'][$page] = array_filter($list, static function (array $seen) use ($now): bool {
				return (int) $seen['last'] >= $now - 30 * DAY_IN_SECONDS;
			});
		}
		update_option(self::OPTION, $state, false);
	}

	public static function forget(): void {
		delete_option(self::OPTION);
	}

	private static function take_rate_slot(): bool {
		$minute = (int) floor(Calmfox_Watch_Activity::now() / MINUTE_IN_SECONDS);
		$rate   = get_transient(self::RATE);
		$rate   = is_array($rate) && (int) ($rate['m'] ?? 0) === $minute ? $rate : array('m' => $minute, 'n' => 0);
		if ((int) $rate['n'] >= self::RATE_PER_MINUTE) {
			return false;
		}
		++$rate['n'];
		set_transient(self::RATE, $rate, 2 * MINUTE_IN_SECONDS);

		return true;
	}

	/** @param mixed $value */
	private static function text($value, int $max): string {
		if (!is_string($value)) {
			return '';
		}
		$clean = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($value)));

		return mb_substr($clean, 0, $max);
	}

	/**
	 * Źródło: host i ścieżka pliku, czasem z numerem wiersza albo akcją WooCommerce.
	 * Biała lista znaków, bo ten tekst ląduje w powiadomieniu i w panelu.
	 *
	 * @param mixed $value
	 */
	private static function source($value): string {
		$value = self::text($value, 200);
		if ('' === $value || !preg_match('#^[A-Za-z0-9._~%+@/:\-]+(\?wc-ajax=[a-z0-9_\-]+)?(:\d+)?$#', $value)) {
			return '';
		}

		return $value;
	}
}
