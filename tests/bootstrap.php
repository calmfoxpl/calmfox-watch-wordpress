<?php

/**
 * Środowisko testów bez WordPressa: garść funkcji rdzenia podstawiona atrapami,
 * opcje i transienty w pamięci, a HTTP z kolejki odpowiedzi (Calmfox_Watch_Test_Http),
 * która zapisuje też każde wysłane żądanie. Dzięki temu test sprawdza dokładnie to,
 * co wtyczka wysłałaby do huba, bez sieci i bez bazy.
 *
 * Atrapy są celowo głupie. `wp_kses_post` nie udaje prawdziwego filtra: wycina
 * <script> i zapisuje, że został wywołany. Test pilnuje więc, ŻE treść z huba
 * przechodzi przez filtr, a nie tego, jak filtruje WordPress.
 */

declare(strict_types=1);

// Plik trafia do paczki razem z wtyczką; wywołany przez serwer WWW ma nie robić nic.
if ('cli' !== PHP_SAPI) {
	exit;
}

define('ABSPATH', __DIR__.'/');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WEEK_IN_SECONDS', 604800);
define('CALMFOX_WATCH_DIR', dirname(__DIR__).'/');

final class WP_Error {

	/** @var string */
	private $message;

	public function __construct(string $code = '', string $message = '') {
		$this->message = $message;
	}

	public function get_error_message(): string {
		return $this->message;
	}
}

final class Calmfox_Watch_Test_Http {

	/** @var array<int, array{method: string, url: string, args: array<string, mixed>}> */
	public static $requests = array();

	/** @var array<string, array<int, mixed>> Kolejki odpowiedzi pod fragmentem adresu. */
	private static $responses = array();

	public static function reset(): void {
		self::$requests  = array();
		self::$responses = array();
	}

	/** @param mixed $body Tablica pójdzie jako JSON, tekst dosłownie. */
	public static function respond(string $url_part, int $code, $body): void {
		self::$responses[$url_part][] = array(
			'response' => array('code' => $code),
			'body'     => is_string($body) ? $body : json_encode($body),
		);
	}

	public static function fail(string $url_part, string $message): void {
		self::$responses[$url_part][] = new WP_Error('http_request_failed', $message);
	}

	/**
	 * @param array<string, mixed> $args
	 *
	 * @return mixed
	 */
	public static function send(string $method, string $url, array $args) {
		self::$requests[] = array('method' => $method, 'url' => $url, 'args' => $args);
		foreach (self::$responses as $url_part => $queue) {
			if (false !== strpos($url, $url_part) && array() !== $queue) {
				return array_shift(self::$responses[$url_part]);
			}
		}

		throw new RuntimeException('Test nie przewidział żądania: '.$method.' '.$url);
	}

	/** @return array<int, array{method: string, url: string, args: array<string, mixed>}> */
	public static function sent_to(string $url_part): array {
		return array_values(array_filter(self::$requests, static function (array $request) use ($url_part): bool {
			return false !== strpos($request['url'], $url_part);
		}));
	}
}

final class Calmfox_Watch_Test_State {

	/** @var array<string, mixed> */
	public static $options = array();

	/** @var array<string, mixed> */
	public static $transients = array();

	/** @var string */
	public static $user_locale = 'pl_PL';

	/** @var bool */
	public static $textdomain_loaded = false;

	/** @var int */
	public static $kses_calls = 0;

	/** @var array<string, int> Zaplanowane zdarzenia crona: nazwa => czas. */
	public static $scheduled = array();

	public static function reset(): void {
		self::$options           = array();
		self::$transients        = array();
		self::$user_locale       = 'pl_PL';
		self::$textdomain_loaded = false;
		self::$kses_calls        = 0;
		self::$scheduled         = array();
	}
}

function wp_remote_get(string $url, array $args = array()) {
	return Calmfox_Watch_Test_Http::send('GET', $url, $args);
}

function wp_remote_post(string $url, array $args = array()) {
	return Calmfox_Watch_Test_Http::send('POST', $url, $args);
}

function is_wp_error($thing): bool {
	return $thing instanceof WP_Error;
}

function wp_remote_retrieve_response_code($response) {
	return is_array($response) ? $response['response']['code'] : '';
}

function wp_remote_retrieve_body($response): string {
	return is_array($response) ? (string) $response['body'] : '';
}

function wp_json_encode($data) {
	return json_encode($data);
}

function get_option(string $name, $default = false) {
	return array_key_exists($name, Calmfox_Watch_Test_State::$options) ? Calmfox_Watch_Test_State::$options[$name] : $default;
}

function update_option(string $name, $value, $autoload = null): bool {
	Calmfox_Watch_Test_State::$options[$name] = $value;

	return true;
}

function get_transient(string $name) {
	return array_key_exists($name, Calmfox_Watch_Test_State::$transients) ? Calmfox_Watch_Test_State::$transients[$name] : false;
}

function set_transient(string $name, $value, int $expiration = 0): bool {
	Calmfox_Watch_Test_State::$transients[$name] = $value;

	return true;
}

function delete_transient(string $name): bool {
	unset(Calmfox_Watch_Test_State::$transients[$name]);

	return true;
}

function get_user_locale(): string {
	return Calmfox_Watch_Test_State::$user_locale;
}

function is_textdomain_loaded(string $domain): bool {
	return Calmfox_Watch_Test_State::$textdomain_loaded;
}

function home_url(string $path = ''): string {
	return 'https://sklep.example'.$path;
}

function rest_url(string $path = ''): string {
	return 'https://sklep.example/wp-json/'.ltrim($path, '/');
}

function wp_parse_url(string $url, int $component = -1) {
	return parse_url($url, $component);
}

function add_query_arg($key, $value, string $url): string {
	return $url.(false === strpos($url, '?') ? '?' : '&').rawurlencode((string) $key).'='.rawurlencode((string) $value);
}

function untrailingslashit(string $value): string {
	return rtrim($value, '/\\');
}

function apply_filters(string $hook, $value) {
	return $value;
}

function wp_generate_password(int $length = 12, bool $special_chars = true, bool $extra_special_chars = false): string {
	return substr(str_repeat('n0nce', 10), 0, $length);
}

function __(string $text, string $domain = 'default'): string {
	return $text;
}

function esc_html__(string $text, string $domain = 'default'): string {
	return esc_html($text);
}

function esc_html(string $text): string {
	return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function esc_attr(string $text): string {
	return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
}

function wp_kses_post(string $html): string {
	++Calmfox_Watch_Test_State::$kses_calls;

	return (string) preg_replace('#<script\b.*?</script>#is', '', $html);
}

function wp_unslash($value) {
	return is_string($value) ? stripslashes($value) : $value;
}

function esc_url(string $url): string {
	return htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
}

function wp_next_scheduled(string $hook) {
	return isset(Calmfox_Watch_Test_State::$scheduled[$hook]) ? Calmfox_Watch_Test_State::$scheduled[$hook] : false;
}

function wp_schedule_single_event(int $timestamp, string $hook): bool {
	Calmfox_Watch_Test_State::$scheduled[$hook] = $timestamp;

	return true;
}

function delete_option(string $name): bool {
	unset(Calmfox_Watch_Test_State::$options[$name]);

	return true;
}

function wp_strip_all_tags(string $text): string {
	return trim(strip_tags($text));
}

function _n(string $single, string $plural, int $number, string $domain = 'default'): string {
	return 1 === $number ? $single : $plural;
}

function wp_date(string $format, int $timestamp): string {
	return gmdate($format, $timestamp);
}

final class WP_REST_Response {

	/** @var mixed */
	public $data;

	/** @var int */
	public $status;

	/** @var array<string, string> */
	public $headers = array();

	/** @param mixed $data */
	public function __construct($data = null, int $status = 200) {
		$this->data   = $data;
		$this->status = $status;
	}

	public function header(string $name, string $value): void {
		$this->headers[$name] = $value;
	}
}

final class Calmfox_Watch_Test_Request {

	/** @var string */
	private $body;

	public function __construct(string $body) {
		$this->body = $body;
	}

	public function get_body(): string {
		return $this->body;
	}
}

/**
 * Sklep i formularze: testy uruchamiają się bez WordPressa, więc obecność WooCommerce
 * i Contact Form 7 udajemy atrapami. Moduły sprawdzają je przez class_exists/defined,
 * czyli dokładnie tak, jak na żywej stronie.
 */
class WooCommerce {
}

define('WPCF7_VERSION', '6.0.1');

function wc_get_cart_url(): string {
	return 'https://sklep.example/koszyk/';
}

function calmfox_watch_api_url(): string {
	return 'https://hub.example';
}

require_once __DIR__.'/../includes/class-settings.php';
require_once __DIR__.'/../includes/class-hub.php';
require_once __DIR__.'/../includes/class-agreements.php';
require_once __DIR__.'/../includes/class-activity.php';
require_once __DIR__.'/../includes/class-modules.php';
require_once __DIR__.'/../includes/class-front.php';
require_once __DIR__.'/../includes/class-decoys.php';
