import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';

const baseUrl = (process.env.SITE_URL || 'http://127.0.0.1:8080').replace(/\/$/, '');
const outDir = path.resolve('playwright-artifacts');
fs.mkdirSync(outDir, { recursive: true });

const pagesToCheck = [
  { name: 'home', path: '/' },
  { name: 'login', path: '/login' },
  { name: 'download', path: '/download_page' },
];

const viewports = [
  { label: 'desktop', width: 1440, height: 900 },
  { label: 'mobile', width: 390, height: 844 },
];

const browser = await chromium.launch();
const results = [];
let hasFailure = false;

try {
  for (const vp of viewports) {
    const context = await browser.newContext({
      viewport: { width: vp.width, height: vp.height },
    });

    for (const target of pagesToCheck) {
      const page = await context.newPage();
      const pageErrors = [];
      const consoleErrors = [];

      page.on('pageerror', (err) => pageErrors.push(err.message));
      page.on('console', (msg) => {
        if (msg.type() === 'error') consoleErrors.push(msg.text());
      });

      const url = `${baseUrl}${target.path}`;
      const response = await page.goto(url, { waitUntil: 'networkidle', timeout: 30000 });
      const status = response ? response.status() : 0;

      const metrics = await page.evaluate(() => {
        const overflowPx = Math.max(0, document.documentElement.scrollWidth - window.innerWidth);
        const brokenImages = Array.from(document.querySelectorAll('img'))
          .filter((img) => img.complete && img.naturalWidth === 0)
          .map((img) => img.getAttribute('src') || '(no src)');
        return {
          title: document.title || '(no title)',
          overflowPx,
          brokenImages,
        };
      });

      const screenshotPath = path.join(outDir, `${target.name}-${vp.label}.png`);
      await page.screenshot({ path: screenshotPath, fullPage: false });

      const passed = status >= 200 && status < 400 && pageErrors.length === 0;
      if (!passed) hasFailure = true;

      results.push({
        page: target.path,
        viewport: `${vp.label} (${vp.width}x${vp.height})`,
        status,
        pageErrors: pageErrors.length,
        consoleErrors: consoleErrors.length,
        overflowPx: metrics.overflowPx,
        brokenImages: metrics.brokenImages.length,
        passed,
      });

      if (pageErrors.length > 0) {
        console.error(`[FAIL] ${url} (${vp.label}) JS errors:`, pageErrors);
      }
      if (metrics.overflowPx > 2) {
        console.warn(`[WARN] ${url} (${vp.label}) horizontal overflow: ${metrics.overflowPx}px`);
      }
      if (metrics.brokenImages.length > 0) {
        console.warn(`[WARN] ${url} (${vp.label}) broken images:`, metrics.brokenImages);
      }

      await page.close();
    }

    await context.close();
  }
} finally {
  await browser.close();
}

// Write Markdown summary for GitHub Actions
const summaryLines = [
  '## Playwright UX & Mobile Smoke Test',
  '',
  '| Page | Viewport | HTTP | JS Errors | Console Errors | Horizontal Overflow | Broken Images | Status |',
  '| :--- | :--- | :---: | :---: | :---: | :---: | :---: | :---: |',
  ...results.map(
    (r) =>
      `| \`${r.page}\` | ${r.viewport} | ${r.status} | ${r.pageErrors} | ${r.consoleErrors} | ${r.overflowPx}px | ${r.brokenImages} | ${r.passed ? 'PASS' : 'FAIL'} |`
  ),
];

const summary = summaryLines.join('\n') + '\n';
console.log(summary);
if (process.env.GITHUB_STEP_SUMMARY) {
  fs.appendFileSync(process.env.GITHUB_STEP_SUMMARY, summary);
}

if (hasFailure) {
  process.exit(1);
}
