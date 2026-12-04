<?php

namespace Tests\Unit;

use App\AI\AiGateway;
use App\Planning\Load;
use App\Planning\ManualPlan;
use App\Planning\RecommendedPlan;
use App\Planning\TaskDraft;
use App\Schedule\Intervals;
use App\Time\TimeService;
use Carbon\CarbonImmutable;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PlanningTest extends TestCase
{
    public static function validIntervals(): iterable
    {
        yield 'нет рабочего времени' => [[], []];
        yield 'смежные интервалы разрешены и сортируются' => [[[720, 780], [540, 720]], [[540, 720], [720, 780]]];
        yield 'границы календарного дня' => [[[0, 1440]], [[0, 1440]]];
    }

    #[DataProvider('validIntervals')]
    public function test_weekly_work_intervals_are_ordered(array $input, array $result): void
    {
        self::assertSame($result, Intervals::ordered($input));
    }

    public static function invalidIntervals(): iterable
    {
        yield 'пересечение' => [[[540, 660], [600, 720]]];
        yield 'некратность 15 минутам' => [[[541, 660]]];
        yield 'конец раньше начала' => [[[720, 540]]];
        yield 'нулевой интервал' => [[[540, 540]]];
        yield 'за границей суток' => [[[0, 1455]]];
    }

    #[DataProvider('invalidIntervals')]
    public function test_invalid_work_intervals_are_rejected(array $intervals): void
    {
        $this->expectException(DomainException::class);
        Intervals::ordered($intervals);
    }

    public function test_overlapping_absences_are_subtracted_once(): void
    {
        $result = Intervals::available([[540, 780], [840, 960]], [[480, 600], [585, 645], [720, 855], [945, 1020]]);
        self::assertSame([[645, 720], [855, 945]], $result);
        self::assertSame(165, Intervals::minutes($result));
    }

    public function test_absence_for_whole_day_covers_all_intervals(): void
    {
        self::assertSame([], Intervals::available([[0, 60], [540, 780]], [[0, 1440], [600, 720]]));
    }

    public static function loadCases(): iterable
    {
        yield 'нет плана и графика' => [0, 0, 'none', null, 0];
        yield 'есть план и нет графика' => [0, 60, 'red', null, 60];
        yield 'меньше 50 процентов' => [240, 105, 'green', 43.75, 0];
        yield 'граница 50 процентов' => [240, 120, 'yellow', 50.0, 0];
        yield 'граница 100 процентов' => [240, 240, 'yellow', 100.0, 0];
        yield 'свыше 100 процентов' => [240, 300, 'red', 125.0, 60];
    }

    #[DataProvider('loadCases')]
    public function test_load_tones_and_shortage(int $available, int $plan, string $tone, ?float $percent, int $deficit): void
    {
        $load = Load::of($available, $plan);
        self::assertSame($tone, $load['tone']);
        self::assertEquals($percent, $load['percent']);
        self::assertSame($deficit, $load['deficit_minutes']);
        self::assertSame($available - $plan, $load['remaining_minutes']);
    }

    public function test_weekly_surplus_does_not_hide_daily_shortage(): void
    {
        $week = Load::total([Load::of(240, 300), Load::of(240, 0)]);
        self::assertSame(180, $week['remaining_minutes']);
        self::assertSame(0, $week['deficit_minutes']);
        self::assertSame(60, $week['daily_deficit_minutes']);
    }

    public function test_recommendation_blocks_growth_on_one_day_while_manual_policy_warns(): void
    {
        $old = Load::of(240, 300);
        $monday = Load::of(240, 240);
        $tuesday = Load::of(240, 360);
        $policy = new RecommendedPlan;
        self::assertTrue($policy->allows($old, $monday));
        self::assertTrue($policy->allows($old, $old));
        self::assertFalse($policy->allows($old, $tuesday));
        self::assertTrue((new ManualPlan)->allows($old, $tuesday));
    }

    public static function draftCases(): iterable
    {
        yield 'план равен оценке, срок включён' => [60, '2026-12-04', null];
        yield 'план не равен оценке' => [75, '2026-12-04', 'Сумма дневного плана должна совпадать с оценкой.'];
        yield 'план позже срока' => [60, '2026-12-03', 'День плана 2026-12-04 позже срока задачи.'];
    }

    #[DataProvider('draftCases')]
    public function test_plan_sum_and_due_date(int $estimate, string $due, ?string $problem): void
    {
        self::assertSame($problem, TaskDraft::problem(['estimate_minutes' => $estimate, 'due_date' => $due,
            'days' => [['date' => '2026-12-04', 'planned_minutes' => 60]]]));
    }

    public function test_only_local_date_segment_is_counted(): void
    {
        $from = new CarbonImmutable('2026-12-04T00:00:00+04:00');
        $to = $from->addDay();
        self::assertSame(1800, TimeService::secondsInPeriod('2026-12-03T23:45:00+04:00', '2026-12-04T00:30:00+04:00', $from, $to));
        self::assertSame(0, TimeService::secondsInPeriod('2026-12-03T23:30:00+04:00', '2026-12-04T00:00:00+04:00', $from, $to));
    }

    public function test_ai_description_removes_email_and_marked_password(): void
    {
        self::assertSame('Задача для [email скрыт], [пароль скрыт].',
            AiGateway::description('Задача для demo@example.test, пароль="не передавать".'));
    }
}
