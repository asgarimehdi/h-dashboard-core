import { test, expect, login } from '../shared/fixtures';

/**
 * Plan 009 — Reports persons (filename kept from the original plan)
 * Probed DOM facts:
 * - /reports/persons → "گزارش پرسنل" with unit/education/position/employment
 *   filter selectors.
 */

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
});
