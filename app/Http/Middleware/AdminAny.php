<?php

namespace App\Http\Middleware;

use App\Services\FirebaseTokenVerifier;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Khusus admin. Header "Authorization: Bearer <token>" boleh berupa:
 *   - token Laravel/Sanctum hasil POST /login dari akun MySQL ber-role admin (mis. Postman), atau
 *   - Firebase ID token akun aplikasi ber-role admin (web & aplikasi mobile).
 */
class AdminAny
{
    /** $level: 'admin' (bawaan) = khusus admin; 'login' = siapa pun yang sudah login */
    public function handle(Request $request, Closure $next, string $level = 'admin'): Response
    {
        $token = (string) $request->bearerToken();
        if ($token === '') {
            $msg = $level === 'login' ? 'Silakan login terlebih dahulu' : 'Silakan login sebagai admin terlebih dahulu';
            return response()->json(['success' => false, 'message' => $msg], 401);
        }

        if (!str_contains($token, '.')) {
            // 1. Token Laravel (Sanctum)
            $user = PersonalAccessToken::findToken($token)?->tokenable;
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Token tidak valid'], 401);
            }
            $request->setUserResolver(fn () => $user);
            $isAdmin = ($user->role ?? null) === 'admin';
        } else {
            // 2. Firebase ID token (JWT)
            try {
                $claims = FirebaseTokenVerifier::verify($token);
            } catch (\Throwable $e) {
                return response()->json(['success' => false, 'message' => 'Sesi login tidak valid'], 401);
            }
            $isAdmin = FirebaseTokenVerifier::roleFor($claims['sub'], $token) === 'admin';
            $request->attributes->set('firebase_uid', $claims['sub']);
        }

        $request->attributes->set('is_admin', $isAdmin);
        if ($level !== 'login' && !$isAdmin) {
            return response()->json(['success' => false, 'message' => 'Akses khusus admin'], 403);
        }
        return $next($request);
    }
}
