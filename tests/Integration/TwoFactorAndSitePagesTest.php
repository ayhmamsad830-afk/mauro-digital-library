<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Config;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Kernel;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Repositories\LibraryRepositoryFactory;
use App\Repositories\MySqlLibraryRepository;
use App\Services\AdminPasswordAuth;
use App\Services\TwoFactorAuth;
use Tests\Support\LibraryFixtures;
use Tests\Support\TestDatabase;
use Tests\TestCase;

/**
 * Two-step verification and editable site pages through the real Kernel (router, CSRF/Origin,
 * auth + admin middleware, controllers, views) on the SQLite harness.
 */
final class TwoFactorAndSitePagesTest extends TestCase
{
    private const PASSWORD = 'a long private passphrase 9';
    private array $ids = [];
    private mixed $demo;
    private mixed $key;
    private int $adminId = 0;

    public function setUp(): void
    {
        TestDatabase::sqlite();
        $this->ids = LibraryFixtures::load();
        $this->demo = Config::get('ui.demo');
        $this->key = Config::get('app.key');
        Config::set('ui.demo', false);
        Config::set('app.key', 'base64:' . base64_encode(random_bytes(32)));
        LibraryRepositoryFactory::set(new MySqlLibraryRepository(static fn () => LibraryFixtures::NOW));
        $_SESSION = [];
        $this->adminId = AdminPasswordAuth::createAdmin('Owner', 'owner.admin', self::PASSWORD);
        Database::query('UPDATE users SET password_must_change = 0 WHERE id = :id', ['id' => $this->adminId]);
    }

    public function tearDown(): void
    {
        Config::set('ui.demo', $this->demo);
        Config::set('app.key', $this->key);
        Kernel::resetRouter();
        $_SESSION = [];
        TestDatabase::release();
    }

    private function send(string $method, string $uri, array $post = [], string $locale = 'en', bool $withToken = true): Response
    {
        if ($method !== 'GET' && $withToken) {
            $post['_token'] = Csrf::token();
        }
        Session::resetForNextRequest();
        $parts = parse_url($uri);
        parse_str($parts['query'] ?? '', $query);
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $uri, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'localhost'];
        return (new Kernel())->handle(new Request($query, $post, $server, ['dl_locale' => $locale]));
    }

    private function signIn(): void
    {
        $r = $this->send('POST', '/admin/login', ['username' => 'owner.admin', 'password' => self::PASSWORD, 'redirect' => '/admin/books']);
        $this->assertSame(303, $r->status(), 'password accepted');
    }

    private function signOut(): void
    {
        $this->send('POST', '/logout');
        $_SESSION = [];
    }

    private function code(string $secret, int $offset = 0): string
    {
        return TwoFactorAuth::codeAt($secret, TwoFactorAuth::currentStep() + $offset);
    }

    /** Turn 2FA on through the pages; returns [secret, recovery codes]. */
    private function enable(): array
    {
        $this->signIn();
        $page = $this->send('GET', '/admin/security');
        $this->assertSame(200, $page->status());
        $this->assertSame('private, no-store', $page->getHeader('Cache-Control'));
        $this->assertTrue((bool) preg_match('/<img src="data:image\/svg\+xml;base64,([A-Za-z0-9+\/=]+)"/', $page->body(), $qr), 'QR code shown');
        $this->assertContains('<svg', (string) base64_decode($qr[1]), 'QR image is an SVG');
        $this->assertTrue((bool) preg_match('/data-testid="twofa-secret">([A-Z2-7 ]+)</', $page->body(), $m), 'setup key shown');
        $secret = str_replace(' ', '', $m[1]);
        $this->assertSame(32, strlen($secret));
        $this->assertSame($secret, str_replace(' ', '', preg_match('/data-testid="twofa-secret">([A-Z2-7 ]+)</', $this->send('GET', '/admin/security')->body(), $m2) ? $m2[1] : ''), 'same pending secret on reload');

        $bad = $this->send('POST', '/admin/security/2fa/enable', ['code' => '000000' === $this->code($secret) ? '111111' : '000000']);
        $this->assertSame(303, $bad->status());
        $this->assertFalse(TwoFactorAuth::enabledFor($this->adminId), 'wrong first code: still off');
        $this->assertContains('does not match', $this->send('GET', '/admin/security')->body());

        $ok = $this->send('POST', '/admin/security/2fa/enable', ['code' => $this->code($secret)]);
        $this->assertSame(303, $ok->status());
        $this->assertTrue(TwoFactorAuth::enabledFor($this->adminId));
        $shown = $this->send('GET', '/admin/security')->body();
        preg_match_all('/<code>([a-z2-9]{5}-[a-z2-9]{5})<\/code>/', $shown, $rc);
        $this->assertSame(TwoFactorAuth::RECOVERY_CODES, count($rc[1]), 'recovery codes shown once');
        $this->assertNotContains($rc[1][0], $this->send('GET', '/admin/security')->body(), '… and only once');
        return [$secret, $rc[1]];
    }

    public function testSetupStoresOnlyEncryptedSecretAndHashedRecoveryCodes(): void
    {
        [$secret, $codes] = $this->enable();
        $row = Database::first('SELECT * FROM users WHERE id = :id', ['id' => $this->adminId]);
        $this->assertNotContains($secret, json_encode($row), 'no plaintext secret in the row');
        $this->assertTrue(str_starts_with((string) $row['totp_secret'], 'v1:'));
        foreach ($codes as $c) {
            $this->assertNotContains($c, (string) $row['totp_recovery_codes'], 'recovery codes are hashed');
        }
        $this->assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM admin_activity_logs WHERE action = 'twofa.enabled' AND admin_id = :id", ['id' => $this->adminId]));
        $this->assertContains(TwoFactorAuth::RECOVERY_CODES . '', $this->send('GET', '/admin/security')->body(), 'unused count shown');
    }

    public function testEverySignInMustPassTheCodeAndCodesCannotBeReused(): void
    {
        [$secret] = $this->enable();
        $this->signOut();
        $this->signIn();

        $r = $this->send('GET', '/admin/books');
        $this->assertSame('/admin/2fa?redirect=%2Fadmin%2Fbooks', $r->getHeader('Location'), 'admin pages locked until the code');
        foreach (['/admin', '/admin/settings', '/admin/security', '/admin/password'] as $path) {
            $this->assertTrue(str_starts_with((string) $this->send('GET', $path)->getHeader('Location'), '/admin/2fa'), "$path locked");
        }
        $this->assertSame(200, $this->send('GET', '/admin/2fa?redirect=%2Fadmin%2Fbooks')->status());

        $wrong = $this->send('POST', '/admin/2fa', ['code' => '12345x', 'redirect' => '/admin/books']);
        $this->assertSame(422, $wrong->status());
        $this->assertContains('not valid', $wrong->body());

        // The step used to turn 2FA on is spent: the same code is refused (replay), the next one works.
        $replay = $this->send('POST', '/admin/2fa', ['code' => $this->code($secret), 'redirect' => '/admin/books']);
        $this->assertSame(422, $replay->status(), 'a code already used is refused');
        $next = $this->send('POST', '/admin/2fa', ['code' => $this->code($secret, 1), 'redirect' => '/admin/books']);
        $this->assertSame(303, $next->status());
        $this->assertSame('/admin/books', $next->getHeader('Location'));
        $this->assertSame(200, $this->send('GET', '/admin/books')->status(), 'unlocked for this session');
        $this->assertSame('/admin', $this->send('GET', '/admin/2fa')->getHeader('Location'), 'challenge skipped once passed');

        // Open redirect / loop protection on the target.
        $this->signOut();
        $this->signIn();
        $evil = $this->send('POST', '/admin/2fa', ['code' => 'xxxxx-yyyyy', 'redirect' => 'https://evil.example/']);
        $this->assertSame(422, $evil->status());
    }

    public function testAnySignInMethodIsChallengedNotOnlyPasswords(): void
    {
        $this->enable();
        $this->signOut();
        // What the Google sign-in flow does after verifying the token.
        Session::resetForNextRequest();
        \App\Services\Auth::login($this->adminId);
        $this->assertTrue(str_starts_with((string) $this->send('GET', '/admin')->getHeader('Location'), '/admin/2fa'), 'Google-style session is challenged too');
    }

    public function testRecoveryCodeWorksExactlyOnce(): void
    {
        [, $codes] = $this->enable();
        $this->signOut();
        $this->signIn();
        $use = $this->send('POST', '/admin/2fa', ['code' => strtoupper(str_replace('-', ' ', $codes[2])), 'redirect' => '/admin']);
        $this->assertSame(303, $use->status(), 'recovery code accepted (case/spacing tolerant)');
        $this->assertContains('Recovery codes left: ' . (TwoFactorAuth::RECOVERY_CODES - 1), $this->send('GET', '/admin')->body());
        $this->assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM admin_activity_logs WHERE action = 'twofa.recovery_used'"));

        $this->signOut();
        $this->signIn();
        $this->assertSame(422, $this->send('POST', '/admin/2fa', ['code' => $codes[2], 'redirect' => '/admin'])->status(), 'a used recovery code is refused');
        $this->assertSame(303, $this->send('POST', '/admin/2fa', ['code' => $codes[3], 'redirect' => '/admin'])->status());
    }

    public function testCodeAttemptsAreRateLimited(): void
    {
        [$secret] = $this->enable();
        $this->signOut();
        $this->signIn();
        $statuses = [];
        for ($i = 0; $i < 6; $i++) {
            $statuses[] = $this->send('POST', '/admin/2fa', ['code' => 'bad-code-' . $i, 'redirect' => '/admin'])->status();
        }
        $this->assertSame(429, end($statuses), 'blocked after repeated wrong codes');
        $blocked = $this->send('POST', '/admin/2fa', ['code' => $this->code($secret, 1), 'redirect' => '/admin']);
        $this->assertSame(429, $blocked->status(), 'even a right code waits for the window');
        $this->assertTrue((int) Database::scalar("SELECT COUNT(*) FROM admin_activity_logs WHERE action = 'twofa.failed'") >= 5);
    }

    public function testDisableNeedsPasswordAndCodeAndCsrf(): void
    {
        [$secret] = $this->enable();
        $this->assertSame(419, $this->send('POST', '/admin/security/2fa/disable', ['password' => self::PASSWORD, 'code' => $this->code($secret, 1)], 'en', false)->status());
        $this->send('POST', '/admin/security/2fa/disable', ['password' => 'wrong password here', 'code' => $this->code($secret, 1)]);
        $this->assertTrue(TwoFactorAuth::enabledFor($this->adminId), 'wrong password: still on');
        $this->assertContains('password is not correct', $this->send('GET', '/admin/security')->body());
        $this->send('POST', '/admin/security/2fa/disable', ['password' => self::PASSWORD, 'code' => $this->code($secret, 1)]);
        $this->assertFalse(TwoFactorAuth::enabledFor($this->adminId), 'off');
        $this->assertSame(null, Database::scalar('SELECT totp_secret FROM users WHERE id = :id', ['id' => $this->adminId]), 'secret wiped');
        $this->signOut();
        $this->signIn();
        $this->assertSame(200, $this->send('GET', '/admin/books')->status(), 'no challenge once off');
    }

    public function testMembersAndGuestsCannotReachSecurityOrPages(): void
    {
        foreach (['/admin/security', '/admin/pages', '/admin/pages/privacy', '/admin/2fa'] as $path) {
            $this->assertTrue(in_array($this->send('GET', $path)->status(), [302, 303], true), "guest redirected from $path");
        }
        $_SESSION['user_id'] = (int) $this->ids['u_member'];
        foreach (['/admin/security', '/admin/pages'] as $path) {
            $this->assertSame(403, $this->send('GET', $path)->status(), "member forbidden on $path");
        }
        $this->assertSame(403, $this->send('POST', '/admin/pages/privacy', ['title_ar' => 'x', 'body_ar' => 'x', 'title_en' => 'x', 'body_en' => 'x'])->status());
    }

    public function testOwnerEditsPagesAndVisitorsSeeEscapedText(): void
    {
        $this->signIn();
        $list = $this->send('GET', '/admin/pages');
        $this->assertSame(200, $list->status());
        foreach (['/admin/pages/about', '/admin/pages/privacy', '/admin/pages/terms', '/admin/pages/copyright'] as $href) {
            $this->assertContains($href, $list->body());
        }
        $this->assertSame(404, $this->send('GET', '/admin/pages/contact')->status(), 'only the four pages');

        $form = $this->send('GET', '/admin/pages/privacy');
        $this->assertContains('## Reading without an account', $form->body(), 'form prefilled with the built-in text');
        $this->assertContains('Default text', $form->body());

        // Before: built-in draft with the legal-review notice.
        $this->assertContains('legal review', $this->send('GET', '/privacy')->body());

        // Validation: nothing saved when a field is empty.
        $this->send('POST', '/admin/pages/privacy', ['title_ar' => '', 'body_ar' => 'نص', 'title_en' => 'Privacy', 'body_en' => 'Text']);
        $this->assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM site_pages'));
        $this->assertContains('This field is required.', $this->send('GET', '/admin/pages/privacy')->body());
        $this->assertSame(419, $this->send('POST', '/admin/pages/privacy', ['title_ar' => 'a', 'body_ar' => 'b', 'title_en' => 'c', 'body_en' => 'd'], 'en', false)->status());

        $saved = $this->send('POST', '/admin/pages/privacy', [
            'title_ar' => 'سياسة خصوصية المكتبة',
            'body_ar' => "مقدمة عربية.\n\n## ما نجمعه\n- البريد الإلكتروني\n- تقدّم القراءة",
            'title_en' => 'Library privacy <i>policy</i>',
            'body_en' => "Our intro.\r\nSecond line.\n\n## What we collect\n- Your e-mail\n- Reading progress\n\n<script>alert('x')</script>",
        ]);
        $this->assertSame(303, $saved->status());
        $this->assertSame(2, (int) Database::scalar("SELECT COUNT(*) FROM site_pages WHERE page_key = 'privacy'"));
        $this->assertSame(1, (int) Database::scalar("SELECT COUNT(*) FROM admin_activity_logs WHERE action = 'page.updated' AND description = 'privacy'"));

        $en = $this->send('GET', '/privacy', [], 'en');
        $this->assertSame(200, $en->status());
        $body = $en->body();
        $this->assertContains('Library privacy &lt;i&gt;policy&lt;/i&gt;</h1>', $body, 'title escaped');
        $this->assertContains('<h2>What we collect</h2>', $body);
        $this->assertContains('<li>Your e-mail</li>', $body);
        $this->assertContains('Our intro.<br>' . "\n" . 'Second line.', $body, 'line break kept');
        $this->assertNotContains("<script>alert('x')</script>", $body, 'no HTML injection');
        $this->assertContains('&lt;script&gt;', $body);
        $this->assertNotContains('legal review', $body, 'draft notice gone once the owner wrote the text');
        $this->assertContains('<meta name="description" content="Our intro. Second line.">', $body, 'meta description from the first paragraph');

        $ar = $this->send('GET', '/privacy', [], 'ar')->body();
        $this->assertContains('سياسة خصوصية المكتبة', $ar);
        $this->assertContains('<li>تقدّم القراءة</li>', $ar);
        $this->assertContains('Your text', $this->send('GET', '/admin/pages')->body());

        // Other pages untouched.
        $this->assertContains('legal review', $this->send('GET', '/terms')->body());

        // Restore default.
        $this->send('POST', '/admin/pages/privacy/reset');
        $this->assertSame(0, (int) Database::scalar('SELECT COUNT(*) FROM site_pages'));
        $this->assertContains('legal review', $this->send('GET', '/privacy')->body(), 'built-in text back');
    }

    public function testAboutAndCopyrightKeepTheirExtras(): void
    {
        $this->signIn();
        \App\Models\Setting::set('site.contact_email', 'rights@example.org', $this->adminId);
        foreach (['about' => 'About us', 'copyright' => 'Rights'] as $key => $title) {
            $this->send('POST', "/admin/pages/$key", ['title_ar' => $title . ' ع', 'body_ar' => 'نص', 'title_en' => $title, 'body_en' => "Custom $key text."]);
        }
        $about = $this->send('GET', '/about')->body();
        $this->assertContains('Custom about text.', $about);
        $this->assertContains('href="/books"', $about, 'browse call-to-action kept');
        $copy = $this->send('GET', '/copyright')->body();
        $this->assertContains('Custom copyright text.', $copy);
        $this->assertContains('mailto:rights@example.org', $copy, 'rights contact e-mail still shown');
    }
}
