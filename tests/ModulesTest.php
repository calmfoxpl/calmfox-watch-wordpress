<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Moduły ochrony włącza klient i tylko w pakiecie płatnym. Wyłączony moduł
 * nie zgłasza procesu, więc panel nie ma czego pilnować — i odwrotnie:
 * włączony wysyła proces z etykietą i adresem, z którego hub zrobi element.
 */
final class ModulesTest extends TestCase {

	private const NOW = 1790713800;

	/** @var int */
	private $now = self::NOW;

	protected function setUp(): void {
		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Settings::update(array('connected' => true, 'secret' => str_repeat('c', 32), 'plan' => 'start'));
		$this->now = self::NOW;
		Calmfox_Watch_Activity::$clock = function (): int {
			return $this->now;
		};
	}

	protected function tearDown(): void {
		Calmfox_Watch_Activity::$clock = null;
	}

	public function test_nothing_is_enabled_by_default(): void {
		self::assertSame(array(), Calmfox_Watch_Modules::enabled());
		self::assertSame(array(), Calmfox_Watch_Modules::processes());
		self::assertSame(array(), Calmfox_Watch_Modules::watched_pages());
	}

	public function test_free_plan_gets_no_modules_even_when_chosen(): void {
		Calmfox_Watch_Settings::update(array('plan' => 'Free', 'modules' => array('cart' => true)));

		self::assertFalse(Calmfox_Watch_Modules::plan_allows());
		self::assertSame(array(), Calmfox_Watch_Modules::enabled());
	}

	public function test_unknown_plan_from_older_pairing_is_not_treated_as_free(): void {
		Calmfox_Watch_Settings::update(array('plan' => '', 'modules' => array('cart' => true)));

		self::assertSame(array('cart'), Calmfox_Watch_Modules::enabled());
	}

	public function test_disconnected_site_reports_no_modules(): void {
		Calmfox_Watch_Settings::update(array('connected' => false, 'modules' => array('cart' => true)));

		self::assertSame(array(), Calmfox_Watch_Modules::enabled());
	}

	public function test_enabled_cart_module_reports_process_with_label_and_url(): void {
		Calmfox_Watch_Settings::update(array('modules' => array('cart' => true)));

		self::assertSame(array(array('id' => 'cart', 'label' => 'Koszyk i zamówienie', 'url' => 'https://sklep.example/koszyk/')),
			Calmfox_Watch_Modules::processes());
		self::assertSame(array('cart', 'checkout', 'product'), Calmfox_Watch_Modules::watched_pages());
	}

	public function test_check_is_ok_with_numbers_when_nothing_is_wrong(): void {
		Calmfox_Watch_Settings::update(array('modules' => array('forms' => true)));

		$checks = Calmfox_Watch_Modules::checks();

		self::assertCount(1, $checks);
		self::assertSame('forms', $checks[0]['id']);
		self::assertSame('ok', $checks[0]['status']);
		self::assertStringContainsString('0 wysłanych formularzy', $checks[0]['detail']);
	}

	public function test_check_warns_with_first_reason_and_counts_the_rest(): void {
		Calmfox_Watch_Settings::update(array('modules' => array('forms' => true)));
		// Poczta nie wychodzi i od doby nikt nie wysłał formularza — dwa objawy naraz.
		$this->historyOfForms();
		Calmfox_Watch_Activity::on_mail_failed(new WP_Error('wp_mail_failed', 'SMTP connect() failed'));

		$check = Calmfox_Watch_Modules::checks()[0];

		self::assertSame('warn', $check['status']);
		self::assertStringContainsString('nie wyszła', $check['detail']);
		self::assertStringContainsString('1 inny objaw', $check['detail']);
		self::assertStringContainsString('SMTP', $check['detail']);
		self::assertArrayHasKey('fix', $check);
		self::assertLessThanOrEqual(300, mb_strlen($check['detail']), 'hub przycina opis do 300 znaków');
	}

	/** Tydzień po 10 zgłoszeń dziennie, ostatnia doba pusta. */
	private function historyOfForms(): void {
		$hours = array();
		$hour  = $this->now - ($this->now % HOUR_IN_SECONDS);
		for ($i = 24; $i < 8 * 24; ++$i) {
			$hours[$hour - $i * HOUR_IN_SECONDS]['form'] = 10;
		}
		update_option(Calmfox_Watch_Activity::OPTION,
			array('since' => $hour - 8 * DAY_IN_SECONDS, 'hours' => $hours, 'mail' => array()));
	}
}
