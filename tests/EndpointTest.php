<?php

/**
 * Uruchomienie bez instalacji WordPressa: phpunit --bootstrap tests/bootstrap.php tests/EndpointTest.php
 */

declare(strict_types=1);

// Plik trafia do paczki razem z wtyczką; wywołany przez serwer WWW ma nie robić nic.
if ('cli' !== PHP_SAPI) {
	exit;
}

require_once dirname(__DIR__).'/includes/class-endpoint.php';

final class EndpointTest extends \PHPUnit\Framework\TestCase {

	protected function setUp(): void {
		Calmfox_Watch_Test_State::reset();
	}

	public function test_fresh_read_is_allowed_once_per_interval(): void {
		self::assertTrue(Calmfox_Watch_Endpoint::claim_fresh_read());
		self::assertFalse(Calmfox_Watch_Endpoint::claim_fresh_read(), 'druga prośba w oknie dostaje wynik z pamięci podręcznej');
	}

	public function test_fresh_read_is_allowed_again_after_lock_expires(): void {
		self::assertTrue(Calmfox_Watch_Endpoint::claim_fresh_read());
		delete_transient(Calmfox_Watch_Endpoint::FRESH_LOCK); // transient wygasł
		self::assertTrue(Calmfox_Watch_Endpoint::claim_fresh_read());
	}

	public function test_fresh_lock_does_not_touch_section_cache(): void {
		set_transient(Calmfox_Watch_Endpoint::SECURITY_CACHE, array('status' => 'ok'), 600);
		Calmfox_Watch_Endpoint::claim_fresh_read();
		self::assertSame(array('status' => 'ok'), get_transient(Calmfox_Watch_Endpoint::SECURITY_CACHE));
	}
}
