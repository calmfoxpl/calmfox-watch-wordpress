<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Cisza w sklepie jako sygnał: zero dodań do koszyka o porze, w której zwykle
 * jest ich kilkanaście, ma dać ostrzeżenie; zero o trzeciej w nocy nie.
 */
final class ActivityTest extends TestCase {

	/** Wtorek, 20:30 UTC: środek zwykłego wieczornego ruchu. */
	private const NOW = 1790713800;

	/** @var int */
	private $now = self::NOW;

	protected function setUp(): void {
		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Settings::update(array('connected' => true, 'secret' => str_repeat('a', 32)));
		$this->now = self::NOW;
		Calmfox_Watch_Activity::$clock = function (): int {
			return $this->now;
		};
	}

	protected function tearDown(): void {
		Calmfox_Watch_Activity::$clock = null;
	}

	public function test_no_verdict_before_baseline(): void {
		$this->history(2, 'cart', 5);

		self::assertNull(Calmfox_Watch_Activity::shop_check(), 'dwa dni historii to za mało, żeby mówić o zwykłym poziomie');
	}

	public function test_silent_cart_at_busy_hour_warns(): void {
		$this->history(7, 'cart', 4); // 4 na godzinę → ok. 10 w oknie po skalowaniu

		$check = Calmfox_Watch_Activity::shop_check();

		self::assertSame('shop_activity', $check['id']);
		self::assertSame('warn', $check['status']);
		self::assertStringContainsString('nikt nie dodał produktu do koszyka', $check['detail']);
	}

	public function test_quiet_shop_stays_ok(): void {
		$this->history(7, 'cart', 1); // za mały ruch, żeby brak czegoś znaczył

		self::assertSame('ok', Calmfox_Watch_Activity::shop_check()['status']);
	}

	public function test_carts_without_orders_warn(): void {
		$this->history(7, 'cart', 4);
		$this->history(7, 'order', 2);
		for ($i = 0; $i < 5; ++$i) {
			Calmfox_Watch_Activity::bump('cart');
		}

		$check = Calmfox_Watch_Activity::shop_check();

		self::assertSame('warn', $check['status']);
		self::assertStringContainsString('nie złożyli żadnego zamówienia', $check['detail']);
	}

	public function test_normal_traffic_is_ok_with_numbers(): void {
		$this->history(7, 'cart', 4);
		Calmfox_Watch_Activity::bump('cart');
		Calmfox_Watch_Activity::bump('order');

		$check = Calmfox_Watch_Activity::shop_check();

		self::assertSame('ok', $check['status']);
		self::assertStringContainsString('1 dodań do koszyka, 1 zamówień', $check['detail']);
	}

	public function test_failed_payments_warn(): void {
		$this->history(7, 'cart', 1);
		for ($i = 0; $i < 3; ++$i) {
			Calmfox_Watch_Activity::bump('order_failed');
		}

		self::assertStringContainsString('nieudanych płatności', Calmfox_Watch_Activity::shop_check()['detail']);
	}

	public function test_mail_failure_warns_until_next_success_without_leaking_addresses(): void {
		Calmfox_Watch_Activity::on_mail_failed(new WP_Error('wp_mail_failed', 'SMTP Error: The following recipients failed: jan.kowalski@example.pl'));

		$check = Calmfox_Watch_Activity::form_check();
		self::assertSame('warn', $check['status']);
		self::assertStringNotContainsString('jan.kowalski', $check['detail']);
		self::assertStringContainsString('[adres]', $check['detail']);

		$this->now += 60;
		Calmfox_Watch_Activity::on_mail_succeeded();
		self::assertNull(Calmfox_Watch_Activity::form_check(), 'bez wtyczki formularzy i bez awarii poczty nie ma czego meldować');
	}

	public function test_old_hours_are_pruned(): void {
		$this->history(10, 'cart', 1);
		Calmfox_Watch_Activity::bump('cart'); // przycinanie dzieje się przy zapisie

		$hours = Calmfox_Watch_Activity::state()['hours'];

		self::assertLessThanOrEqual(Calmfox_Watch_Activity::KEEP_HOURS, count($hours));
	}

	public function test_nothing_is_reported_when_disconnected(): void {
		Calmfox_Watch_Settings::update(array('connected' => false));

		self::assertSame(array(), Calmfox_Watch_Activity::checks());
	}

	/** Równy ruch przez N dni wstecz, godzina po godzinie, bez bieżącego okna. */
	private function history(int $days, string $metric, int $perHour): void {
		$current = $this->now;
		$start   = $current - $days * DAY_IN_SECONDS - 3 * HOUR_IN_SECONDS;
		$state   = Calmfox_Watch_Activity::state();
		$since   = 0 === $state['since'] ? $start : min($state['since'], $start);
		$hours   = $state['hours'];
		$firstWindow = $current - ($current % HOUR_IN_SECONDS) - 2 * HOUR_IN_SECONDS;
		for ($ts = $start - ($start % HOUR_IN_SECONDS); $ts < $firstWindow; $ts += HOUR_IN_SECONDS) {
			$hours[$ts][$metric] = $perHour;
		}
		update_option(Calmfox_Watch_Activity::OPTION, array('since' => $since, 'hours' => $hours, 'mail' => array()));
	}
}
