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
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        if ($token === '') {
            return response()->json(['success' => false, 'message' => 'Silakan login sebagai admin terlebih dahulu'], 401);
        }

        // 1. Token Laravel (Sanctum)
        if (!str_contains($token, '.')) {
            $user = PersonalAccessToken::findToken($token)?->tokenable;
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Token tidak valid'], 401);
            }
            if (($user->role ?? null) !== 'admin') {
                return response()->json(['success' => false, 'message' => 'Akses khusus admin'], 403);
            }
            return $next($request);
        }

        // 2. Firebase ID token (JWT)
        try {
            $claims = FirebaseTokenVerifier::verify($token);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => 'Sesi login tidak valid'], 401);
        }
        if (FirebaseTokenVerifier::roleFor($claims['sub'], $token) !== 'admin') {
            return response()->json(['success' => false, 'message' => 'Akses khusus admin'], 403);
        }
        return $next($request);
    }
}
