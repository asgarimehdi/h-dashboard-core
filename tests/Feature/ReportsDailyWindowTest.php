<?php

namespace Tests\Feature;

use App\Models\Todo;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Morilog\Jalali\Jalalian;
use Tests\Support\Concerns\InteractsWithTestSetup;
use Tests\TestCase;

/**
 * Issue #736 — the UI side of the one-window rule.
 *
 * A daily trend clipped with `ORDER BY day ASC` + `LIMIT 30` returns the
 * *oldest* 30 days, so recent days are missing from the chart entirely; and
 * report pages that group the whole history render a different chart than
 * the same data clipped to the picked window. The advanced todos report is
 * the surviving daily-series surface these pins run against.
 */
class ReportsDailyWindowTest extends TestCase
{
    use InteractsWithTestSetup;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PermissionSeeder::class);
        $this->seedLookupTables();
    }

    /**
     * A todo pinned to one day: `end_at` equals `start_at` so the advanced
     * report's overlap filter cannot leak it into a later range.
     */
    protected function createTodoAt($user, string $title, \DateTimeInterface $day): Todo
    {
        return Todo::create([
            'title' => $title,
            'unit_id' => $user->units()->first()->id,
            'is_completed' => false,
            'start_at' => $day,
            'end_at' => $day,
        ]);
    }

    /**
     * The advanced todos by-day series over an explicit range.
     *
     * @return list<array{day: string, count: int}>
     */
    protected function advancedByDay(\DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $component = Livewire::test('reports.advanced')
            ->set('reportType', 'todos')
            ->set('dateFrom', Jalalian::fromCarbon($from)->format('Y/m/d'))
            ->set('dateTo', Jalalian::fromCarbon($to)->format('Y/m/d'));

        return $component->instance()->chartPayload()['byDay'];
    }

    public function test_advanced_todos_chart_shows_the_most_recent_days_not_the_oldest(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        // 40 distinct days: more than the 30-day window, so a LIMIT applied
        // before the ORDER BY would keep the wrong end of the range.
        for ($i = 0; $i < 40; $i++) {
            $this->createTodoAt($user, 'TREND-'.$i, now()->subDays(39 - $i)->startOfDay()->addHours(9));
        }

        $byDay = $this->advancedByDay(now()->subDays(29), now());

        $this->assertCount(30, $byDay, 'the chart is clipped to the 30-day window');
        $this->assertSame(30, array_sum(array_column($byDay, 'count')), 'only 30 of the 40 days are shown');

        // The window must END today. With `ORDER BY day ASC` + `LIMIT 30` the
        // first label is 10 days ago and the last is 39 days ago — the
        // opposite, which is exactly the bug this asserts against.
        $this->assertSame(
            Jalalian::fromCarbon(now())->format('Y/m/d'),
            end($byDay)['day'],
            'the newest day in the chart is today'
        );
        $this->assertSame(
            Jalalian::fromCarbon(now()->subDays(29))->format('Y/m/d'),
            $byDay[0]['day'],
            'the oldest day in the chart is 29 days ago'
        );
    }

    public function test_advanced_todos_chart_keeps_ascending_display_order(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $this->createTodoAt($user, 'OLD', now()->subDays(5)->startOfDay());
        $this->createTodoAt($user, 'NEW', now()->startOfDay());

        Cache::flush();
        $byDay = $this->advancedByDay(now()->subDays(29), now());

        // Exactly the 30 labels of the window, oldest first — the whole
        // sequence, so a reversed order or a different window both fail here.
        $expected = [];
        for ($i = 29; $i >= 0; $i--) {
            $expected[] = Jalalian::fromCarbon(now()->subDays($i))->format('Y/m/d');
        }

        $this->assertSame($expected, array_column($byDay, 'day'), 'oldest first, so the line reads left to right');
        $this->assertSame(1, $byDay[24]['count'], 'the 5-days-ago todo sits in its own slot');
        $this->assertSame(1, $byDay[29]['count'], 'today holds the newest todo');
        $this->assertSame(2, array_sum(array_column($byDay, 'count')));
    }

    public function test_advanced_todos_chart_includes_days_without_todos_as_zero(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $this->createTodoAt($user, 'ONE', now()->startOfDay());

        Cache::flush();
        $byDay = $this->advancedByDay(now()->subDays(29), now());
        $counts = array_column($byDay, 'count');

        $this->assertCount(30, $byDay, 'every day in the window has a slot');
        $this->assertSame(1, array_sum($counts), 'only the one real todo is counted');
        $this->assertContains(0, $counts, 'a day with no todos is a zero, not a gap');
        $this->assertSame(29, count(array_keys($counts, 0, true)), 'the other 29 days are zero');
    }

    public function test_reports_todos_by_day_fills_empty_days_over_the_chosen_range(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $from = now()->subDays(6);
        $to = now()->addDays(1);

        // end_at is set so this fixture pins the dated case; since #1792 the
        // page's "to" filter also keeps todos with no due date (open-ended,
        // not out of range).
        Todo::create([
            'title' => 'یک',
            'unit_id' => $user->units()->first()->id,
            'is_completed' => false,
            'start_at' => now()->startOfDay(),
            'end_at' => now()->startOfDay(),
        ]);

        $component = Livewire::test('reports.todos')
            ->set('dateFrom', Jalalian::fromCarbon($from)->format('Y/m/d'))
            ->set('dateTo', Jalalian::fromCarbon($to)->format('Y/m/d'));

        $byDay = $component->instance()->chartPayload()['byDay'];

        $this->assertCount(8, $byDay, 'from..to inclusive is 8 days and all 8 are present');

        // Issue #866: length was never the contract — the *labels* are. A
        // `window()` that rebuilds "8 days ending today" also returns 8 rows, so
        // an assertCount-only test certifies the wrong axis.
        $this->assertSame(
            Jalalian::fromCarbon($from)->format('Y/m/d'),
            $byDay[0]['day'],
            'the first axis label is the picked from-day',
        );
        $this->assertSame(
            Jalalian::fromCarbon($to)->format('Y/m/d'),
            $byDay[7]['day'],
            'the last axis label is the picked to-day, even when it is in the future',
        );
        $this->assertSame(1, array_sum(array_column($byDay, 'count')));
        $this->assertSame(7, count(array_filter(array_column($byDay, 'count'), fn ($c) => $c === 0)));
    }

    /**
     * Issue #866 — the page's own default is "30 days back .. 30 days forward",
     * a window that ends *after* today. The rebuilt axis ended today, so the
     * default page shipped the wrong range on first paint, with no user action.
     */
    public function test_reports_todos_by_day_axis_follows_a_past_range(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $from = now()->subDays(40);
        $to = now()->subDays(35);

        $component = Livewire::test('reports.todos')
            ->set('dateFrom', Jalalian::fromCarbon($from)->format('Y/m/d'))
            ->set('dateTo', Jalalian::fromCarbon($to)->format('Y/m/d'));

        $byDay = $component->instance()->chartPayload()['byDay'];
        $days = array_column($byDay, 'day');

        $this->assertSame(
            Jalalian::fromCarbon($from)->format('Y/m/d'),
            $days[0],
            'a past window starts on the day the user picked',
        );
        $this->assertSame(
            Jalalian::fromCarbon($to)->format('Y/m/d'),
            end($days),
            'and ends on the picked to-day, not today',
        );
    }

    public function test_reports_advanced_by_day_fills_empty_days_over_the_chosen_range(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        // One todo *outside* the picked range. The old test put its only todo
        // at `now()` and asserted four zeros for a `now()-4d..now()-1d` window,
        // which passed only because the buggy axis (`now()-3d..now()`) excluded
        // `now()` — the assertion certified the bug instead of catching it.
        $this->createTodoAt($user, 'ADV-1', now()->startOfDay());

        $from = now()->subDays(4);
        $to = now()->subDays(1);

        $component = Livewire::test('reports.advanced')
            ->set('dateFrom', Jalalian::fromCarbon($from)->format('Y/m/d'))
            ->set('dateTo', Jalalian::fromCarbon($to)->format('Y/m/d'));

        $byDay = $component->instance()->chartPayload()['byDay'];
        $days = array_column($byDay, 'day');

        $this->assertSame(
            Jalalian::fromCarbon($from)->format('Y/m/d'),
            $days[0],
            'the first axis label is the picked from-day',
        );
        $this->assertSame(
            Jalalian::fromCarbon($to)->format('Y/m/d'),
            end($days),
            'the last axis label is the picked to-day',
        );
        $this->assertSame([0, 0, 0, 0], array_column($byDay, 'count'), 'the range really is empty of todos');
    }

    /**
     * Issue #866 — the same page, a range whose todo is genuinely inside it.
     * With the axis rebuilt to end at today, a todo in a past window fell off
     * the axis and the «مجموع» card and the daily chart disagreed silently.
     */
    public function test_reports_advanced_by_day_counts_a_todo_inside_a_past_range(): void
    {
        ['user' => $user] = $this->createUserWithUnit(['manage_personnel']);
        $this->actingAs($user);

        $inRange = now()->subDays(37)->startOfDay();
        $this->createTodoAt($user, 'ADV-IN', $inRange);
        $this->createTodoAt($user, 'ADV-OUT', now()->startOfDay());

        $from = now()->subDays(40);
        $to = now()->subDays(35);

        $component = Livewire::test('reports.advanced')
            ->set('dateFrom', Jalalian::fromCarbon($from)->format('Y/m/d'))
            ->set('dateTo', Jalalian::fromCarbon($to)->format('Y/m/d'));

        $payload = $component->instance()->chartPayload();
        $byDay = $payload['byDay'];

        $this->assertSame(
            Jalalian::fromCarbon($from)->format('Y/m/d'),
            $byDay[0]['day'],
            'the first axis label is the picked from-day',
        );
        $this->assertSame(
            Jalalian::fromCarbon($to)->format('Y/m/d'),
            end($byDay)['day'],
            'the last axis label is the picked to-day',
        );
        $this->assertSame(
            1,
            array_sum(array_column($byDay, 'count')),
            'the todo inside the picked range is on the chart',
        );
        $this->assertSame(
            $payload['total'],
            array_sum(array_column($byDay, 'count')),
            'the «مجموع» card and the daily chart must not disagree',
        );
    }
}
