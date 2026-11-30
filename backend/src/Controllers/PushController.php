<?php

declare(strict_types=1);

namespace Sacco\Controllers;

use Sacco\Auth\Auth;
use Sacco\Database;
use Sacco\Http\Request;
use Sacco\Http\Response;
use Sacco\Support\Push;

/**
 * Members turning push alerts on or off for a device. The browser gives an "endpoint" (its push
 * address) and two keys; we keep them so the server can send an encrypted alert to that device.
 */
final class PushController
{
    /** GET /api/me/push/key - the public key the browser needs to subscribe, and whether push is set up */
    public function key(Request $request): never
    {
        Response::ok(['key' => Push::publicKey(), 'enabled' => Push::enabled()]);
    }

    /** POST /api/me/push/subscribe { endpoint, keys: { p256dh, auth } } */
    public function subscribe(Request $request): never
    {
        if (!Push::enabled()) {
            Response::error('Push alerts are not set up on this SACCO.', 503);
        }
        $endpoint = trim((string) $request->input('endpoint', ''));
        $keys = $request->input('keys', []);
        $p256dh = is_array($keys) ? (string) ($keys['p256dh'] ?? '') : '';
        $auth = is_array($keys) ? (string) ($keys['auth'] ?? '') : '';

        if (!preg_match('#^https://#', $endpoint) || strlen($endpoint) > 2000 || $p256dh === '' || $auth === '') {
            Response::error('That subscription is not valid.', 422);
        }

        $ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 190) ?: null;
        Database::tenant()->prepare(
            'INSERT INTO push_subscriptions (user_id, endpoint, endpoint_hash, p256dh, auth, user_agent)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth = VALUES(auth),
                                     user_agent = VALUES(user_agent), last_used_at = NULL'
        )->execute([(int) Auth::id(), $endpoint, hash('sha256', $endpoint), $p256dh, $auth, $ua]);

        Response::ok(['subscribed' => true]);
    }

    /** POST /api/me/push/unsubscribe { endpoint } - this device only */
    public function unsubscribe(Request $request): never
    {
        $endpoint = trim((string) $request->input('endpoint', ''));
        if ($endpoint !== '') {
            Database::tenant()->prepare('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?')
                ->execute([(int) Auth::id(), hash('sha256', $endpoint)]);
        }
        Response::ok(['subscribed' => false]);
    }
}
