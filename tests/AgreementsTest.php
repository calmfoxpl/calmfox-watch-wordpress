<?php

declare(strict_types=1);

if ('cli' !== PHP_SAPI) {
	exit;
}

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zgoda na regulamin przy rejestracji konta Free (DEV-282). Cztery sytuacje, które hub
 * rozróżnia, plus to, czego pilnuje sama wtyczka: blokada po stronie PHP, zgoda tylko
 * na dokumenty pokazane administratorowi i treść zawsze przez wp_kses_post.
 */
final class AgreementsTest extends TestCase {

	private const TERMS   = '0196f3a2-7c1e-7b51-9a3e-5d2f8c4b1a01';
	private const PRIVACY = '0196f3a2-7c1e-7b51-9a3e-5d2f8c4b1a02';

	protected function setUp(): void {
		Calmfox_Watch_Test_Http::reset();
		Calmfox_Watch_Test_State::reset();
	}

	// ── Lista pusta: nic nie obowiązuje ──────────────────────────────────

	public function test_empty_list_draws_nothing(): void {
		self::assertSame('', $this->rendered(array()));
	}

	public function test_empty_list_registers_with_empty_field_and_no_checkbox(): void {
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array());
		$this->hub_accepts_registration();

		$result = Calmfox_Watch_Agreements::register('anna@example.com', false, array());

		self::assertTrue($result['ok']);
		// Pusta lista to dla huba co innego niż brak pola, więc liczy się dosłowny JSON.
		self::assertStringContainsString('"acceptedAgreements":[]', $this->register_request()['args']['body']);
		self::assertTrue(Calmfox_Watch_Settings::get('connected'));
	}

	// ── Lista z dokumentem ───────────────────────────────────────────────

	public function test_documents_are_listed_with_one_checkbox(): void {
		$html = $this->rendered(array($this->agreement(self::TERMS, 'Regulamin', '1.2'), $this->agreement(self::PRIVACY, 'Polityka prywatności', '2.0')));

		self::assertStringContainsString('<strong>Regulamin</strong>', $html);
		self::assertStringContainsString('wersja 1.2', $html);
		self::assertStringContainsString('<strong>Polityka prywatności</strong>', $html);
		self::assertStringContainsString('name="agreement_ids[]" value="'.self::TERMS.'"', $html);
		self::assertStringContainsString('name="agreement_ids[]" value="'.self::PRIVACY.'"', $html);
		self::assertSame(1, substr_count($html, 'type="checkbox"'));
		self::assertStringContainsString('name="agreements_accepted" value="1" required', $html);
		self::assertStringContainsString('Akceptuję powyższe dokumenty', $html);
	}

	public function test_content_goes_through_kses_and_metadata_is_escaped(): void {
		$agreement            = $this->agreement(self::TERMS, 'Regulamin <img src=x onerror=alert(1)>', '1.2');
		$agreement['content'] = '<p>Treść</p><script>alert(1)</script>';

		$html = $this->rendered(array($agreement));

		self::assertSame(1, Calmfox_Watch_Test_State::$kses_calls);
		self::assertStringContainsString('<p>Treść</p>', $html);
		self::assertStringNotContainsString('<script', $html);
		self::assertStringNotContainsString('<img', $html);
	}

	public function test_registration_is_blocked_in_php_without_the_checkbox(): void {
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array($this->agreement(self::TERMS, 'Regulamin', '1.2')));

		$result = Calmfox_Watch_Agreements::register('anna@example.com', false, array(self::TERMS));

		self::assertFalse($result['ok']);
		self::assertStringContainsString('akceptacja dokumentów', $result['message']);
		self::assertSame(array(), Calmfox_Watch_Test_Http::sent_to('/plugin/register'), 'Bez zgody żądanie rejestracji nie może wyjść.');
	}

	public function test_forged_form_without_documents_does_not_skip_consent(): void {
		// Ktoś wyciął blok zgody z formularza: nie ma ani identyfikatorów, ani pola wyboru.
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array($this->agreement(self::TERMS, 'Regulamin', '1.2')));

		$result = Calmfox_Watch_Agreements::register('anna@example.com', false, array());

		self::assertFalse($result['ok']);
		self::assertSame(array(), Calmfox_Watch_Test_Http::sent_to('/plugin/register'));
	}

	public function test_accepted_documents_go_to_the_hub_by_id(): void {
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array(
			$this->agreement(self::TERMS, 'Regulamin', '1.2'),
			$this->agreement(self::PRIVACY, 'Polityka prywatności', '2.0'),
		));
		$this->hub_accepts_registration();

		$result = Calmfox_Watch_Agreements::register('anna@example.com', true, array(self::PRIVACY, self::TERMS));

		self::assertTrue($result['ok']);
		$body = json_decode($this->register_request()['args']['body'], true);
		self::assertSame(array(self::TERMS, self::PRIVACY), $body['acceptedAgreements']);
		self::assertSame('anna@example.com', $body['email']);
		self::assertSame('WordPress', $body['cms']);
	}

	public function test_document_published_after_the_form_was_shown_is_not_accepted_blindly(): void {
		// Formularz pokazał sam regulamin; zanim poszedł, hub opublikował politykę.
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array(
			$this->agreement(self::TERMS, 'Regulamin', '1.2'),
			$this->agreement(self::PRIVACY, 'Polityka prywatności', '2.0'),
		));

		$result = Calmfox_Watch_Agreements::register('anna@example.com', true, array(self::TERMS));

		self::assertFalse($result['ok']);
		self::assertStringContainsString('zmieniła się', $result['message']);
		self::assertSame(array(), Calmfox_Watch_Test_Http::sent_to('/plugin/register'));
	}

	// ── Lista nie doszła: rejestracja jak dotąd, bez pola ────────────────

	/** @return array<string, array{0: callable}> */
	public static function unavailable_lists(): array {
		return array(
			'błąd sieci'          => array(static function (): void { Calmfox_Watch_Test_Http::fail('/api/public/agreements', 'cURL error 28'); }),
			'404 ze starego huba' => array(static function (): void { Calmfox_Watch_Test_Http::respond('/api/public/agreements', 404, array('detail' => 'Not Found')); }),
			'503 w trakcie wdrożenia' => array(static function (): void { Calmfox_Watch_Test_Http::respond('/api/public/agreements', 503, '<html>Service Unavailable</html>'); }),
			'200 z obcą treścią'  => array(static function (): void { Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, '<html>captive portal</html>'); }),
			'dokument bez id'     => array(static function (): void { Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array(array('title' => 'Regulamin'))); }),
		);
	}

	#[DataProvider('unavailable_lists')]
	public function test_unavailable_list_does_not_stop_registration(callable $hub_fails): void {
		$hub_fails();
		$this->hub_accepts_registration();

		self::assertNull(Calmfox_Watch_Agreements::fetch());

		$hub_fails();
		$result = Calmfox_Watch_Agreements::register('anna@example.com', false, array());

		self::assertTrue($result['ok']);
		$body = json_decode($this->register_request()['args']['body'], true);
		self::assertArrayNotHasKey('acceptedAgreements', $body, 'Gdy lista nie doszła, pole nie może pójść wcale: o zgodę zapyta panel.');
		self::assertSame('anna@example.com', $body['email']);
	}

	// ── 422: lista zmieniła się między pobraniem a wysłaniem ─────────────

	public function test_422_returns_hub_message_and_next_screen_gets_a_fresh_list(): void {
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array($this->agreement(self::TERMS, 'Regulamin', '1.2')));
		Calmfox_Watch_Test_Http::respond('/plugin/register', 422, array('detail' => 'Brakuje akceptacji dokumentów: Polityka prywatności 2.0.'));

		$result = Calmfox_Watch_Agreements::register('anna@example.com', true, array(self::TERMS));

		self::assertFalse($result['ok']);
		self::assertSame('Brakuje akceptacji dokumentów: Polityka prywatności 2.0.', $result['message']);
		self::assertNotTrue(Calmfox_Watch_Settings::get('connected'));
		self::assertSame('', Calmfox_Watch_Settings::pairing_nonce(), 'Nonce parowania nie może przeżyć nieudanej rejestracji.');

		// Ekran po przekierowaniu rysuje się od nowa i pyta hub jeszcze raz, więc
		// administrator dostaje listę z nowym dokumentem, a nie tę sprzed chwili.
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array(
			$this->agreement(self::TERMS, 'Regulamin', '1.2'),
			$this->agreement(self::PRIVACY, 'Polityka prywatności', '2.0'),
		));
		$fresh = Calmfox_Watch_Agreements::fetch();

		self::assertNotNull($fresh);
		self::assertStringContainsString('Polityka prywatności', $this->rendered($fresh));
		self::assertCount(2, Calmfox_Watch_Test_Http::sent_to('/api/public/agreements'));
	}

	// ── Język ────────────────────────────────────────────────────────────

	public function test_list_is_requested_in_the_language_of_the_screen(): void {
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array());
		Calmfox_Watch_Agreements::fetch();

		Calmfox_Watch_Test_State::$user_locale       = 'en_US';
		Calmfox_Watch_Test_State::$textdomain_loaded = true;
		Calmfox_Watch_Test_Http::respond('/api/public/agreements', 200, array());
		Calmfox_Watch_Agreements::fetch();

		$requests = Calmfox_Watch_Test_Http::sent_to('/api/public/agreements');
		self::assertSame('GET', $requests[0]['method']);
		self::assertSame('https://hub.example/api/public/agreements', $requests[0]['url']);
		self::assertSame('pl', $requests[0]['args']['headers']['X-Locale']);
		self::assertSame('en', $requests[1]['args']['headers']['X-Locale']);
	}

	public function test_screen_without_translation_stays_polish(): void {
		// Kokpit po niemiecku, ale wtyczka nie ma tłumaczenia: ekran jest polski.
		Calmfox_Watch_Test_State::$user_locale = 'de_DE';

		self::assertSame('pl', Calmfox_Watch_Agreements::locale());
	}

	public function test_note_appears_only_when_content_language_differs_from_the_screen(): void {
		$agreement = $this->agreement(self::TERMS, 'Regulamin', '1.2');

		self::assertStringNotContainsString('dostępny w języku', $this->rendered(array($agreement)));

		Calmfox_Watch_Test_State::$user_locale       = 'en_GB';
		Calmfox_Watch_Test_State::$textdomain_loaded = true;

		self::assertStringContainsString('Ten dokument jest dostępny w języku polskim.', $this->rendered(array($agreement)));
	}

	// ── Dane z formularza ────────────────────────────────────────────────

	public function test_only_uuids_survive_from_the_form(): void {
		self::assertSame(
			array(self::TERMS),
			Calmfox_Watch_Agreements::seen_ids(array(self::TERMS, '<script>', '', array('x'), 17, "' OR 1=1"))
		);
		self::assertSame(array(), Calmfox_Watch_Agreements::seen_ids('nie-tablica'));
		self::assertSame(array(), Calmfox_Watch_Agreements::seen_ids(null));
	}

	// ── Pomocnicze ───────────────────────────────────────────────────────

	/** @return array<string, string> */
	private function agreement(string $id, string $title, string $version): array {
		return array(
			'id'            => $id,
			'type'          => 'terms_of_service',
			'typeLabel'     => 'Regulamin',
			'title'         => $title,
			'version'       => $version,
			'effectiveAt'   => '2026-10-01T00:00:00+02:00',
			'content'       => '<p>Treść dokumentu.</p>',
			'contentLocale' => 'pl',
		);
	}

	/** @param array<int, array<string, string>> $agreements */
	private function rendered(array $agreements): string {
		ob_start();
		Calmfox_Watch_Agreements::render($agreements);

		return (string) ob_get_clean();
	}

	private function hub_accepts_registration(): void {
		Calmfox_Watch_Test_Http::respond('/plugin/register', 201, array(
			'installToken' => 'fxp_live_0123456789abcdef',
			'siteId'       => 'site-1',
			'plan'         => 'free',
			'panelUrl'     => 'https://hub.example',
		));
	}

	/** @return array{method: string, url: string, args: array<string, mixed>} */
	private function register_request(): array {
		$requests = Calmfox_Watch_Test_Http::sent_to('/plugin/register');
		self::assertCount(1, $requests);
		self::assertSame('POST', $requests[0]['method']);

		return $requests[0];
	}
}
