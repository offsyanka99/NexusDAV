import {dirname, join} from 'node:path';
import {fileURLToPath} from 'node:url';

import {defineConfig, devices} from '@playwright/test';

// This repository is an ES module ("type": "module"), so no __dirname.
const directory = dirname(fileURLToPath(import.meta.url));

// The portal browser smoke (PR 85): a few flows in Chromium against the app
// served by the CI "browser" job (.github/workflows/ci.yml). The job starts
// the server and its SQLite file, then runs `npx playwright test -c
// tests/Browser/playwright.config.ts` from the repository root. The fixture's
// address and sign-in go through the SMOKE_BASE_URL, SMOKE_EMAIL and
// SMOKE_PASSWORD environment variables. The locale is English; the server
// runs in UTC.
export default defineConfig({
    testDir: directory,
    outputDir: join(directory, 'test-results'),
    timeout: 60_000,
    expect: {
        timeout: 10_000,
    },
    fullyParallel: false,
    // CI retries a failed test once.
    retries: process.env.CI ? 1 : 0,
    reporter: process.env.CI
        ? [['list'], ['html', {open: 'never', outputFolder: join(directory, 'playwright-report')}]]
        : 'list',
    use: {
        baseURL: process.env.SMOKE_BASE_URL ?? 'http://127.0.0.1:8000',
        locale: 'en-US',
        timezoneId: 'UTC',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'off',
    },
    projects: [
        {
            name: 'chromium',
            use: {...devices['Desktop Chrome']},
        },
    ],
});