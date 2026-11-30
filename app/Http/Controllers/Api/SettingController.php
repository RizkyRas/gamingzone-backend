<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\AppSetting;

/**
 * Pengaturan aplikasi (kontak, pembayaran manual, promo) dalam bentuk key -> JSON.
 * Endpoint ini publik, jadi HANYA key yang aman ditampilkan ke pelanggan yang diizinkan.
 * Jangan menambah key berisi rahasia (mis. server key Midtrans) ke daftar ini.
 */
class SettingController extends Controller
{
    private const ALLOWED_KEYS = ['kontak', 'pembayaran', 'promo'];

    private function notAllowed()
    {
        return response()->json([
            'success' => false,
            'message' => 'Pengaturan tidak ditemukan'
        ], 404);
    }

    public function show($key)
    {
        if (!in_array($key, self::ALLOWED_KEYS, true)) {
            return $this->notAllowed();
        }

        $setting = AppSetting::find($key);

        return response()->json([
            'success' => true,
            'data' => $setting?->value ?? new \stdClass(),
            'updated_at' => $setting?->updated_at,
        ]);
    }

    /** Menggabungkan (merge) field yang dikirim ke nilai yang sudah ada */
    public function update(Request $request, $key)
    {
        if (!in_array($key, self::ALLOWED_KEYS, true)) {
            return $this->notAllowed();
        }

        $input = $request->except(['_method']);
        if (empty($input)) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada data pengaturan yang dikirim'
            ], 422);
        }

        $setting = AppSetting::find($key) ?? new AppSetting(['key' => $key, 'value' => []]);
        $setting->value = array_merge($setting->value ?? [], $input);
        $setting->save();

        return response()->json([
            'success' => true,
            'message' => 'Pengaturan berhasil disimpan',
            'data' => $setting->value,
            'updated_at' => $setting->updated_at,
        ]);
    }
}
