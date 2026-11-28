import { test as setup, expect } from '@playwright/test';
import WpAdmin from '../fixtures/WpAdmin';
import { adminState } from './admin-state';

setup('log the admin in', async ({ page, baseURL }) => {
    // eslint-disable-next-line no-restricted-syntax -- this is the one login that writes the saved session.
    await new WpAdmin(page, baseURL, expect).login({ force: true });
    await page.context().storageState({ path: adminState(baseURL) });
});
