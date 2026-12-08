import {expect, Page, test} from '@playwright/test';
import {EMAIL, PASSWORD, USERNAME, signIn} from './fixture';

// The portal browser smoke (PR 85): sign-in, the calendar menu and the import
// dialog, a small upload and the Dashboard. Every control is looked up by its
// accessible name; no fixed delay and no screenshot comparison. One run
// covers the flows in order, so the calendar and Files pages are loaded once.
// Run it against the CI "browser" job's server (the prepared admin fixture).

const signInFixture = async (page: Page): Promise<void> => {
    await signIn(page, EMAIL, PASSWORD);
    await expect(page.getByText(`Welcome, ${USERNAME}.`)).toBeVisible();
};

test.describe('the portal', () => {
    test.describe.configure({mode: 'serial'});

    let page: Page;

    test.beforeAll(async ({browser}) => {
        page = await browser.newPage();
    });

    test.afterAll(async () => {
        await page.close();
    });

    test('a wrong password stays on the sign-in page', async () => {
        await signIn(page, EMAIL, 'not-the-password');

        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByText('These credentials do not match our records.')).toBeVisible();
    });

    test('the fixture user reaches the dashboard', async () => {
        await signInFixture(page);

        await expect(page.getByText(`Welcome, ${USERNAME}.`)).toBeVisible();
        await expect(page.getByRole('heading', {name: 'Upcoming events'})).toBeVisible();
        await expect(page.getByRole('heading', {name: 'Storage'})).toBeVisible();
        // The fixture is fresh: no events in the next seven days, and the
        // storage card still counts (a completed count also counts).
        await expect(page.getByText('No events in the next seven days.')).toBeVisible();
    });

    test('the calendar menu opens and the import dialog shows the calendar', async () => {
        await page.goto('/calendar');
        await expect(page.getByRole('heading', {name: 'Calendar'}).first()).toBeVisible();

        await page.getByRole('button', {name: 'Actions for Calendar'}).click();

        const menu = page.getByRole('menu');
        await expect(menu).toBeVisible();
        await expect(menu.getByRole('menuitem', {name: 'Edit details'})).toBeVisible();
        await expect(menu.getByRole('menuitem', {name: 'Export ICS'})).toBeVisible();
        await expect(menu.getByRole('menuitem', {name: 'Import ICS'})).toBeVisible();
        await expect(menu.getByRole('menuitem', {name: 'Share'})).toBeVisible();
        await expect(menu.getByRole('menuitem', {name: 'Delete'})).toBeVisible();

        await menu.getByRole('menuitem', {name: 'Import ICS'}).click();

        // The dialog is a Livewire action modal: wait for its content rather
        // than the container, which is still hidden while it renders.
        const heading = page.getByRole('heading', {name: 'Import into "Calendar"'});
        const dialog = page.getByRole('dialog').filter({has: heading});
        await expect(heading).toBeVisible();
        await expect(dialog.locator('input[type="file"]')).toBeVisible();
        await expect(dialog.getByText('Skip: keep the ones in the collection')).toBeVisible();
        await expect(dialog.getByText('Replace them with the ones in the file')).toBeVisible();

        // Close without importing; the calendar keeps its events.
        await dialog.getByRole('button', {name: 'Cancel'}).click();
        await expect(heading).toBeHidden();
    });

    test('a small upload finishes and its name appears', async () => {
        await page.goto('/files');
        await expect(page.getByRole('heading', {name: 'Files', exact: true})).toBeVisible();

        const name = `smoke-${Date.now()}.txt`;
        await page.getByLabel('Upload', {exact: true}).setInputFiles([
            {name, mimeType: 'text/plain', buffer: Buffer.from('smoke test\n')},
        ]);

        await expect(page.getByText(name).first()).toBeVisible();
        await expect(page.getByText('Uploaded')).toBeVisible();
    });

    test('the dashboard shows the welcome and the cards', async () => {
        await page.goto('/');

        await expect(page.getByText(`Welcome, ${USERNAME}.`)).toBeVisible();
        await expect(page.getByRole('heading', {name: 'Upcoming events'})).toBeVisible();
        await expect(page.getByRole('heading', {name: 'Storage'})).toBeVisible();
    });
});