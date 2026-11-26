<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Session;

/**
 * Two-step verification for administrators: time-based one-time codes (TOTP, RFC 6238 —
 * SHA-1, 6 digits, 30-second steps; what Google Authenticator, Microsoft Authenticator,
 * 1Password, Bitwarden, Authy … use) plus single-use recovery codes.
 *
 * - The shared secret is stored encrypted (AES-256-GCM, key derived from APP_KEY), never in plaintext.
 *   Rotating APP_KEY therefore turns 2FA off in practice: use `bin/console admin:2fa-disable`.
 * - A code is accepted for the current step ±1 (clock drift), and never twice (replay protection
 *   through users.totp_last_step, updated atomically).
 * - Recovery codes are stored as SHA-256 hashes and removed when used.
 * - Attempts are rate-limited per account (security.rate_limits.admin_2fa).
 * - It is enforced for every /admin request by AdminMiddleware, whatever the sign-in method
 *   (username/password or Google): the session must have passed the challenge for this user.
 */
final class TwoFactorAuth
{
    public const DIGITS = 6;
    public const PERIOD = 30;
    public const RECOVERY_CODES = 8;
    private const SESSION_PASSED = 'twofa_uid';
    private const SESSION_PENDING = 'twofa_pending_secret';
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    // ---- RFC 4648 base32 / RFC 6238 TOTP ---------------------------------------------------

    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::BASE32[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[\s=-]+/', '', $secret) ?? '');
        $bits = '';
        foreach (str_split($secret) as $c) {
            $v = strpos(self::BASE32, $c);
            if ($v === false) {
                throw new \InvalidArgumentException('Invalid base32 secret.');
            }
            $bits .= str_pad(decbin($v), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    /** HOTP value for a time step (RFC 4226 dynamic truncation). */
    public static function codeAt(string $secret, int $step, int $digits = self::DIGITS): string
    {
        $h = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $o = ord($h[19]) & 0x0F;
        $bin = ((ord($h[$o]) & 0x7F) << 24) | (ord($h[$o + 1]) << 16) | (ord($h[$o + 2]) << 8) | ord($h[$o + 3]);
        return str_pad((string) ($bin % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public static function currentStep(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    /** Matching step within ±1 of now, or null. */
    public static function matchStep(string $secret, string $code, ?int $time = null): ?int
    {
        $code = preg_replace('/\D+/', '', $code) ?? '';
        if (strlen($code) !== self::DIGITS) {
            return null;
        }
        $now = self::currentStep($time);
        foreach ([0, -1, 1] as $off) {
            if (hash_equals(self::codeAt($secret, $now + $off), $code)) {
                return $now + $off;
            }
        }
        return null;
    }

    public static function otpauthUri(string $secret, string $account, string $issuer): string
    {
        return 'otpauth://totp/' . rawurlencode($issuer) . ':' . rawurlencode($account)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer) . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::PERIOD;
    }

    // ---- secret encryption -----------------------------------------------------------------

    private static function key(): string
    {
        return hash_hmac('sha256', 'mauro-totp-secret-v1', app_key(), true);
    }

    public static function encryptSecret(string $secret): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($secret, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            throw new \RuntimeException('Could not encrypt the two-step verification secret.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public static function decryptSecret(string $stored): ?string
    {
        if (!str_starts_with($stored, 'v1:')) {
            return null;
        }
        $raw = base64_decode(substr($stored, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $pt = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $pt === false ? null : $pt;
    }

    // ---- recovery codes --------------------------------------------------------------------

    /** @return list<string> plaintext codes like "k7m2q-x9p4d" (shown once) */
    public static function generateRecoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $codes = [];
        while (count($codes) < self::RECOVERY_CODES) {
            $c = '';
            for ($i = 0; $i < 10; $i++) {
                $c .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $codes[substr($c, 0, 5) . '-' . substr($c, 5)] = true;
        }
        return array_keys($codes);
    }

    private static function hashRecovery(string $code): string
    {
        return hash('sha256', strtolower(preg_replace('/[^a-z0-9]+/i', '', $code) ?? ''));
    }

    /** @param list<string> $codes */
    private static function storeRecovery(int $userId, array $codes): void
    {
        Database::query('UPDATE users SET totp_recovery_codes = :c WHERE id = :id',
            ['c' => json_encode(array_map(self::hashRecovery(...), $codes)), 'id' => $userId]);
    }

    // ---- per-user state --------------------------------------------------------------------

    /** @return array{secret:?string, enabled_at:?string, recovery:list<string>, last_step:?int}|null */
    private static function row(int $userId): ?array
    {
        $r = Database::first('SELECT totp_secret, totp_enabled_at, totp_recovery_codes, totp_last_step FROM users WHERE id = :id', ['id' => $userId]);
        if (!$r) {
            return null;
        }
        $recovery = json_decode((string) ($r['totp_recovery_codes'] ?? ''), true);
        return [
            'secret' => $r['totp_secret'] !== null ? self::decryptSecret((string) $r['totp_secret']) : null,
            'enabled_at' => $r['totp_enabled_at'] !== null ? (string) $r['totp_enabled_at'] : null,
            'recovery' => is_array($recovery) ? array_values(array_filter($recovery, 'is_string')) : [],
            'last_step' => $r['totp_last_step'] !== null ? (int) $r['totp_last_step'] : null,
        ];
    }

    public static function enabledFor(int $userId): bool
    {
        return Database::scalar('SELECT totp_enabled_at FROM users WHERE id = :id', ['id' => $userId]) !== null;
    }

    public static function enabledAt(int $userId): ?string
    {
        return self::row($userId)['enabled_at'] ?? null;
    }

    public static function recoveryLeft(int $userId): int
    {
        return count(self::row($userId)['recovery'] ?? []);
    }

    /** Accept a fresh TOTP code (never the same step twice) or an unused recovery code. */
    public static function verify(int $userId, string $input, ?int $time = null): bool
    {
        $row = self::row($userId);
        if (!$row || $row['enabled_at'] === null) {
            return false;
        }
        $input = trim($input);
        if (preg_match('/[a-z]/i', $input)) {
            $hash = self::hashRecovery($input);
            foreach ($row['recovery'] as $i => $stored) {
                if (hash_equals($stored, $hash)) {
                    $left = $row['recovery'];
                    unset($left[$i]);
                    // Compare-and-swap: two simultaneous uses of the same code cannot both succeed.
                    return Database::query('UPDATE users SET totp_recovery_codes = :c WHERE id = :id AND totp_recovery_codes = :old',
                        ['c' => json_encode(array_values($left)), 'id' => $userId, 'old' => json_encode($row['recovery'])])->rowCount() === 1;
                }
            }
            return false;
        }
        if ($row['secret'] === null) {
            return false; // undecryptable (APP_KEY changed): only a recovery code or the CLI can help
        }
        $step = self::matchStep($row['secret'], $input, $time);
        if ($step === null) {
            return false;
        }
        // Atomic replay guard: succeeds only if this step is newer than the last accepted one.
        return Database::query('UPDATE users SET totp_last_step = :s WHERE id = :id AND (totp_last_step IS NULL OR totp_last_step < :s2)',
            ['s' => $step, 's2' => $step, 'id' => $userId])->rowCount() === 1;
    }

    /**
     * Turn 2FA on after the administrator proved they can generate codes from $secret.
     * @return list<string>|null recovery codes (plaintext, to show once), or null if the code is wrong
     */
    public static function enable(int $userId, string $secret, string $code, ?int $time = null): ?array
    {
        $step = self::matchStep($secret, $code, $time);
        if ($step === null) {
            return null;
        }
        $codes = self::generateRecoveryCodes();
        Database::query('UPDATE users SET totp_secret = :s, totp_enabled_at = :t, totp_last_step = :st WHERE id = :id',
            ['s' => self::encryptSecret($secret), 't' => gmdate('Y-m-d H:i:s'), 'st' => $step, 'id' => $userId]);
        self::storeRecovery($userId, $codes);
        return $codes;
    }

    /** @return list<string> new recovery codes (old ones stop working) */
    public static function regenerateRecovery(int $userId): array
    {
        $codes = self::generateRecoveryCodes();
        self::storeRecovery($userId, $codes);
        return $codes;
    }

    public static function disable(int $userId): void
    {
        Database::query('UPDATE users SET totp_secret = NULL, totp_enabled_at = NULL, totp_recovery_codes = NULL, totp_last_step = NULL WHERE id = :id', ['id' => $userId]);
    }

    // ---- session ---------------------------------------------------------------------------

    public static function passed(int $userId): bool
    {
        return Session::get(self::SESSION_PASSED) === $userId;
    }

    public static function markPassed(int $userId): void
    {
        Session::regenerate();
        Session::put(self::SESSION_PASSED, $userId);
    }

    public static function forgetPassed(): void
    {
        Session::forget(self::SESSION_PASSED);
    }

    /** The not-yet-confirmed secret shown on the setup page (kept in the server-side session only). */
    public static function pendingSecret(bool $create = true): ?string
    {
        $s = Session::get(self::SESSION_PENDING);
        if (!is_string($s) && $create) {
            Session::put(self::SESSION_PENDING, $s = self::generateSecret());
        }
        return is_string($s) ? $s : null;
    }

    public static function clearPending(): void
    {
        Session::forget(self::SESSION_PENDING);
    }
}
