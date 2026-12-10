<?php
defined('ABSPATH') || exit;

/**
 * Moduły ochrony: koszyk i formularze. Klient włącza je świadomie, bo dopiero
 * wtedy wtyczka wpina się w proces strony, a panel zaczyna go pilnować jako
 * osobny element (WTYCZKI.md, rozdz. 2a).
 *
 * Domyślnie NIC nie jest włączone. Skrypt na froncie i liczniki w bazie to
 * ingerencja w cudzą stronę, więc zgoda ma być decyzją, a nie skutkiem
 * aktualizacji wtyczki. Wyłączenie modułu zdejmuje skrypt, wyłącza liczniki
 * i usuwa element z panelu przy najbliższym odpytaniu.
 *
 * Moduły są funkcją PŁATNĄ. Bramka rozstrzygająca stoi w hubie (pakiet strony
 * zmienia się tam, nie tutaj), a ten ekran pokazuje ją uczciwie: w pakiecie Free
 * przełącznik jest zablokowany razem ze zdaniem, co daje pakiet płatny. Gdy nazwy
 * pakietu nie znamy (parowanie sprzed tej wersji), przełącznik jest dostępny,
 * a ostatnie słowo i tak ma hub: włączony moduł po prostu nie dostanie elementu.
 */
final class Calmfox_Watch_Modules {

	/** Identyfikator modułu = identyfikator checku = identyfikator procesu w hubie. */
	const CART  = 'cart';
	const FORMS = 'forms';
	/** Próby włamania (DEV-450): liczniki po stronie serwera, bez skryptu i bez procesu w hubie. */
	const INTRUSION = 'intrusion';

	/** Strony, z których moduł przyjmuje zgłoszenia z przeglądarek. */
	const PAGES = array(
		self::CART  => array('cart', 'checkout', 'product'),
		self::FORMS => array('form'),
		self::INTRUSION => array(),
	);

	/** @return array<int, string> wszystkie moduły, także niedostępne na tej stronie */
	public static function all(): array {
		return array(self::CART, self::FORMS, self::INTRUSION);
	}

	public static function label(string $module): string {
		if (self::INTRUSION === $module) {
			return __('Próby włamania', 'calmfox-watch');
		}

		return self::CART === $module
			? __('Koszyk i zamówienie', 'calmfox-watch')
			: __('Formularze', 'calmfox-watch');
	}

	public static function description(string $module): string {
		if (self::INTRUSION === $module) {
			return __('Liczymy nieudane logowania, ile różnych kont próbowano, udane logowanie po serii nieudanych, wywołania XML-RPC, odpowiedzi 404 i żądania o pliki z hasłami. Panel dostaje same liczby, bez adresów IP i loginów. Niczego nie blokujemy.', 'calmfox-watch');
		}

		return self::CART === $module
			? __('Pilnujemy ścieżki zakupowej: błędy skryptów na stronie produktu, koszyka i zamówienia, dodania do koszyka, zamówienia i nieudane płatności. Zepsuty koszyk przy działającej stronie otwiera zdarzenie w panelu.', 'calmfox-watch')
			: __('Pilnujemy formularzy: błędy skryptów na stronach z formularzem, przyjęte zgłoszenia i wysyłkę poczty. Formularz, który przyjmuje zgłoszenie i nie wysyła maila, z zewnątrz wygląda na działający.', 'calmfox-watch');
	}

	/** Czy ten moduł ma na tej stronie co pilnować. */
	public static function available(string $module): bool {
		if (self::INTRUSION === $module) {
			return true; // logowanie i 404 ma każda strona
		}

		return self::CART === $module ? Calmfox_Watch_Activity::has_shop() : Calmfox_Watch_Activity::has_forms();
	}

	public static function why_unavailable(string $module): string {
		return self::CART === $module
			? __('Ten moduł pilnuje sklepu WooCommerce, a nie znaleźliśmy go na tej stronie.', 'calmfox-watch')
			: __('Nie znaleźliśmy na tej stronie znanego nam systemu formularzy (Contact Form 7, Gravity Forms, WPForms, Elementor Pro, Fluent Forms, Formidable).', 'calmfox-watch');
	}

	/** Czy klient ma pakiet płatny. Pusta nazwa = parowanie sprzed tej wersji, patrz nagłówek klasy. */
	public static function plan_allows(): bool {
		$plan = strtolower(trim((string) Calmfox_Watch_Settings::get('plan')));

		return 'free' !== $plan;
	}

	/** Czy klient włączył moduł (sam przełącznik, bez sprawdzania, czy jest czego pilnować). */
	public static function chosen(string $module): bool {
		$modules = Calmfox_Watch_Settings::get('modules');

		return is_array($modules) && !empty($modules[$module]);
	}

	/** @return array<int, string> moduły, które naprawdę pracują na tej stronie */
	public static function enabled(): array {
		if (!Calmfox_Watch_Settings::get('connected') || !self::plan_allows()) {
			return array();
		}
		$out = array();
		foreach (self::all() as $module) {
			if (self::chosen($module) && self::available($module)) {
				$out[] = $module;
			}
		}

		return $out;
	}

	/** Strony, z których w ogóle przyjmujemy zgłoszenia — suma stron włączonych modułów. */
	public static function watched_pages(): array {
		$pages = array();
		foreach (self::enabled() as $module) {
			$pages = array_merge($pages, self::PAGES[$module]);
		}

		return array_values(array_unique($pages));
	}

	/**
	 * Procesy zgłaszane hubowi. Z tej listy hub zakłada i zdejmuje elementy obserwowane,
	 * więc jest dokładnie tym, co klient włączył — nie tym, co wtyczka umie.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function processes(): array {
		$out = array();
		foreach (self::enabled() as $module) {
			// Próba włamania mówi o atakującym, nie o działaniu strony: hub ocenia ją
			// własnym strażnikiem jako „podatność”, a proces dałby „błąd krytyczny”.
			if (self::INTRUSION === $module) {
				continue;
			}
			$out[] = array(
				'id'    => $module,
				'label' => self::label($module),
				'url'   => self::url($module),
			);
		}

		return $out;
	}

	/**
	 * Checki do sekcji health, po jednym na włączony moduł. Wyłącznie ok albo warn:
	 * `fail` przełączyłby adres kontrolny na 503, a sonda ogłosiłaby awarię całej
	 * strony, choć strona w tym czasie odpowiada.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function checks(): array {
		$checks = array();
		foreach (self::enabled() as $module) {
			if (self::INTRUSION === $module) {
				$checks[] = Calmfox_Watch_Intrusion::check();
				continue;
			}
			$reasons = self::reasons($module);
			$check   = array('id' => $module, 'label' => self::label($module));
			if (array() === $reasons) {
				$checks[] = $check + array('status' => 'ok', 'detail' => self::summary($module));
				continue;
			}

			// Pokazujemy JEDEN powód, ten pierwszy z listy (najbliższy przyczynie),
			// a o pozostałych mówimy liczbą: opis ma 300 znaków i zdanie ucięte
			// w połowie jest gorsze niż zdanie, którego nie ma.
			$first  = $reasons[0];
			$detail = $first['detail'];
			if (count($reasons) > 1) {
				/* translators: %d: liczba pozostałych powodów */
				$detail .= ' '.sprintf(_n('Widzimy też %d inny objaw.', 'Widzimy też %d inne objawy.', count($reasons) - 1, 'calmfox-watch'), count($reasons) - 1);
			}
			$checks[] = $check + array('status' => 'warn', 'detail' => $detail, 'fix' => $first['fix']);
		}

		return $checks;
	}

	/**
	 * Powody w kolejności od najbardziej konkretnego: błąd zobaczony w przeglądarce
	 * bije wniosek ze statystyki, bo mówi wprost, co i gdzie padło.
	 *
	 * @return array<int, array{detail: string, fix: string}>
	 */
	public static function reasons(string $module): array {
		$front = Calmfox_Watch_Front::errors_reason(self::PAGES[$module]);
		$rest  = self::CART === $module ? Calmfox_Watch_Activity::shop_reasons() : Calmfox_Watch_Activity::form_reasons();

		return null === $front ? $rest : array_merge(array($front), $rest);
	}

	private static function summary(string $module): string {
		return self::CART === $module ? Calmfox_Watch_Activity::shop_summary() : Calmfox_Watch_Activity::form_summary();
	}

	private static function url(string $module): string {
		if (self::CART === $module && function_exists('wc_get_cart_url')) {
			return (string) wc_get_cart_url();
		}

		return home_url('/');
	}
}
