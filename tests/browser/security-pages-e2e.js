/*
 * Two-step verification + editable site pages in a real browser (Playwright/Chromium):
 *   node tests/browser/security-pages-e2e.js <baseUrl> <adminSessionId> <secondAdminSessionId> [shotsDir]
 *
 *  1. Admin → Security: QR code is drawn (SVG data: image under the strict CSP), the setup key is
 *     readable; a code computed from it (RFC 6238, here in Node) turns 2FA on; 8 recovery codes show.
 *  2. Another session of the same admin is locked on /admin/2fa until a recovery code is entered.
 *  3. Admin → Pages: edit Privacy (EN), save; a guest sees the new text, headings and list, escaped.
 *     Restore the default text, then turn 2FA off again (leaves the harness as it found it).
 * Any console/page error fails the run.
 */
const crypto = require('crypto');
const { chromium } = require('playwright');
const [, , BASE, SID, SID2, SHOTS] = process.argv;
const failures = [];
let checks = 0;
const ok = (c, m) => { checks++; if (!c) failures.push(m); };

function totp(secretB32, offset = 0) {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    let bits = '';
    for (const ch of secretB32.replace(/\s+/g, '').toUpperCase()) bits += alphabet.indexOf(ch).toString(2).padStart(5, '0');
    const key = Buffer.from(bits.match(/.{8}/g).map(b => parseInt(b, 2)));
    const step = Math.floor(Date.now() / 1000 / 30) + offset;
    const msg = Buffer.alloc(8);
    msg.writeBigUInt64BE(BigInt(step));
    const h = crypto.createHmac('sha1', key).update(msg).digest();
    const o = h[19] & 0x0f;
    const bin = ((h[o] & 0x7f) << 24) | (h[o + 1] << 16) | (h[o + 2] << 8) | h[o + 3];
    return String(bin % 1e6).padStart(6, '0');
}

function isUnregisteredGoogleOrigin(m) {
    if (/^\[GSI_LOGGER\]: The given origin is not allowed for the given client ID\.?$/.test(m.text())) return true;
    return /^https:\/\/accounts\.google\.com\//.test((m.location() || {}).url || '') && /status of 403/.test(m.text());
}

async function adminPage(browser, sid, errors, label) {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 1000 } });
    await ctx.addCookies([{ name: 'dl_session', value: sid, url: BASE }, { name: 'dl_locale', value: 'en', url: BASE }]);
    const page = await ctx.newPage();
    // A wrong code on /admin/2fa is answered 422 on purpose (Chrome logs it); nothing else is excused.
    const expected422 = m => /status of 422/.test(m.text()) && new URL(page.url()).pathname === '/admin/2fa';
    page.on('console', m => { if (m.type() === 'error' && !isUnregisteredGoogleOrigin(m) && !expected422(m)) errors.push(`${label} ${page.url()}: ${m.text()}`); });
    page.on('pageerror', e => errors.push(`${label} ${page.url()}: ${e}`));
    return { ctx, page };
}

(async () => {
    const browser = await chromium.launch();
    const errors = [];

    // ---- 1. turn 2FA on
    const { ctx, page } = await adminPage(browser, SID, errors, 'admin');
    await page.goto(`${BASE}/admin`);
    const navLink = page.locator('a[href$="/admin/security"]').first();
    ok(await navLink.count() > 0, 'nav: Security link');
    await Promise.all([page.waitForNavigation(), navLink.click()]);
    ok(new URL(page.url()).pathname === '/admin/security', 'security page opened from the nav');
    const qr = page.locator('.twofa-qr img');
    const box = await qr.boundingBox();
    ok(!!box && box.width >= 150 && box.height >= 150, `QR code drawn (${box ? Math.round(box.width) + 'px' : 'missing'})`);
    ok(await qr.evaluate(i => i.complete && i.naturalWidth > 0 && i.src.startsWith('data:image/svg+xml;base64,')), 'QR image decoded by the browser (CSP allows it)');
    ok((await qr.getAttribute('alt')).length > 10, 'QR has a text alternative');
    const secret = (await page.textContent('[data-testid="twofa-secret"]')).trim();
    ok(/^[A-Z2-7 ]{32,40}$/.test(secret), `setup key readable (${secret.length} chars)`);
    if (SHOTS) await page.screenshot({ path: `${SHOTS}/twofa-setup.png`, fullPage: true });

    await page.fill('#enable-code', '000000' === totp(secret) ? '111111' : '000000');
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/2fa/enable"] button[type=submit]')]);
    ok((await page.textContent('.admin-content')).includes('does not match'), 'wrong first code refused');

    await page.fill('#enable-code', totp(secret));
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/2fa/enable"] button[type=submit]')]);
    ok((await page.textContent('.admin-content')).includes('Two-step verification is on'), '2FA turned on');
    const recovery = await page.$$eval('.twofa-recovery__list code', els => els.map(e => e.textContent.trim()));
    ok(recovery.length === 8, `8 recovery codes shown (${recovery.length})`);
    if (SHOTS) await page.screenshot({ path: `${SHOTS}/twofa-recovery.png`, fullPage: true });
    await page.reload();
    ok(await page.locator('.twofa-recovery__list').count() === 0, 'recovery codes shown only once');

    // ---- 2. a second session is locked until a code
    const second = await adminPage(browser, SID2, errors, 'admin2');
    await second.page.goto(`${BASE}/admin/books`);
    ok(new URL(second.page.url()).pathname === '/admin/2fa', `other session sent to the challenge (${second.page.url()})`);
    ok(await second.page.getAttribute('#twofa-code', 'autocomplete') === 'one-time-code', 'code field uses one-time-code autofill');
    if (SHOTS) await second.page.screenshot({ path: `${SHOTS}/twofa-challenge.png` });
    await second.page.fill('#twofa-code', 'zzzzz-zzzzz');
    await Promise.all([second.page.waitForNavigation(), second.page.click('form[action$="/admin/2fa"] button[type=submit]')]);
    ok((await second.page.textContent('main')).includes('not valid'), 'wrong code refused');
    await second.page.fill('#twofa-code', recovery[0]);
    await Promise.all([second.page.waitForNavigation(), second.page.click('form[action$="/admin/2fa"] button[type=submit]')]);
    ok(new URL(second.page.url()).pathname === '/admin/books', `recovery code opens the requested page (${second.page.url()})`);
    ok((await second.page.textContent('.admin-content')).includes('Recovery codes left: 7'), 'remaining recovery codes announced');
    await second.ctx.close();

    // ---- 3. edit a site page
    await page.goto(`${BASE}/admin/pages`);
    ok(await page.locator('a[href$="/admin/pages/privacy"]').count() > 0, 'pages list links Privacy');
    await Promise.all([page.waitForNavigation(), page.locator('a[href$="/admin/pages/privacy"]').first().click()]);
    ok((await page.inputValue('#p-body-en')).includes('## '), 'form prefilled with the current text');
    await page.fill('#p-title-en', 'Our privacy promise');
    await page.fill('#p-body-en', 'We keep very little.\n\n## What we store\n- Your reading position\n- Your favourites\n\n<img src=x onerror=alert(1)>');
    await Promise.all([page.waitForNavigation(), page.click('.site-pages-form button[type=submit]')]);
    ok((await page.textContent('.admin-content')).includes('Page saved'), 'page saved');

    const guest = await browser.newContext({ viewport: { width: 390, height: 844 } });
    await guest.addCookies([{ name: 'dl_locale', value: 'en', url: BASE }]);
    const gp = await guest.newPage();
    gp.on('console', m => { if (m.type() === 'error') errors.push(`guest ${gp.url()}: ${m.text()}`); });
    gp.on('pageerror', e => errors.push(`guest ${gp.url()}: ${e}`));
    gp.on('dialog', d => { errors.push('dialog opened: ' + d.message()); d.dismiss(); });
    await gp.goto(`${BASE}/privacy`);
    ok((await gp.textContent('h1')).includes('Our privacy promise'), 'guest sees the new title');
    ok(await gp.locator('.site-page h2', { hasText: 'What we store' }).count() === 1, 'heading rendered');
    ok(await gp.locator('.site-page li').count() === 2, 'list rendered');
    ok(await gp.locator('.site-page img').count() === 0, 'HTML in the text is not rendered');
    ok((await gp.textContent('.site-page')).includes('<img src=x onerror=alert(1)>'), 'HTML shown as plain text');
    const overflow = await gp.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    ok(!overflow, 'no horizontal scroll on a phone');
    if (SHOTS) await gp.screenshot({ path: `${SHOTS}/site-page-custom.png`, fullPage: true });

    await page.goto(`${BASE}/admin/pages/privacy`);
    await Promise.all([page.waitForNavigation(), page.click('.site-pages-reset button[type=submit]')]);
    ok((await page.textContent('.admin-content')).includes('default text is restored'), 'default text restored');
    await gp.goto(`${BASE}/privacy`);
    ok(!(await gp.textContent('h1')).includes('Our privacy promise'), 'guest sees the default again');
    await guest.close();

    // ---- turn 2FA off again (Google-only fixture admin: code only)
    await page.goto(`${BASE}/admin/security`);
    if (await page.locator('#off-password').count()) ok(false, 'fixture admin unexpectedly has a password');
    await page.fill('#off-code', totp(secret, 1));
    await Promise.all([page.waitForNavigation(), page.click('form[action$="/2fa/disable"] button[type=submit]')]);
    ok((await page.textContent('.admin-content')).includes('Two-step verification is off'), '2FA turned off');
    await ctx.close();

    errors.forEach(e => failures.push('JS error: ' + e));
    ok(errors.length === 0, `no console/page errors (${errors.length})`);
    await browser.close();
    console.log(`${checks} security/pages checks, ${failures.length} failed`);
    failures.forEach(f => console.log('  ✗ ' + f));
    process.exit(failures.length ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
