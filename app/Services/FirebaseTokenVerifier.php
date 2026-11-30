<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;

/**
 * Verifikasi Firebase ID Token (JWT RS256) tanpa library tambahan.
 * Mengikuti aturan resmi: https://firebase.google.com/docs/auth/admin/verify-id-tokens#verify_id_tokens_using_a_third-party_jwt_library
 *
 * Tidak memakai kunci rahasia apa pun: tanda tangan dicek dengan sertifikat PUBLIK Google.
 */
class FirebaseTokenVerifier
{
    private const CERT_URL = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';
    private const CACHE_FILE = '/tmp/firebase_certs.json';
    private const LEEWAY = 300; // toleransi selisih jam (detik)

    public static function projectId(): string
    {
        return (string) (env('FIREBASE_PROJECT_ID') ?: 'gaming-zone-41b5d');
    }

    /**
     * @return array claims token (sub = uid, email, dst)
     * @throws \RuntimeException bila token tidak valid
     */
    public static function verify(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new \RuntimeException('Format token tidak valid');
        }
        [$h64, $p64, $s64] = $parts;

        $header = json_decode(self::b64urlDecode($h64), true);
        $claims = json_decode(self::b64urlDecode($p64), true);
        $signature = self::b64urlDecode($s64);

        if (!is_array($header) || !is_array($claims) || ($header['alg'] ?? '') !== 'RS256' || empty($header['kid'])) {
            throw new \RuntimeException('Header token tidak valid');
        }

        $certs = self::certs();
        $cert = $certs[$header['kid']] ?? null;
        if (!$cert) {
            // Sertifikat Google berganti berkala: ambil ulang sekali
            $certs = self::certs(true);
            $cert = $certs[$header['kid']] ?? null;
        }
        if (!$cert) {
            throw new \RuntimeException('Kunci penandatangan token tidak dikenal');
        }

        $ok = openssl_verify($h64 . '.' . $p64, $signature, $cert, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new \RuntimeException('Tanda tangan token tidak valid');
        }

        $now = time();
        $project = self::projectId();
        if (($claims['aud'] ?? null) !== $project) {
            throw new \RuntimeException('Token bukan untuk project ini');
        }
        if (($claims['iss'] ?? null) !== 'https://securetoken.google.com/' . $project) {
            throw new \RuntimeException('Penerbit token tidak valid');
        }
        if (($claims['exp'] ?? 0) < $now - self::LEEWAY) {
            throw new \RuntimeException('Token sudah kedaluwarsa');
        }
        if (($claims['iat'] ?? PHP_INT_MAX) > $now + self::LEEWAY) {
            throw new \RuntimeException('Token belum berlaku');
        }
        if (empty($claims['sub']) || !is_string($claims['sub'])) {
            throw new \RuntimeException('Token tanpa user id');
        }

        return $claims;
    }

    /**
     * Ambil role user dari dokumen Firestore users/{uid}, memakai token user itu sendiri
     * (aturan keamanan Firestore tetap berlaku). Default 'user' bila gagal / tidak ada.
     */
    public static function roleFor(string $uid, string $idToken): string
    {
        // Cache 5 menit per uid (di /tmp instance serverless) supaya tidak membaca Firestore tiap request
        $cacheFile = '/tmp/fb_role_' . sha1($uid) . '.json';
        $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && ($cached['expires'] ?? 0) > time() && isset($cached['role'])) {
            return (string) $cached['role'];
        }
        $role = self::fetchRole($uid, $idToken);
        @file_put_contents($cacheFile, json_encode(['role' => $role, 'expires' => time() + 300]));
        return $role;
    }

    private static function fetchRole(string $uid, string $idToken): string
    {
        try {
            $url = sprintf(
                'https://firestore.googleapis.com/v1/projects/%s/databases/(default)/documents/users/%s',
                self::projectId(),
                rawurlencode($uid)
            );
            $res = Http::timeout(5)->withToken($idToken)->get($url);
            if ($res->ok()) {
                return (string) ($res->json('fields.role.stringValue') ?? 'user');
            }
        } catch (\Throwable $e) {
            // abaikan, anggap user biasa
        }
        return 'user';
    }

    private static function certs(bool $refresh = false): array
    {
        if (!$refresh && is_file(self::CACHE_FILE)) {
            $cached = json_decode((string) @file_get_contents(self::CACHE_FILE), true);
            if (is_array($cached) && ($cached['expires'] ?? 0) > time() && is_array($cached['certs'] ?? null)) {
                return $cached['certs'];
            }
        }

        $res = Http::timeout(5)->get(self::CERT_URL);
        if (!$res->ok()) {
            throw new \RuntimeException('Gagal mengambil sertifikat Google');
        }
        $certs = $res->json() ?: [];

        $maxAge = 3600;
        if (preg_match('/max-age=(\d+)/', (string) $res->header('Cache-Control'), $m)) {
            $maxAge = (int) $m[1];
        }
        @file_put_contents(self::CACHE_FILE, json_encode(['expires' => time() + $maxAge, 'certs' => $certs]));

        return $certs;
    }

    private static function b64urlDecode(string $data): string
    {
        $data = strtr($data, '-_', '+/');
        $pad = strlen($data) % 4;
        if ($pad) {
            $data .= str_repeat('=', 4 - $pad);
        }
        return (string) base64_decode($data);
    }
}
