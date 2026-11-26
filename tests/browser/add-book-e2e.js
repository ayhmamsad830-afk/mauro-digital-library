/*
 * Full "add a book" journey in a real browser (Playwright/Chromium), exactly as the
 * library owner does it from the dashboard, then as a visitor sees it:
 *   node tests/browser/add-book-e2e.js <baseUrl> <adminSessionId> <pdfPath> <coverPath> <pageCount> [shotsDir]
 *
 *  1. Admin opens "New book"; an empty submit shows field errors and creates nothing.
 *  2. Admin fills the form (title, authors, categories, rights) -> draft created,
 *     publish button disabled while the book has no PDF.
 *  3. Admin uploads a cover and a PDF, clicks "Process now" -> pages rendered.
 *  4. Admin publishes -> "Book published."
 *  5. Guest: the book is in the catalogue, its page shows title + cover, and the
 *     reader opens it with every page count from the PDF.
 * Any console/page error on any of these pages fails the run.
 */
const { chromium } = require('playwright');
const [, , BASE, SID, PDF, COVER, PAGES, SHOTS] = process.argv;
const failures = [];
let checks = 0;
const ok = (c, m) => { checks++; if (!c) failures.push(m); };

/** Same environmental exception as ui-check.js (docs/KNOWN_ISSUES.md KI-2). */
function isUnregisteredGoogleOrigin(m) {
    if (/^\[GSI_LOGGER\]: The given origin is not allowed for the given client ID\.?$/.test(m.text())) return true;
    return /^https:\/\/accounts\.google\.com\//.test((m.location() || {}).url || '') && /status of 403/.test(m.text());
}

function watch(page, label, errors) {
    page.on('console', m => {
        if (m.type() === 'error' && !isUnregisteredGoogleOrigin(m)) errors.push(`${label} ${page.url()}: ${m.text()}`);
    });
    page.on('pageerror', e => errors.push(`${label} ${page.url()}: ${e}`));
}

(async () => {
    const browser = await chromium.launch();
    const errors = [];
    const stamp = Date.now().toString(36);
    const title = `كتاب تجربة الإضافة ${stamp}`;
    const titleEn = `Add-book journey ${stamp}`;

    // ---- 1-4. admin
    const admin = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
    await admin.addCookies([{ name: 'dl_session', value: SID, url: BASE }, { name: 'dl_locale', value: 'en', url: BASE }]);
    const ap = await admin.newPage();
    watch(ap, 'admin', errors);
    const content = async () => (await ap.textContent('.admin-content')) || '';

    // The dashboard's own "add book" entry point.
    await ap.goto(`${BASE}/admin/books`);
    const createLink = ap.locator('a[href$="/admin/books/create"]').first();
    ok(await createLink.isVisible(), 'admin: "new book" link on the books list');
    await Promise.all([ap.waitForNavigation(), createLink.click()]);
    ok(new URL(ap.url()).pathname === '/admin/books/create', `admin: create form opened (${ap.url()})`);

    // 1. Empty submit: validation errors, nothing created.
    await Promise.all([ap.waitForNavigation(), ap.click('.admin-book-form button[type=submit]')]);
    ok(new URL(ap.url()).pathname === '/admin/books/create', 'admin: empty form stays on create');
    ok((await content()).includes('This field is required.'), 'admin: required-field error shown');
    ok(await ap.getAttribute('#f-title', 'aria-invalid') === 'true', 'admin: title marked invalid');

    // 2. Fill the form like a person would.
    await ap.fill('#f-title', title);
    await ap.fill('#f-title_en', titleEn);
    await ap.selectOption('#f-language', 'ar');
    await ap.selectOption('#f-visibility', 'public');
    await ap.fill('#f-publisher', 'دار التجربة');
    await ap.fill('#f-publication_year', '2026');
    await ap.fill('#f-description', 'وصف كتاب أُضيف من لوحة التحكم في اختبار المتصفح.');
    await ap.fill('#f-description_en', 'A book added from the dashboard by the browser test.');
    await ap.locator('input[name="author_ids[]"]').first().check();
    await ap.locator('input[name="category_ids[]"]').first().check();
    await ap.selectOption('#f-rights_status', 'owned');
    await ap.fill('#f-rights_source', 'Owned by the library (browser test).');
    await Promise.all([ap.waitForNavigation(), ap.click('.admin-book-form button[type=submit]')]);
    const m = new URL(ap.url()).pathname.match(/^\/admin\/books\/(\d+)$/);
    ok(!!m, `admin: redirected to the new book (${ap.url()})`);
    ok((await content()).includes('Book created as a draft.'), 'admin: "created as a draft" message');
    const slug = await ap.inputValue('#f-slug');
    ok(/^[a-z0-9-]+$/.test(slug), `admin: slug generated (${slug})`);
    const publishBtn = () => ap.locator('form[action$="/publish"] button');
    ok(await publishBtn().isDisabled(), 'admin: publish disabled before a PDF is ready');

    // Guest cannot see the draft yet.
    const early = await (await browser.newContext()).newPage();
    ok((await early.goto(`${BASE}/books/${slug}`)).status() === 404, 'guest: draft is not public');
    await early.context().close();

    // 3a. Cover.
    await ap.setInputFiles('#f-cover', COVER);
    await Promise.all([ap.waitForNavigation(), ap.click('#cover button[type=submit]')]);
    ok((await content()).includes('Cover saved'), 'admin: cover saved');
    ok(await ap.evaluate(() => { const i = document.querySelector('.admin-cover-preview'); return !!i && i.complete && i.naturalWidth > 0; }), 'admin: cover preview loads');

    // 3b. PDF upload + processing.
    await ap.setInputFiles('#f-pdf', PDF);
    await Promise.all([ap.waitForNavigation(), ap.click('form[action$="/replace-pdf"] button[type=submit]')]);
    ok((await content()).includes('File uploaded as a new version'), 'admin: PDF upload accepted');
    const processBtn = ap.locator('.version form[action$="/process"] button').first();
    ok(await processBtn.isVisible(), 'admin: "process now" button');
    await Promise.all([ap.waitForNavigation({ timeout: 120000 }), processBtn.click()]);
    ok((await content()).includes(`Processed ${PAGES} pages`), `admin: ${PAGES} pages processed`);

    // 4. Publish.
    ok(await publishBtn().isEnabled(), 'admin: publish enabled once the PDF is ready');
    await Promise.all([ap.waitForNavigation(), publishBtn().click()]);
    ok((await content()).includes('Book published.'), 'admin: "Book published." message');
    ok(await ap.locator(`a[href$="/books/${slug}"]`).first().isVisible(), 'admin: "view public page" link');
    if (SHOTS) await ap.screenshot({ path: `${SHOTS}/add-book-admin.png`, fullPage: true });
    await admin.close();

    // ---- 5. guest, Arabic desktop + English phone
    for (const [name, vp, locale] of [['desktop', { width: 1280, height: 900 }, 'ar'], ['mobile', { width: 390, height: 844 }, 'en']]) {
        const ctx = await browser.newContext({ viewport: vp });
        await ctx.addCookies([{ name: 'dl_locale', value: locale, url: BASE }]);
        const page = await ctx.newPage();
        watch(page, `guest/${name}`, errors);

        await page.goto(`${BASE}/books`);
        ok(await page.locator(`a[href$="/books/${slug}"]`).count() > 0, `${name}: new book listed in the catalogue`);

        const res = await page.goto(`${BASE}/books/${slug}`);
        ok(res.status() === 200, `${name}: book page 200 (${res.status()})`);
        const body = (await page.textContent('main')) || '';
        ok(body.includes(locale === 'ar' ? title : titleEn) || body.includes(title), `${name}: title shown`);
        await page.waitForFunction(() => [...document.querySelectorAll('.cover img')].some(i => i.complete && i.naturalWidth > 0), null, { timeout: 15000 })
            .then(() => ok(true, ''), () => ok(false, `${name}: cover image loads`));
        const readLink = page.locator(`a[href$="/read/${slug}"]`).first();
        ok(await readLink.count() > 0, `${name}: "read" link on the book page`);

        await page.goto(`${BASE}/read/${slug}`);
        await page.waitForFunction(() => { const i = document.querySelector('[data-page-img]'); return i && i.complete && i.naturalWidth > 0; }, null, { timeout: 30000 })
            .then(() => ok(true, ''), () => ok(false, `${name}: first page renders in the reader`));
        ok(+(await page.textContent('[data-page-total]')) === +PAGES, `${name}: reader shows ${PAGES} pages`);
        if (SHOTS) await page.screenshot({ path: `${SHOTS}/add-book-reader-${name}.png` });
        await ctx.close();
    }

    errors.forEach(e => failures.push('JS error: ' + e));
    ok(errors.length === 0, `no console/page errors (${errors.length})`);
    await browser.close();
    console.log(`${checks} add-book checks, ${failures.length} failed`);
    failures.forEach(f => console.log('  ✗ ' + f));
    process.exit(failures.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
