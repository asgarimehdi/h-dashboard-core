import { execSync } from 'child_process';
import type { Locator, Page } from '@playwright/test';
import { test, expect, login, waitForLivewire, TEST_USER } from '../shared/fixtures';

/**
 * Issue #2388 — role/permission grant and revoke through the real UI.
 *
 * A permission is granted to a fresh role through `/roles`, the holder's open
 * session starts using it, and then the same permission is revoked through the
 * same UI. Two separate contracts are pinned:
 *
 *   1. UI hiding — after the revoke a fresh page load no longer renders the
 *      `/units` sidebar item.
 *   2. Server enforcement — the already-open tab's next Livewire update AND a
 *      fresh direct request are both refused (403), not merely hidden.
 *
 * No seeded role, user or id is mutated; the fixture creates its own isolated
 * role/user/unit per run via `tests/e2e/create-rbac-fixture.php`.
 */

interface RbacFixture {
  roleName: string;
  roleLabel: string;
  roleId: number;
  adminNCode: string;
  adminUserId: number;
  adminUnitId: number;
  nCode: string;
  userId: number;
  unitId: number;
}

interface RoleInspect {
  role: string;
  label: string | null;
  permissions: string[];
}

const ORGANIZATION_LABEL = 'ساختار سازمانی';
const ORGANIZATION_NAME = 'organization';

function createFixture(): RbacFixture {
  const output = execSync(
    `php tests/e2e/create-rbac-fixture.php create ${JSON.stringify(TEST_USER.password)}`,
    { cwd: process.cwd(), encoding: 'utf-8' },
  );
  return JSON.parse(output.trim()) as RbacFixture;
}

function inspectRole(roleName: string): RoleInspect {
  const output = execSync(`php tests/e2e/create-rbac-fixture.php inspect ${roleName}`, {
    cwd: process.cwd(),
    encoding: 'utf-8',
  });
  return JSON.parse(output.trim()) as RoleInspect;
}

async function openRoleEditor(page: Page, roleLabel: string): Promise<Locator> {
  const row = page.locator('tbody tr', { hasText: roleLabel });
  if ((await row.count()) === 0) {
    const searched = waitForLivewire(page);
    await page.locator('.breadcrumbs input').first().fill(roleLabel);
    await searched;
  }
  await expect(row).toHaveCount(1);

  const opened = waitForLivewire(page);
  await row.locator('button[wire\\:click*="editRole"]').first().click();
  await opened;

  const modal = page.locator('dialog.modal', {
    has: page.locator('input[wire\\:model="name"]'),
  });
  await expect(modal).toHaveClass(/modal-open/);
  return modal;
}

async function toggleRolePermission(
  modal: Locator,
  label: string,
  expectSelected: boolean,
): Promise<void> {
  // Click the search input itself, not the container label: the label's
  // centre can land on a selected chip (whose remove icon would toggle a
  // different permission) now that the preserved permission set is small.
  const input = modal.locator('input[x-ref="searchInput"]').first();
  await input.click();
  await input.fill('');
  await input.pressSequentially(label);
  const option = modal.locator(`[search-value="${label}"]`).first();
  await expect(option).toBeVisible();
  await option.click();

  // `wire:model="permissions"` is deferred (not `.live`), so the pick fires
  // no Livewire request; the chip is the proof the toggle registered before
  // the save below submits the deferred value.
  const chip = modal.locator('.mary-choices-element', { hasText: label });
  await expect(chip).toHaveCount(expectSelected ? 1 : 0);

  // Choices keeps its option list open after a pick; clicking another field
  // inside the modal closes it so the submit button is not covered.
  await modal.locator('input[wire\\:model="name"]').click();
}

/**
 * The step-up prompt's `<dialog>` is always rendered, but #2407 deliberately
 * keeps its password field OUT of the DOM while the prompt is closed (a closed
 * page must not contain a password input, or password managers autofill the
 * listing search with the national ID). So locate the prompt by its
 * always-rendered title, never by that field, and treat the field's presence
 * as part of the prompt's open state.
 */
function passwordPrompt(page: Page): Locator {
  return page.locator('dialog.modal', { hasText: 'تأیید رمز عبور' });
}

async function saveRoleEdit(page: Page, modal: Locator, expectPasswordPrompt: boolean): Promise<void> {
  const passwordModal = passwordPrompt(page);
  const passwordInput = passwordModal.locator('input[wire\\:model="confirmPassword"]');

  // #2407 contract: while the prompt is closed its password field is absent,
  // so nothing can autofill it before the save that opens it.
  await expect(passwordModal).not.toHaveClass(/modal-open/);
  await expect(passwordInput).toHaveCount(0);

  const saved = waitForLivewire(page);
  await modal.locator('button[type="submit"]').click();
  await saved;

  if (!expectPasswordPrompt) {
    // A removal grants nothing, so the prompt must stay shut — and stays free
    // of a password field.
    await expect(passwordModal).not.toHaveClass(/modal-open/);
    await expect(passwordInput).toHaveCount(0);

    return;
  }

  await expect(passwordModal).toHaveClass(/modal-open/);
  await expect(passwordInput).toBeVisible();
  await passwordInput.fill(TEST_USER.password);
  await expect(passwordInput).toHaveValue(TEST_USER.password);

  const confirmed = waitForLivewire(page);
  await passwordModal.getByRole('button', { name: 'تأیید و ذخیره', exact: true }).click();
  await confirmed;

  // The prompt closes only once the password was accepted AND the gated save
  // ran, so this — not the bare response — anchors the DB assertion that
  // follows. A rejected password leaves it open with a validation error.
  await expect(passwordModal).not.toHaveClass(/modal-open/);
  await expect(passwordInput).toHaveCount(0);
}

test.describe('RBAC — role permission revoke is enforced server-side', () => {
  test('grant then revoke via the roles UI hides the control and refuses the next request in the same session', async ({
    browser,
  }) => {
    const fixture = createFixture();
    const adminContext = await browser.newContext();
    const targetContext = await browser.newContext();

    try {
      const adminPage = await adminContext.newPage();
      const targetPage = await targetContext.newPage();

      // ── 1. Admin grants organization to the role through /roles ──
      await login(adminPage, fixture.adminNCode, TEST_USER.password);
      await adminPage.goto('/roles');
      let modal = await openRoleEditor(adminPage, fixture.roleLabel);
      await toggleRolePermission(modal, ORGANIZATION_LABEL, true);
      await saveRoleEdit(adminPage, modal, true);

      expect(inspectRole(fixture.roleName).permissions.sort()).toEqual(
        ['op-cache', ORGANIZATION_NAME].sort(),
      );

      // ── 2. The holder's session sees and uses the granted access ──
      await login(targetPage, fixture.nCode, TEST_USER.password);
      const granted = await targetPage.goto('/units');
      expect(granted!.status()).toBe(200);
      await expect(targetPage.locator('body')).toContainText('مدیریت واحدهای زیر مجموعه');
      await expect(targetPage.locator('.drawer-side a[href="/units"]')).not.toHaveCount(0);

      // ── 3. Admin revokes organization through the same UI ──
      modal = await openRoleEditor(adminPage, fixture.roleLabel);
      await toggleRolePermission(modal, ORGANIZATION_LABEL, false);
      await saveRoleEdit(adminPage, modal, false);

      expect(inspectRole(fixture.roleName).permissions).toEqual(['op-cache']);

      // ── 4. Server enforcement in the SAME open tab: next Livewire action 403 ──
      // The units search input renders `placeholder="جستجو... "` (MaryUI's
      // x-input appends a trailing space), so match by prefix — the same
      // selector the users list spec uses.
      const deniedUpdate = waitForLivewire(targetPage);
      await targetPage.locator('input[placeholder^="جستجو"]').first().fill('revoked');
      const deniedResponse = await deniedUpdate;
      expect(deniedResponse.status()).toBe(403);

      // ── 5. UI hiding on a fresh load + direct request still 403 ──
      const dashboard = await targetPage.goto('/dashboard');
      expect(dashboard!.status()).toBe(200);
      await expect(targetPage.locator('.drawer-side a[href="/units"]')).toHaveCount(0);

      const forbidden = await targetPage.goto('/units');
      expect(forbidden!.status()).toBe(403);
      await expect(targetPage.locator('body')).toContainText('access rights');
    } finally {
      await targetContext.close();
      await adminContext.close();
    }
  });
});
