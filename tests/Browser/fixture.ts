import {Page} from '@playwright/test';

// The smoke runs against one prepared admin, the fixture the CI "browser" job
// makes with nexusdav:prepare: a known email, password and username (the
// username is the local part of the email, the display name too), a fresh
// user, so the dashboard's Storage card still counts and the upcoming events
// list is empty.
export const EMAIL = process.env.SMOKE_EMAIL ?? 'admin@example.com';
export const PASSWORD = process.env.SMOKE_PASSWORD ?? 'smoke-browser-password';
export const USERNAME = (EMAIL.split('@')[0] ?? 'admin').toLowerCase();

// The sign-in page and the failed sign-in.
export const signIn = async (page: import('@playwright/test').Page, email: string, password: string): Promise<void> => {
    await page.goto('/login');
    // A value typed before Livewire binds the form never reaches the server.
    await page.waitForFunction(() => ((window as any).Livewire?.all?.() ?? []).length > 0);
    await page.getByLabel('Email or username').fill(email);
    await page.getByRole('textbox', {name: 'Password'}).fill(password);
    await page.getByRole('button', {name: 'Sign in', exact: true}).click();
};