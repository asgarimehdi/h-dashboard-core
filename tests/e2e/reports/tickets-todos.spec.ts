import { test, expect, login } from '../shared/fixtures';

/**
 * Plan 009 — Reports todos/persons (filename kept from the original plan)
 * Probed DOM facts:
 * - /reports/todos → "گزارش وظایف", columns # | عنوان | واحد | شروع | پایان | وضعیت (50 rows)
 * - /reports/persons → "گزارش پرسنل" with unit/education/position/employment
 *   filter selectors.
 */

test.describe('reports todos', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/reports/todos');
    await page.waitForLoadState('networkidle');
  });

  test('todos report renders with columns', async ({ page }) => {
    await expect(page.locator('body')).toContainText('گزارش وظایف');
    const headers = await page.locator('table thead th').evaluateAll((th) =>
      th.map((x) => x.textContent!.trim()),
    );
    for (const col of ['عنوان', 'واحد', 'شروع', 'پایان', 'وضعیت']) {
      expect(headers).toContain(col);
    }
  });
});

test.describe('reports persons', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/reports/persons');
    await page.waitForLoadState('networkidle');
  });

  test('persons report renders with filter selectors', async ({ page }) => {
    await expect(page.locator('body')).toContainText('گزارش پرسنل');
    await expect(page.locator('select[wire\\:model\\.live="selectedUnitId"]')).toHaveCount(1);
    await expect(page.locator('select[wire\\:model\\.live="selectedTahsilId"]')).toHaveCount(1);
    await expect(page.locator('select[wire\\:model\\.live="selectedSematId"]')).toHaveCount(1);
    await expect(page.locator('select[wire\\:model\\.live="selectedEstekhdamId"]')).toHaveCount(1);
  });

  test('todos status filter applies without a 500', async ({ page }) => {
    await page.goto('/reports/todos');
    await page.waitForLoadState('networkidle');
    const statusSelect = page.locator('select[wire\\:model\\.live="statusFilter"]');
    await statusSelect.selectOption('completed');
    await expect(page.locator('body')).toContainText('گزارش وظایف');
  });
});
