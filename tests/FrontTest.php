<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Strażnik frontu: raport z przeglądarki trafia do opcji tylko ze znacznikiem,
 * grupuje się po odcisku, a check mówi, co, gdzie i czy przy okazji doszedł skrypt.
 */
final class FrontTest extends TestCase {

	private const NOW = 1790713800;

	/** @var int */
	private $now = self::NOW;

	protected function setUp(): void {
		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Settings::update(array(
			'connected' => true,
			'secret'    => str_repeat('b', 32),
			'plan'      => 'start',
			'modules'   => array('cart' => true, 'forms' => true),
		));
		$this->now = self::NOW;
		Calmfox_Watch_Activity::$clock = function (): int {
			return $this->now;
		};
	}

	protected function tearDown(): void {
		Calmfox_Watch_Activity::$clock = null;
	}

	public function test_report_without_valid_token_is_dropped_silently(): void {
		$response = Calmfox_Watch_Front::handle_report(new Calmfox_Watch_Test_Request(json_encode(array(
			't' => 'zly', 'p' => 'cart', 'e' => array(array('k' => 'js', 'm' => 'boom', 's' => 'x.js:1')),
		))));

		self::assertSame(204, $response->status);
		self::assertSame(array(), Calmfox_Watch_Front::state()['errors']);
	}

	public function test_previous_week_token_still_accepted_for_cached_pages(): void {
		$old = Calmfox_Watch_Front::token();
		$this->now += WEEK_IN_SECONDS;

		self::assertTrue(Calmfox_Watch_Front::token_is_valid($old));
		$this->now += WEEK_IN_SECONDS;
		self::assertFalse(Calmfox_Watch_Front::token_is_valid($old));
	}

	public function test_repeated_error_on_cart_warns_and_names_new_script(): void {
		// Dzień wcześniej: spis skryptów koszyka jako punkt odniesienia.
		$this->now -= DAY_IN_SECONDS;
		$this->report(array('s' => array('/wp-content/plugins/woocommerce/cart.js')));
		$this->now += DAY_IN_SECONDS - 600;
		// Dziś pojawia się nowy skrypt...
		$this->report(array('s' => array('/wp-content/plugins/woocommerce/cart.js', 'cdn.piksel.example/tag.js')));
		$this->now += 600;
		// ...i trzech odwiedzających dostaje ten sam błąd.
		for ($i = 0; $i < 3; ++$i) {
			$this->report(array('e' => array(array('k' => 'js', 'm' => "TypeError: Cannot read properties of undefined (reading 'add')", 's' => 'cdn.piksel.example/tag.js:12'))));
		}

		$reason = Calmfox_Watch_Front::errors_reason(array('cart', 'checkout', 'product'));

		self::assertStringContainsString('Koszyk: TypeError', $reason['detail']);
		self::assertStringContainsString('3×', $reason['detail']);
		self::assertStringContainsString('Nowy skrypt na tej stronie', $reason['detail']);
		self::assertStringContainsString('cdn.piksel.example/tag.js', $reason['detail']);
		self::assertLessThanOrEqual(300, mb_strlen($reason['detail']), 'hub przycina opis do 300 znaków');
		self::assertCount(1, Calmfox_Watch_Front::state()['errors'], 'ten sam błąd to jeden wpis z licznikiem');
	}

	public function test_single_error_or_page_outside_module_does_not_warn(): void {
		$this->report(array('e' => array(array('k' => 'js', 'm' => 'boom', 's' => 'a.js:1'))));
		for ($i = 0; $i < 5; ++$i) {
			$this->report(array('p' => 'form', 'e' => array(array('k' => 'js', 'm' => 'formularz', 's' => 'b.js:1'))));
		}

		self::assertNull(Calmfox_Watch_Front::errors_reason(array('cart', 'checkout', 'product')),
			'jeden błąd to za mało, a błędy formularza należą do innego modułu');
		self::assertNotNull(Calmfox_Watch_Front::errors_reason(array('form')));
	}

	public function test_error_clears_after_two_quiet_hours(): void {
		for ($i = 0; $i < 3; ++$i) {
			$this->report(array('p' => 'checkout', 'e' => array(array('k' => 'request', 'm' => 'HTTP 500 POST', 's' => '/?wc-ajax=checkout'))));
		}
		self::assertStringContainsString('nieudane żądanie HTTP 500 POST',
			Calmfox_Watch_Front::errors_reason(array('cart', 'checkout', 'product'))['detail']);

		$this->now += 2 * HOUR_IN_SECONDS;

		self::assertNull(Calmfox_Watch_Front::errors_reason(array('cart', 'checkout', 'product')));
	}

	public function test_first_inventory_is_baseline_not_new(): void {
		$this->report(array('s' => array('cdn.stary.example/a.js')));

		self::assertSame(array(), Calmfox_Watch_Front::new_scripts('cart'));
	}

	public function test_hostile_sources_and_kinds_are_rejected(): void {
		$this->report(array('e' => array(
			array('k' => 'js', 'm' => '<img src=x onerror=alert(1)>boom', 's' => 'javascript:alert(1) <b>'),
			array('k' => 'eval', 'm' => 'nie nasz rodzaj', 's' => 'a.js'),
		), 's' => array('"><script>', 'cdn.ok.example/x.js')));

		$errors = array_values(Calmfox_Watch_Front::state()['errors']);
		self::assertCount(1, $errors);
		self::assertSame('boom', $errors[0]['message']);
		self::assertSame('', $errors[0]['source']);
		self::assertSame(array('cdn.ok.example/x.js'), array_keys(Calmfox_Watch_Front::state()['scripts']['cart']));
	}

	public function test_disabled_modules_report_nothing(): void {
		Calmfox_Watch_Settings::update(array('modules' => array()));

		self::assertFalse(Calmfox_Watch_Front::enabled());
		self::assertFalse(Calmfox_Watch_Front::payload_block()['watch']);
		self::assertSame(array(), Calmfox_Watch_Modules::checks());
		self::assertSame(array(), Calmfox_Watch_Modules::processes());
	}

	public function test_payload_block_shape(): void {
		$this->report(array('e' => array(array('k' => 'load', 'm' => 'Skrypt się nie wczytał', 's' => 'cdn.x.example/a.js'))));

		$block = Calmfox_Watch_Front::payload_block();

		self::assertTrue($block['watch']);
		self::assertSame(array('page', 'kind', 'message', 'source', 'count', 'firstAt', 'lastAt'), array_keys($block['errors'][0]));
		self::assertArrayHasKey('cart', $block['activity']);
	}

	/** @param array<string, mixed> $report */
	private function report(array $report): void {
		$report += array('t' => Calmfox_Watch_Front::token(), 'p' => 'cart');
		Calmfox_Watch_Front::handle_report(new Calmfox_Watch_Test_Request((string) json_encode($report)));
		delete_transient(Calmfox_Watch_Front::RATE);
	}
}
