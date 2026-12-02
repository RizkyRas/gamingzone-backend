<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Notification;

class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $target = $request->query('target', 'user');

        $query = Notification::orderBy('id', 'desc');

        // Notifikasi admin hanya untuk admin; user lain hanya notifikasinya sendiri
        if (($user && $user->role === 'admin') || $request->attributes->get('is_admin')) {
            $query->where('target', 'admin');
        } elseif ($user) {
            $query->where('target', 'user')->where('user_id', $user->id);
        } else {
            $query->whereRaw('0 = 1');
        }

        return response()->json([
            'success' => true,
            'data' => $query->get()
        ]);
    }

    public function markAsRead(Request $request, $id)
    {
        $notification = Notification::findOrFail($id);
        $user = $request->user();
        $boleh = $user && ($user->role === 'admin'
            ? $notification->target === 'admin'
            : ($notification->target === 'user' && (int) $notification->user_id === (int) $user->id));
        if (!$boleh) {
            return response()->json(['success' => false, 'message' => 'Notifikasi tidak ditemukan'], 404);
        }
        $notification->update(['dibaca' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Notifikasi ditandai sudah dibaca'
        ]);
    }

    public function markAllAsRead(Request $request)
    {
        $user = $request->user();
        $target = $request->query('target', 'user');

        $query = Notification::where('dibaca', false);

        // Notifikasi admin hanya untuk admin; user lain hanya notifikasinya sendiri
        if (($user && $user->role === 'admin') || $request->attributes->get('is_admin')) {
            $query->where('target', 'admin');
        } elseif ($user) {
            $query->where('target', 'user')->where('user_id', $user->id);
        } else {
            $query->whereRaw('0 = 1');
        }

        $query->update(['dibaca' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Semua notifikasi ditandai sudah dibaca'
        ]);
    }
}

