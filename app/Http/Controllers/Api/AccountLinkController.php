<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Menghubungkan akun Firebase (login aplikasi) dengan akun MySQL/Laravel yang sama.
 *
 * Hanya bisa dilakukan oleh orang yang memegang KEDUA bukti:
 *   - Firebase ID token (header Authorization, dicek middleware firebase.auth)
 *   - token Laravel/Sanctum hasil POST /login (artinya tahu password akun MySQL)
 * dan email kedua akun harus sama. Hasilnya disimpan di users.firebase_uid, sehingga
 * transaksi & notifikasi dari REST API Laravel (mis. Postman) ikut tampil di aplikasi.
 */
class AccountLinkController extends Controller
{
    public function link(Request $request)
    {
        $validated = $request->validate(['laravel_token' => 'required|string|max:500']);

        $token = PersonalAccessToken::findToken($validated['laravel_token']);
        $user = $token?->tokenable;
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Token Laravel tidak valid'], 401);
        }

        $uid = (string) $request->attributes->get('firebase_uid');
        $email = (string) $request->attributes->get('firebase_email');
        if ($email === '' || strtolower((string) $user->email) !== $email) {
            return response()->json(['success' => false, 'message' => 'Email akun tidak sama'], 409);
        }

        DB::transaction(function () use ($user, $uid) {
            // Satu uid Firebase hanya untuk satu akun MySQL
            DB::table('users')->where('firebase_uid', $uid)->where('id', '!=', $user->id)->update(['firebase_uid' => null]);
            DB::table('users')->where('id', $user->id)->update(['firebase_uid' => $uid]);

            // Notifikasi yang dibuat sebelum akun terhubung ("mysql:<id>") dipindah ke uid Firebase
            $rows = DB::table('user_notifications')->where('user_uid', 'mysql:' . $user->id)->get(['id', 'data']);
            foreach ($rows as $row) {
                $data = json_decode((string) $row->data, true) ?: [];
                $data['userId'] = $uid;
                DB::table('user_notifications')->where('id', $row->id)->update([
                    'user_uid' => $uid,
                    'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                ]);
            }
        });

        return response()->json(['success' => true, 'message' => 'Akun terhubung', 'data' => ['mysql_user_id' => $user->id]]);
    }

    /**
     * Samakan nama & no HP di akun MySQL yang terhubung setelah pelanggan mengubah profil
     * di aplikasi. Hanya mengubah akun milik pemanggil sendiri (lewat users.firebase_uid).
     */
    public function updateProfile(Request $request)
    {
        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'no_hp' => 'sometimes|nullable|string|max:30',
        ]);
        $id = self::mysqlUserIdFor($request);
        if (!$id) {
            return response()->json(['success' => true, 'message' => 'Akun belum terhubung ke MySQL', 'data' => null]);
        }
        $patch = [];
        if (array_key_exists('name', $validated) && trim($validated['name']) !== '') $patch['name'] = trim($validated['name']);
        if (array_key_exists('no_hp', $validated)) $patch['no_hp'] = trim((string) $validated['no_hp']);
        if ($patch) {
            $patch['updated_at'] = now();
            DB::table('users')->where('id', $id)->update($patch);
        }
        return response()->json(['success' => true, 'message' => 'Profil MySQL diperbarui', 'data' => ['mysql_user_id' => $id]]);
    }

    /**
     * Samakan password akun MySQL setelah password login aplikasi (Firebase) diubah di
     * Pengaturan Akun web / aplikasi, supaya login REST API (POST /login) tetap sama.
     * Hanya untuk akun milik pemanggil: yang sudah terhubung, atau yang emailnya sama DAN
     * password lamanya cocok dengan password MySQL (sekaligus dihubungkan).
     */
    public function updatePassword(Request $request)
    {
        $validated = $request->validate([
            'password' => 'required|string|min:6|max:255',
            'current_password' => 'nullable|string|max:255',
        ]);
        $uid = (string) $request->attributes->get('firebase_uid');
        $id = self::mysqlUserIdFor($request);

        if (!$id && !empty($validated['current_password'])) {
            $email = (string) $request->attributes->get('firebase_email');
            $user = $email !== '' ? DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->first() : null;
            if ($user && Hash::check($validated['current_password'], $user->password)) {
                DB::table('users')->where('firebase_uid', $uid)->where('id', '!=', $user->id)->update(['firebase_uid' => null]);
                DB::table('users')->where('id', $user->id)->update(['firebase_uid' => $uid]);
                $id = (int) $user->id;
            }
        }

        if (!$id) {
            return response()->json(['success' => true, 'message' => 'Akun MySQL belum terhubung, password MySQL tidak diubah', 'data' => ['synced' => false]]);
        }

        DB::table('users')->where('id', $id)->update([
            'password' => Hash::make($validated['password']),
            'updated_at' => now(),
        ]);
        return response()->json(['success' => true, 'message' => 'Password MySQL ikut diperbarui', 'data' => ['synced' => true]]);
    }

    /** id user MySQL yang terhubung ke akun Firebase pemanggil (atau null) */
    public static function mysqlUserIdFor(Request $request): ?int
    {
        if (!$request->attributes->has('mysql_user_id')) {
            $id = DB::table('users')->where('firebase_uid', (string) $request->attributes->get('firebase_uid'))->value('id');
            $request->attributes->set('mysql_user_id', $id ? (int) $id : null);
        }
        return $request->attributes->get('mysql_user_id');
    }
}
