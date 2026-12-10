<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Moduł „próby włamania” (DEV-450): liczniki, progi wobec zwykłego szumu
 * i blok dla huba bez adresów, loginów i dowolnych ścieżek.
 */
final class IntrusionTest extends TestCase {

	private const NOW = 1790713800; // wtorek, 06:30 UTC

	/** @var int */
	private $now = self::NOW;

	protected function setUp(): void {
		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Settings::update(array('connected' => true, 'secret' => str_repeat('c', 32), 'plan' => 'start'));
		$this->now = self::NOW;
		Calmfox_Watch_Intrusion::$clock = function (): int {
			return $this->now;
		};
		Calmfox_Watch_Intrusion::start();
	}

	protected function tearDown(): void {
		Calmfox_Watch_Intrusion::$clock = null;
	}

	private function times(int $n, callable $event): void {
		for ($i = 0; $i < $n; $i++) {
			$event($i);
		}
	}

	public function test_module_is_off_by_default_and_never_a_process(): void {
		self::assertNotContains('intrusion', Calmfox_Watch_Modules::enabled());

		Calmfox_Watch_Settings::update(array('modules' => array('intrusion' => true)));

		self::assertContains('intrusion', Calmfox_Watch_Modules::enabled());
		self::assertSame(array(), Calmfox_Watch_Modules::processes(), 'próba włamania nie jest elementem z sondą procesu');
		self::assertSame(array('intrusion'), array_column(Calmfox_Watch_Modules::checks(), 'id'));
	}

	public function test_free_plan_gets_no_intrusion_module(): void {
		Calmfox_Watch_Settings::update(array('plan' => 'Free', 'modules' => array('intrusion' => true)));

		self::assertSame(array(), Calmfox_Watch_Modules::enabled());
	}

	public function test_everyday_noise_stays_ok(): void {
		$this->times(12, static function (): void { Calmfox_Watch_Intrusion::on_login_failed('admin'); });
		Calmfox_Watch_Intrusion::on_login_failed('');

		$check = Calmfox_Watch_Intrusion::check();

		self::assertSame('ok', $check['status']);
		self::assertStringContainsString('13 nieudanych logowań', $check['detail']);
	}

	public function test_brute_force_warns(): void {
		$this->times(60, static function (): void { Calmfox_Watch_Intrusion::on_login_failed('admin'); });

		$check = Calmfox_Watch_Intrusion::check();

		self::assertSame('warn', $check['status']);
		self::assertStringContainsString('60 nieudanych logowań', $check['detail']);
	}

	public function test_password_spraying_counts_distinct_accounts_not_logins(): void {
		$this->times(12, static function (int $i): void { Calmfox_Watch_Intrusion::on_login_failed('konto'.$i); });

		$reasons = Calmfox_Watch_Intrusion::reasons();

		self::assertCount(1, $reasons);
		self::assertStringContainsString('12 różnych kont', $reasons[0]['detail']);
		$block = wp_json_encode(Calmfox_Watch_Intrusion::payload_block());
		self::assertStringNotContainsString('konto1', (string) $block, 'loginy nie opuszczają strony');
	}

	public function test_login_after_a_series_of_failures_is_the_first_reason(): void {
		$this->times(5, static function (): void { Calmfox_Watch_Intrusion::on_login_failed('Redakcja'); });
		Calmfox_Watch_Intrusion::on_login('redakcja');

		$check = Calmfox_Watch_Intrusion::check();

		self::assertSame('warn', $check['status']);
		self::assertStringContainsString('Hasło mogło zostać odgadnięte', $check['detail']);
	}

	public function test_one_typo_before_login_is_not_suspicious(): void {
		Calmfox_Watch_Intrusion::on_login_failed('redakcja');
		Calmfox_Watch_Intrusion::on_login('redakcja');

		self::assertSame('ok', Calmfox_Watch_Intrusion::check()['status']);
	}

	public function test_bait_alone_is_noise_but_with_logins_it_warns(): void {
		Calmfox_Watch_Test_State::$is_404 = true;
		$_SERVER['REQUEST_URI'] = '/blog/.env?x=1';
		Calmfox_Watch_Intrusion::on_template_redirect();
		$_SERVER['REQUEST_URI'] = '/wp-config.php.bak';
		Calmfox_Watch_Intrusion::on_template_redirect();
		Calmfox_Watch_Test_State::$is_404 = false;

		self::assertSame('ok', Calmfox_Watch_Intrusion::check()['status']);

		$this->times(10, static function (): void { Calmfox_Watch_Intrusion::on_login_failed('admin'); });
		$reasons = Calmfox_Watch_Intrusion::reasons();

		self::assertStringContainsString('/.env, /wp-config.php.bak', $reasons[0]['detail']);
		self::assertSame(array('/.env', '/wp-config.php.bak'), Calmfox_Watch_Intrusion::payload_block()['baits']);
	}

	public function test_only_listed_baits_are_named(): void {
		self::assertSame('/.git/config', Calmfox_Watch_Intrusion::bait_of('/sklep/.git/config'));
		self::assertNull(Calmfox_Watch_Intrusion::bait_of('/moje-konto/zamowienie-123'));
	}

	public function test_counter_stops_writing_at_the_limit(): void {
		Calmfox_Watch_Test_State::$is_404 = true;
		$_SERVER['REQUEST_URI'] = '/nie-ma';
		$this->times(Calmfox_Watch_Intrusion::LIMIT + 50, static function (): void { Calmfox_Watch_Intrusion::on_template_redirect(); });
		Calmfox_Watch_Test_State::$is_404 = false;

		self::assertSame(Calmfox_Watch_Intrusion::LIMIT, Calmfox_Watch_Intrusion::totals(1)['not_found']);
		self::assertTrue(Calmfox_Watch_Intrusion::payload_block()['capped']);
	}

	public function test_surge_is_measured_against_the_same_hours_on_previous_days(): void {
		// Moduł liczy od pięciu dni, cztery z nich po 80 nieudanych logowań o tej porze: tyle to tutaj norma.
		Calmfox_Watch_Intrusion::forget();
		$this->now = self::NOW - 5 * DAY_IN_SECONDS;
		Calmfox_Watch_Intrusion::start();
		for ($day = 4; $day >= 1; $day--) {
			$this->now = self::NOW - $day * DAY_IN_SECONDS;
			$this->times(80, static function (): void { Calmfox_Watch_Intrusion::on_login_failed('admin'); });
		}
		$this->now = self::NOW;
		$this->times(90, static function (): void { Calmfox_Watch_Intrusion::on_login_failed('admin'); });

		self::assertSame('ok', Calmfox_Watch_Intrusion::check()['status'], '90 przy zwykłych 80 to nie atak');
		self::assertSame(80, Calmfox_Watch_Intrusion::payload_block()['usual']['loginFailed']);

		$this->times(320, static function (): void { Calmfox_Watch_Intrusion::on_login_failed('admin'); });

		self::assertSame('warn', Calmfox_Watch_Intrusion::check()['status']);
	}

	public function test_old_hours_are_dropped(): void {
		Calmfox_Watch_Intrusion::on_login_failed('admin');
		$this->now = self::NOW + (Calmfox_Watch_Intrusion::KEEP_HOURS + 2) * HOUR_IN_SECONDS;
		Calmfox_Watch_Intrusion::on_login_failed('admin');

		self::assertCount(1, get_option(Calmfox_Watch_Intrusion::OPTION)['hours']);
	}

	public function test_block_shape_for_the_hub(): void {
		Calmfox_Watch_Intrusion::on_login_failed('admin');
		Calmfox_Watch_Intrusion::on_xmlrpc();

		$block = Calmfox_Watch_Intrusion::payload_block();

		self::assertSame(gmdate('c', self::NOW), $block['since']);
		self::assertSame(3, $block['window']);
		self::assertSame(array('loginFailed' => 1, 'accounts' => 1, 'loginAfterFailures' => 0, 'xmlrpc' => 1, 'bait' => 0, 'notFound' => 0), $block['day']);
		self::assertNull($block['usual'], 'krótka historia: nie udajemy zwykłego poziomu');
		self::assertNull($block['antiFlood'], 'bez Anti-Flood pole jest puste');
	}
}
