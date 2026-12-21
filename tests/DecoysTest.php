<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Przynęty włącza klient i tylko w pakiecie płatnym. Samo wejście na adres-wabik zostaje
 * w dzienniku strony; do huba jedzie wysłany formularz i wywołana trasa REST, z siecią
 * zamiast adresu i nie częściej niż raz na minutę.
 */
final class DecoysTest extends TestCase {

	private const NOW = 1798113600; // 2026-12-24 12:00:00 UTC

	/** @var int */
	private $now = self::NOW;

	protected function setUp(): void {
		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Test_Http::reset();
		Calmfox_Watch_Settings::update(array(
			'connected' => true, 'secret' => str_repeat('c', 32), 'plan' => 'start',
			'install_token' => 'fxp_live_'.str_repeat('a', 32), 'decoys' => true, 'decoy_slug' => 'old-admin',
		));
		$this->now = self::NOW;
		Calmfox_Watch_Activity::$clock = function (): int {
			return $this->now;
		};
	}

	protected function tearDown(): void {
		Calmfox_Watch_Activity::$clock = null;
	}

	/** @return array<string, mixed> treść ostatniego zgłoszenia do huba */
	private function last_signal(): array {
		$sent = Calmfox_Watch_Test_Http::sent_to('/api/public/plugin/signal');
		self::assertNotSame(array(), $sent, 'do huba nie wyszło żadne zgłoszenie');

		return json_decode((string) end($sent)['args']['body'], true);
	}

	public function test_disabled_by_default(): void {
		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Settings::update(array('connected' => true, 'secret' => str_repeat('c', 32), 'plan' => 'start'));

		self::assertFalse(Calmfox_Watch_Decoys::enabled());
	}

	public function test_free_plan_and_disconnected_site_get_no_decoys(): void {
		Calmfox_Watch_Settings::update(array('plan' => 'Free'));
		self::assertFalse(Calmfox_Watch_Decoys::enabled());

		Calmfox_Watch_Settings::update(array('plan' => 'start', 'connected' => false));
		self::assertFalse(Calmfox_Watch_Decoys::enabled());
	}

	public function test_visit_stays_in_local_log_and_is_not_signalled(): void {
		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::VISIT, '203.0.113.77', 'curl/8.5');

		self::assertSame(array(), Calmfox_Watch_Test_Http::$requests);
		$log = Calmfox_Watch_Decoys::log();
		self::assertCount(1, $log);
		self::assertSame('203.0.113.77', $log[0]['ip']);
		self::assertSame('decoy_visit', $log[0]['kind']);
	}

	public function test_submitted_form_is_signalled_with_network_instead_of_address(): void {
		Calmfox_Watch_Test_Http::respond('/api/public/plugin/signal', 204, '');

		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::LOGIN, '203.0.113.77', 'python-httpx/0.27');

		$body = $this->last_signal();
		self::assertSame('fxp_live_'.str_repeat('a', 32), $body['token']);
		self::assertSame(str_repeat('c', 32), $body['key']);
		self::assertSame('WordPress', $body['cms']);
		self::assertSame(array(array(
			'kind' => 'decoy_login', 'at' => gmdate('c', self::NOW), 'network' => '203.0.113.0/24', 'agent' => 'python-httpx/0.27', 'count' => 1,
		)), $body['events']);
		self::assertStringNotContainsString('203.0.113.77', (string) json_encode($body));
		self::assertSame('203.0.113.77', Calmfox_Watch_Decoys::log()[0]['ip'], 'pełny adres zostaje w dzienniku strony');
	}

	public function test_ipv6_is_cut_to_48_bits(): void {
		self::assertSame('2001:db8:1::/48', Calmfox_Watch_Decoys::network('2001:db8:1:2:3:4:5:6'));
		self::assertSame('198.51.100.0/24', Calmfox_Watch_Decoys::network('198.51.100.200'));
		self::assertSame('', Calmfox_Watch_Decoys::network('nie-adres'));
	}

	public function test_hits_within_a_minute_wait_in_queue_and_go_out_together(): void {
		Calmfox_Watch_Test_Http::respond('/api/public/plugin/signal', 204, '');
		Calmfox_Watch_Test_Http::respond('/api/public/plugin/signal', 204, '');

		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::ENDPOINT, '203.0.113.77', 'a');
		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::ENDPOINT, '203.0.113.78', 'a');
		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::LOGIN, '203.0.113.79', 'a');

		self::assertCount(1, Calmfox_Watch_Test_Http::sent_to('/signal'), 'drugie i trzecie trafienie czekają na okno wysyłki');
		self::assertArrayHasKey(Calmfox_Watch_Decoys::CRON, Calmfox_Watch_Test_State::$scheduled);

		delete_transient(Calmfox_Watch_Decoys::THROTTLE); // minęła minuta
		Calmfox_Watch_Decoys::flush();

		$events = $this->last_signal()['events'];
		self::assertCount(2, $events);
		self::assertSame('decoy_endpoint', $events[0]['kind']);
		self::assertSame(1, $events[0]['count'], 'pierwsze trafienie wyszło wcześniej, w kolejce zostało jedno z tej sieci');
		self::assertSame('decoy_login', $events[1]['kind']);
	}

	public function test_failed_delivery_keeps_the_queue_and_schedules_retry(): void {
		Calmfox_Watch_Test_Http::fail('/api/public/plugin/signal', 'timeout');
		Calmfox_Watch_Test_Http::respond('/api/public/plugin/signal', 204, '');

		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::LOGIN, '203.0.113.77', 'a');
		self::assertArrayHasKey(Calmfox_Watch_Decoys::CRON, Calmfox_Watch_Test_State::$scheduled);

		delete_transient(Calmfox_Watch_Decoys::THROTTLE);
		Calmfox_Watch_Decoys::flush();

		self::assertCount(2, Calmfox_Watch_Test_Http::sent_to('/signal'));
		self::assertSame('decoy_login', $this->last_signal()['events'][0]['kind']);

		delete_transient(Calmfox_Watch_Decoys::THROTTLE);
		Calmfox_Watch_Decoys::flush();
		self::assertCount(2, Calmfox_Watch_Test_Http::sent_to('/signal'), 'po dostarczeniu kolejka jest pusta');
	}

	public function test_flood_is_cut_before_it_reaches_the_database(): void {
		for ($i = 0; $i < 100; ++$i) {
			Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::VISIT, '203.0.113.77', 'a');
		}

		self::assertCount(Calmfox_Watch_Decoys::RATE_PER_MINUTE, Calmfox_Watch_Decoys::log());
	}

	public function test_log_drops_entries_older_than_thirty_days(): void {
		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::VISIT, '203.0.113.77', 'stary');
		$this->now += 31 * DAY_IN_SECONDS;
		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::VISIT, '203.0.113.78', 'nowy');

		$log = Calmfox_Watch_Decoys::log();
		self::assertCount(1, $log);
		self::assertSame('nowy', $log[0]['agent']);
	}

	public function test_agent_header_is_stripped_of_control_characters_and_cut(): void {
		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::VISIT, '203.0.113.77', "Mozilla\r\nX-Inject: 1\x00".str_repeat('a', 400));

		$agent = Calmfox_Watch_Decoys::log()[0]['agent'];
		self::assertSame(Calmfox_Watch_Decoys::MAX_AGENT, strlen($agent));
		self::assertSame(0, preg_match('/[\x00-\x1F]/', $agent));
	}

	public function test_robots_entry_joins_the_existing_group(): void {
		$robots = Calmfox_Watch_Decoys::robots("User-agent: *\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n");

		self::assertSame("User-agent: *\nDisallow: /old-admin/\nDisallow: /wp-admin/\nAllow: /wp-admin/admin-ajax.php\n", $robots);
		self::assertSame($robots, Calmfox_Watch_Decoys::robots($robots), 'drugi przebieg filtra nie dubluje wpisu');
	}

	public function test_robots_without_wildcard_group_gets_its_own(): void {
		self::assertSame("Sitemap: https://sklep.example/sitemap.xml\n\nUser-agent: *\nDisallow: /old-admin/\n",
			Calmfox_Watch_Decoys::robots("Sitemap: https://sklep.example/sitemap.xml\n"));
	}

	public function test_link_is_hidden_from_people_and_assistive_technology(): void {
		$html = Calmfox_Watch_Decoys::link_html();

		self::assertStringContainsString('href="https://sklep.example/old-admin/"', $html);
		self::assertStringContainsString(' hidden ', $html);
		self::assertStringContainsString('display:none', $html);
		self::assertStringContainsString('aria-hidden="true"', $html);
		self::assertStringContainsString('tabindex="-1"', $html);
		self::assertStringContainsString('rel="nofollow"', $html);
	}

	public function test_request_path_is_matched_regardless_of_slashes_query_and_case(): void {
		self::assertSame('old-admin', Calmfox_Watch_Decoys::relative_path('/old-admin/'));
		self::assertSame('old-admin', Calmfox_Watch_Decoys::relative_path('/Old-Admin?next=%2Fwp-admin'));
		self::assertSame('old-admin/x', Calmfox_Watch_Decoys::relative_path('/old-admin/x'));
		self::assertSame('', Calmfox_Watch_Decoys::relative_path('/'));
	}

	public function test_slug_avoids_addresses_taken_by_real_pages(): void {
		$first = Calmfox_Watch_Decoys::choose_slug(static function (): bool {
			return false;
		});
		$second = Calmfox_Watch_Decoys::choose_slug(static function (string $slug) use ($first): bool {
			return $slug === $first;
		});

		self::assertContains($first, Calmfox_Watch_Decoys::SLUGS);
		self::assertContains($second, Calmfox_Watch_Decoys::SLUGS);
		self::assertNotSame($first, $second);
		self::assertSame('', Calmfox_Watch_Decoys::choose_slug(static function (): bool {
			return true;
		}));
	}

	public function test_decoy_address_differs_between_installations(): void {
		Calmfox_Watch_Settings::update(array('decoy_slug' => ''));
		$seen = array();
		foreach (array('a', 'b', 'c', 'd', 'e', 'f', '1', '2', '3', '4', '5', '6') as $char) {
			Calmfox_Watch_Settings::update(array('secret' => str_repeat($char, 32)));
			$seen[Calmfox_Watch_Decoys::slug()] = true;
		}

		self::assertGreaterThan(1, count($seen));
	}

	public function test_rest_decoy_answers_like_a_protected_core_route_and_is_signalled(): void {
		Calmfox_Watch_Test_Http::respond('/api/public/plugin/signal', 204, '');
		$_SERVER['REMOTE_ADDR']     = '198.51.100.200';
		$_SERVER['HTTP_USER_AGENT'] = 'agent/1.0';

		$response = Calmfox_Watch_Decoys::handle_route();
		unset($_SERVER['REMOTE_ADDR'], $_SERVER['HTTP_USER_AGENT']);

		self::assertSame(401, $response->status);
		self::assertSame('rest_forbidden', $response->data['code']);
		$event = $this->last_signal()['events'][0];
		self::assertSame('decoy_endpoint', $event['kind']);
		self::assertSame('198.51.100.0/24', $event['network']);
	}

	public function test_decoy_page_stores_nothing_of_what_was_typed(): void {
		$html = Calmfox_Watch_Decoys::page_html(true);

		self::assertStringContainsString('name="password"', $html);
		self::assertStringContainsString('noindex', $html);
		self::assertStringContainsString('Invalid username or password', $html);
		self::assertStringNotContainsString('calmfox', strtolower($html), 'przynęta nie zdradza, kto ją postawił');
	}

	public function test_turning_decoys_off_forgets_the_log(): void {
		Calmfox_Watch_Decoys::record(Calmfox_Watch_Decoys::VISIT, '203.0.113.77', 'a');
		Calmfox_Watch_Decoys::forget();

		self::assertSame(array(), Calmfox_Watch_Decoys::log());
	}
}
