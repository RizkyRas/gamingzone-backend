<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use App\Services\FirebaseTokenVerifier;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wajib login Firebase: header "Authorization: Bearer <Firebase ID Token>".
 * Menyimpan ke request attributes:
 *   firebase_uid, firebase_email, firebase_role ('admin' | 'user'), is_admin (bool)
 *
 * Pemakaian di route: ->middleware('firebase.auth')        (user login mana pun)
 *                     ->middleware('firebase.auth:admin')  (khusus admin)
 */
class FirebaseAuth
{
    public function handle(Request $request, Closure $next, ?string $level = null): Response
    {
        $token = $request->bearerToken();

        if (!$token) {
            return response()->json([
                'success' => false,
                'message' => 'Silakan login terlebih dahulu (token Firebase tidak ada)'
            ], 401);
        }

        try {
            $claims = FirebaseTokenVerifier::verify($token);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Sesi login tidak valid: ' . $e->getMessage()
            ], 401);
        }

        $uid = $claims['sub'];
        $role = FirebaseTokenVerifier::roleFor($uid, $token);

        $request->attributes->set('firebase_uid', $uid);
        $request->attributes->set('firebase_email', strtolower((string) ($claims['email'] ?? '')));
        $request->attributes->set('firebase_role', $role);
        $request->attributes->set('is_admin', $role === 'admin');

        if ($level === 'admin' && $role !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Akses khusus admin'
            ], 403);
        }

        return $next($request);
    }
}
