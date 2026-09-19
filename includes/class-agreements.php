<?php
defined('ABSPATH') || exit;

/**
 * Akceptacja regulaminu i dokumentów prawnych przy zakładaniu konta Free z wtyczki.
 *
 * Dokumenty żyją w hubie (wersjonowane, z zamrożoną treścią) i tylko tam: wtyczka
 * niczego nie zapisuje ani w opcjach, ani w kodzie — przy każdym wyświetleniu ekranu
 * i przy każdej rejestracji bierze świeżą listę. Dopóki hub nie opublikuje pierwszego
 * dokumentu, lista jest pusta i ekran wygląda dokładnie tak, jak przed tą zmianą.
 *
 * Parowanie tokenem i „Połącz przez watch.calmfox.net" tędy nie przechodzą: tam konto
 * już istnieje, a o dokumenty pyta panel.
 */
final class Calmfox_Watch_Agreements {

	/**
	 * Język ekranu wtyczki jako wartość nagłówka X-Locale (hub zna `pl` i `en`).
	 *
	 * Teksty źródłowe wtyczki są po polsku, więc ekran jest polski także wtedy, gdy
	 * kokpit chodzi w innym języku, ale tłumaczenia wtyczki nie ma. Angielski dokument
	 * pod polskim ekranem byłby gorszy niż polski pod polskim.
	 */
	public static function locale(): string {
		if (0 === strpos((string) get_user_locale(), 'pl')) {
			return 'pl';
		}

		return is_textdomain_loaded('calmfox-watch') ? 'en' : 'pl';
	}

	/**
	 * Świeża lista dokumentów z huba; `null`, gdy nie doszła (patrz Calmfox_Watch_Hub::agreements).
	 *
	 * @return array<int, array<string, string>>|null
	 */
	public static function fetch(): ?array {
		return Calmfox_Watch_Hub::agreements(self::locale());
	}

	/**
	 * Rejestracja konta Free z rozstrzygnięciem zgody PO STRONIE SERWERA.
	 *
	 * Formularzowi nie wierzymy w niczym poza tym, co administrator widział i zaznaczył:
	 * o tym, czy zgoda jest wymagana, decyduje lista pobrana tutaj, nie ukryte pole.
	 *
	 * - lista nie doszła: rejestrujemy bez pola `acceptedAgreements`, jak wtyczka sprzed
	 *   tej zmiany. Strona nie może utknąć z powodu dokumentów, o zgodę zapyta panel;
	 * - lista pusta: rejestrujemy z pustym polem („pobrałem, nic nie obowiązuje");
	 * - lista z dokumentami: wysyłamy zgodę wyłącznie na dokumenty, które administrator
	 *   MIAŁ PRZED OCZAMI. Gdy między wyświetleniem a wysłaniem doszedł nowy dokument albo
	 *   nowa wersja, ekran wraca z aktualną listą — zgoda na treść, której nikt nie widział,
	 *   nie jest zgodą.
	 *
	 * Ten sam wyścig może się zdarzyć o ułamek sekundy później, między naszym pobraniem
	 * a rejestracją. Wtedy hub odpowiada 422 z nazwami brakujących dokumentów; komunikat
	 * idzie na ekran, a ekran przy ponownym wyświetleniu i tak pobiera listę od nowa.
	 *
	 * @param bool               $accepted Czy zaznaczono „Akceptuję powyższe dokumenty".
	 * @param array<int, string> $seen     Identyfikatory dokumentów pokazanych w formularzu.
	 *
	 * @return array{ok: bool, message: string, data?: array<string, mixed>}
	 */
	public static function register(string $email, bool $accepted, array $seen): array {
		$agreements = self::fetch();
		if (null === $agreements) {
			return Calmfox_Watch_Hub::register($email);
		}

		$ids = array();
		foreach ($agreements as $agreement) {
			$ids[] = $agreement['id'];
		}

		if (array() !== array_diff($ids, $seen)) {
			return array('ok' => false, 'message' => __('Lista dokumentów do akceptacji zmieniła się od wyświetlenia formularza. Przeczytaj aktualne dokumenty i zaznacz zgodę jeszcze raz.', 'calmfox-watch'));
		}
		if (array() !== $ids && !$accepted) {
			return array('ok' => false, 'message' => __('Do aktywacji potrzebna jest akceptacja dokumentów wymienionych w formularzu.', 'calmfox-watch'));
		}

		return Calmfox_Watch_Hub::register($email, $ids);
	}

	/**
	 * Identyfikatory dokumentów z formularza. To UUID-y, więc wszystko, co nim nie jest,
	 * odpada już tutaj i nie trafia ani do porównania, ani do huba.
	 *
	 * @param mixed $raw Wartość $_POST['agreement_ids'].
	 *
	 * @return array<int, string>
	 */
	public static function seen_ids($raw): array {
		$seen = array();
		foreach (is_array($raw) ? $raw : array() as $id) {
			if (is_string($id) && 1 === preg_match('/^[0-9a-fA-F-]{36}$/', $id)) {
				$seen[] = $id;
			}
		}

		return $seen;
	}

	/**
	 * Blok zgody w formularzu „załóż pakiet Free": tytuły z wersją, rozwijana treść
	 * i JEDNO pole wyboru na komplet. Przy pustej liście nie rysuje nic.
	 *
	 * Treść dokumentu to HTML z huba. Przechodzi przez wp_kses_post, nigdy surowo:
	 * ekran ogląda administrator, a źródłem jest sieć.
	 *
	 * @param array<int, array<string, string>> $agreements
	 */
	public static function render(array $agreements): void {
		if (array() === $agreements) {
			return;
		}

		$locale = self::locale();

		echo '<div class="cw-agreements">';
		echo '<p class="cw-agreements-label">'.esc_html__('Dokumenty do akceptacji', 'calmfox-watch').'</p>';
		foreach ($agreements as $agreement) {
			echo '<details class="cw-agreement"><summary><strong>'.esc_html($agreement['title']).'</strong>';
			if ('' !== $agreement['version']) {
				/* translators: %s: oznaczenie wersji dokumentu */
				echo ' <span class="cw-detail">'.esc_html(sprintf(__('wersja %s', 'calmfox-watch'), $agreement['version'])).'</span>';
			}
			echo '</summary>';
			if ('' !== $agreement['contentLocale'] && $locale !== $agreement['contentLocale']) {
				echo '<p class="cw-detail">'.esc_html(self::locale_note($agreement['contentLocale'])).'</p>';
			}
			echo '<div class="cw-agreement-content">'.wp_kses_post($agreement['content']).'</div>';
			echo '</details>';
			echo '<input type="hidden" name="agreement_ids[]" value="'.esc_attr($agreement['id']).'">';
		}
		echo '<p><label><input type="checkbox" name="agreements_accepted" value="1" required> ';
		echo esc_html__('Akceptuję powyższe dokumenty', 'calmfox-watch').'</label></p>';
		echo '</div>';
	}

	/** Zdanie pod tytułem, gdy hub nie ma treści w języku ekranu i oddał inną. */
	private static function locale_note(string $content_locale): string {
		return 'en' === $content_locale
			? __('Ten dokument jest dostępny w języku angielskim.', 'calmfox-watch')
			: __('Ten dokument jest dostępny w języku polskim.', 'calmfox-watch');
	}
}
