import {expect, Page, Request, test} from '@playwright/test';
import {EMAIL, PASSWORD, USERNAME, signIn} from './fixture';
import {REMOTE, documentFile, workbookFile} from './samples';

// The portal browser smoke (PR 85): sign-in, the calendar menu and the import
// dialog, a small upload, View of office files (PR 93) and the Dashboard. Every control is looked up by its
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
        // FilePond keeps its <input type="file"> visually hidden; check the drop area instead.
        await expect(dialog.getByRole('group', {name: 'File (required)'})).toBeVisible();
        await expect(dialog.getByText('Drag & Drop your files or Browse')).toBeVisible();
        await expect(dialog.locator('input[type="file"]')).toBeAttached();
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

    test('View shows a Word document and a workbook and loads nothing remote', async () => {
        const remote: string[] = [];
        const record = (request: Request): void => {
            if (request.url().startsWith(REMOTE)) {
                remote.push(request.url());
            }
        };
        page.on('request', record);

        const stamp = Date.now();
        const document = `report-${stamp}.docx`;
        const workbook = `sales-${stamp}.xlsx`;
        await page.goto('/files');
        await page.getByLabel('Upload', {exact: true}).setInputFiles([
            {name: document, mimeType: 'application/octet-stream', buffer: documentFile()},
            {name: workbook, mimeType: 'application/octet-stream', buffer: workbookFile()},
        ]);
        await expect(page.getByRole('cell', {name: workbook, exact: true})).toBeVisible();

        await page.getByRole('cell', {name: document, exact: true}).dblclick();
        const report = page.frameLocator(`iframe[title="${document}"]`);
        await expect(report.getByText('Quarterly report for the smoke')).toBeVisible();
        await expect(report.getByText('<script>window.top.smokeRan = 1</script>')).toBeVisible();
        await expect(report.getByText('A remote link')).toBeVisible();
        await expect(report.locator('img[src^="data:image/png"]')).toHaveCount(1);
        await expect(report.getByText('Chunk text')).toHaveCount(0);
        await page.getByRole('dialog', {name: document}).getByRole('button', {name: 'Close', exact: true}).last().click();

        await page.getByRole('cell', {name: workbook, exact: true}).dblclick();
        const sheets = page.getByRole('tablist', {name: 'Sheets'});
        const sheet = page.frameLocator(`iframe[title="${workbook}"]`);
        await expect(sheets.getByRole('tab', {name: 'Summary'})).toHaveAttribute('aria-selected', 'true');
        await expect(sheet.getByText('North')).toBeVisible();
        await expect(sheet.getByText('<img src=x onerror=alert(1)>')).toBeVisible();
        await expect(page.getByText('Only the first 1,000 rows')).toBeHidden();

        await sheets.getByRole('tab', {name: 'Long'}).click();
        // The header row and 999 numbers make the first 1,000 rows.
        await expect(sheet.getByText('999', {exact: true})).toBeVisible();
        await expect(sheet.getByText('1000', {exact: true})).toHaveCount(0);
        await expect(page.getByText('Only the first 1,000 rows and 100 columns of this sheet are shown.')).toBeVisible();
        await page.getByRole('dialog', {name: workbook}).getByRole('button', {name: 'Close', exact: true}).last().click();

        page.off('request', record);
        expect(remote).toEqual([]);
        expect(await page.evaluate(() => (window as any).smokeRan)).toBeUndefined();
    });

    test('the dashboard shows the welcome and the cards', async () => {
        await page.goto('/');

        await expect(page.getByText(`Welcome, ${USERNAME}.`)).toBeVisible();
        await expect(page.getByRole('heading', {name: 'Upcoming events'})).toBeVisible();
        await expect(page.getByRole('heading', {name: 'Storage'})).toBeVisible();
    });
});