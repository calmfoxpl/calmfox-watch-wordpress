<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Ślady utrwalenia po włamaniu (DEV-452, DEV-459). Pliki sprawdzamy na prawdziwym
 * katalogu tymczasowym, bo cała wartość skanu to zachowanie na systemie plików:
 * dowiązania, podwójne rozszerzenia, limity.
 */
final class FootprintTest extends TestCase {

	/** @var string */
	private $dir = '';

	protected function setUp(): void {
		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Settings::update(array('secret' => str_repeat('c', 32)));
		$this->dir = sys_get_temp_dir().'/cw-footprint-'.bin2hex(random_bytes(4));
		mkdir($this->dir.'/2026/11', 0777, true);
	}

	protected function tearDown(): void {
		Calmfox_Watch_Footprint::$clock = null;
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
		foreach ($it as $file) {
			$file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}
		rmdir($this->dir);
	}

	private function put(string $relative, int $mtime = 1790000000): void {
		file_put_contents($this->dir.'/'.$relative, 'x');
		touch($this->dir.'/'.$relative, $mtime);
	}

	public function test_scan_counts_executables_configs_and_links_but_not_images(): void {
		$this->put('2026/11/zdjecie.jpg');
		$this->put('2026/11/shell.php', 1790000100);
		$this->put('2026/11/obraz.php.jpg');
		$this->put('2026/11/.ukryty.phtml');
		$this->put('2026/11/dokument.pdf');
		$this->put('.htaccess');
		symlink('/etc', $this->dir.'/2026/link');

		$scan = Calmfox_Watch_Footprint::scan($this->dir);

		self::assertSame(3, $scan['count']);
		self::assertSame(1, $scan['configs']);
		self::assertSame(1, $scan['links']);
		self::assertSame(1790000100, $scan['newest']);
		self::assertFalse($scan['truncated']);
	}

	public function test_scan_stops_at_the_entry_limit_and_says_so(): void {
		for ($i = 0; $i < 10; $i++) {
			$this->put('2026/11/plik'.$i.'.jpg');
		}

		self::assertTrue(Calmfox_Watch_Footprint::scan($this->dir, 5)['truncated']);
	}

	public function test_scan_stops_at_the_time_limit(): void {
		$this->put('2026/11/a.jpg');
		$tick = 0.0;
		Calmfox_Watch_Footprint::$clock = static function () use (&$tick): float {
			return $tick += 10.0;
		};

		self::assertTrue(Calmfox_Watch_Footprint::scan($this->dir)['truncated']);
	}

	public function test_missing_directory_is_an_empty_result(): void {
		self::assertSame(0, Calmfox_Watch_Footprint::scan($this->dir.'/nie-ma')['count']);
	}

	public function test_root_lists_only_files_outside_the_distribution(): void {
		foreach (array('index.php', 'wp-login.php', 'wp-config.php', 'wordfence-waf.php', 'readme.html', 'google1234.html', 'wp-tmp.php', '.cache.php') as $name) {
			$this->put($name);
		}

		self::assertSame(array('.cache.php', 'wp-tmp.php'), Calmfox_Watch_Footprint::root_unknown($this->dir)['names']);
	}

	public function test_first_clean_read_becomes_the_baseline(): void {
		$verdict = Calmfox_Watch_Footprint::evaluate(array('count' => 0, 'newest' => null), null);

		self::assertSame('ok', $verdict['status']);
		self::assertSame(array('count' => 0, 'newest' => null), $verdict['baseline']);
	}

	public function test_files_found_on_first_read_are_not_trusted(): void {
		$verdict = Calmfox_Watch_Footprint::evaluate(array('count' => 2, 'newest' => 100), null);

		self::assertSame('warn', $verdict['status']);
		self::assertNull($verdict['baseline']);
	}

	public function test_new_file_warns_even_when_another_was_removed(): void {
		$verdict = Calmfox_Watch_Footprint::evaluate(array('count' => 2, 'newest' => 300), array('count' => 2, 'newest' => 200));

		self::assertSame('warn', $verdict['status']);
		self::assertSame(array('count' => 2, 'newest' => 200), $verdict['baseline']);
	}

	public function test_cleanup_lowers_the_baseline_without_a_click(): void {
		$verdict = Calmfox_Watch_Footprint::evaluate(array('count' => 1, 'newest' => 100), array('count' => 3, 'newest' => 200));

		self::assertSame('ok', $verdict['status']);
		self::assertSame(array('count' => 1, 'newest' => 100), $verdict['baseline']);
	}

	public function test_uploads_warning_carries_no_paths_and_a_safe_command(): void {
		$check = Calmfox_Watch_Footprint::uploads_check(
			array('count' => 1, 'configs' => 1, 'links' => 0, 'newest' => 1790000000, 'truncated' => false),
			array('status' => 'warn', 'fresh' => 2, 'baseline' => null),
			'wp-content/uploads');

		self::assertSame('warn', $check['status']);
		self::assertStringNotContainsString('2026/11', $check['detail']);
		self::assertStringStartsWith('find wp-content/uploads -type f', (string) $check['command']);
		self::assertMatchesRegularExpression('/^[\x20-\x7E]+$/', (string) $check['command']);
	}

	public function test_files_block_is_numbers_and_dates_only(): void {
		$block = Calmfox_Watch_Footprint::files_block(
			array('count' => 2, 'configs' => 0, 'links' => 1, 'newest' => 1790000000, 'truncated' => true),
			array('names' => array('wp-tmp.php'), 'newest' => null));

		self::assertSame(array(
			'uploadsExecutable' => 2,
			'uploadsConfigs'    => 0,
			'uploadsLinks'      => 1,
			'uploadsNewest'     => gmdate('c', 1790000000),
			'uploadsTruncated'  => true,
			'rootUnknown'       => 1,
			'rootNewest'        => null,
		), $block);
	}

	public function test_privileged_roles_skip_shop_manager_style_caps(): void {
		$roles = array(
			'administrator' => array('capabilities' => array('manage_options' => true)),
			'shop_manager'  => array('capabilities' => array('edit_users' => true, 'manage_woocommerce' => true)),
			'seo_admin'     => array('capabilities' => array('manage_options' => true)),
			'odebrana'      => array('capabilities' => array('install_plugins' => false)),
		);

		self::assertSame(array('administrator', 'seo_admin'), Calmfox_Watch_Footprint::privileged_roles($roles));
	}

	public function test_directly_granted_critical_cap_is_a_privileged_account(): void {
		$roles = array('administrator' => array(), 'subscriber' => array());
		$rows  = array(
			array('user_id' => '7', 'meta_value' => serialize(array('subscriber' => true, 'install_plugins' => true))),
			array('user_id' => '1', 'meta_value' => serialize(array('administrator' => true))),
			array('user_id' => '3', 'meta_value' => serialize(array('subscriber' => true))),
			array('user_id' => '9', 'meta_value' => 'O:8:"stdClass":0:{}'),
		);

		self::assertSame(array(
			array('id' => 1, 'grants' => array('role:administrator'), 'direct' => false),
			array('id' => 7, 'grants' => array('cap:install_plugins'), 'direct' => true),
		), Calmfox_Watch_Footprint::privileged_users($rows, $roles, array('administrator')));
	}

	public function test_app_passwords_count_privileged_owners_separately(): void {
		$rows = array(
			array('user_id' => 1, 'meta_value' => serialize(array(array('uuid' => 'a'), array('uuid' => 'b')))),
			array('user_id' => 5, 'meta_value' => serialize(array(array('uuid' => 'c')))),
		);

		$apps = Calmfox_Watch_Footprint::app_passwords($rows, array(1));

		self::assertSame(3, $apps['count']);
		self::assertSame(2, $apps['privileged']);
		self::assertSame(array('1:a', '1:b', '5:c'), $apps['keys']);
	}

	public function test_only_recurring_cron_hooks_count(): void {
		$cron = array(
			1790000000 => array('wp_version_check' => array('k1' => array('schedule' => 'twicedaily', 'args' => array()))),
			1790000500 => array('publish_future_post' => array('k2' => array('schedule' => false, 'args' => array(12)))),
			1790000900 => array('evil_hook' => array('k3' => array('schedule' => 'hourly', 'args' => array('http://x')))),
			'version'  => 2,
		);

		self::assertSame(array('evil_hook', 'wp_version_check'), Calmfox_Watch_Footprint::recurring_hooks($cron));
	}

	public function test_fingerprint_depends_on_the_installation_secret(): void {
		$first = Calmfox_Watch_Footprint::fingerprint(array('a', 'b'));
		Calmfox_Watch_Settings::update(array('secret' => str_repeat('d', 32)));

		self::assertSame(32, strlen($first));
		self::assertNotSame($first, Calmfox_Watch_Footprint::fingerprint(array('a', 'b')));
	}
}
