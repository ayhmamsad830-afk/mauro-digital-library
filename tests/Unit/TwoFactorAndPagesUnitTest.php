<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config;
use App\Models\SitePage;
use App\Services\TwoFactorAuth;
use App\Support\QrCode;
use Tests\TestCase;

/** TOTP maths (RFC 6238 / 4226 / 4648 vectors), secret encryption, QR structure, page markup. */
final class TwoFactorAndPagesUnitTest extends TestCase
{
    private mixed $key;

    public function setUp(): void
    {
        $this->key = Config::get('app.key');
        Config::set('app.key', 'base64:' . base64_encode(str_repeat("\x42", 32)));
    }

    public function tearDown(): void
    {
        Config::set('app.key', $this->key);
    }

    public function testBase32MatchesRfc4648(): void
    {
        foreach (['' => '', 'f' => 'MY', 'fo' => 'MZXQ', 'foo' => 'MZXW6', 'foob' => 'MZXW6YQ', 'fooba' => 'MZXW6YTB', 'foobar' => 'MZXW6YTBOI'] as $plain => $b32) {
            $this->assertSame($b32, TwoFactorAuth::base32Encode((string) $plain), "encode '$plain'");
            $this->assertSame((string) $plain, TwoFactorAuth::base32Decode($b32), "decode '$b32'");
        }
        $this->assertSame('foobar', TwoFactorAuth::base32Decode('mzxw 6ytb-oi'), 'spaces, dashes and lowercase are accepted');
        $this->assertThrows(\InvalidArgumentException::class, fn () => TwoFactorAuth::base32Decode('MZXW1'));
        $secret = TwoFactorAuth::generateSecret();
        $this->assertSame(32, strlen($secret), '160-bit secret = 32 base32 characters');
        $this->assertSame(20, strlen(TwoFactorAuth::base32Decode($secret)));
    }

    public function testTotpMatchesRfc6238Sha1Vectors(): void
    {
        $secret = TwoFactorAuth::base32Encode('12345678901234567890');
        $vectors = [59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'];
        foreach ($vectors as $time => $code) {
            $this->assertSame($code, TwoFactorAuth::codeAt($secret, TwoFactorAuth::currentStep($time), 8), "T=$time");
            $this->assertSame(substr($code, -6), TwoFactorAuth::codeAt($secret, TwoFactorAuth::currentStep($time)), "6 digits at T=$time");
        }
    }

    public function testCodeWindowIsOneStepEachWay(): void
    {
        $secret = TwoFactorAuth::generateSecret();
        $t = 1_800_000_000;
        $step = TwoFactorAuth::currentStep($t);
        $this->assertSame($step, TwoFactorAuth::matchStep($secret, TwoFactorAuth::codeAt($secret, $step), $t));
        $this->assertSame($step - 1, TwoFactorAuth::matchStep($secret, TwoFactorAuth::codeAt($secret, $step - 1), $t));
        $this->assertSame($step + 1, TwoFactorAuth::matchStep($secret, ' ' . TwoFactorAuth::codeAt($secret, $step + 1) . ' ', $t));
        $this->assertSame(null, TwoFactorAuth::matchStep($secret, TwoFactorAuth::codeAt($secret, $step - 2), $t), 'older than one step: refused');
        $this->assertSame(null, TwoFactorAuth::matchStep($secret, TwoFactorAuth::codeAt($secret, $step + 2), $t));
        $this->assertSame(null, TwoFactorAuth::matchStep($secret, '12345', $t), 'wrong length');
        $this->assertSame(null, TwoFactorAuth::matchStep($secret, '', $t));
    }

    public function testSecretIsEncryptedAndTamperProof(): void
    {
        $secret = TwoFactorAuth::generateSecret();
        $a = TwoFactorAuth::encryptSecret($secret);
        $b = TwoFactorAuth::encryptSecret($secret);
        $this->assertTrue(str_starts_with($a, 'v1:'));
        $this->assertNotContains($secret, $a, 'no plaintext');
        $this->assertTrue($a !== $b, 'random IV: two encryptions differ');
        $this->assertSame($secret, TwoFactorAuth::decryptSecret($a));
        $raw = base64_decode(substr($a, 3));
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $this->assertSame(null, TwoFactorAuth::decryptSecret('v1:' . base64_encode($raw)), 'GCM tag rejects tampering');
        $this->assertSame(null, TwoFactorAuth::decryptSecret('garbage'));
        Config::set('app.key', 'base64:' . base64_encode(str_repeat("\x43", 32)));
        $this->assertSame(null, TwoFactorAuth::decryptSecret($a), 'another APP_KEY cannot read it');
    }

    public function testRecoveryCodesAndOtpauthUri(): void
    {
        $codes = TwoFactorAuth::generateRecoveryCodes();
        $this->assertSame(TwoFactorAuth::RECOVERY_CODES, count(array_unique($codes)));
        foreach ($codes as $c) {
            $this->assertTrue((bool) preg_match('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $c), "format: $c");
        }
        $uri = TwoFactorAuth::otpauthUri('JBSWY3DPEHPK3PXP', 'moein.khairy', 'مكتبة');
        $this->assertSame('otpauth://totp/%D9%85%D9%83%D8%AA%D8%A8%D8%A9:moein.khairy?secret=JBSWY3DPEHPK3PXP&issuer=%D9%85%D9%83%D8%AA%D8%A8%D8%A9&algorithm=SHA1&digits=6&period=30', $uri);
    }

    public function testQrCodeStructure(): void
    {
        $m = QrCode::matrix('A');
        $this->assertSame(21, count($m), 'version 1 = 21×21');
        $big = QrCode::matrix(str_repeat('x', 150));
        $this->assertSame(49, count($big), '150 bytes at level M = version 8 (49×49)');
        $this->assertSame(57, count(QrCode::matrix(str_repeat('x', 213))), '213 bytes = version 10 (57×57)');
        $this->assertSame(97, count(QrCode::matrix(str_repeat('x', 666))), '666 bytes = version 20 (97×97), the maximum');
        // Finder pattern: dark 7×7 ring with a 3×3 centre, light separator.
        foreach ([[0, 0], [0, 6], [6, 0], [6, 6], [2, 2], [4, 4], [3, 3]] as [$y, $x]) {
            $this->assertTrue($m[$y][$x], "finder dark at $y,$x");
        }
        foreach ([[1, 1], [1, 5], [5, 1], [7, 7], [0, 7]] as [$y, $x]) {
            $this->assertFalse($m[$y][$x], "finder light at $y,$x");
        }
        $this->assertTrue($m[21 - 8][8], 'dark module');
        $svg = QrCode::svg('otpauth://totp/x:y?secret=AAAA', 200, 'Scan <me>');
        $this->assertContains('<svg', $svg);
        $this->assertNotContains('style=', $svg, 'no inline style (strict CSP)');
        $this->assertNotContains('<script', $svg);
        $this->assertContains('aria-label="Scan &lt;me&gt;"', $svg, 'label escaped');
        $this->assertThrows(\InvalidArgumentException::class, fn () => QrCode::matrix(str_repeat('x', 667)));
        // An Arabic issuer and a long e-mail account still fit (they once overflowed version 10).
        $uri = \App\Services\TwoFactorAuth::otpauthUri(\App\Services\TwoFactorAuth::generateSecret(), str_repeat('a', 64) . '@' . str_repeat('b', 120) . '.example', 'مُعِين خيري — المكتبة الرقمية');
        $this->assertTrue(count(QrCode::matrix($uri)) > 57, 'long otpauth URI encoded');
    }

    public function testPageMarkupIsParsedAndNeverHtml(): void
    {
        $blocks = SitePage::blocks("Intro line one\nline two\n\n## A heading\n- first\n- <b>second</b>\n\n<script>alert(1)</script>\n### Small");
        $this->assertSame([
            ['type' => 'p', 'text' => "Intro line one\nline two"],
            ['type' => 'h', 'text' => 'A heading'],
            ['type' => 'ul', 'items' => ['first', '<b>second</b>']],
            ['type' => 'p', 'text' => '<script>alert(1)</script>'],
            ['type' => 'h', 'text' => 'Small'],
        ], $blocks, 'raw text is kept for the view to escape');
        $this->assertSame([], SitePage::blocks("  \n\n "));
        $this->assertSame('Intro line one line two', SitePage::summary("## H\n\nIntro line one\nline two"));
        $this->assertSame(160, mb_strlen(SitePage::summary(str_repeat('أ', 300))));
        $this->assertTrue(SitePage::valid('privacy') && SitePage::valid('about'));
        $this->assertFalse(SitePage::valid('contact') || SitePage::valid('../x'));
    }

    public function testDefaultTextCoversEveryBuiltInSection(): void
    {
        foreach (['ar', 'en'] as $loc) {
            foreach (SitePage::KEYS as $key) {
                $body = SitePage::defaultBody($key, $loc);
                $this->assertFalse((bool) preg_match('/\b(?:pages|about)\.[a-z0-9_.]*_/', $body), "$key/$loc: no untranslated key left");
                $headings = array_filter(SitePage::blocks($body), static fn ($b) => $b['type'] === 'h');
                $this->assertSame(['about' => 4, 'privacy' => 4, 'terms' => 4, 'copyright' => 3][$key], count($headings), "$key/$loc sections");
                $this->assertTrue(SitePage::defaultTitle($key, $loc) !== '', "$key/$loc title");
            }
        }
        $this->assertContains('- ', SitePage::defaultBody('about', 'en'), 'about features become a list');
    }
}
