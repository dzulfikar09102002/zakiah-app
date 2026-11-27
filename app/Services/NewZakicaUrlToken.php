<?php

namespace App\Services;

use RuntimeException;

/**
 * Token id terenkripsi untuk URL NewZakicaPOS (pasangan Lib/General/UrlToken.cs di sana):
 * AES-256-GCM atas "{jenis}:{entitas}:{id}", nonce = HMAC-SHA256 dari teksnya (deterministik),
 * base64url(nonce | cipher | tag). Kunci bersama: NEWZAKICA_URL_KEY = Security:UrlKey.
 */
class NewZakicaUrlToken
{
    public const SALE = 's';

    public const TAKING = 'r';

    public static function encode(string $kind, int $entityId, int $id): string
    {
        $secret = trim((string) config('services.newzakica.url_key'));
        if ($secret === '') {
            throw new RuntimeException('NEWZAKICA_URL_KEY belum dikonfigurasi.');
        }

        $plain = "{$kind}:{$entityId}:{$id}";
        $encKey = hash('sha256', 'zk-url-enc|'.$secret, true);
        $nonceKey = hash('sha256', 'zk-url-nonce|'.$secret, true);
        $nonce = substr(hash_hmac('sha256', $plain, $nonceKey, true), 0, 12);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $encKey, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);

        return rtrim(strtr(base64_encode($nonce.$cipher.$tag), '+/', '-_'), '=');
    }
}
