<?php

declare(strict_types=1);

namespace Sacco\Support;

use Sacco\Config;
use Sacco\Database;

/**
 * Web push: a short alert on the member's phone even when the app is closed, for the same things
 * that reach the bell. It rides on the browser's push service (no SMS cost). Messages are encrypted
 * end to end to the device (RFC 8291) and signed to the push service with VAPID (RFC 8292), both in
 * plain PHP with openssl - no outside library.
 *
 * It is best-effort: a device that has gone away (404/410) is quietly dropped, and any failure never
 * breaks the request that caused the notification. Sending waits until after the reply, like email.
 */
final class Push
{
    /** @var array<int, array{0:int,1:string,2:string,3:?string}> queued [userId, title, body, link] */
    private static array $queue = [];
    private static bool $scheduled = false;

    public static function enabled(): bool
    {
        return (string) Config::get('VAPID_PUBLIC_KEY', '') !== '' && (string) Config::get('VAPID_PRIVATE_PEM', '') !== '';
    }

    public static function publicKey(): string
    {
        return (string) Config::get('VAPID_PUBLIC_KEY', '');
    }

    /** Queue an alert to a member's devices, sent after the reply. */
    public static function toMember(int $userId, string $title, string $body, ?string $link = null): void
    {
        if (!self::enabled()) {
            return;
        }
        self::$queue[] = [$userId, $title, $body, $link];
        if (!self::$scheduled) {
            self::$scheduled = true;
            register_shutdown_function(static function () {
                if (function_exists('fastcgi_finish_request')) {
                    @fastcgi_finish_request();
                }
                try {
                    self::flush();
                } catch (\Throwable) {
                    // never let a push failure matter
                }
            });
        }
    }

    private static function flush(): void
    {
        $queue = self::$queue;
        self::$queue = [];
        foreach ($queue as [$userId, $title, $body, $link]) {
            try {
                self::deliver($userId, $title, $body, $link);
            } catch (\Throwable) {
            }
        }
    }

    private static function deliver(int $userId, string $title, string $body, ?string $link): void
    {
        $db = Database::tenant();
        $stmt = $db->prepare('SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = ?');
        $stmt->execute([$userId]);
        $subs = $stmt->fetchAll();
        if (!$subs) {
            return;
        }
        // How many unread, so the phone can put that number on the app icon. Mirrors the bell:
        // a member doesn't count office notices. The just-sent message is already saved, so it's in.
        $role = (string) $db->query('SELECT role FROM users WHERE id = ' . (int) $userId)->fetchColumn();
        $only = $role === 'member' ? " AND kind <> 'accountability'" : '';
        $c = $db->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND read_at IS NULL' . $only);
        $c->execute([$userId]);
        $payload = json_encode([
            'title' => $title,
            'body' => mb_substr($body, 0, 300),
            'link' => $link,
            'count' => (int) $c->fetchColumn(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        foreach ($subs as $sub) {
            $code = self::sendOne($sub['endpoint'], $sub['p256dh'], $sub['auth'], (string) $payload);
            if ($code === 404 || $code === 410) {
                $db->prepare('DELETE FROM push_subscriptions WHERE id = ?')->execute([$sub['id']]);
            } elseif ($code >= 200 && $code < 300) {
                $db->prepare('UPDATE push_subscriptions SET last_used_at = NOW() WHERE id = ?')->execute([$sub['id']]);
            }
        }
    }

    /** Encrypt, sign and POST one message. Returns the HTTP status (0 on a transport error). */
    public static function sendOne(string $endpoint, string $p256dhB64, string $authB64, string $payload): int
    {
        $clientPub = self::b64uDecode($p256dhB64);
        $authSecret = self::b64uDecode($authB64);
        if (strlen($clientPub) !== 65 || strlen($authSecret) < 16) {
            return 400;
        }

        [$body] = self::encrypt($payload, $clientPub, $authSecret);
        $vapid = self::vapidAuth($endpoint);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/octet-stream',
                'Content-Encoding: aes128gcm',
                'TTL: 2419200',
                'Urgency: normal',
                'Authorization: ' . $vapid,
            ],
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $code;
    }

    /**
     * RFC 8291 aes128gcm. Returns [body, salt, serverPublic] so a test can decrypt it.
     * @return array{0:string,1:string,2:string}
     */
    public static function encrypt(string $payload, string $clientPub, string $authSecret): array
    {
        $server = self::newEcKey();
        $serverPub = self::rawPublic($server);
        $shared = openssl_pkey_derive(self::publicFromRaw($clientPub), $server, 32);
        if ($shared === false) {
            throw new \RuntimeException('ECDH failed');
        }

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $clientPub . $serverPub, $authSecret);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        $ciphertext = $cipher . $tag;

        // header: salt(16) | record size(4) | key id length(1) | key id (server public, 65)
        $header = $salt . pack('N', 4096) . chr(strlen($serverPub)) . $serverPub;
        return [$header . $ciphertext, $salt, $serverPub];
    }

    /** The VAPID "Authorization: vapid t=<jwt>, k=<public key>" header for this endpoint. */
    public static function vapidAuth(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        $aud = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');

        $header = self::b64uEncode((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64uEncode((string) json_encode([
            'aud' => $aud,
            'exp' => time() + 12 * 3600,
            'sub' => (string) Config::get('VAPID_SUBJECT', 'mailto:admin@example.com'),
        ]));
        $signingInput = $header . '.' . $claims;

        $pem = base64_decode((string) Config::get('VAPID_PRIVATE_PEM', ''));
        $key = openssl_pkey_get_private($pem) ?: throw new \RuntimeException('Bad VAPID private key');
        $der = '';
        openssl_sign($signingInput, $der, $key, OPENSSL_ALGO_SHA256);
        $jwt = $signingInput . '.' . self::b64uEncode(self::sigDerToRaw($der));

        return 'vapid t=' . $jwt . ', k=' . self::publicKey();
    }

    // --- small helpers -------------------------------------------------------

    private static function newEcKey(): \OpenSSLAsymmetricKey
    {
        $args = ['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC];
        $key = @openssl_pkey_new($args);
        if ($key) {
            return $key;
        }
        // Windows/XAMPP needs an explicit openssl config; Linux does not.
        foreach ([getenv('OPENSSL_CONF') ?: '', 'C:/xampp/apache/conf/openssl.cnf'] as $cfg) {
            if ($cfg && is_file($cfg) && ($key = @openssl_pkey_new($args + ['config' => $cfg]))) {
                return $key;
            }
        }
        throw new \RuntimeException('Could not create an EC key (openssl config?)');
    }

    private static function rawPublic(\OpenSSLAsymmetricKey $key): string
    {
        $d = openssl_pkey_get_details($key);
        return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }

    private static function publicFromRaw(string $raw): \OpenSSLAsymmetricKey
    {
        $der = "\x30\x59\x30\x13\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07\x03\x42\x00" . $raw;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return openssl_pkey_get_public($pem) ?: throw new \RuntimeException('Bad subscription key');
    }

    /** DER ECDSA signature -> raw r||s (64 bytes). */
    private static function sigDerToRaw(string $der): string
    {
        $o = 0;
        if (ord($der[$o++]) !== 0x30) {
            throw new \RuntimeException('Bad signature');
        }
        $seqLen = ord($der[$o++]);
        if ($seqLen & 0x80) {
            $o += $seqLen & 0x7f; // long-form length bytes (not expected for P-256)
        }
        if (ord($der[$o++]) !== 0x02) {
            throw new \RuntimeException('Bad signature r');
        }
        $rlen = ord($der[$o++]);
        $r = ltrim(substr($der, $o, $rlen), "\0");
        $o += $rlen;
        if (ord($der[$o++]) !== 0x02) {
            throw new \RuntimeException('Bad signature s');
        }
        $slen = ord($der[$o++]);
        $s = ltrim(substr($der, $o, $slen), "\0");
        return str_pad($r, 32, "\0", STR_PAD_LEFT) . str_pad($s, 32, "\0", STR_PAD_LEFT);
    }

    public static function b64uEncode(string $b): string
    {
        return rtrim(strtr(base64_encode($b), '+/', '-_'), '=');
    }

    public static function b64uDecode(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4));
    }
}
