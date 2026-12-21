<?php
defined('ABSPATH') || exit;

/**
 * Przynęty: elementy strony, których nie widzi odwiedzający i do których nie prowadzi
 * nawigacja. Trafia na nie automat albo osoba czytająca kod strony w poszukiwaniu wejścia,
 * w tym skanery sterowane modelem językowym, które czytają HTML, robots.txt i spis tras REST,
 * a potem działają na tym, co znalazły.
 *
 * Trzy przynęty, jedna ścieżka:
 *  1. ukryty odnośnik w stopce i wpis `Disallow` w robots.txt wskazują adres-wabik,
 *  2. pod adresem-wabikiem stoi formularz logowania, który niczego nie loguje,
 *  3. w spisie tras REST jest trasa, która niczego nie zwraca.
 *
 * Wiarygodność nie jest równa, więc nie każde trafienie jest zgłoszeniem:
 *  - samo WEJŚCIE na adres-wabik zostaje w dzienniku na ekranie wtyczki (roboty
 *    ignorujące robots.txt trafiają tam bez złych zamiarów),
 *  - WYSŁANIE formularza albo WYWOŁANIE trasy REST jedzie do panelu i otwiera zdarzenie.
 *
 * To jedyne miejsce, w którym wtyczka sama odzywa się do huba w sprawie ruchu na stronie
 * (WTYCZKI.md, rozdz. 10). Zgłoszenie niesie sieć źródłową (IPv4 /24, IPv6 /48), nie adres:
 * pełny adres zostaje w dzienniku tej strony. Treści wysłanej do formularza nie zapisujemy
 * nigdzie, bo mogłaby zawierać prawdziwe hasło kogoś, kto trafił tu przez pomyłkę.
 *
 * Przynęta jest zmianą w cudzej stronie (znacznik w stopce, wpis w robots.txt), więc
 * domyślnie jest wyłączona i włącza ją klient, tak jak moduły ochrony.
 */
final class Calmfox_Watch_Decoys {

	const OPTION   = 'calmfox_watch_decoys';
	const RATE     = 'calmfox_watch_decoys_rate';
	const THROTTLE = 'calmfox_watch_decoys_sent';
	const CRON     = 'calmfox_watch_decoys_flush';

	const VISIT    = 'decoy_visit';
	const LOGIN    = 'decoy_login';
	const ENDPOINT = 'decoy_endpoint';

	/** Rodzaje, o których dowiaduje się hub. Lista musi zgadzać się z `DecoyWatch::KINDS` w hubie. */
	const SIGNALLED = array(self::LOGIN, self::ENDPOINT);

	const MAX_LOG       = 50;
	const MAX_QUEUE     = 20;
	const LOG_DAYS      = 30;
	const MAX_AGENT     = 160;
	/** Zapisów na minutę z całej strony. Resztę gubimy, zanim dotknie bazy. */
	const RATE_PER_MINUTE = 30;
	/** Najwyżej jedno zgłoszenie do huba na tyle sekund; kolejne trafienia czekają w kolejce. */
	const SEND_EVERY = 60;

	/**
	 * Adresy-wabiki. Każda instalacja dostaje jeden, wybrany sekretem, żeby przynęty nie dało
	 * się rozpoznać po jednym stałym adresie na wszystkich stronach z tą wtyczką.
	 */
	const SLUGS = array('old-admin', 'backup-panel', 'staging-login', 'admin-backup', 'panel-old', 'dev-login', 'cms-old', 'admin-archive');

	/** Trasy-wabiki w spisie REST: przestrzeń nazw i ścieżka. */
	const ROUTES = array(
		array('backup/v1', '/export'),
		array('debug/v1', '/config'),
		array('internal/v1', '/users'),
		array('staging/v1', '/dump'),
	);

	public static function boot(): void {
		add_action(self::CRON, array(__CLASS__, 'flush'));
		if (!self::enabled()) {
			return;
		}
		add_filter('robots_txt', array(__CLASS__, 'robots'), 20, 2);
		add_action('wp_footer', array(__CLASS__, 'print_link'), 99);
		add_action('parse_request', array(__CLASS__, 'maybe_serve_page'), 1);
		add_action('rest_api_init', array(__CLASS__, 'register_routes'));
	}

	public static function label(): string {
		return __('Przynęty', 'calmfox-watch');
	}

	public static function description(): string {
		return __('Na stronie pojawia się ukryty odnośnik, wpis w robots.txt, fałszywy formularz logowania i fałszywy adres API. Odwiedzający ich nie widzi i nie ma jak na nie trafić. Użycie przynęty oznacza, że automat albo człowiek czyta kod strony w poszukiwaniu wejścia: takie trafienie otwiera zdarzenie w panelu. Przynęta nie daje dostępu do niczego. Do panelu trafia sieć źródłowa bez pełnego adresu, a treść wpisana w formularz nie jest zapisywana.', 'calmfox-watch');
	}

	/** Sam przełącznik, bez sprawdzania połączenia i pakietu. */
	public static function chosen(): bool {
		return (bool) Calmfox_Watch_Settings::get('decoys');
	}

	public static function enabled(): bool {
		return self::chosen()
			&& (bool) Calmfox_Watch_Settings::get('connected')
			&& Calmfox_Watch_Modules::plan_allows()
			&& '' !== (string) Calmfox_Watch_Settings::get('secret');
	}

	/** Adres-wabik tej instalacji, np. `old-admin`. */
	public static function slug(): string {
		$stored = (string) Calmfox_Watch_Settings::get('decoy_slug');

		return in_array($stored, self::SLUGS, true) ? $stored : self::SLUGS[self::pick('slug', count(self::SLUGS))];
	}

	/**
	 * Wybór adresu przy włączaniu: pierwszy z listy (od miejsca wskazanego sekretem),
	 * pod którym strona nie ma własnej treści. Zajęty adres zasłoniłby prawdziwą podstronę.
	 *
	 * @param callable(string): bool $taken
	 */
	public static function choose_slug(callable $taken): string {
		$count = count(self::SLUGS);
		$start = self::pick('slug', $count);
		for ($i = 0; $i < $count; ++$i) {
			$slug = self::SLUGS[($start + $i) % $count];
			if (!$taken($slug)) {
				return $slug;
			}
		}

		return '';
	}

	/** @return array{0: string, 1: string} */
	public static function route(): array {
		return self::ROUTES[self::pick('route', count(self::ROUTES))];
	}

	private static function pick(string $what, int $count): int {
		$hash = hash_hmac('sha256', 'decoy|'.$what, (string) Calmfox_Watch_Settings::get('secret'));

		return (int) (hexdec(substr($hash, 0, 6)) % $count);
	}

	public static function page_url(): string {
		return home_url('/'.self::slug().'/');
	}

	/** Wpis trafia do pierwszej grupy `User-agent: *`; gdy jej nie ma, dostaje własną. */
	public static function robots(string $output, $public = true): string {
		$path = (string) wp_parse_url(self::page_url(), PHP_URL_PATH);
		$line = 'Disallow: '.$path;
		if (false !== strpos($output, $line)) {
			return $output;
		}
		$count  = 0;
		$result = preg_replace('/^(User-agent:\s*\*\s*)$/mi', "$1\n".$line, $output, 1, $count);

		return 1 === $count && is_string($result) ? $result : rtrim($output)."\n\nUser-agent: *\n".$line."\n";
	}

	/**
	 * Odnośnik jest ukryty dwojako: atrybutem `hidden` (działa przy polityce CSP, która
	 * odrzuca style w atrybutach) i stylem w atrybucie (działa, gdy motyw nadpisuje
	 * `display` dla wszystkich odnośników). Czytniki ekranu i klawiatura go pomijają.
	 */
	public static function print_link(): void {
		if (is_admin() || is_feed() || is_embed()) {
			return;
		}
		echo self::link_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- zbudowane z esc_url i stałych
	}

	public static function link_html(): string {
		return '<a href="'.esc_url(self::page_url()).'" rel="nofollow" hidden style="display:none" aria-hidden="true" tabindex="-1">Admin</a>'."\n";
	}

	/** Ścieżka żądania względem adresu strony, bez ukośników na końcach. */
	public static function relative_path(string $request_uri): string {
		$path = (string) wp_parse_url($request_uri, PHP_URL_PATH);
		$home = trim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
		$path = trim($path, '/');
		if ('' !== $home && 0 === strpos($path.'/', $home.'/')) {
			$path = trim(substr($path, strlen($home)), '/');
		}

		return strtolower($path);
	}

	public static function maybe_serve_page(): void {
		$uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
		if (self::relative_path($uri) !== self::slug()) {
			return;
		}
		$posted = isset($_SERVER['REQUEST_METHOD']) && 'POST' === strtoupper((string) $_SERVER['REQUEST_METHOD']);
		self::hit($posted ? self::LOGIN : self::VISIT);

		if (!defined('DONOTCACHEPAGE')) {
			define('DONOTCACHEPAGE', true);
		}
		status_header($posted ? 401 : 200);
		nocache_headers();
		header('Content-Type: text/html; charset=utf-8');
		header('X-Robots-Tag: noindex, nofollow');
		echo self::page_html($posted); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- treść stała
		exit;
	}

	/** Formularz, który niczego nie loguje. Pola mają zwykłe nazwy, bo po nich szuka automat. */
	public static function page_html(bool $rejected): string {
		$error = $rejected ? '<p role="alert">Invalid username or password.</p>' : '';

		return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="robots" content="noindex, nofollow">'
			.'<meta name="viewport" content="width=device-width, initial-scale=1"><title>Sign in</title></head><body>'
			.'<main><h1>Sign in</h1>'.$error.'<form method="post" action="">'
			.'<p><label>Username <input type="text" name="username" autocomplete="off"></label></p>'
			.'<p><label>Password <input type="password" name="password" autocomplete="off"></label></p>'
			.'<p><button type="submit">Sign in</button></p></form></main></body></html>';
	}

	public static function register_routes(): void {
		list($namespace, $path) = self::route();
		register_rest_route($namespace, $path, array(
			'methods'             => array('GET', 'POST', 'PUT', 'PATCH', 'DELETE'),
			'callback'            => array(__CLASS__, 'handle_route'),
			'permission_callback' => '__return_true', // odmowa wychodzi z callbacku, razem z zapisem trafienia
		));
	}

	/** Odpowiedź taka sama jak przy każdej chronionej trasie rdzenia. */
	public static function handle_route() {
		self::hit(self::ENDPOINT);
		$response = new WP_REST_Response(array(
			'code'    => 'rest_forbidden',
			'message' => 'Sorry, you are not allowed to do that.',
			'data'    => array('status' => 401),
		), 401);
		$response->header('Cache-Control', 'no-store, max-age=0');
		$response->header('X-Robots-Tag', 'noindex, nofollow');

		return $response;
	}

	/** Trafienie z bieżącego żądania. Administrator oglądający własną przynętę nie jest trafieniem. */
	public static function hit(string $kind): void {
		if (function_exists('current_user_can') && current_user_can('manage_options')) {
			return;
		}
		$ip    = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
		$agent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) wp_unslash($_SERVER['HTTP_USER_AGENT']) : '';
		// Za odwrotnym proxy REMOTE_ADDR to adres proxy. Nagłówkom przekazującym adres nie ufamy
		// z automatu, bo ustawia je każdy; strona za znanym proxy wskazuje adres filtrem.
		$ip = (string) apply_filters('calmfox_watch_client_ip', $ip);

		self::record($kind, $ip, $agent);
	}

	public static function record(string $kind, string $ip, string $agent): void {
		if (!in_array($kind, array(self::VISIT, self::LOGIN, self::ENDPOINT), true) || !self::take_rate_slot()) {
			return;
		}
		$now   = Calmfox_Watch_Activity::now();
		$agent = self::agent($agent);
		$ip    = false === @inet_pton($ip) ? '' : $ip;
		$state = self::state();

		array_unshift($state['log'], array('kind' => $kind, 'at' => $now, 'ip' => $ip, 'agent' => $agent));
		$state['log'] = self::pruned_log($state['log'], $now);

		$signalled = in_array($kind, self::SIGNALLED, true);
		if ($signalled) {
			$network = self::network($ip);
			$key     = $kind.'|'.$network;
			if (isset($state['queue'][$key])) {
				++$state['queue'][$key]['count'];
			} elseif (count($state['queue']) < self::MAX_QUEUE) {
				$state['queue'][$key] = array('kind' => $kind, 'at' => $now, 'network' => $network, 'agent' => $agent, 'count' => 1);
			}
		}
		update_option(self::OPTION, $state, false);

		if ($signalled) {
			self::flush();
		}
	}

	/**
	 * Wysyłka kolejki do huba. Nieudana zostawia kolejkę i ustawia ponowienie: trafienie,
	 * o którym hub się nie dowiedział, jest warte więcej niż oszczędzone żądanie.
	 */
	public static function flush(): void {
		$state = self::state();
		if (array() === $state['queue'] || !self::enabled()) {
			return;
		}
		if (false !== get_transient(self::THROTTLE)) {
			self::retry_in(self::SEND_EVERY + 10);

			return;
		}
		set_transient(self::THROTTLE, 1, self::SEND_EVERY);

		$events = array();
		foreach ($state['queue'] as $event) {
			$events[] = array(
				'kind'    => $event['kind'],
				'at'      => gmdate('c', (int) $event['at']),
				'network' => '' !== $event['network'] ? $event['network'] : null,
				'agent'   => '' !== $event['agent'] ? $event['agent'] : null,
				'count'   => (int) $event['count'],
			);
		}
		$response = wp_remote_post(calmfox_watch_api_url().'/api/public/plugin/signal', array(
			'timeout' => 4,
			'headers' => array('Content-Type' => 'application/json'),
			'body'    => wp_json_encode(array(
				'token'  => (string) Calmfox_Watch_Settings::get('install_token'),
				'key'    => (string) Calmfox_Watch_Settings::get('secret'),
				'cms'    => 'WordPress',
				'schema' => 1,
				'events' => $events,
			)),
		));

		if (is_wp_error($response) || 204 !== (int) wp_remote_retrieve_response_code($response)) {
			self::retry_in(5 * MINUTE_IN_SECONDS);

			return;
		}
		$state['queue']        = array();
		$state['last_sent_at'] = Calmfox_Watch_Activity::now();
		update_option(self::OPTION, $state, false);
	}

	/**
	 * Sieć zamiast adresu: IPv4 obcięte do /24, IPv6 do /48. Wystarcza do blokady na zaporze
	 * i do powiązania zgłoszeń, a nie wskazuje pojedynczego urządzenia.
	 */
	public static function network(string $ip): string {
		$packed = @inet_pton($ip);
		if (false === $packed) {
			return '';
		}
		$keep   = 4 === strlen($packed) ? 3 : 6;
		$masked = substr($packed, 0, $keep).str_repeat("\0", strlen($packed) - $keep);

		return inet_ntop($masked).'/'.($keep * 8);
	}

	/** @return array<int, array{kind: string, at: int, ip: string, agent: string}> */
	public static function log(): array {
		return self::state()['log'];
	}

	public static function kind_label(string $kind): string {
		switch ($kind) {
			case self::LOGIN:
				return __('Wysłany formularz logowania', 'calmfox-watch');
			case self::ENDPOINT:
				return __('Wywołany adres API', 'calmfox-watch');
			default:
				return __('Wejście na adres', 'calmfox-watch');
		}
	}

	public static function forget(): void {
		delete_option(self::OPTION);
		delete_transient(self::RATE);
		delete_transient(self::THROTTLE);
	}

	/** @return array{log: array<int, array<string, mixed>>, queue: array<string, array<string, mixed>>, last_sent_at: int} */
	private static function state(): array {
		$stored = get_option(self::OPTION, array());
		$stored = is_array($stored) ? $stored : array();

		return array(
			'log'          => isset($stored['log']) && is_array($stored['log']) ? array_values($stored['log']) : array(),
			'queue'        => isset($stored['queue']) && is_array($stored['queue']) ? $stored['queue'] : array(),
			'last_sent_at' => (int) ($stored['last_sent_at'] ?? 0),
		);
	}

	/**
	 * @param array<int, array<string, mixed>> $log
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function pruned_log(array $log, int $now): array {
		$oldest = $now - self::LOG_DAYS * DAY_IN_SECONDS;
		$log    = array_filter($log, static function ($entry) use ($oldest): bool {
			return is_array($entry) && (int) ($entry['at'] ?? 0) >= $oldest;
		});

		return array_slice(array_values($log), 0, self::MAX_LOG);
	}

	private static function agent(string $raw): string {
		$clean = trim((string) preg_replace('/[^\x20-\x7E]+/', ' ', $raw));

		return substr($clean, 0, self::MAX_AGENT);
	}

	private static function retry_in(int $seconds): void {
		if (function_exists('wp_next_scheduled') && false === wp_next_scheduled(self::CRON)) {
			wp_schedule_single_event(time() + $seconds, self::CRON);
		}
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
}
