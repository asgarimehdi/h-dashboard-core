import { test, expect, login } from '../shared/fixtures';

/**
 * Plan 011 — Dashboard charts
 * Probed DOM facts:
 * - The main dashboard carries no Highcharts; the HR dashboard renders
 *   #hrChartByUnit / #hrChartBySemat / #hrChartByTahsil / #hrChartByEstekhdam
 *   bar charts (.highcharts-root containers with .highcharts-point nodes).
 * - Task progress card "وضعیت وظایف" with % bar; recent activity "آخرین فعالیت‌ها"
 *   with "مشاهده همه →" link to /activity-log.
 */

test.describe('dashboard charts', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500); // Highcharts async init
  });

  test('HR dashboard bar charts render', async ({ page }) => {
    await page.goto('/hr-dashboard');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500); // Highcharts async init
    await expect(page.locator('#hrChartByUnit')).toBeVisible();
    await expect(page.locator('#hrChartBySemat')).toBeVisible();
    // Highcharts draws SVG containers.
    expect(await page.locator('.highcharts-root').count()).toBeGreaterThanOrEqual(2);
  });

  test('charts render SVG data points', async ({ page }) => {
    await page.goto('/hr-dashboard');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500); // Highcharts async init
    // Bar series produce .highcharts-point nodes.
    expect(await page.locator('.highcharts-point').count()).toBeGreaterThan(0);
  });

  test('palette comes from the app stylesheet, not a runtime <style> (#2151)', async ({ page }) => {
    // Highcharts 13 injects its CSS variables into a <style class="highcharts-palette">
    // element at chart init, with a nonce `CspPolicy` never accepts. Under
    // CSP_ENFORCING the browser blocks that element (style-src-elem) and every
    // default fill resolves to black, so the documented fix ships the variables
    // through resources/css/app.css and sets `palette.injectCSS: false`.
    await page.goto('/hr-dashboard');
    await page.waitForLoadState('networkidle');
    await page.waitForTimeout(2500); // Highcharts async init
    await expect(page.locator('style.highcharts-palette')).toHaveCount(0);

    const facts = await page.evaluate(() => ({
      color0: getComputedStyle(document.documentElement).getPropertyValue('--highcharts-color-0').trim(),
      background: getComputedStyle(document.documentElement)
        .getPropertyValue('--highcharts-background-color')
        .trim(),
    }));

    expect(facts.color0).toBe('#2caffe');
    expect(facts.background).not.toBe('');
  });

  test('task progress bar renders', async ({ page }) => {
    await expect(page.locator('body')).toContainText('وضعیت وظایف');
    await expect(page.locator('body')).toContainText('%');
  });

  test('"مشاهده همه" links to activity log', async ({ page }) => {
    await expect(page.locator('body')).toContainText('آخرین فعالیت‌ها');
    const link = page.locator('a[href="/activity-log"]').first();
    await expect(link).toBeVisible();
  });
});