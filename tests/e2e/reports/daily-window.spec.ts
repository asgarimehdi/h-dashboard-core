import { test, expect, login, waitForLivewire, TEST_USER } from '../shared/fixtures';
import { execSync } from 'child_process';

/**
 * Issue #736 — one definition for the daily window, and no missing days.
 *
 * Two things are asserted here that the API tests cannot see:
 * 1) The daily series is materialised day by day — 30 entries, not only the
 *    days that happen to have rows. A day without a todo must be a zero,
 *    not a gap.
 * 2) The by_day series the JS receives keeps its shape across a filter change,
 *    because a chart that collapses when a filter is set is the same bug in a
 *    different place.
 *
 * `/api/reports/*` needs a `reports:read` token (session cookies don't satisfy
 * the `ability:` middleware), so one is minted with the existing helper.
 */

test.describe('daily window is materialised', () => {
  let token: string;
  let emptyScopeToken: string;

  test.beforeAll(async () => {
    token = execSync(
      `php tests/e2e/create-token.php ${TEST_USER.nCode} "reports:read"`,
      { cwd: process.cwd(), encoding: 'utf-8' },
    ).trim();

    // A throwaway account whose unit is created after `migrate:fresh --seed`
    // owns no todos. On an empty scope a plain GROUP BY returns
    // no days at all, so a full window of zeros is the decisive proof that the
    // window materialised the days, not the rows — and it does not depend on
    // how the seed happened to fall. (`TodoSeeder` spreads 50 todos over the
    // last 60 days and skips Fridays — TodoSeeder.php:29, :90, :97-99.)
    const nCode = `8${Date.now().toString().slice(-7)}${String(
      Math.floor(Math.random() * 100),
    ).padStart(2, '0')}`;
    execSync(
      `php tests/e2e/create-pwd-user.php ${nCode} ${TEST_USER.password} "E2E-empty-${nCode}"`,
      { cwd: process.cwd(), encoding: 'utf-8' },
    );
    emptyScopeToken = execSync(
      `php tests/e2e/create-token.php ${nCode} "reports:read"`,
      { cwd: process.cwd(), encoding: 'utf-8' },
    ).trim();
  });

  test('todos report page charts render', async ({ page }) => {
    await login(page);
    await page.goto('/reports/todos');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500); // Highcharts async init

    await expect(page.locator('#statusChart')).toBeVisible();
    expect(await page.locator('#statusChart .highcharts-point').count()).toBeGreaterThan(0);
  });

  test('GET /api/reports/todos returns a full window of days', async ({ request }) => {
    const response = await request.get('/api/reports/todos', {
      headers: { Authorization: `Bearer ${token}` },
    });

    expect(response.ok()).toBeTruthy();
    const body = await response.json();

    expect(body.by_day).toHaveLength(30);
    expect(body.by_day.every((d: any) => typeof d.count === 'number')).toBeTruthy();

    // Ascending, oldest first.
    const days = body.by_day.map((d: any) => d.day);
    expect(days).toEqual([...days].sort());
  });

  test('GET /api/reports/todos?days=7 narrows the window and still fills it', async ({ request }) => {
    const response = await request.get('/api/reports/todos?days=7', {
      headers: { Authorization: `Bearer ${token}` },
    });

    expect(response.ok()).toBeTruthy();
    const body = await response.json();

    expect(body.by_day).toHaveLength(7);
    const days = body.by_day.map((d: any) => d.day);
    expect(new Set(days).size).toBe(7);
    expect(days).toEqual([...days].sort());
    expect(body.by_day.every((d: any) => typeof d.count === 'number')).toBeTruthy();
  });

  test('GET /api/reports/todos?days=30 on an empty scope returns thirty zeros', async ({ request }) => {
    // Same proof as the todos block: a plain GROUP BY over zero rows returns no
    // days at all, so a full window of zeros shows the window materialised the
    // days, not the rows.
    const empty = await request.get('/api/reports/todos?days=30', {
      headers: { Authorization: `Bearer ${emptyScopeToken}` },
    });
    expect(empty.ok()).toBeTruthy();
    const body = await empty.json();
    expect(body.by_day).toHaveLength(30);
    expect(body.by_day.every((d: any) => d.count === 0)).toBeTruthy();
    expect(body.completed + body.pending).toBe(0);
  });

  test('GET /api/reports/todos?days=365 keeps a zero for a day with no todos', async ({ request }) => {
    const response = await request.get('/api/reports/todos?days=365', {
      headers: { Authorization: `Bearer ${token}` },
    });
    expect(response.ok()).toBeTruthy();
    const body = await response.json();
    // 365 is DailySeries::MAX_DAYS and TodoSeeder only reaches 60 days back,
    // so empty days exist whatever the date. The by_day sum is bounded by
    // the completed+pending total.
    expect(body.by_day).toHaveLength(365);
    expect(body.completed + body.pending).toBeGreaterThan(0);
    expect(body.by_day.reduce((n: number, d: any) => n + d.count, 0)).toBeLessThanOrEqual(
      body.completed + body.pending,
    );
    expect(body.by_day.some((d: any) => d.count === 0)).toBeTruthy();
  });

  test('GET /api/reports/todos?days=14 returns the whole window, oldest first', async ({ request }) => {
    // An empty scope still has to come back as a materialised window of 14
    // days: a plain GROUP BY over zero rows returns no days at all.
    const empty = await request.get('/api/reports/todos?days=14', {
      headers: { Authorization: `Bearer ${emptyScopeToken}` },
    });

    expect(empty.ok()).toBeTruthy();
    const emptyBody = await empty.json();

    expect(emptyBody.by_day).toHaveLength(14);
    expect(emptyBody.by_day.every((d: any) => d.count === 0)).toBeTruthy();

    // The seeded scope keeps the same shape, ascending and oldest first.
    const response = await request.get('/api/reports/todos?days=14', {
      headers: { Authorization: `Bearer ${token}` },
    });

    expect(response.ok()).toBeTruthy();
    const body = await response.json();

    // The window decides the shape, never the rows: 14 entries, one per day,
    // no duplicate and no gap.
    expect(body.by_day).toHaveLength(14);
    const days = body.by_day.map((d: any) => d.day);
    expect(new Set(days).size).toBe(14);
    expect(days).toEqual([...days].sort());
    expect(body.by_day.every((d: any) => typeof d.count === 'number')).toBeTruthy();

    // Deliberately NOT asserting a zero-count day on the seeded window: the
    // zero-fill contract is pinned on the empty scope above, which does not
    // depend on the seed geometry. `TodoSeeder` now spreads 50 todos over the
    // last 60 days and skips Fridays (TodoSeeder.php:29, :90, :97-99), so a
    // 7+ day window does contain a zero day — but that is the seeder's shape,
    // not this endpoint's contract. The pre-#1495 seeder (current month, days
    // 1..28) made this a calendar-dependent coin flip and failed run
    // 43564479894; retries reuse the same seeded database, so it was reported
    // `failed`, not `flaky`.
  });

  test('GET /api/reports/todos?days=365 keeps a zero for a day with no todos', async ({ request }) => {
    const response = await request.get('/api/reports/todos?days=365', {
      headers: { Authorization: `Bearer ${token}` },
    });

    expect(response.ok()).toBeTruthy();
    const body = await response.json();

    // 365 is `DailySeries::MAX_DAYS`, so this also pins the cap. A year-long
    // window always reaches days before the seeded month, where no todo can
    // exist — those days must come back as `0`, not as a gap.
    expect(body.by_day).toHaveLength(365);
    expect(body.by_day.some((d: any) => d.count === 0)).toBeTruthy();
    expect(body.by_day.every((d: any) => typeof d.count === 'number')).toBeTruthy();
  });

  test('GET /api/reports/todos crosses a month boundary and still fills empty days', async ({ request }) => {
    // 40 days is wider than any month, so the window always reaches into the
    // previous month — and `TodoSeeder` only seeds the CURRENT month (random
    // days, never future). That guarantees at least one day with no rows.
    // A 14-day window cannot: from the 14th onward it stays inside the seeded
    // month, where 50 random draws over 14 days leave no gap ~70% of the time,
    // so this test failed on CI intermittently (issue #1483 PR run).
    const response = await request.get('/api/reports/todos?days=40', {
      headers: { Authorization: `Bearer ${token}` },
    });

    expect(response.ok()).toBeTruthy();
    const body = await response.json();

    expect(body.by_day).toHaveLength(40);
    // Zero-filled days exist, not only the days that have rows.
    expect(body.by_day.every((d: any) => typeof d.count === 'number')).toBeTruthy();
    expect(body.by_day.some((d: any) => d.count === 0)).toBeTruthy();
  });

  test('GET /api/reports/todos?days=0 is rejected', async ({ request }) => {
    const response = await request.get('/api/reports/todos?days=0', {
      headers: { Authorization: `Bearer ${token}` },
    });

    expect(response.status()).toBe(422);
  });

  test('reports page charts still render after the change', async ({ page }) => {
    await login(page);
    await page.goto('/reports/todos');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2000);

    await expect(page.locator('#statusChart')).toBeVisible();
    expect(await page.locator('.highcharts-root').count()).toBeGreaterThanOrEqual(1);
  });

  /**
   * Issue #866 — the picker pages charted an axis rebuilt as "N days ending
   * today", so every past range drew the wrong days. The todos report keeps
   * its picked range in the date inputs and still renders after the change.
   */
  test('reports page keeps the picked past range', async ({ page }) => {
    await login(page);
    await page.goto('/reports/todos');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2000);

    const from = '1403/10/01';
    const to = '1403/10/07';

    // The date inputs are `readonly` and live inside `wire:ignore`, so they are
    // driven by jalali-datepicker, which dispatches `jdp:change` — exactly what
    // the page's own listener binds to `$wire.set('dateFrom'|'dateTo', …)`.
    const setRange = async (inputId: string, value: string) => {
      await page.locator(`#${inputId}`).evaluate(
        (el, v) => {
          const input = el as HTMLInputElement;
          input.value = v;
          input.dispatchEvent(new CustomEvent('jdp:change', { detail: { value: v }, bubbles: true }));
        },
        value,
      );
    };

    const fromUpdate = waitForLivewire(page);
    await setRange('todo_date_from', from);
    await fromUpdate;

    const toUpdate = waitForLivewire(page);
    await setRange('todo_date_to', to);
    await toUpdate;

    await expect(page.locator('#todo_date_from')).toHaveValue(from);
    await expect(page.locator('#todo_date_to')).toHaveValue(to);
    await expect(page.locator('#statusChart')).toBeVisible();
  });
});
