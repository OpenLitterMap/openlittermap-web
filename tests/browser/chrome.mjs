import { existsSync } from 'node:fs';
import { detectBrowserPlatform, getInstalledBrowsers } from '@puppeteer/browsers';
import puppeteer from 'puppeteer';

// Prefer the configured executable or Puppeteer's pinned build. Local test
// machines may already have Chrome for Testing from a previous npm install.
export async function launchChrome(options) {
    const { cacheDirectory, executablePath } = await puppeteer.configuration();
    if (executablePath || existsSync(await puppeteer.executablePath())) {
        return puppeteer.launch(options);
    }

    const platform = detectBrowserPlatform();
    const installed = await getInstalledBrowsers({ cacheDir: cacheDirectory });
    const cached = installed
        .filter(item => item.browser === 'chrome' && item.platform === platform && existsSync(item.executablePath))
        .sort((a, b) => b.buildId.localeCompare(a.buildId, 'en', { numeric: true }))[0];

    if (!cached) return puppeteer.launch(options);
    console.info('Using cached Chrome for Testing', cached.buildId);
    return puppeteer.launch({ ...options, executablePath: cached.executablePath });
}
