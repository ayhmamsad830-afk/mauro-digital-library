<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Core\Config;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Models\ActivityLog;
use App\Services\Auth;
use App\Services\RateLimiter;
use App\Services\TwoFactorAuth;
use App\Support\QrCode;

/**
 *  GET  /admin/2fa                         code challenge after sign-in (when 2FA is on)
 *  POST /admin/2fa                         verify a 6-digit code or a recovery code
 *  GET  /admin/security                    set up / manage two-step verification
 *  POST /admin/security/2fa/enable         confirm the first code → on, recovery codes shown once
 *  POST /admin/security/2fa/recovery       new recovery codes (needs a current code)
 *  POST /admin/security/2fa/disable        off (needs a current code, and the password if the account has one)
 *
 * All routes sit behind AuthMiddleware + AdminMiddleware; AdminMiddleware lets only /admin/2fa
 * through before the challenge is passed. CSRF is global.
 */
final class TwoFactorController extends AdminController
{
    private const RECOVERY_FLASH = 'twofa_recovery_once';

    public function challenge(Request $request): Response
    {
        $uid = $this->adminId();
        $redirect = self::target((string) $request->query('redirect', '/admin'));
        if (!TwoFactorAuth::enabledFor($uid) || TwoFactorAuth::passed($uid)) {
            return $this->redirect($redirect);
        }
        return $this->challengeView($redirect, null, 200);
    }

    public function verify(Request $request): Response
    {
        $uid = $this->adminId();
        $redirect = self::target((string) $request->input('redirect', '/admin'));
        if (!TwoFactorAuth::enabledFor($uid)) {
            return $this->redirect($redirect, 303);
        }
        if (!RateLimiter::attempt('admin_2fa', 'u:' . $uid)) {
            $r = $this->challengeView($redirect, __('twofa.too_many'), 429);
            $r->header('Retry-After', (string) (int) Config::get('security.rate_limits.admin_2fa.window', 900));
            return $r;
        }
        $code = is_string($request->input('code')) ? (string) $request->input('code') : '';
        $recovery = (bool) preg_match('/[a-z]/i', $code);
        if (!TwoFactorAuth::verify($uid, $code)) {
            ActivityLog::record($uid, 'twofa.failed', 'user', $uid, null, $request->ip());
            return $this->challengeView($redirect, __('twofa.invalid'), 422);
        }
        RateLimiter::clear('admin_2fa', 'u:' . $uid); // only wrong codes accumulate
        TwoFactorAuth::markPassed($uid);
        ActivityLog::record($uid, $recovery ? 'twofa.recovery_used' : 'twofa.passed', 'user', $uid, null, $request->ip());
        if ($recovery) {
            Session::flash('notice', __('twofa.recovery_used', ['n' => TwoFactorAuth::recoveryLeft($uid)]));
        }
        return $this->redirect($redirect, 303);
    }

    public function show(Request $request): Response
    {
        $uid = $this->adminId();
        $enabled = TwoFactorAuth::enabledFor($uid);
        $data = [
            'pageTitle' => __('twofa.title'),
            'enabled' => $enabled,
            'enabledAt' => $enabled ? TwoFactorAuth::enabledAt($uid) : null,
            'recoveryLeft' => $enabled ? TwoFactorAuth::recoveryLeft($uid) : 0,
            'recoveryOnce' => Session::getFlash(self::RECOVERY_FLASH),
            'hasPassword' => $this->hasPassword($uid),
            'error' => Session::getFlash('twofa_error'),
        ];
        if (!$enabled) {
            $secret = (string) TwoFactorAuth::pendingSecret();
            // Latin site name as issuer: short and readable in every authenticator app, whatever the UI language.
            $uri = TwoFactorAuth::otpauthUri($secret, $this->accountLabel($uid), brand_name('en'));
            $data += [
                'secretGroups' => trim(chunk_split($secret, 4, ' ')),
                // Served as a data: image (img-src allows data:), so the view prints only an escaped URL.
                'qrDataUri' => 'data:image/svg+xml;base64,' . base64_encode(QrCode::svg($uri, 220)),
            ];
        }
        $r = $this->adminView('admin/security', $data);
        $r->header('Cache-Control', 'private, no-store'); // secret / recovery codes on the page
        return $r;
    }

    public function enable(Request $request): Response
    {
        $uid = $this->adminId();
        if (TwoFactorAuth::enabledFor($uid)) {
            return $this->redirect(route('admin.security'), 303);
        }
        if (!RateLimiter::attempt('admin_2fa', 'u:' . $uid)) {
            return $this->securityError(__('twofa.too_many'));
        }
        $secret = TwoFactorAuth::pendingSecret(false);
        $codes = $secret !== null ? TwoFactorAuth::enable($uid, $secret, (string) $request->input('code', '')) : null;
        if ($codes === null) {
            return $this->securityError(__('twofa.invalid_setup'));
        }
        TwoFactorAuth::clearPending();
        RateLimiter::clear('admin_2fa', 'u:' . $uid);
        TwoFactorAuth::markPassed($uid); // this session just proved possession of the authenticator
        ActivityLog::record($uid, 'twofa.enabled', 'user', $uid, null, $request->ip());
        Session::flash(self::RECOVERY_FLASH, $codes);
        Session::flash('success', __('twofa.enabled'));
        return $this->redirect(route('admin.security'), 303);
    }

    public function recovery(Request $request): Response
    {
        $uid = $this->adminId();
        if (!TwoFactorAuth::enabledFor($uid)) {
            return $this->redirect(route('admin.security'), 303);
        }
        if ($error = $this->confirmCode($request, $uid, false)) {
            return $this->securityError($error);
        }
        Session::flash(self::RECOVERY_FLASH, TwoFactorAuth::regenerateRecovery($uid));
        ActivityLog::record($uid, 'twofa.recovery_regenerated', 'user', $uid, null, $request->ip());
        Session::flash('success', __('twofa.recovery_regenerated'));
        return $this->redirect(route('admin.security'), 303);
    }

    public function disable(Request $request): Response
    {
        $uid = $this->adminId();
        if (!TwoFactorAuth::enabledFor($uid)) {
            return $this->redirect(route('admin.security'), 303);
        }
        if ($error = $this->confirmCode($request, $uid, true)) {
            return $this->securityError($error);
        }
        TwoFactorAuth::disable($uid);
        TwoFactorAuth::forgetPassed();
        ActivityLog::record($uid, 'twofa.disabled', 'user', $uid, null, $request->ip());
        Session::flash('success', __('twofa.disabled'));
        return $this->redirect(route('admin.security'), 303);
    }

    /** Re-authentication for sensitive changes: a fresh code, plus the password when the account has one. */
    private function confirmCode(Request $request, int $uid, bool $withPassword): ?string
    {
        if (!RateLimiter::attempt('admin_2fa', 'u:' . $uid)) {
            return __('twofa.too_many');
        }
        if ($withPassword && $this->hasPassword($uid)) {
            $hash = (string) Database::scalar('SELECT password_hash FROM users WHERE id = :id', ['id' => $uid]);
            $pw = is_string($request->input('password')) ? (string) $request->input('password') : '';
            if (!password_verify($pw, $hash)) {
                return __('twofa.wrong_password');
            }
        }
        $code = is_string($request->input('code')) ? (string) $request->input('code') : '';
        if (!TwoFactorAuth::verify($uid, $code)) {
            return __('twofa.invalid');
        }
        RateLimiter::clear('admin_2fa', 'u:' . $uid);
        return null;
    }

    private function securityError(string $message): Response
    {
        Session::flash('twofa_error', $message);
        return $this->redirect(route('admin.security'), 303);
    }

    private function hasPassword(int $uid): bool
    {
        return (string) Database::scalar('SELECT password_hash FROM users WHERE id = :id', ['id' => $uid]) !== '';
    }

    private function accountLabel(int $uid): string
    {
        $row = Database::first('SELECT username, email FROM users WHERE id = :id', ['id' => $uid]);
        return (string) (($row['username'] ?? '') !== '' ? $row['username'] : ($row['email'] ?? 'admin'));
    }

    private function challengeView(string $redirect, ?string $error, int $status): Response
    {
        $r = $this->view('admin/auth/two-factor', [
            'pageTitle' => __('twofa.challenge_title'),
            'noindex' => true,
            'redirectTo' => $redirect,
            'error' => $error,
        ], $status);
        $r->header('Cache-Control', 'private, no-store');
        return $r;
    }

    /** Only same-site admin paths (never the challenge itself) are valid targets. */
    private static function target(string $path): string
    {
        $path = safe_redirect_path($path, '/admin');
        return str_starts_with($path, '/admin') && !str_starts_with($path, '/admin/2fa') && !str_starts_with($path, '/admin/login') ? $path : '/admin';
    }
}
