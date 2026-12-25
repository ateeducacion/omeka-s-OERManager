// Opens the module's pages in a real browser, on the instance of
// disposable-omeka.sh, and fails on what no PHPUnit or node test can see:
// server errors, script errors, missing assets, markup of a title that runs.
//
// Usage: node .agents/skills/verify/scripts/browser-smoke.cjs [output directory]
// Needs Playwright with Chromium. Screenshots go to the output directory: LOOK
// at them. VERIFY_PORT as in disposable-omeka.sh. Exit 1 if a check fails.
const { mkdtempSync, mkdirSync } = require('node:fs');
const { tmpdir } = require('node:os');
const { join } = require('node:path');
const { chromium } = require('playwright');

const base = `http://127.0.0.1:${process.env.VERIFY_PORT || 8099}`;
const out = process.argv[2] || mkdtempSync(join(tmpdir(), 'oer-smoke-'));
mkdirSync(out, { recursive: true });

const pages = {
    'master-view': '/admin/oer-manager',
    search: '/admin/oer-manager/search',
    'my-proposals': '/admin/oer-manager/my-proposals',
    wizard: '/admin/oer-manager/wizard',
    stats: '/admin/oer-manager/stats',
    config: '/admin/oer-manager/config',
};

(async () => {
    const browser = await chromium.launch();
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    let problems = [];
    const failures = [];
    page.on('pageerror', (error) => problems.push(`script error: ${error.message}`));
    page.on('console', (message) => {
        if (message.type() === 'error') problems.push(`console: ${message.text()}`);
    });
    page.on('response', (response) => {
        if (response.status() >= 400) problems.push(`HTTP ${response.status()}: ${response.url()}`);
    });
    page.on('requestfailed', (request) => {
        problems.push(`not loaded: ${request.url()} (${request.failure()?.errorText})`);
    });
    const report = async (name) => {
        if (await page.evaluate(() => window.oerVerifyXss === 1)) problems.push('the markup of a title ran');
        await page.screenshot({ path: join(out, `${name}.png`), fullPage: true });
        const found = [...new Set(problems)];
        console.log(`${found.length ? 'FAIL' : 'PASS'}  ${name}`);
        found.forEach((problem) => console.log(`      ${problem}`));
        failures.push(...found);
        problems = [];
    };

    await page.goto(`${base}/login`);
    await page.fill('[name=email]', 'admin@example.com');
    await page.fill('[name=password]', 'password');
    await Promise.all([page.waitForURL('**/admin**'), page.click('[name=submit]')]);
    problems = [];

    for (const [name, path] of Object.entries(pages)) {
        await page.goto(base + path, { waitUntil: 'networkidle' });
        await report(name);
    }

    // The panel, opened as a curator does.
    await page.goto(`${base}/admin/oer-manager`, { waitUntil: 'networkidle' });
    problems = [];
    await page.locator('.oer-open-drawer').first().click({ timeout: 5000 });
    await page.locator('#oer-detail-sidebar.active .oer-detail-panel').waitFor({ timeout: 10000 })
        .catch(() => problems.push('the panel did not open with its content'));
    await page.waitForLoadState('networkidle');
    await report('panel');

    await browser.close();
    console.log(`Screenshots in ${out}`);
    process.exit(failures.length ? 1 : 0);
})().catch((error) => {
    console.error(error);
    process.exit(1);
});
