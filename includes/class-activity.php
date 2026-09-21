<?php
defined('ABSPATH') || exit;

/**
 * Liczniki ruchu w sklepie i w formularzach, godzina po godzinie.
 *
 * Po co, skoro jest strażnik frontu: gdy skrypt wysypie koszyk, żądanie
 * „dodaj do koszyka" w ogóle nie wychodzi z przeglądarki. Serwer nie widzi
 * wtedy błędu, widzi CISZĘ, i ta cisza jest tu sygnałem: zero dodań do koszyka
 * o porze, w której zwykle jest ich kilkanaście. Porównujemy zawsze z tym samym
 * oknem godzinowym z poprzednich dni, bo sklep o trzeciej w nocy milczy
 * z natury, a o dwudziestej nie powinien.
 *
 * Checki mają wyłącznie stan ok albo warn. `fail` przełączyłby endpoint na 503,
 * a sonda ogłosiłaby awarię całej strony, choć strona odpowiada. Zdarzenie
 * otwiera hub na podstawie samego checku (rodzaj „błąd krytyczny").
 *
 * Zapis to odczyt, zmiana i zapis jednej opcji. Przy dwóch zdarzeniach w tej
 * samej milisekundzie jedno może przepaść. Świadomie: licznik ma odróżnić
 * „kilkanaście" od „zero", a nie prowadzić księgowość.
 */
final class Calmfox_Watch_Activity {

	const OPTION = 'calmfox_watch_activity';

	/** Godzin historii: tydzień porównań + doba zapasu. */
	const KEEP_HOURS = 192;
	/** Okno oceny ruchu w sklepie. */
	const WINDOW_HOURS = 3;
	/** Od tylu dni historii wolno mówić o „zwykłym poziomie”. */
	const BASELINE_DAYS = 3;
	const COMPARE_DAYS  = 7;

	/** Progi: poniżej nich ruch jest za mały, żeby brak zdarzeń cokolwiek znaczył. */
	const MIN_EXPECTED_CART   = 5.0;
	const MIN_EXPECTED_ORDERS = 3.0;
	const MIN_EXPECTED_FORMS  = 4.0;
	const MIN_FAILED_ORDERS   = 3;

	const METRICS = array('cart', 'order', 'order_failed', 'checkout_error', 'form', 'form_failed');

	/** @var callable|null Zegar podmieniany w testach. */
	public static $clock = null;

	public static function boot(): void {
		if (!Calmfox_Watch_Settings::get('connected')) {
			return; // bez połączenia nikt tych liczb nie czyta, szkoda zapisów przy każdym koszyku
		}

		// WooCommerce: koszyk klasyczny i blokowy (Store API) wołają tę samą akcję.
		add_action('woocommerce_add_to_cart', array(__CLASS__, 'on_cart'));
		add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'on_order'));
		add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'on_order'));
		add_action('woocommerce_order_status_failed', array(__CLASS__, 'on_order_failed'));
		add_action('woocommerce_after_checkout_validation', array(__CLASS__, 'on_checkout_validation'), 99, 2);

		// Formularze: każdy system ma własną akcję „zgłoszenie przyjęte".
		add_action('wpcf7_mail_sent', array(__CLASS__, 'on_form'));
		add_action('wpcf7_mail_failed', array(__CLASS__, 'on_form_failed'));
		add_action('gform_after_submission', array(__CLASS__, 'on_form'));
		add_action('wpforms_process_complete', array(__CLASS__, 'on_form'));
		add_action('elementor_pro/forms/new_record', array(__CLASS__, 'on_form'));
		add_action('fluentform/submission_inserted', array(__CLASS__, 'on_form'));
		add_action('fluentform_submission_inserted', array(__CLASS__, 'on_form'));
		add_action('frm_after_create_entry', array(__CLASS__, 'on_form'));

		// Poczta: formularz, który przyjmuje zgłoszenie i nie wysyła maila, wygląda
		// z zewnątrz na działający. Tylko tu widać, że wiadomość nie wyszła.
		add_action('wp_mail_failed', array(__CLASS__, 'on_mail_failed'));
		add_action('wp_mail_succeeded', array(__CLASS__, 'on_mail_succeeded'));
	}

	public static function on_cart(): void {
		self::bump('cart');
	}

	public static function on_order(): void {
		self::bump('order');
	}

	public static function on_order_failed(): void {
		self::bump('order_failed');
	}

	/**
	 * @param mixed $data
	 * @param mixed $errors WP_Error z błędami walidacji
	 */
	public static function on_checkout_validation($data = null, $errors = null): void {
		if (is_object($errors) && method_exists($errors, 'has_errors') && $errors->has_errors()) {
			self::bump('checkout_error');
		}
	}

	public static function on_form(): void {
		self::bump('form');
	}

	public static function on_form_failed(): void {
		self::bump('form_failed');
	}

	/** @param mixed $error WP_Error z PHPMailera */
	public static function on_mail_failed($error = null): void {
		$message = is_object($error) && method_exists($error, 'get_error_message') ? (string) $error->get_error_message() : '';
		$state   = self::state();
		$state['mail']['fail_at']  = self::now();
		$state['mail']['fail_msg'] = self::scrub($message);
		self::save($state);
	}

	public static function on_mail_succeeded(): void {
		$state = self::state();
		$state['mail']['ok_at'] = self::now();
		self::save($state);
	}

	public static function bump(string $metric): void {
		if (!in_array($metric, self::METRICS, true)) {
			return;
		}
		$state = self::state();
		$hour  = self::hour(self::now());
		if (!isset($state['hours'][$hour])) {
			$state['hours'][$hour] = array();
		}
		$state['hours'][$hour][$metric] = (int) ($state['hours'][$hour][$metric] ?? 0) + 1;
		self::save($state);
	}

	// ── Ocena ────────────────────────────────────────────────────────────

	/**
	 * Checki do sekcji health. Pusta lista, gdy nie ma czego pilnować: brak
	 * WooCommerce to brak checku sklepu, a nie „sklep ok”.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function checks(): array {
		if (!Calmfox_Watch_Settings::get('connected')) {
			return array();
		}
		$checks = array();
		if (self::has_shop()) {
			$shop = self::shop_check();
			if (null !== $shop) {
				$checks[] = $shop;
			}
		}
		$forms = self::form_check();
		if (null !== $forms) {
			$checks[] = $forms;
		}

		return $checks;
	}

	/** @return array<string, mixed>|null null = za krótka historia, nie ma z czym porównywać */
	public static function shop_check(): ?array {
		if (!self::has_baseline()) {
			return null;
		}
		$cart     = self::observed('cart');
		$orders   = self::observed('order');
		$failed   = self::observed('order_failed');
		$usualCart   = self::expected('cart');
		$usualOrders = self::expected('order');

		$check = array('id' => 'shop_activity', 'label' => __('Ruch w koszyku i zamówieniach', 'calmfox-watch'));

		if ($usualCart >= self::MIN_EXPECTED_CART && 0 === $cart) {
			return $check + array(
				'status' => 'warn',
				/* translators: 1: okno w godzinach, 2: zwykła liczba dodań */
				'detail' => sprintf(__('Od %1$d godzin nikt nie dodał produktu do koszyka, a zwykle o tej porze jest ich około %2$d. Tak wygląda koszyk wyłączony przez błąd skryptu albo wtyczki.', 'calmfox-watch'), self::WINDOW_HOURS, (int) round($usualCart)),
				'fix'    => __('Dodaj produkt do koszyka w oknie prywatnym. Jeśli nie działa, cofnij ostatnią zmianę na stronie produktu lub koszyka.', 'calmfox-watch'),
			);
		}
		if ($usualOrders >= self::MIN_EXPECTED_ORDERS && 0 === $orders && $cart >= 3) {
			return $check + array(
				'status' => 'warn',
				/* translators: 1: okno w godzinach, 2: dodania do koszyka, 3: zwykła liczba zamówień */
				'detail' => sprintf(__('W ciągu %1$d godzin klienci dodali do koszyka %2$d razy i nie złożyli żadnego zamówienia, a zwykle o tej porze zamówień jest około %3$d.', 'calmfox-watch'), self::WINDOW_HOURS, $cart, (int) round($usualOrders)),
				'fix'    => __('Przejdź zamówienie do kroku płatności w oknie prywatnym i sprawdź, czy formularz zamówienia się wysyła.', 'calmfox-watch'),
			);
		}
		if ($failed >= self::MIN_FAILED_ORDERS && $failed > $orders) {
			return $check + array(
				'status' => 'warn',
				/* translators: 1: nieudane, 2: okno w godzinach, 3: udane */
				'detail' => sprintf(__('%1$d nieudanych płatności w ciągu %2$d godzin, udanych zamówień: %3$d.', 'calmfox-watch'), $failed, self::WINDOW_HOURS, $orders),
				'fix'    => __('Sprawdź w panelu bramki płatności, czy przyjmuje transakcje, i czy klucze w WooCommerce są aktualne.', 'calmfox-watch'),
			);
		}

		return $check + array(
			'status' => 'ok',
			/* translators: 1: okno w godzinach, 2: dodania, 3: zamówienia */
			'detail' => sprintf(__('Ostatnie %1$d godziny: %2$d dodań do koszyka, %3$d zamówień.', 'calmfox-watch'), self::WINDOW_HOURS, $cart, $orders),
		);
	}

	/** @return array<string, mixed>|null */
	public static function form_check(): ?array {
		$state = self::state();
		$now   = self::now();
		$mail  = $state['mail'];
		$check = array('id' => 'form_delivery', 'label' => __('Formularze i wysyłka poczty', 'calmfox-watch'));

		$failAt = (int) ($mail['fail_at'] ?? 0);
		if ($failAt > (int) ($mail['ok_at'] ?? 0) && $failAt >= $now - DAY_IN_SECONDS) {
			$reason = (string) ($mail['fail_msg'] ?? '');

			return $check + array(
				'status' => 'warn',
				'detail' => '' !== $reason
					/* translators: %s: komunikat serwera poczty */
					? sprintf(__('Ostatnia wiadomość wysyłana przez tę stronę nie wyszła: %s. Formularze mogą przyjmować zgłoszenia, których nikt nie dostanie.', 'calmfox-watch'), mb_substr($reason, 0, 140))
					: __('Ostatnia wiadomość wysyłana przez tę stronę nie wyszła. Formularze mogą przyjmować zgłoszenia, których nikt nie dostanie.', 'calmfox-watch'),
				'fix'    => __('Sprawdź ustawienia wysyłki poczty (wtyczka SMTP, login i hasło skrzynki) i wyślij formularz testowo.', 'calmfox-watch'),
			);
		}

		if (!self::has_forms()) {
			return null;
		}

		$sent   = self::sum('form', DAY_IN_SECONDS / HOUR_IN_SECONDS);
		$failed = self::sum('form_failed', DAY_IN_SECONDS / HOUR_IN_SECONDS);
		if ($failed > 0 && 0 === $sent) {
			return $check + array(
				'status' => 'warn',
				/* translators: %d: liczba */
				'detail' => sprintf(__('Formularz nie wysłał wiadomości %d razy w ciągu doby i żadna nie wyszła.', 'calmfox-watch'), $failed),
				'fix'    => __('Sprawdź ustawienia poczty w formularzu (adres nadawcy, odbiorca) i wtyczce SMTP.', 'calmfox-watch'),
			);
		}

		if (self::has_baseline()) {
			$usual = self::usual_daily('form');
			if ($usual >= self::MIN_EXPECTED_FORMS && 0 === $sent) {
				return $check + array(
					'status' => 'warn',
					/* translators: %d: zwykła liczba zgłoszeń */
					'detail' => sprintf(__('Od doby nikt nie wysłał formularza, a zwykle przychodzi około %d zgłoszeń dziennie.', 'calmfox-watch'), (int) round($usual)),
					'fix'    => __('Wyślij formularz testowo w oknie prywatnym i sprawdź, czy pojawia się potwierdzenie.', 'calmfox-watch'),
				);
			}
		}

		return $check + array(
			'status' => 'ok',
			/* translators: %d: liczba */
			'detail' => sprintf(__('Ostatnia doba: %d wysłanych formularzy.', 'calmfox-watch'), $sent),
		);
	}

	/**
	 * Podsumowanie ostatniej doby do bloku `front` w payloadzie: liczby,
	 * które hub dopisuje do opisu zdarzenia.
	 *
	 * @return array<string, int|string|null>
	 */
	public static function summary(): array {
		$hours = DAY_IN_SECONDS / HOUR_IN_SECONDS;
		$state = self::state();

		return array(
			'since'          => $state['since'] > 0 ? gmdate('c', (int) $state['since']) : null,
			'cart'           => self::sum('cart', $hours),
			'orders'         => self::sum('order', $hours),
			'failedOrders'   => self::sum('order_failed', $hours),
			'checkoutErrors' => self::sum('checkout_error', $hours),
			'forms'          => self::sum('form', $hours),
			'formsFailed'    => self::sum('form_failed', $hours),
			'mailFailedAt'   => (int) ($state['mail']['fail_at'] ?? 0) > 0 ? gmdate('c', (int) $state['mail']['fail_at']) : null,
		);
	}

	/**
	 * Suma z bieżącego okna. Ostatnia godzina jest w toku, więc okno kończy się TERAZ,
	 * a nie na pełnej godzinie: czekanie na domknięcie godziny opóźniałoby alarm.
	 */
	public static function observed(string $metric): int {
		return self::sum($metric, self::WINDOW_HOURS);
	}

	/**
	 * Zwykły poziom w tym samym oknie: średnia z poprzednich dni, tylko tych,
	 * które mieszczą się w historii. Okno bieżące jest krótsze o niedokończoną
	 * godzinę, więc średnią skalujemy do tej samej długości.
	 */
	public static function expected(string $metric): float {
		$now  = self::now();
		$hour = self::hour($now);
		$fill = (self::WINDOW_HOURS - 1 + ($now - $hour) / HOUR_IN_SECONDS) / self::WINDOW_HOURS;

		$state = self::state();
		$sums  = array();
		for ($day = 1; $day <= self::COMPARE_DAYS; ++$day) {
			$end = $hour - $day * DAY_IN_SECONDS;
			if ($end - (self::WINDOW_HOURS - 1) * HOUR_IN_SECONDS < self::hour((int) $state['since'])) {
				break;
			}
			$sum = 0;
			for ($i = 0; $i < self::WINDOW_HOURS; ++$i) {
				$sum += (int) ($state['hours'][$end - $i * HOUR_IN_SECONDS][$metric] ?? 0);
			}
			$sums[] = $sum;
		}

		return array() === $sums ? 0.0 : array_sum($sums) / count($sums) * $fill;
	}

	/** Średnia dzienna z pełnych dób historii (bez bieżącej). */
	public static function usual_daily(string $metric): float {
		$state = self::state();
		$days  = min(self::COMPARE_DAYS, (int) floor((self::now() - (int) $state['since']) / DAY_IN_SECONDS) - 1);
		if ($days < 1) {
			return 0.0;
		}
		$total = self::sum($metric, ($days + 1) * 24) - self::sum($metric, 24);

		return $total / $days;
	}

	/** Suma z ostatnich N godzin, licząc bieżącą (niedokończoną). */
	public static function sum(string $metric, int $hours): int {
		$state = self::state();
		$hour  = self::hour(self::now());
		$sum   = 0;
		for ($i = 0; $i < $hours; ++$i) {
			$sum += (int) ($state['hours'][$hour - $i * HOUR_IN_SECONDS][$metric] ?? 0);
		}

		return $sum;
	}

	public static function has_baseline(): bool {
		$since = (int) self::state()['since'];

		return $since > 0 && self::now() - $since >= self::BASELINE_DAYS * DAY_IN_SECONDS;
	}

	public static function has_shop(): bool {
		return class_exists('WooCommerce');
	}

	public static function has_forms(): bool {
		return defined('WPCF7_VERSION') || class_exists('GFForms') || function_exists('wpforms')
			|| defined('ELEMENTOR_PRO_VERSION') || defined('FLUENTFORM') || class_exists('FrmAppHelper');
	}

	// ── Przechowywanie ──────────────────────────────────────────────────

	/** @return array{since: int, hours: array<int, array<string, int>>, mail: array<string, mixed>} */
	public static function state(): array {
		$stored = get_option(self::OPTION, array());
		$stored = is_array($stored) ? $stored : array();

		return array(
			'since' => (int) ($stored['since'] ?? 0),
			'hours' => is_array($stored['hours'] ?? null) ? $stored['hours'] : array(),
			'mail'  => is_array($stored['mail'] ?? null) ? $stored['mail'] : array(),
		);
	}

	/**
	 * Liczenie rusza z pierwszym zapisem albo z pierwszym odczytem przez hub:
	 * od tej chwili cisza zaczyna coś znaczyć. Sklep, w którym nikt nic nie kupił
	 * od instalacji wtyczki, i tak dostaje punkt odniesienia.
	 */
	public static function start(): void {
		$state = self::state();
		if (0 === $state['since']) {
			self::save($state);
		}
	}

	/** @param array{since: int, hours: array<int, array<string, int>>, mail: array<string, mixed>} $state */
	private static function save(array $state): void {
		if (0 === $state['since']) {
			$state['since'] = self::now();
		}
		$oldest = self::hour(self::now()) - (self::KEEP_HOURS - 1) * HOUR_IN_SECONDS;
		foreach (array_keys($state['hours']) as $hour) {
			if ((int) $hour < $oldest) {
				unset($state['hours'][$hour]);
			}
		}
		update_option(self::OPTION, $state, false);
	}

	/**
	 * Komunikat PHPMailera potrafi zawierać adres odbiorcy („The following
	 * recipients failed: jan@…"). Do huba jedzie przyczyna, nie adresy.
	 */
	public static function scrub(string $message): string {
		$message = (string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[adres]', $message);

		return mb_substr(trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($message))), 0, 200);
	}

	public static function now(): int {
		return null !== self::$clock ? (int) call_user_func(self::$clock) : time();
	}

	private static function hour(int $ts): int {
		return $ts - ($ts % HOUR_IN_SECONDS);
	}
}
