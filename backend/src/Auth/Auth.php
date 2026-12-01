<?php

declare(strict_types=1);

namespace Sacco\Auth;

use Sacco\Config;
use Sacco\Database;

/**
 * The signed-in user. The session holds only the user's id and SACCO; the user row is re-read
 * on every request so a suspended account or a changed role takes effect at once.
 */
final class Auth
{
    /** "Keep me logged in" on a member's own phone: 30 days */
    public const REMEMBER_SECONDS = 2592000;

    private static array|false|null $user = null;

    /** The developer portal uses its own cookie, so it never mixes with a SACCO login */
    public static function startSession(string $name = 'sacco_session'): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        // Our own folder, kept as long as a remembered login lasts (the server's shared folder
        // may be cleaned much sooner); short sessions still end after SESSION_IDLE_MINUTES
        $dir = __DIR__ . '/../../storage/sessions';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
        ini_set('session.gc_maxlifetime', (string) self::REMEMBER_SECONDS);
        session_name($name);
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => Config::isProduction(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        // Logged out after IDLE_MINUTES without activity, or REMEMBER_SECONDS on a remembered device
        $idle = !empty($_SESSION['remember']) ? self::REMEMBER_SECONDS : (int) Config::get('SESSION_IDLE_MINUTES', 30) * 60;
        if ((isset($_SESSION['user_id']) || isset($_SESSION['dev_id'])) && isset($_SESSION['last_seen']) && time() - $_SESSION['last_seen'] > $idle) {
            self::logout();
            session_start();
        }
        $_SESSION['last_seen'] = time();
    }

    public static function user(): ?array
    {
        if (self::$user === null) {
            self::$user = false;
            if (isset($_SESSION['user_id'], $_SESSION['sacco'])) {
                $stmt = Database::tenant()->prepare('SELECT * FROM users WHERE id = ?');
                $stmt->execute([$_SESSION['user_id']]);
                $row = $stmt->fetch();
                $stale = $row && $row['password_changed_at'] && strtotime($row['password_changed_at']) > (int) ($_SESSION['auth_at'] ?? 0);
                if ($row && $row['status'] === 'active' && !$stale) {
                    self::$user = $row;
                    self::touch((int) $row['id']);
                } else {
                    self::logout();
                }
            }
        }
        return self::$user ?: null;
    }

    public static function id(): ?int
    {
        return self::user() ? (int) self::user()['id'] : null;
    }

    /**
     * Office accounts must use two-step login (Setup: office_two_step, off unless turned on). What
     * counts is the login the person signed in with: their own office login, or, for an office
     * account reached with the round switch, their member login. Returns null when all is well,
     * 'setup' when this office login must turn two-step on now, or 'member' when the person must
     * go back to their member account and turn it on there.
     */
    public static function twoStepMissing(?array $user = null): ?string
    {
        // Two-step login is turned off across the system: nobody is ever required to set it up.
        // (The rule below is kept dormant; remove this line to bring the requirement back.)
        return null;
        $user ??= self::user();
        if (!$user || !in_array($user['role'], Roles::OFFICE, true) || \Sacco\Support\Settings::get('office_two_step', 'no') !== 'yes') {
            return null;
        }
        if (empty($user['office_via_member'])) {
            return $user['totp_enabled_at'] ? null : 'setup';
        }
        $s = Database::tenant()->prepare('SELECT totp_enabled_at FROM users WHERE id = ?');
        $s->execute([(int) $user['linked_member_id']]);
        return $s->fetchColumn() ? null : 'member';
    }

    /** Whether a member login may open an office account under the two-step rule */
    public static function memberMayOpenOffice(array $member): bool
    {
        // Two-step login is off across the system, so a member may always open their office account.
        return true;
    }

    /**
     * Whether this account is the logged-in person's own: the account they are using, or, from an
     * office account, the member account it belongs to. Office staff never handle their own money
     * (loans, withdrawals, entries, fees), whichever of their accounts they are in.
     */
    public static function isMe(int $userId): bool
    {
        $u = self::user();
        if (!$u) {
            return false;
        }
        return $userId === (int) $u['id'] || (!empty($u['linked_member_id']) && $userId === (int) $u['linked_member_id']);
    }

    public static function login(array $user, string $saccoCode): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['sacco'] = $saccoCode;
        $_SESSION['auth_at'] = time();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        self::$user = null;
    }

    /** Keeps this login for REMEMBER_SECONDS, even after the browser closes */
    public static function remember(): void
    {
        $_SESSION['remember'] = true;
        $p = session_get_cookie_params();
        setcookie(session_name(), session_id(), [
            'expires' => time() + self::REMEMBER_SECONDS,
            'path' => $p['path'],
            'secure' => $p['secure'],
            'httponly' => true,
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }

    public static function logout(): void
    {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        self::$user = false;
    }

    public static function csrfToken(): string
    {
        return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    }

    /**
     * Mark the user as online now, at most once a minute (one small write, not one per request).
     * Best-effort: a SACCO not yet updated to have the last_seen_at column simply shows no presence.
     */
    private static function touch(int $userId): void
    {
        $now = time();
        if (($_SESSION['seen_written'] ?? 0) > $now - 60) {
            return;
        }
        $_SESSION['seen_written'] = $now;
        try {
            Database::tenant()->prepare('UPDATE users SET last_seen_at = NOW() WHERE id = ?')->execute([$userId]);
        } catch (\Throwable) {
            // last_seen is only for the developer portal's "who is online"; never break a request over it
        }
    }

    /** Forget the cached row so the next user() call re-reads it (after the user's row changes) */
    public static function refresh(): void
    {
        self::$user = null;
        $_SESSION['auth_at'] = time();
    }
}
