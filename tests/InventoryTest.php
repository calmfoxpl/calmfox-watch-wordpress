<?php

/**
 * Uruchomienie bez instalacji WordPressa: phpunit --no-configuration tests/InventoryTest.php
 */

declare(strict_types=1);

// Plik trafia do paczki razem z wtyczką; wywołany przez serwer WWW ma nie robić nic.
if ('cli' !== PHP_SAPI) {
	exit;
}

defined('ABSPATH') || define('ABSPATH', __DIR__.'/');

if (!function_exists('wp_json_encode')) {
	function wp_json_encode($data) {
		return json_encode($data);
	}
}

require_once dirname(__DIR__).'/includes/class-inventory.php';

final class InventoryTest extends \PHPUnit\Framework\TestCase {

	/** @return array{slug: string, version: string, active: bool} */
	private static function item(string $slug, string $version, bool $active = true): array {
		return array('slug' => $slug, 'version' => $version, 'active' => $active);
	}

	public function testSlugIsTheDirectoryOrTheFileName(): void {
		self::assertSame('contact-form-7', Calmfox_Watch_Inventory::plugin_slug('contact-form-7/wp-contact-form-7.php'));
		self::assertSame('hello', Calmfox_Watch_Inventory::plugin_slug('hello.php'));
		self::assertSame('pakiet', Calmfox_Watch_Inventory::plugin_slug('pakiet/src/main.php'));
	}

	public function testListsCorePluginsAndThemesWithActiveFlag(): void {
		$inventory = Calmfox_Watch_Inventory::build('6.8.3',
			array(self::item('woocommerce', '9.4.1'), self::item('akismet', '5.3', false)),
			array(self::item('astra', '4.8.1', false)));

		self::assertSame(array(
			array('type' => 'core', 'name' => 'wordpress', 'version' => '6.8.3'),
			array('type' => 'plugin', 'name' => 'akismet', 'version' => '5.3', 'active' => false),
			array('type' => 'plugin', 'name' => 'woocommerce', 'version' => '9.4.1', 'active' => true),
			array('type' => 'theme', 'name' => 'astra', 'version' => '4.8.1', 'active' => false),
		), $inventory);
	}

	public function testComponentWithoutVersionIsSkipped(): void {
		$inventory = Calmfox_Watch_Inventory::build('6.8.3', array(self::item('bez-wersji', '  ')), array());

		self::assertSame(array(array('type' => 'core', 'name' => 'wordpress', 'version' => '6.8.3')), $inventory);
	}

	public function testTwoPluginFilesInOneDirectoryAreOneComponent(): void {
		$inventory = Calmfox_Watch_Inventory::build('', array(self::item('pakiet', '1.0', false), self::item('pakiet', '1.0', true)), array());

		self::assertSame(array(array('type' => 'plugin', 'name' => 'pakiet', 'version' => '1.0', 'active' => true)), $inventory);
	}

	public function testNoDataMeansNoInventoryRatherThanAnEmptyOne(): void {
		self::assertNull(Calmfox_Watch_Inventory::build('', array(), array()));
	}

	public function testInventoryOverTheHubCeilingIsNotSent(): void {
		$plugins = array();
		for ($i = 0; $i < Calmfox_Watch_Inventory::MAX_ENTRIES; ++$i) {
			$plugins[] = self::item('p'.$i, '1.0');
		}

		self::assertNull(Calmfox_Watch_Inventory::build('6.8.3', $plugins, array()));
	}

	/** Odpowiedź ponad limit huba wyglądałaby jak milczący pakiet i otworzyłaby alarm. */
	public function testInventoryOverTheByteBudgetIsNotSent(): void {
		$plugins = array();
		for ($i = 0; $i < 2900; ++$i) {
			$plugins[] = self::item(str_repeat('wtyczka-o-bardzo-dlugiej-nazwie-', 2).$i, '1.0');
		}

		self::assertNull(Calmfox_Watch_Inventory::build('6.8.3', $plugins, array()));
	}
}
