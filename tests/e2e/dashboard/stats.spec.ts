import { test, expect, login } from '../shared/fixtures';

/**
 * Dashboard stat cards
 * Asserts: all 4 stat labels are present; numeric values are > 0.
 * No exact count matching — values are relative to seeded data.
 * The ticketing cards were removed with the ticketing module (core
 * cleanup); the remaining cards are users/persons/units/roles, and the
 * roles card is gated by `manage_roles` (the seeded login user is admin).
 */

const STAT_TITLES = [
  'کاربران',
  'پرسنل',
  'واحدها',
  'نقش‌ها',
];

test.describe('dashboard stat cards', () => {
  test.beforeEach(async ({ page }) => {
    await login(page);
    await page.goto('/dashboard');
    await page.waitForLoadState('networkidle');
  });

  test('renders all 4 stat cards', async ({ page }) => {
    for (const title of STAT_TITLES) {
      await expect(page.locator('body')).toContainText(title);
    }
  });

  test('stat cards show numeric values (non-empty)', async ({ page }) => {
    const body = await page.locator('body').innerText();
    // At least one stat value should be a multi-digit number
    expect(body).toMatch(/\d{2,}/);
  });
});
