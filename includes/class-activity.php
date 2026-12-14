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

	/**
	 * Komentarze: przyrost od tylu na dobę i tyle razy powyżej zwykłego poziomu jest
	 * nadmierny. Bez historii porównawczej rozstrzyga sam sufit dobowy, bo zalew
	 * spamu potrafi zacząć się w dniu włączenia modułu.
	 */
	const MIN_COMMENT_SURGE   = 30;
	const COMMENT_SURGE_RATIO = 5.0;
	const COMMENT_FLOOD       = 200;

	/** Rodzaje komentarzy liczone jako komentarze. Notatki redakcji i zamówień to nie ruch z zewnątrz. */
	const COMMENT_TYPES = array('', 'comment', 'pingback', 'trackback', 'review');

	const METRICS = array('cart', 'order', 'order_failed', 'checkout_error', 'form', 'form_failed', 'comment', 'comment_pending', 'comment_spam');

	/** @var callable|null Zegar podmieniany w testach. */
	public static $clock = null;

	public static function boot(): void {
		// Liczniki chodzą tylko dla WŁĄCZONYCH modułów: bez nich nikt tych liczb nie czyta,
		// a każdy zapis to zapytanie do bazy przy każdym dodaniu do koszyka.
		$modules = Calmfox_Watch_Modules::enabled();
		if (array() === $modules) {
			return;
		}

		if (in_array('cart', $modules, true)) {
			self::boot_shop();
		}
		if (in_array('forms', $modules, true)) {
			self::boot_forms();
		}
		if (in_array('comments', $modules, true)) {
			add_action('wp_insert_comment', array(__CLASS__, 'on_comment'), 10, 2);
		}
	}

	private static function boot_shop(): void {
		// WooCommerce: koszyk klasyczny i blokowy (Store API) wołają tę samą akcję.
		add_action('woocommerce_add_to_cart', array(__CLASS__, 'on_cart'));
		add_action('woocommerce_checkout_order_processed', array(__CLASS__, 'on_order'));
		add_action('woocommerce_store_api_checkout_order_processed', array(__CLASS__, 'on_order'));
		add_action('woocommerce_order_status_failed', array(__CLASS__, 'on_order_failed'));
		add_action('woocommerce_after_checkout_validation', array(__CLASS__, 'on_checkout_validation'), 99, 2);
	}

	private static function boot_forms(): void {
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

	/**
	 * Każdy zapisany komentarz, z podziałem na stan w chwili zapisu. Filtr antyspamowy
	 * (Akismet i podobne) rozstrzyga przed zapisem, więc spam jest tu już oznaczony.
	 *
	 * @param mixed $id
	 * @param mixed $comment WP_Comment
	 */
	public static function on_comment($id = 0, $comment = null): void {
		if (!is_object($comment) || !in_array((string) ($comment->comment_type ?? ''), self::COMMENT_TYPES, true)) {
			return;
		}
		$approved = (string) ($comment->comment_approved ?? '');
		$metrics  = array('comment');
		if ('spam' === $approved) {
			$metrics[] = 'comment_spam';
		} elseif ('0' === $approved) {
			$metrics[] = 'comment_pending';
		}
		self::bump_all($metrics);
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
		self::bump_all(array($metric));
	}

	/** @param array<int, string> $metrics kilka liczników jednym zapisem opcji */
	public static function bump_all(array $metrics): void {
		$metrics = array_values(array_intersect($metrics, self::METRICS));
		if (array() === $metrics) {
			return;
		}
		$state = self::state();
		$hour  = self::hour(self::now());
		if (!isset($state['hours'][$hour])) {
			$state['hours'][$hour] = array();
		}
		foreach ($metrics as $metric) {
			$state['hours'][$hour][$metric] = (int) ($state['hours'][$hour][$metric] ?? 0) + 1;
		}
		self::save($state);
	}

	// ── Ocena ────────────────────────────────────────────────────────────

	/**
	 * Powody, dla których koszyk wygląda na zepsuty. Pusta lista znaczy „nic nie widać”,
	 * a nie „wszystko sprawdzone”: przy krótkiej historii nie ma z czym porównywać
	 * i wtedy milczymy zamiast meldować spokój.
	 *
	 * @return array<int, array{detail: string, fix: string}>
	 */
	public static function shop_reasons(): array {
		if (!self::has_baseline()) {
			return array();
		}
		$cart     = self::observed('cart');
		$orders   = self::observed('order');
		$failed   = self::observed('order_failed');
		$usualCart   = self::expected('cart');
		$usualOrders = self::expected('order');
		$reasons  = array();

		if ($usualCart >= self::MIN_EXPECTED_CART && 0 === $cart) {
			$reasons[] = array(
				/* translators: 1: okno w godzinach, 2: zwykła liczba dodań */
				'detail' => sprintf(__('Od %1$d godzin nikt nie dodał produktu do koszyka, a zwykle o tej porze jest ich około %2$d.', 'calmfox-watch'), self::WINDOW_HOURS, (int) round($usualCart)),
				'fix'    => __('Dodaj produkt do koszyka w oknie prywatnym. Jeśli nie działa, cofnij ostatnią zmianę na stronie produktu lub koszyka.', 'calmfox-watch'),
			);
		}
		if ($usualOrders >= self::MIN_EXPECTED_ORDERS && 0 === $orders && $cart >= 3) {
			$reasons[] = array(
				/* translators: 1: okno w godzinach, 2: dodania do koszyka, 3: zwykła liczba zamówień */
				'detail' => sprintf(__('W ciągu %1$d godzin klienci dodali do koszyka %2$d razy i nie złożyli żadnego zamówienia, a zwykle o tej porze zamówień jest około %3$d.', 'calmfox-watch'), self::WINDOW_HOURS, $cart, (int) round($usualOrders)),
				'fix'    => __('Przejdź zamówienie do kroku płatności w oknie prywatnym i sprawdź, czy formularz zamówienia się wysyła.', 'calmfox-watch'),
			);
		}
		if ($failed >= self::MIN_FAILED_ORDERS && $failed > $orders) {
			$reasons[] = array(
				/* translators: 1: nieudane, 2: okno w godzinach, 3: udane */
				'detail' => sprintf(__('%1$d nieudanych płatności w ciągu %2$d godzin, udanych zamówień: %3$d.', 'calmfox-watch'), $failed, self::WINDOW_HOURS, $orders),
				'fix'    => __('Sprawdź w panelu bramki płatności, czy przyjmuje transakcje, i czy klucze w WooCommerce są aktualne.', 'calmfox-watch'),
			);
		}

		return $reasons;
	}

	/** Zdanie o zwykłym ruchu do opisu działającego koszyka. */
	public static function shop_summary(): string {
		/* translators: 1: okno w godzinach, 2: dodania, 3: zamówienia */
		return sprintf(__('Ostatnie %1$d godziny: %2$d dodań do koszyka, %3$d zamówień.', 'calmfox-watch'),
			self::WINDOW_HOURS, self::observed('cart'), self::observed('order'));
	}

	/**
	 * Powody, dla których formularze wyglądają na zepsute: poczta, która nie wychodzi,
	 * odrzucone wysyłki i cisza wobec zwykłego poziomu zgłoszeń.
	 *
	 * @return array<int, array{detail: string, fix: string}>
	 */
	public static function form_reasons(): array {
		$state   = self::state();
		$now     = self::now();
		$mail    = $state['mail'];
		$reasons = array();

		$failAt = (int) ($mail['fail_at'] ?? 0);
		if ($failAt > (int) ($mail['ok_at'] ?? 0) && $failAt >= $now - DAY_IN_SECONDS) {
			$reason    = (string) ($mail['fail_msg'] ?? '');
			$reasons[] = array(
				'detail' => '' !== $reason
					/* translators: %s: komunikat serwera poczty */
					? sprintf(__('Ostatnia wiadomość wysyłana przez tę stronę nie wyszła: %s. Formularz może przyjmować zgłoszenia, których nikt nie dostanie.', 'calmfox-watch'), mb_substr($reason, 0, 140))
					: __('Ostatnia wiadomość wysyłana przez tę stronę nie wyszła. Formularz może przyjmować zgłoszenia, których nikt nie dostanie.', 'calmfox-watch'),
				'fix'    => __('Sprawdź ustawienia wysyłki poczty (wtyczka SMTP, login i hasło skrzynki) i wyślij formularz testowo.', 'calmfox-watch'),
			);
		}

		$sent   = self::sum('form', (int) (DAY_IN_SECONDS / HOUR_IN_SECONDS));
		$failed = self::sum('form_failed', (int) (DAY_IN_SECONDS / HOUR_IN_SECONDS));
		if ($failed > 0 && 0 === $sent) {
			$reasons[] = array(
				/* translators: %d: liczba */
				'detail' => sprintf(__('Formularz nie wysłał wiadomości %d razy w ciągu doby i żadna nie wyszła.', 'calmfox-watch'), $failed),
				'fix'    => __('Sprawdź ustawienia poczty w formularzu (adres nadawcy, odbiorca) i wtyczce SMTP.', 'calmfox-watch'),
			);
		}

		if (self::has_baseline()) {
			$usual = self::usual_daily('form');
			if ($usual >= self::MIN_EXPECTED_FORMS && 0 === $sent) {
				$reasons[] = array(
					/* translators: %d: zwykła liczba zgłoszeń */
					'detail' => sprintf(__('Od doby nikt nie wysłał formularza, a zwykle przychodzi około %d zgłoszeń dziennie.', 'calmfox-watch'), (int) round($usual)),
					'fix'    => __('Wyślij formularz testowo w oknie prywatnym i sprawdź, czy pojawia się potwierdzenie.', 'calmfox-watch'),
				);
			}
		}

		return $reasons;
	}

	/** Zdanie o zwykłym ruchu do opisu działających formularzy. */
	public static function form_summary(): string {
		/* translators: %d: liczba */
		return sprintf(__('Ostatnia doba: %d wysłanych formularzy.', 'calmfox-watch'),
			self::sum('form', (int) (DAY_IN_SECONDS / HOUR_IN_SECONDS)));
	}

	/**
	 * Nadmierny przyrost komentarzy: zalew spamu, nieraz z tych samych sieci, które
	 * w tym czasie próbują haseł. Liczy się każdy zapisany komentarz, także
	 * odrzucony jako spam: filtr chroni treść strony, ale sam napływ jest sygnałem
	 * ataku i obciąża bazę.
	 *
	 * @return array<int, array{detail: string, fix: string}>
	 */
	public static function comment_reasons(): array {
		$day   = (int) (DAY_IN_SECONDS / HOUR_IN_SECONDS);
		$total = self::sum('comment', $day);
		if ($total < self::MIN_COMMENT_SURGE) {
			return array();
		}

		$usual = self::has_baseline() ? self::usual_daily('comment') : null;
		$surge = null !== $usual && $total >= self::COMMENT_SURGE_RATIO * max($usual, 1.0);
		if (!$surge && $total < self::COMMENT_FLOOD) {
			return array();
		}

		$spam      = self::sum('comment_spam', $day);
		$pending   = self::sum('comment_pending', $day);
		$published = max(0, $total - $spam - $pending);

		$detail = null !== $usual
			/* translators: 1: komentarze z doby, 2: zwykła liczba dzienna */
			? sprintf(__('Wykryto nadmierny przyrost komentarzy: %1$d w ciągu doby, przy zwykłym poziomie około %2$d dziennie.', 'calmfox-watch'), $total, (int) round($usual))
			/* translators: %d: komentarze z doby */
			: sprintf(__('Wykryto nadmierny przyrost komentarzy: %d w ciągu doby.', 'calmfox-watch'), $total);
		/* translators: 1: spam, 2: oczekujące, 3: opublikowane */
		$detail .= ' '.sprintf(__('Oznaczone jako spam: %1$d, oczekujące na moderację: %2$d, opublikowane: %3$d.', 'calmfox-watch'), $spam, $pending, $published);

		$fix = $published > 0
			? __('Należy przejrzeć komentarze opublikowane w ostatniej dobie, włączyć moderację lub filtr antyspamowy i rozważyć zamknięcie komentarzy pod starszymi wpisami.', 'calmfox-watch')
			: __('Należy zweryfikować, czy filtr antyspamowy obejmuje cały napływ, i rozważyć zamknięcie komentarzy pod starszymi wpisami.', 'calmfox-watch');

		return array(array('detail' => $detail, 'fix' => $fix));
	}

	/** Zdanie o zwykłym ruchu do opisu modułu komentarzy; przy nieużywanych komentarzach z tym faktem. */
	public static function comment_summary(): string {
		$day = (int) (DAY_IN_SECONDS / HOUR_IN_SECONDS);

		/* translators: 1: komentarze, 2: spam */
		$summary = sprintf(__('Ostatnia doba: %1$d komentarzy, w tym %2$d oznaczonych jako spam.', 'calmfox-watch'),
			self::sum('comment', $day), self::sum('comment_spam', $day));
		$unused = self::comments_unused();

		return null === $unused ? $summary : $summary.' '.$unused['detail'];
	}

	/**
	 * Komentarze nieużywane: od początku historii (najwyżej tydzień) nikt nie dodał
	 * komentarza, który trafił na stronę albo do moderacji. Napływa najwyżej spam.
	 * Otwarte komentarze bez czytelników są wtedy wyłącznie kanałem spamu, więc
	 * zalecenie mówi o wyłączeniu ich w WordPressie. Przy krótkiej historii
	 * zalecenia nie ma: trzy dni ciszy to jeszcze nie wzorzec.
	 *
	 * @return array{detail: string, fix: string}|null
	 */
	public static function comments_unused(): ?array {
		if (!self::has_baseline()) {
			return null;
		}
		$days  = max(self::BASELINE_DAYS, min(self::COMPARE_DAYS, (int) floor((self::now() - (int) self::state()['since']) / DAY_IN_SECONDS)));
		$hours = $days * (int) (DAY_IN_SECONDS / HOUR_IN_SECONDS);
		$total = self::sum('comment', $hours);
		$spam  = self::sum('comment_spam', $hours);
		if ($total > $spam) {
			return null;
		}

		return array(
			'detail' => 0 === $total
				/* translators: %d: liczba dni */
				? sprintf(__('Od %d dni nie dodano żadnego komentarza.', 'calmfox-watch'), $days)
				/* translators: 1: liczba dni, 2: spam */
				: sprintf(__('Od %1$d dni nie dodano żadnego komentarza poza spamem (%2$d).', 'calmfox-watch'), $days, $spam),
			'fix'    => __('Jeśli strona nie korzysta z komentarzy, zaleca się ich wyłączenie w WordPressie (Ustawienia → Dyskusja, także pod istniejącymi wpisami). Zamyka to kanał spamu.', 'calmfox-watch'),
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
		) + (in_array(Calmfox_Watch_Modules::COMMENTS, Calmfox_Watch_Modules::enabled(), true) ? array(
			// Tylko przy włączonym module: brak pól znaczy w hubie „nie liczymy”, a zero — „zero komentarzy”.
			'comments'        => self::sum('comment', $hours),
			'commentsPending' => self::sum('comment_pending', $hours),
			'commentsSpam'    => self::sum('comment_spam', $hours),
		) : array());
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

	/**
	 * Komentarze mają sens tam, gdzie nowe wpisy je przyjmują albo gdzie już jakieś są:
	 * spam trafia też pod stare wpisy z otwartymi komentarzami.
	 */
	public static function has_comments(): bool {
		if ('open' === get_option('default_comment_status')) {
			return true;
		}
		if (!function_exists('wp_count_comments')) {
			return false;
		}
		$counts = wp_count_comments();

		return is_object($counts) && (int) ($counts->total_comments ?? 0) > 0;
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
