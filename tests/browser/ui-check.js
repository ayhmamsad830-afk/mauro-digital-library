/*
 * Browser UI checks (Playwright + Chromium).
 *   node tests/browser/ui-check.js http://127.0.0.1:8099 [screenshotDir]
 * Exits 1 on any failure. Run against a server with APP_DEMO_UI=true.
 *
 * Checks, for every page × viewport (mobile 375, tablet 768, desktop 1280):
 *   HTTP 200, no console/page errors, no horizontal scroll, lang/dir set.
 * Plus interactions: mobile drawer, theme persistence, AR⇄EN switch,
 * catalogue filters drawer, and the protected reader (images only, no PDF).
 */
const { chromium } = require('playwright');

const BASE = process.argv[2] || 'http://127.0.0.1:8099';
const SHOTS = process.argv[3] || null;
const failures = [];
let checks = 0;
const ok = (cond, msg) => { checks++; if (!cond) failures.push(msg); };

const PAGES = [
    '/', '/books', '/books?category=history&sort=rating', '/search?q=xyz-no-match', '/books/gardens-of-the-quiet-river',
    '/books/the-patient-machine', '/categories', '/categories/science', '/authors', '/latest', '/popular',
    '/login', '/demo/account', '/demo/admin', '/styleguide', '/privacy', '/read/gardens-of-the-quiet-river', '/does-not-exist',
];
// Basic accessibility audit run in the page: labelled controls, alt text,
// named buttons/links, exactly one <h1>, unique ids, lang attribute.
const A11Y = () => {
    const issues = [];
    const name = el => (el.getAttribute('aria-label') || el.getAttribute('title') || el.textContent || '').trim()
        || (el.getAttribute('aria-labelledby') || '').split(/\s+/).map(id => document.getElementById(id)?.textContent || '').join('').trim()
        || [...el.querySelectorAll('img[alt]')].map(i => i.alt).join('').trim();
    const visible = el => !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length);
    document.querySelectorAll('input:not([type=hidden]), select, textarea').forEach(el => {
        const labelled = (el.id && document.querySelector(`label[for="${CSS.escape(el.id)}"]`)) || el.closest('label') || el.getAttribute('aria-label') || el.getAttribute('aria-labelledby');
        if (!labelled) issues.push(`unlabelled ${el.tagName.toLowerCase()}[name=${el.name}]`);
    });
    document.querySelectorAll('img').forEach(el => { if (!el.hasAttribute('alt')) issues.push(`img without alt ${el.src.slice(-40)}`); });
    document.querySelectorAll('button, a[href]').forEach(el => { if (visible(el) && !name(el)) issues.push(`unnamed ${el.tagName.toLowerCase()} ${el.outerHTML.slice(0, 80)}`); });
    const h1 = document.querySelectorAll('h1').length;
    if (h1 !== 1) issues.push(`${h1} h1 elements`);
    const ids = {};
    document.querySelectorAll('[id]').forEach(el => { ids[el.id] = (ids[el.id] || 0) + 1; });
    Object.entries(ids).filter(([, n]) => n > 1).forEach(([id]) => issues.push(`duplicate id ${id}`));
    if (!document.documentElement.lang) issues.push('missing lang');
    return issues;
};

const VIEWPORTS = { mobile: { width: 375, height: 760 }, tablet: { width: 768, height: 1000 }, desktop: { width: 1280, height: 860 } };

/**
 * Google answers 403 + "[GSI_LOGGER]: The given origin is not allowed" because the
 * suite serves 127.0.0.1 on a random port, which is not an authorised JavaScript
 * origin for the client ID (docs/KNOWN_ISSUES.md KI-2). That is environmental, so
 * only that exact message from accounts.google.com is ignored; CSP violations and
 * every other error still fail the check.
 */
function isUnregisteredGoogleOrigin(m) {
    if (/^\[GSI_LOGGER\]: The given origin is not allowed for the given client ID\.?$/.test(m.text())) return true;
    const fromGoogle = /^https:\/\/accounts\.google\.com\//.test((m.location() || {}).url || '');
    return fromGoogle && /status of 403/.test(m.text());
}

async function newPage(browser, vp, cookies = []) {
    const ctx = await browser.newContext({ viewport: vp });
    if (cookies.length) await ctx.addCookies(cookies.map(c => ({ ...c, url: BASE })));
    const page = await ctx.newPage();
    page._errors = [];
    page.on('console', m => {
        if (m.type() !== 'error' || /status of 404/.test(m.text()) || isUnregisteredGoogleOrigin(m)) return;
        page._errors.push(m.text());
    });
    page.on('pageerror', e => page._errors.push(String(e)));
    return { ctx, page };
}

(async () => {
    const browser = await chromium.launch();

    // 1. Every page × viewport × locale
    for (const locale of ['ar', 'en']) {
        for (const [vpName, vp] of Object.entries(VIEWPORTS)) {
            const { ctx, page } = await newPage(browser, vp, [{ name: 'dl_locale', value: locale }]);
            for (const path of PAGES) {
                const res = await page.goto(BASE + path, { waitUntil: 'load' });
                const expected = path === '/does-not-exist' ? 404 : 200;
                ok(res.status() === expected, `${locale}/${vpName} ${path}: status ${res.status()}`);
                const info = await page.evaluate(() => ({
                    overflow: document.documentElement.scrollWidth - window.innerWidth,
                    lang: document.documentElement.lang, dir: document.documentElement.dir,
                }));
                ok(info.overflow <= 1, `${locale}/${vpName} ${path}: horizontal overflow ${info.overflow}px`);
                ok(info.lang === locale && info.dir === (locale === 'ar' ? 'rtl' : 'ltr'), `${locale}/${vpName} ${path}: lang/dir ${info.lang}/${info.dir}`);
                const issues = await page.evaluate(A11Y);
                ok(issues.length === 0, `${locale}/${vpName} ${path}: a11y ${issues.join(' | ')}`);
                ok(page._errors.length === 0, `${locale}/${vpName} ${path}: JS errors ${page._errors.join(' | ')}`);
                page._errors = [];
                if (SHOTS && ['/', '/books', '/books/gardens-of-the-quiet-river', '/login', '/demo/account', '/demo/admin', '/read/gardens-of-the-quiet-river', '/styleguide'].includes(path) && vpName !== 'tablet') {
                    const name = `${locale}-${vpName}-${(path.replace(/[/?=&]+/g, '_').replace(/^_|_$/g, '') || 'home')}.png`;
                    await page.waitForTimeout(path.startsWith('/read') ? 600 : 50);
                    await page.screenshot({ path: `${SHOTS}/${name}`, fullPage: !path.startsWith('/read') && !path.startsWith('/demo/admin') });
                }
            }
            await ctx.close();
        }
    }

    // 2. Mobile drawer navigation
    {
        const { ctx, page } = await newPage(browser, VIEWPORTS.mobile);
        await page.goto(BASE + '/');
        ok(await page.isVisible('.menu-toggle'), 'mobile: menu button visible');
        ok(!(await page.isVisible('.site-nav')), 'mobile: desktop nav hidden');
        await page.click('.menu-toggle');
        ok(await page.isVisible('#site-drawer .drawer__panel'), 'mobile: drawer opens');
        ok((await page.getAttribute('.menu-toggle', 'aria-expanded')) === 'true', 'mobile: aria-expanded=true');
        await page.keyboard.press('Escape');
        ok(!(await page.isVisible('#site-drawer .drawer__panel')), 'mobile: Escape closes drawer');
        await page.click('.menu-toggle');
        await page.click('#site-drawer .drawer__link[href="/books"]');
        await page.waitForURL(BASE + '/books');
        ok(true, 'mobile: drawer link navigates');
        // filters drawer
        await page.click('.toolbar__filter-btn');
        ok(await page.isVisible('#filters-drawer .drawer__panel'), 'mobile: filters drawer opens');
        await page.click('#filters-drawer .filters__close');
        ok(!(await page.isVisible('#filters-drawer .drawer__panel')), 'mobile: filters drawer closes');
        await ctx.close();
    }

    // 3. Theme toggle persists across reloads (cookie + localStorage)
    {
        const { ctx, page } = await newPage(browser, VIEWPORTS.desktop);
        await page.goto(BASE + '/');
        const before = await page.evaluate(() => document.documentElement.getAttribute('data-theme'));
        await page.click('.site-tools [data-theme-toggle]');
        const after = await page.evaluate(() => document.documentElement.getAttribute('data-theme'));
        ok(after && after !== before, `theme: toggled (${before} → ${after})`);
        await page.reload();
        const persisted = await page.evaluate(() => document.documentElement.getAttribute('data-theme'));
        ok(persisted === after, `theme: persisted after reload (${persisted})`);
        const bg = await page.evaluate(() => getComputedStyle(document.body).backgroundColor);
        // Design baseline (intentional change, approved 2026-11-19): Vintage Paper theme from
        // commit 0a1ac0a (public/assets/css/app.css) — parchment #ead8b0 (light) and aged
        // dark paper #1b1712 (dark). Replaces the retired Pearl Cosmic #f8f8fc / navy #060a17.
        ok(after === 'dark' ? bg === 'rgb(27, 23, 18)' : bg === 'rgb(234, 216, 176)', `theme: body background matches Vintage Paper (${bg})`);
        await ctx.close();
    }

    // 4. Language switch keeps the page and flips direction
    {
        const { ctx, page } = await newPage(browser, VIEWPORTS.desktop);
        await page.goto(BASE + '/books?sort=popular');
        await page.click('.site-tools form[action="/locale"] button');
        await page.waitForLoadState('load');
        const st = await page.evaluate(() => ({ dir: document.documentElement.dir, url: location.pathname + location.search }));
        ok(st.dir === 'ltr' && st.url === '/books?sort=popular', `lang switch: ${JSON.stringify(st)}`);
        await ctx.close();
    }

    // 5. Protected reader: images only, navigation, deterrence
    for (const [vpName, vp] of [['desktop', VIEWPORTS.desktop], ['mobile', VIEWPORTS.mobile]]) {
        const { ctx, page } = await newPage(browser, vp);
        const requests = [];
        page.on('request', r => requests.push(r.url()));
        await page.goto(BASE + '/read/the-patient-machine');
        await page.waitForFunction(() => { const i = document.querySelector('[data-page-img]'); return i && i.complete && i.naturalWidth > 0; });
        ok(true, `reader/${vpName}: first page image rendered`);
        await page.click('[data-action="next"]');
        await page.waitForFunction(() => document.querySelector('[data-page-input]').value === '2');
        ok((await page.evaluate(() => location.hash)) === '#page=2', `reader/${vpName}: hash updated`);
        await page.waitForTimeout(800);
        const saved = await page.evaluate(() => JSON.parse(localStorage.getItem('dl_progress:the-patient-machine') || 'null'));
        ok(saved && saved.page === 2 && saved.v === 'demo-1', `reader/${vpName}: guest progress saved ${JSON.stringify(saved)}`);
        const prevented = await page.evaluate(() => {
            const ev = new MouseEvent('contextmenu', { bubbles: true, cancelable: true });
            return !document.querySelector('[data-stage]').dispatchEvent(ev);
        });
        ok(prevented, `reader/${vpName}: context menu blocked in reader`);
        const userSelect = await page.evaluate(() => getComputedStyle(document.querySelector('[data-stage]')).userSelect);
        ok(userSelect === 'none', `reader/${vpName}: user-select none`);
        if (vpName === 'desktop') {
            await page.click('[data-action="zoom-in"]');
            ok((await page.textContent('[data-zoom-label]')).trim() === '125%', 'reader: zoom in');
            ok(await page.isVisible('[data-thumbs]'), 'reader: thumbnails open on desktop');
            await page.click('[data-goto-page="5"]');
            await page.waitForFunction(() => document.querySelector('[data-page-input]').value === '5');
            ok(true, 'reader: thumbnail navigation');
            await page.reload();
            await page.waitForFunction(() => document.querySelector('[data-page-input]').value === '5');
            ok(true, 'reader: position restored after reload');
            await page.emulateMedia({ media: 'print' });
            ok(!(await page.isVisible('.reader')), 'reader: hidden in print media');
            await page.emulateMedia({ media: 'screen' });
        }
        const bad = requests.filter(u => /\.pdf(\?|$)|pdf\.js|pdfjs/i.test(u));
        ok(bad.length === 0, `reader/${vpName}: no PDF requests (${bad.join(', ')})`);
        const html = await page.content();
        ok(!/\.pdf\b/i.test(html), `reader/${vpName}: no .pdf reference in markup`);
        ok(page._errors.length === 0, `reader/${vpName}: JS errors ${page._errors.join(' | ')}`);
        await ctx.close();
    }

    // 6. Atmosphere: decorative only, never hides content, honours reduced motion.
    // Design baseline (owner decision 2026-11-19): Vintage Paper everywhere — the Cosmic sky,
    // stars and cursor trail are gone; the page shows the paper grain/stain textures instead.
    {
        const { ctx, page } = await newPage(browser, VIEWPORTS.desktop);
        await page.goto(BASE + '/');
        const sky = await page.evaluate(() => ({
            cosmos: !!document.querySelector('.cosmos'),
            stars: document.querySelectorAll('.star').length,
            trail: document.body.hasAttribute('data-cursor-trail'),
            paper: /paper-(light|dark)\.webp/.test(getComputedStyle(document.body).backgroundImage),
        }));
        ok(!sky.cosmos && sky.stars === 0 && !sky.trail && sky.paper, `vintage paper: no Cosmic sky/stars/trail, paper texture on the page (${JSON.stringify(sky)})`);
        for (let i = 0; i < 14; i++) { await page.mouse.wheel(0, 600); await page.waitForTimeout(120); }
        await page.waitForTimeout(1200);
        const hidden = await page.evaluate(() => [...document.querySelectorAll('.reveal')].filter(e => getComputedStyle(e).opacity < 0.99).length);
        ok(hidden === 0, `effects: all scroll-reveal content visible after scrolling (${hidden} hidden)`);
        ok(page._errors.length === 0, `effects: JS errors ${page._errors.join(' | ')}`);
        await ctx.close();

        const rm = await browser.newContext({ viewport: VIEWPORTS.desktop, reducedMotion: 'reduce' });
        const p2 = await rm.newPage();
        await p2.goto(BASE + '/');
        const still = await p2.evaluate(() => ({
            stars: document.querySelectorAll('.star').length,
            reveal: document.querySelectorAll('.reveal').length,
            trail: !!document.querySelector('.cursor-trail'),
        }));
        ok(still.stars === 0 && still.reveal === 0 && !still.trail, `effects: reduced motion disables decorative effects (${JSON.stringify(still)})`);
        await rm.close();
    }

    // 7. Reader background shield: hidden tab obscures the page, return restores it (AR + EN, reduced motion)
    for (const [lang, reduce] of [['ar', false], ['en', true]]) {
        const ctx = await browser.newContext({ viewport: VIEWPORTS.desktop, reducedMotion: reduce ? 'reduce' : 'no-preference' });
        await ctx.addCookies([{ name: 'dl_locale', value: lang, url: BASE }]);
        const page = await ctx.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(String(e)));
        await page.goto(BASE + '/read/gardens-of-the-quiet-river');
        await page.waitForSelector('[data-page-img]:not(.is-loading)');
        await page.click('[data-action="next"]');
        await page.waitForTimeout(400);
        const setHidden = hidden => page.evaluate(h => {
            Object.defineProperty(document, 'hidden', { value: h, configurable: true });
            Object.defineProperty(document, 'visibilityState', { value: h ? 'hidden' : 'visible', configurable: true });
            document.dispatchEvent(new Event('visibilitychange'));
        }, hidden);
        await setHidden(true);
        const hidden = await page.evaluate(() => ({
            shielded: document.querySelector('[data-reader]').classList.contains('is-shielded'),
            notice: !document.querySelector('[data-shield]').hidden,
            text: document.querySelector('.reader-shield__title').textContent.trim(),
            filter: getComputedStyle(document.querySelector('[data-stage]')).filter,
        }));
        ok(hidden.shielded && hidden.notice && /blur/.test(hidden.filter), `shield/${lang}: page obscured when hidden ${JSON.stringify(hidden)}`);
        ok(lang === 'ar' ? /[؀-ۿ]/.test(hidden.text) : hidden.text === 'Reading paused', `shield/${lang}: notice in the page language (${hidden.text})`);
        await setHidden(false);
        const back = await page.evaluate(() => ({
            shielded: document.querySelector('[data-reader]').classList.contains('is-shielded'),
            page: document.querySelector('[data-page-input]').value,
        }));
        ok(!back.shielded && back.page === '2', `shield/${lang}: restored on return, still on page 2 ${JSON.stringify(back)}`);
        // Focus loss (another window): notice appears; one click resumes reading.
        await page.evaluate(() => { document.hasFocus = () => false; window.dispatchEvent(new Event('blur')); });
        await page.waitForTimeout(500);
        const blurred = await page.evaluate(() => document.querySelector('[data-reader]').classList.contains('is-shielded'));
        await page.evaluate(() => { document.hasFocus = () => true; });
        await page.click('[data-action="unshield"]');
        const resumed = await page.evaluate(() => document.querySelector('[data-reader]').classList.contains('is-shielded'));
        ok(blurred && !resumed, `shield/${lang}: focus loss shields, one click resumes (${blurred} → ${resumed})`);
        ok(errors.length === 0, `shield/${lang}: JS errors ${errors.join(' | ')}`);
        await ctx.close();
    }

    await browser.close();
    console.log(`${checks} browser checks, ${failures.length} failed`);
    failures.forEach(f => console.log('  ✗ ' + f));
    process.exit(failures.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
