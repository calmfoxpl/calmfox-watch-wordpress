<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Moduł komentarzy: nadmierny przyrost (zalew spamu) ma dać ostrzeżenie, a zwykły
 * ruch na stronie, która dużo komentuje, nie. Liczby jadą do huba tylko wtedy,
 * gdy klient włączył moduł.
 */
final class CommentsTest extends TestCase {

	private const NOW = 1790713800;

	/** @var int */
	private $now = self::NOW;

	protected function setUp(): void {
		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Settings::update(array('connected' => true, 'secret' => str_repeat('d', 32), 'plan' => 'start'));
		update_option('default_comment_status', 'open');
		$this->now = self::NOW;
		Calmfox_Watch_Activity::$clock = function (): int {
			return $this->now;
		};
	}

	protected function tearDown(): void {
		Calmfox_Watch_Activity::$clock = null;
	}

	public function test_counts_comments_by_status_and_skips_internal_notes(): void {
		Calmfox_Watch_Activity::on_comment(1, self::comment('1'));
		Calmfox_Watch_Activity::on_comment(2, self::comment('0'));
		Calmfox_Watch_Activity::on_comment(3, self::comment('spam'));
		Calmfox_Watch_Activity::on_comment(4, self::comment('spam', 'pingback'));
		Calmfox_Watch_Activity::on_comment(5, self::comment('1', 'order_note'));
		Calmfox_Watch_Activity::on_comment(6, self::comment('0', 'note'));

		self::assertSame(4, Calmfox_Watch_Activity::sum('comment', 24));
		self::assertSame(1, Calmfox_Watch_Activity::sum('comment_pending', 24));
		self::assertSame(2, Calmfox_Watch_Activity::sum('comment_spam', 24));
	}

	public function test_busy_site_at_its_usual_level_is_quiet(): void {
		$this->history(2);

		self::assertSame(array(), Calmfox_Watch_Activity::comment_reasons(), '48 dziennie przy zwykłych 48 to nie przyrost');
	}

	public function test_surge_against_baseline_is_reported_with_split(): void {
		$this->history(0, 1);
		$this->today(array('comment' => 60, 'comment_spam' => 40, 'comment_pending' => 15));

		$reasons = Calmfox_Watch_Activity::comment_reasons();

		self::assertCount(1, $reasons);
		self::assertStringContainsString('60 w ciągu doby, przy zwykłym poziomie około 1 dziennie', $reasons[0]['detail']);
		self::assertStringContainsString('spam: 40, oczekujące na moderację: 15, opublikowane: 5', $reasons[0]['detail']);
		self::assertStringContainsString('opublikowane w ostatniej dobie', $reasons[0]['fix']);
	}

	public function test_all_caught_by_filter_gets_a_different_recommendation(): void {
		$this->history(0, 1);
		$this->today(array('comment' => 60, 'comment_spam' => 60));

		self::assertStringContainsString('filtr antyspamowy obejmuje cały napływ', Calmfox_Watch_Activity::comment_reasons()[0]['fix']);
	}

	public function test_without_baseline_only_a_flood_counts(): void {
		$this->today(array('comment' => 120));
		self::assertSame(array(), Calmfox_Watch_Activity::comment_reasons(), 'bez historii 120 dziennie to jeszcze nie zalew');

		$this->today(array('comment' => 250, 'comment_spam' => 250));
		$reasons = Calmfox_Watch_Activity::comment_reasons();
		self::assertCount(1, $reasons);
		self::assertStringContainsString('250 w ciągu doby.', $reasons[0]['detail']);
		self::assertStringNotContainsString('zwykłym poziomie', $reasons[0]['detail']);
	}

	public function test_numbers_go_to_hub_only_with_module_enabled(): void {
		$this->today(array('comment' => 7, 'comment_spam' => 3, 'comment_pending' => 1));

		self::assertArrayNotHasKey('comments', Calmfox_Watch_Activity::summary(), 'brak pól znaczy w hubie „nie liczymy”');

		Calmfox_Watch_Settings::update(array('modules' => array('comments' => true)));
		$summary = Calmfox_Watch_Activity::summary();
		self::assertSame(7, $summary['comments']);
		self::assertSame(1, $summary['commentsPending']);
		self::assertSame(3, $summary['commentsSpam']);
	}

	public function test_module_reports_process_and_warns_on_surge(): void {
		Calmfox_Watch_Settings::update(array('modules' => array('comments' => true)));

		self::assertSame(array('comments'), Calmfox_Watch_Modules::enabled());
		self::assertSame(array(), Calmfox_Watch_Modules::watched_pages(), 'komentarze nie wstawiają skryptu na front');
		self::assertSame('Komentarze', Calmfox_Watch_Modules::processes()[0]['label']);
		self::assertSame('ok', Calmfox_Watch_Modules::checks()[0]['status']);

		$this->history(0, 1);
		$this->today(array('comment' => 80, 'comment_spam' => 80));
		$check = Calmfox_Watch_Modules::checks()[0];
		self::assertSame('comments', $check['id']);
		self::assertSame('warn', $check['status']);
	}

	public function test_unused_comments_get_a_recommendation_to_turn_them_off(): void {
		Calmfox_Watch_Settings::update(array('modules' => array('comments' => true)));
		$this->history(0);

		$check = Calmfox_Watch_Modules::checks()[0];
		self::assertSame('ok', $check['status']);
		self::assertStringContainsString('Od 7 dni nie dodano żadnego komentarza.', $check['detail']);
		self::assertStringContainsString('zaleca się ich wyłączenie w WordPressie', $check['fix']);
		self::assertLessThanOrEqual(200, mb_strlen($check['fix']), 'hub ucina fix do 200 znaków');
		self::assertLessThanOrEqual(300, mb_strlen($check['detail']), 'hub ucina detail do 300 znaków');
	}

	public function test_spam_only_still_counts_as_unused(): void {
		$this->history(0);
		$this->today(array('comment' => 4, 'comment_spam' => 4));

		self::assertStringContainsString('poza spamem (4)', Calmfox_Watch_Activity::comments_unused()['detail']);
	}

	public function test_comments_in_use_or_short_history_give_no_recommendation(): void {
		$this->history(0);
		$this->today(array('comment' => 1, 'comment_pending' => 1));
		self::assertNull(Calmfox_Watch_Activity::comments_unused(), 'komentarz w moderacji to ktoś, kto komentuje');

		Calmfox_Watch_Test_State::reset();
		Calmfox_Watch_Settings::update(array('connected' => true, 'secret' => str_repeat('d', 32), 'plan' => 'start'));
		$this->today(array());
		self::assertNull(Calmfox_Watch_Activity::comments_unused(), 'godzina historii to jeszcze nie wzorzec');
	}

	public function test_module_unavailable_where_comments_are_off(): void {
		update_option('default_comment_status', 'closed');
		Calmfox_Watch_Settings::update(array('modules' => array('comments' => true)));

		self::assertFalse(Calmfox_Watch_Modules::available('comments'));
		self::assertSame(array(), Calmfox_Watch_Modules::enabled());
	}

	private static function comment(string $approved, string $type = 'comment'): object {
		return (object) array('comment_approved' => $approved, 'comment_type' => $type);
	}

	/**
	 * Osiem dni historii: każda godzina ma `$perHour` komentarzy (ostatnia doba też),
	 * a do tego `$perDay` w jednej godzinie każdego wcześniejszego dnia.
	 */
	private function history(int $perHour, int $perDay = 0): void {
		$hour  = $this->now - ($this->now % HOUR_IN_SECONDS);
		$hours = array();
		for ($i = 0; $i < 8 * 24; ++$i) {
			$count = $perHour + ($i >= 24 && 0 === $i % 24 ? $perDay : 0);
			if ($count > 0) {
				$hours[$hour - $i * HOUR_IN_SECONDS] = array('comment' => $count);
			}
		}
		update_option(Calmfox_Watch_Activity::OPTION,
			array('since' => $hour - 8 * DAY_IN_SECONDS - HOUR_IN_SECONDS, 'hours' => $hours, 'mail' => array()));
	}

	/** @param array<string, int> $counts liczby z bieżącej godziny, reszta doby bez zmian */
	private function today(array $counts): void {
		$state = Calmfox_Watch_Activity::state();
		$hour  = $this->now - ($this->now % HOUR_IN_SECONDS);
		$state['hours'][$hour] = $counts;
		if (0 === $state['since']) {
			$state['since'] = $this->now - HOUR_IN_SECONDS;
		}
		update_option(Calmfox_Watch_Activity::OPTION, $state);
	}
}
