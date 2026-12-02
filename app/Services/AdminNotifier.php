<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menambah notifikasi ke kotak masuk admin (tabel admin_notifications),
 * yang ditampilkan di menu Notifikasi admin web & aplikasi mobile.
 * Dipakai untuk transaksi yang masuk lewat REST API (mis. dari Postman).
 */
class AdminNotifier
{
    /**
     * Notifikasi untuk pelanggan pemilik akun Laravel (transaksi dari REST API, mis. Postman).
     * Bila akun sudah terhubung ke Firebase -> ditujukan ke uid-nya; bila belum -> "mysql:<id>",
     * yang otomatis terlihat setelah akun dihubungkan saat login di aplikasi.
     */
    public static function pushUser(object $user, array $data): void
    {
        try {
            $owner = $user->firebase_uid ?: ('mysql:' . $user->id);
            $now = now();
            $data['userId'] = $owner;
            $data['dibaca'] = $data['dibaca'] ?? false;
            $data['createdAt'] = $data['createdAt'] ?? ['__ts' => $now->toISOString()];
            DB::table('user_notifications')->insert([
                'doc_id' => Str::random(20),
                'user_uid' => $owner,
                'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function push(array $data): void
    {
        try {
            $now = now();
            $data['dibaca'] = $data['dibaca'] ?? false;
            $data['createdAt'] = $data['createdAt'] ?? ['__ts' => $now->toISOString()];
            DB::table('admin_notifications')->insert([
                'doc_id' => Str::random(20),
                'user_uid' => null,
                'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (\Throwable $e) {
            // Notifikasi tidak boleh menggagalkan transaksi utama
            report($e);
        }
    }
}
