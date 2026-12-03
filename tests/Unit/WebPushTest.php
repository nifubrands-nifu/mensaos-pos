<?php

namespace Tests\Unit;

use App\Services\Push\WebPush;
use PHPUnit\Framework\TestCase;

/** Message encryption checked against the worked example in RFC 8291 appendix A. */
class WebPushTest extends TestCase
{
    private const BODY = 'DGv6ra1nlYgDCS1FRnbzlwAAEABBBP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A_yl95bQpu6cVPTpK4Mqgkf1CXztLVBSt2Ks3oZwbuwXPXLWyouBWLVWGNWQexSgSxsj_Qulcy4a-fN';

    private function vector(): array
    {
        $uaPub = WebPush::unb64('BCVxsr7N_eNgVRqvHtD0zTZsEc6-VV-JvLexhqUzORcxaOzi6-AYWXvTBHm4bjyPjs7Vd8pZGH6SRpkNtoIAiw4');

        return [$uaPub, WebPush::unb64('BTBZMqHH6r4Tts7J_aSIgg'), WebPush::unb64('DGv6ra1nlYgDCS1FRnbzlw'), WebPush::unb64(self::BODY)];
    }

    public function test_encrypt_reproduces_the_rfc_vector(): void
    {
        [$uaPub, $auth, $salt, $expected] = $this->vector();
        $sender = WebPush::privateFromRaw(WebPush::unb64('yfWPiYE-n46HLnH0KqZOF1fJJU3MYrct3AELtAQ-oRw'), substr($expected, 21, 65));
        $this->assertSame(self::BODY, WebPush::b64(WebPush::encrypt('When I grow up, I want to be a watermelon', $uaPub, $auth, $sender, $salt)));
    }

    public function test_the_browser_side_reads_the_rfc_message_and_our_own(): void
    {
        [$uaPub, $auth, , $expected] = $this->vector();
        $ua = WebPush::privateFromRaw(WebPush::unb64('q1dXpw3UpT5VOmu_cf_v6ih07Aems3njxI-JWgLcM94'), $uaPub);
        $this->assertSame('When I grow up, I want to be a watermelon', WebPush::decrypt($expected, $ua, $uaPub, $auth));
        $this->assertSame('{"title":"Hi"}', WebPush::decrypt(WebPush::encrypt('{"title":"Hi"}', $uaPub, $auth), $ua, $uaPub, $auth));
    }

    public function test_vapid_header_is_a_valid_es256_jwt(): void
    {
        $k = WebPush::newKeyPair();
        $h = WebPush::vapidHeader('https://fcm.googleapis.com/fcm/send/abc', $k['private_pem'], $k['public'], 'mailto:a@b.co', 1000);
        $this->assertMatchesRegularExpression('/^vapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k='.preg_quote($k['public'], '/').'$/', $h);
        preg_match('/t=([\w-]+)\.([\w-]+)\.([\w-]+),/', $h, $m);
        $this->assertSame(['aud' => 'https://fcm.googleapis.com', 'exp' => 1000 + 43200, 'sub' => 'mailto:a@b.co'], json_decode(WebPush::unb64($m[2]), true));
        $this->assertSame(64, strlen(WebPush::unb64($m[3])));
        // the signature verifies with the public key
        $raw = WebPush::unb64($m[3]);
        $asn = fn (string $i) => (ord($i[0]) > 127 ? "\0" : '').ltrim($i, "\0") ?: "\0";
        $r = $asn(substr($raw, 0, 32));
        $s = $asn(substr($raw, 32));
        $der = "\x30".chr(4 + strlen($r) + strlen($s))."\x02".chr(strlen($r)).$r."\x02".chr(strlen($s)).$s;
        $pub = openssl_pkey_get_details(openssl_pkey_get_private($k['private_pem']))['key'];
        $this->assertSame(1, openssl_verify($m[1].'.'.$m[2], $der, $pub, OPENSSL_ALGO_SHA256));
    }
}
