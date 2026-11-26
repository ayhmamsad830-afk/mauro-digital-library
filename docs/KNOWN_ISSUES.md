# MAURO — Known issues and accepted exceptions

Issues listed here are understood, accepted by the project owner, and deliberately
**not** hidden from the test suite. A failing check that matches an entry below is
expected; any other failure is a regression.

## KI-1 — `/login`: Google Identity Services inline styles (resolved 2026-11-26)

**Status:** resolved by owner decision on 2026-11-26, replacing the 2026-11-19 decision to accept it.

- Google's sign-in script (`https://accounts.google.com/gsi/client`) injects inline styles at runtime,
  which the strict `style-src 'self' https://accounts.google.com/gsi/style` blocked (6 failing
  browser checks on `/login`).
- Fix: `SecurityHeadersMiddleware::csp()` adds `'unsafe-inline'` to `style-src` **only** on the pages
  that load that script, `/login` and `/register`. `script-src` stays strict everywhere, and every
  other page keeps the strict `style-src` (both asserted in `tests/Security/HardeningTest.php`).
- Trade-off accepted: on those two pages, injected HTML could also carry CSS. MAURO's own markup
  there has no inline styles, and all output is escaped.

## KI-2 — `127.0.0.1` is not an authorised Google origin (development only)

Google sign-in works on `http://localhost:8000` only. Use that URL (not `127.0.0.1`) for manual
Google sign-in tests. Production needs its HTTPS domain added to the OAuth client's
authorised JavaScript origins before launch.

The browser suite serves `127.0.0.1` on random ports, so Google answers 403 and logs
`[GSI_LOGGER]: The given origin is not allowed for the given client ID`. `tests/browser/ui-check.js`
ignores exactly that message (and the 403 from `accounts.google.com`); any other error, including a
CSP violation, still fails the check.
