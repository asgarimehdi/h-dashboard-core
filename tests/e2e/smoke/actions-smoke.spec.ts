import { test, expect, login, waitForLivewire, waitForToast } from '../shared/fixtures';

/**
 * Action smoke suite — the main journeys, end to end.
 *
 * Why this file exists: the suite already had 57 spec files, but almost every
 * one was written AFTER a bug was found, and the one smoke test that existed
 * (`navigation/smoke-links.spec.ts`) only checks that sidebar links return a
 * non-500 — it never clicks a button, saves anything, or submits a form. The
 * bugs the user kept finding by hand (submenu closing #1389, units-map save
 * doing nothing #1391) were pages that LOADED fine while the action on them
 * was dead. Each test here does the one key action of a journey and asserts
 * its durable outcome (toast, badge, row, filter change) — not just that the
 * page renders.
 *
 * Rules for this file:
 * - One key action per journey, no more. Thorough coverage lives in the
 *   feature specs; this file answers "is the main thing broken?" in minutes.
 * - Prefer server-visible outcomes (toast / badge / row / count) over DOM
 *   internals, so a passing test means the action really landed.
 * - No `networkidle` on map pages — Leaflet keeps fetching tiles, so the
 *   network never goes idle (see unit-map-boundary.spec.ts).
 * - Mutating tests (maintenance create, todo create, units-map save) use
 *   timestamped titles / fresh seeded data; the E2E DB is wiped every run.
 */

const DASHBOARD_STATS = [
  'کاربران',
  'پرسنل',
  'واحدها',
  'نقش‌ها',
  'کل وظایف',
  'در انتظار',
  'انجام شده',
];

test.describe('smoke — main journeys (actions, not just loads)', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
  });

  test('dashboard renders all stat cards', async ({ page }) => {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');

    for (const title of DASHBOARD_STATS) {
      await expect(page.locator('body')).toContainText(title);
    }
  });

  test('map-no-boundary report renders its stats and Leaflet map', async ({ page }) => {
    await page.goto('/reports/map-no-boundary');
    await page.waitForLoadState('domcontentloaded');

    await expect(page.locator('body')).toContainText('کل واحدهای فاقد مرز');
    await expect(page.locator('body')).toContainText('دارای مختصات');
    await expect(page.locator('body')).toContainText('بدون مختصات');
    await expect(page.locator('.leaflet-container').first()).toBeVisible({ timeout: 15000 });
  });

  test('units map: drawing a polygon and clicking ذخیره saves the boundary', async ({ page }) => {
    // Compact form of the #1391 regression test: open a unit without a
    // boundary, draw, save, and assert the save lands server-side.
    await page.goto('/units');
    await page.waitForLoadState('domcontentloaded');

    const candidateIds = await page.evaluate(() => {
      const ids = new Set<number>();
      document.querySelectorAll('a[href*="/map"]').forEach((a) => {
        const m = a.getAttribute('href')?.match(/\/units\/(\d+)\/map/);
        if (m) ids.add(Number(m[1]));
      });
      return Array.from(ids);
    });
    expect(candidateIds.length, 'expected at least one unit map link').toBeGreaterThan(0);

    let unitId: number | null = null;
    for (const id of candidateIds) {
      await page.goto(`/units/${id}/map`);
      await page.locator('#unitMap').waitFor({ state: 'visible', timeout: 15000 });
      await page.locator('.leaflet-draw-edit-edit').waitFor({ state: 'visible', timeout: 15000 });
      if ((await page.locator('.badge', { hasText: 'بدون مرز' }).count()) > 0) {
        unitId = id;
        break;
      }
    }
    test.skip(unitId === null, 'no seeded unit without a boundary in this environment');

    await page.locator('.leaflet-draw-draw-polygon').waitFor({ state: 'visible', timeout: 15000 });
    await page.locator('.leaflet-draw-draw-polygon').click();
    await page.waitForTimeout(500);

    const box = await page.locator('#unitMap').boundingBox();
    if (!box) throw new Error('unit map has no bounding box');
    const cx = box.x + box.width / 2;
    const cy = box.y + box.height / 2;
    for (const [x, y] of [
      [cx - 60, cy - 40],
      [cx + 60, cy - 40],
      [cx + 60, cy + 40],
    ] as const) {
      await page.mouse.click(x, y);
      await page.waitForTimeout(300);
    }
    await page.mouse.click(cx - 60, cy - 40);

    await expect
      .poll(async () => page.evaluate(() => (window as unknown as { _mapGeojson?: string | null })._mapGeojson))
      .toBeTruthy();

    const update = waitForLivewire(page);
    await page.locator('#saveMapBoundaryBtn').click();
    await update;
    await expect(page.locator('.badge', { hasText: 'مرز تعریف شده' })).toBeVisible({ timeout: 15000 });
  });

  test('maintenance schedule create lands with a success toast', async ({ page }) => {
    await page.goto('/maintenance');
    await page.waitForLoadState('networkidle');

    const title = `برنامه اسمک ${Date.now()}`;
    await page.getByRole('button', { name: 'برنامه نگهداری جدید' }).click();
    await page.locator('input[wire\\:model="title"]').fill(title);
    // First real unit option (index 0 is the placeholder).
    await page.locator('select[wire\\:model="unitId"]').selectOption({ index: 1 });

    const save = waitForLivewire(page);
    await page.getByRole('button', { name: 'ذخیره', exact: true }).click();
    await save;
    await expect(page.locator('.toast').first()).toContainText('ایجاد شد', { timeout: 10000 });
    await expect(page.locator('body')).toContainText(title);
  });

  test('todo report status filter reacts', async ({ page }) => {
    await page.goto('/reports/todos');
    await page.waitForLoadState('networkidle');

    await expect(page.locator('body')).toContainText('گزارش وظایف');
    const filterUpdate = waitForLivewire(page);
    await page.locator('select[wire\\:model\\.live="statusFilter"]').selectOption('completed');
    await filterUpdate;
    await expect(page.locator('select[wire\\:model\\.live="statusFilter"]')).toHaveValue('completed');
    await expect(page.locator('body')).toContainText('تکمیل شده');
  });

  test('units search narrows the list', async ({ page }) => {
    await page.goto('/units');
    await page.waitForLoadState('networkidle');

    const totalBefore = await page.locator('.mary-table-pagination').innerText();
    const searchUpdate = waitForLivewire(page);
    // A nonsense term must shrink the result set to (near) nothing; the
    // pagination summary is the server-visible outcome.
    await page.locator('input[wire\\:model\\.live\\.debounce="search"]').fill('zzz-no-such-unit-zzz');
    await searchUpdate;
    await expect(page.locator('.mary-table-pagination')).not.toHaveText(totalBefore);
  });

  test('todo create via modal shows a success toast', async ({ page }) => {
    await page.goto('/todo');
    await page.waitForLoadState('networkidle');

    await page.getByRole('button', { name: 'تسک جدید' }).click();
    await page.locator('input[wire\\:model="title"]').fill('تست اسمک تسک');
    await page.waitForTimeout(500);

    // The start-date input is readonly (Jalali picker): set the value via JS
    // and dispatch the events wire:model.live listens to.
    const startDateInput = page.locator('input[data-jdp]').first();
    const dateUpdate = waitForLivewire(page);
    await startDateInput.evaluate((el) => {
      const input = el as HTMLInputElement;
      const nativeInputValueSetter = Object.getOwnPropertyDescriptor(
        window.HTMLInputElement.prototype,
        'value',
      )!.set!;
      nativeInputValueSetter.call(input, '1405/07/01');
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    });
    await dateUpdate;

    await page.locator('input[type="time"]').first().fill('09:00');
    const save = waitForLivewire(page);
    // #2081: FullCalendar v7 renders events as `role="button"`, so an event
    // title containing «ذخیره» collides with an unscoped `getByRole` (its
    // string match is substring-based). Scope the modal control.
    await page
      .locator('dialog[open]')
      .getByRole('button', { name: 'ذخیره', exact: true })
      .click();
    await save;
    await waitForToast(page, 'با موفقیت ذخیره شد');
  });

  test('global search finds the admin user', async ({ page }) => {
    await page.goto('/search');
    await page.waitForLoadState('networkidle');

    const input = page.locator('input[placeholder^="حداقل"]');
    const search = waitForLivewire(page);
    await input.fill('عسگری');
    await search;
    await expect(page.locator('body')).toContainText('نتیجه یافت شد');
    await expect(page.locator('body')).toContainText('کاربران');
  });

  test('settings save round-trips with a success toast', async ({ page }) => {
    // No values are changed: the save rewrites the current settings and
    // proves the save path (Livewire update + toast) works.
    await page.goto('/settings');
    await page.waitForLoadState('networkidle');

    const save = waitForLivewire(page);
    await page.getByRole('button', { name: 'ذخیره تنظیمات' }).click();
    await save;
    await expect(page.locator('.toast').first()).toContainText('تنظیمات ذخیره شد', {
      timeout: 10000,
    });
  });

  test('sidebar navigate swaps to the todo calendar without a reload', async ({ page }) => {
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');

    await page.locator('.drawer-side a[href="/todo"]').waitFor({ state: 'visible', timeout: 10000 });
    await page.evaluate(() => {
      (window as unknown as { __smoke?: number }).__smoke = 1;
    });
    await page.locator('.drawer-side a[href="/todo"]').click();
    await page.waitForURL('**/todo');
    // A surviving marker proves a Livewire navigate swap, not a full reload.
    const marker = await page.evaluate(() => (window as unknown as { __smoke?: number }).__smoke);
    expect(marker).toBe(1);
    await expect(page.getByRole('button', { name: 'تسک جدید' })).toBeVisible();
  });
});
