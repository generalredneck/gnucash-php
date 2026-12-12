<?php

namespace App\Gnucash\Auth;

use Illuminate\Contracts\Session\Session;
use Throwable;

/**
 * The single-password login. It keeps no user table: the password hash lives in the environment, and a session is "logged in"
 * only while it carries a marker derived from that exact hash. Changing the password therefore logs every session out.
 */
final class Gatekeeper
{
    public const MIN_LENGTH = 12;

    /** bcrypt ignores everything after 72 bytes, so a longer password would silently be a shorter one. */
    public const MAX_BYTES = 72;

    private const KEY = 'gnucash_auth';

    public function enabled(): bool
    {
        return (bool) config('gnucash.auth.enabled');
    }

    private function hash(): ?string
    {
        $h = config('gnucash.auth.password_hash');

        return is_string($h) && $h !== '' ? $h : null;
    }

    /** A password is set, and the value is a bcrypt hash (a typo'd or truncated value must not become "no password needed"). */
    public function configured(): bool
    {
        $h = $this->hash();

        return $h !== null && (password_get_info($h)['algoName'] ?? 'unknown') === 'bcrypt';
    }

    public function check(string $password): bool
    {
        $h = $this->hash();
        if (! $this->configured() || strlen($password) > self::MAX_BYTES) {
            return false;
        }
        try {
            return password_verify($password, (string) $h);
        } catch (Throwable) {
            return false;
        }
    }

    /** Why a new password is not acceptable, or null. */
    public static function weakness(string $password): ?string
    {
        if (mb_strlen($password) < self::MIN_LENGTH) {
            return 'Use at least '.self::MIN_LENGTH.' characters (a few words make a good passphrase).';
        }
        if (strlen($password) > self::MAX_BYTES) {
            return 'Use at most '.self::MAX_BYTES.' bytes: longer passwords are silently cut short by bcrypt.';
        }
        if (trim($password) !== $password) {
            return 'Leave out leading and trailing spaces.';
        }

        return null;
    }

    private function marker(): string
    {
        return hash_hmac('sha256', (string) $this->hash(), (string) config('app.key'));
    }

    public function logIn(Session $session): void
    {
        $session->regenerate();
        $session->put(self::KEY, ['m' => $this->marker(), 'at' => time()]);
    }

    public function logOut(Session $session): void
    {
        $session->invalidate();
        $session->regenerateToken();
    }

    public function isLoggedIn(Session $session): bool
    {
        if (! $this->configured()) {
            return false;
        }
        $v = $session->get(self::KEY);
        if (! is_array($v) || ! is_string($v['m'] ?? null) || ! is_int($v['at'] ?? null)) {
            return false;
        }
        $max = (int) config('gnucash.auth.max_age_minutes');

        return hash_equals($this->marker(), $v['m']) && ($max <= 0 || time() - $v['at'] <= $max * 60) && $v['at'] <= time() + 60;
    }

    /** Only same-site paths are ever redirected to after login. */
    public static function safeIntended(mixed $path): string
    {
        if (! is_string($path) || ! preg_match('#^/(?![/\\\\])[^\x00-\x1F\x7F]*$#', $path) || preg_match('#^/(login|logout)(?:[/?\#]|$)#', $path)) {
            return '/';
        }

        return $path;
    }
}
