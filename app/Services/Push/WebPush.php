<?php

namespace App\Services\Push;

use RuntimeException;

/**
 * Web Push without a library: message encryption (RFC 8291, aes128gcm) and VAPID identification (RFC 8292).
 * Needs PHP's openssl extension only. The encrypt() output is checked against the RFC 8291 test vector in tests.
 */
final class WebPush
{
    private const SPKI_P256 = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function b64(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    public static function unb64(string $s): string
    {
        return (string) base64_decode(strtr($s, '-_', '+/').str_repeat('=', (4 - strlen($s) % 4) % 4), true);
    }

    /** @return array{private_pem: string, public: string} public = 65-byte uncompressed point, base64url */
    public static function newKeyPair(): array
    {
        $k = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if (! $k) {
            throw new RuntimeException('This PHP cannot make P-256 keys (openssl).');
        }
        openssl_pkey_export($k, $pem);

        return ['private_pem' => $pem, 'public' => self::b64(self::publicPoint($k))];
    }

    /** @param \OpenSSLAsymmetricKey $key */
    private static function publicPoint($key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return "\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    private static function peerKey(string $point)
    {
        $der = hex2bin(self::SPKI_P256).$point;
        $pem = "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END PUBLIC KEY-----\n";

        return openssl_pkey_get_public($pem) ?: throw new RuntimeException('That is not a valid push key.');
    }

    /** A private key from its raw 32-byte value plus public point (used by tests with the RFC vector). */
    public static function privateFromRaw(string $d, string $point): \OpenSSLAsymmetricKey
    {
        $der = hex2bin('30770201010420').$d.hex2bin('a00a06082a8648ce3d030107a144034200').$point;
        $pem = "-----BEGIN EC PRIVATE KEY-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END EC PRIVATE KEY-----\n";

        return openssl_pkey_get_private($pem) ?: throw new RuntimeException('bad private key');
    }

    /**
     * @param  string  $uaPublic  the browser's p256dh, raw 65 bytes
     * @param  string  $authSecret  the browser's auth, raw 16 bytes
     * @return string the request body
     */
    public static function encrypt(string $plaintext, string $uaPublic, string $authSecret, $senderKey = null, ?string $salt = null): string
    {
        $senderKey ??= openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $salt ??= random_bytes(16);
        $asPublic = self::publicPoint($senderKey);
        $secret = openssl_pkey_derive(self::peerKey($uaPublic), $senderKey, 32);
        if ($secret === false) {
            throw new RuntimeException('Key agreement failed.');
        }
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        if (strlen($plaintext) > 3993) {
            throw new RuntimeException('The notification is too long.');
        }
        $cipher = openssl_encrypt($plaintext."\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

        return $salt.pack('N', 4096).chr(65).$asPublic.$cipher.$tag;
    }

    /** The other end, for tests: what a browser does with the body it receives. */
    public static function decrypt(string $body, $uaPrivate, string $uaPublic, string $authSecret): string
    {
        $salt = substr($body, 0, 16);
        $idlen = ord($body[20]);
        $asPublic = substr($body, 21, $idlen);
        $data = substr($body, 21 + $idlen);
        $secret = openssl_pkey_derive(self::peerKey($asPublic), $uaPrivate, 32);
        $ikm = hash_hkdf('sha256', $secret, 32, "WebPush: info\0".$uaPublic.$asPublic, $authSecret);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $plain = openssl_decrypt(substr($data, 0, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($data, -16));
        if ($plain === false) {
            throw new RuntimeException('Could not decrypt.');
        }

        return rtrim($plain, "\0") === '' ? '' : substr($plain, 0, strrpos($plain, "\x02"));
    }

    /** The Authorization header that proves the push comes from this server (VAPID, ES256). */
    public static function vapidHeader(string $endpoint, string $privatePem, string $publicB64, string $subject, ?int $now = null): string
    {
        $u = parse_url($endpoint);
        $aud = $u['scheme'].'://'.$u['host'].(isset($u['port']) ? ':'.$u['port'] : '');
        $h = self::b64(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $c = self::b64(json_encode(['aud' => $aud, 'exp' => ($now ?? time()) + 12 * 3600, 'sub' => $subject]));
        openssl_sign("$h.$c", $der, openssl_pkey_get_private($privatePem), OPENSSL_ALGO_SHA256);

        return 'vapid t='."$h.$c.".self::b64(self::derToRaw($der)).', k='.$publicB64;
    }

    /** ECDSA signatures come as DER from openssl; JWT wants r||s, 32 bytes each. */
    public static function derToRaw(string $der): string
    {
        $o = 3 + ord($der[3]) - 0;                                     // skip 30 len 02 rlen
        $rlen = ord($der[3]);
        $r = substr($der, 4, $rlen);
        $slen = ord($der[5 + $rlen]);
        $s = substr($der, 6 + $rlen, $slen);

        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT).str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }
}
