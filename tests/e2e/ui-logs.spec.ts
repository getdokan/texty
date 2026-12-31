import { test, expect, type Page } from '@playwright/test';
import { gotoTextyHash } from './helpers/texty';

test.describe('Logs UI', () => {
    test('renders the table column headers or an empty state', async ({ page }) => {
        await gotoTextyHash(page, '/logs');
        await page.waitForLoadState('networkidle');

        // Scope to the SPA root so WP-admin chrome (e.g. the Appsero opt-in
        // notice, a <p class="description"> containing "…environment details…")
        // can't satisfy a broad getByText match. Empty copy is "No logs yet".
        const app = page.locator('#texty-app');
        const empty = app.getByText(/No logs yet|No items found/i);
        const headers = app.getByText(/Date & Time|Type|Details/i).first();
        await expect(empty.or(headers).first()).toBeVisible();
    });

    test('export CSV control is present', async ({ page }) => {
        await gotoTextyHash(page, '/logs');
        await page.waitForLoadState('networkidle');
        await expect(page.getByRole('button', { name: /Export/i })).toBeVisible();
    });

    test('opening a log row reveals the detail dialog (when rows exist)', async ({ page }) => {
        await gotoTextyHash(page, '/logs');
        await page.waitForLoadState('networkidle');

        // "Details" is also a sortable column-header button, so match the row
        // action specifically by its "View Log" label.
        const detailTrigger = page.getByRole('button', { name: /View Log/i }).first();
        const count = await detailTrigger.count();
        test.skip(count === 0, 'no log rows present to drill into');

        await detailTrigger.click();
        await expect(page.getByText(/Log Details/i)).toBeVisible();
    });

    // A link into Logs can ask for a status (and, once an add-on registers a
    // second channel, a channel). The first logs request shows what the page
    // applied.
    const firstLogsRequest = (page: Page) =>
        page.waitForRequest((req) => /texty\/v1\/logs(?!\/export)/.test(decodeURIComponent(req.url())));

    test('a link with ?status=failed opens the Failed tab', async ({ page }) => {
        const request = firstLogsRequest(page);
        await gotoTextyHash(page, '/logs?status=failed');
        const url = decodeURIComponent((await request).url());
        expect(url).toContain('status=failed');
    });

    test('a link without parameters opens Logs unfiltered, as before', async ({ page }) => {
        const request = firstLogsRequest(page);
        await gotoTextyHash(page, '/logs');
        const url = decodeURIComponent((await request).url());
        expect(url).not.toContain('status=');
        expect(url).not.toContain('channel=');
    });

    test('unknown status and channel values in a link are ignored', async ({ page }) => {
        const request = firstLogsRequest(page);
        await gotoTextyHash(page, '/logs?status=bogus&channel=nope');
        const url = decodeURIComponent((await request).url());
        expect(url).not.toContain('status=');
        expect(url).not.toContain('channel=');
    });

    test('with SMS alone a channel in the link is ignored', async ({ page }) => {
        const request = firstLogsRequest(page);
        await gotoTextyHash(page, '/logs?status=failed&channel=sms');
        const url = decodeURIComponent((await request).url());
        const channels = await page.evaluate(
            () => ((window as unknown as { texty?: { log_channels?: unknown[] } }).texty?.log_channels ?? []).length
        );
        expect(url).toContain('status=failed');
        if (channels < 2) {
            expect(url).not.toContain('channel=');
        }
    });
});
