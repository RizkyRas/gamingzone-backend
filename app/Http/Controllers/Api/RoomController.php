<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Room;
use App\Models\Booking;
use App\Models\Banner;

class RoomController extends Controller
{
    public function index(Request $request)
    {
        $query = Room::where('is_active', true);

        if ($request->has('tipe') && $request->tipe != 'Semua') {
            $query->where('tipe', $request->tipe);
        }

        $rooms = $query->orderBy('id', 'asc')->get();

        return response()->json([
            'success' => true,
            'message' => 'Daftar room berhasil diambil',
            'data' => $rooms
        ]);
    }

    /** {id} boleh id MySQL atau id Firestore lama */
    public function show($id)
    {
        $room = Room::findByAnyId($id);

        if (!$room) {
            return response()->json([
                'success' => false,
                'message' => 'Room tidak ditemukan'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $room
        ]);
    }

    private function rules(bool $partial): array
    {
        $req = $partial ? 'sometimes|required' : 'required';
        return [
            'nama' => "$req|string|max:255",
            'tipe' => "$req|string|max:100",
            'harga_per_jam' => "$req|numeric|min:0",
            'kapasitas' => 'nullable|integer|min:0',
            'deskripsi' => 'nullable|string',
            'fasilitas' => 'nullable|array',
            'fasilitas.*' => 'string|max:100',
            'image_url' => 'nullable|string|max:255',
            'bisa_booking' => 'sometimes|boolean',
        ];
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules(false));
        $validated['is_active'] = true;
        $validated['bisa_booking'] = $validated['bisa_booking'] ?? true;
        $validated['fasilitas'] = $validated['fasilitas'] ?? [];

        $room = Room::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Paket room berhasil ditambahkan',
            'data' => $room
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $room = Room::findByAnyId($id);

        if (!$room || !$room->is_active) {
            return response()->json(['success' => false, 'message' => 'Room tidak ditemukan'], 404);
        }

        $oldNama = $room->nama;
        $room->update($request->validate($this->rules(true)));

        // Nama paket berubah -> perbarui label di banner yang menunjuk paket ini
        if ($room->nama !== $oldNama) {
            Banner::where('target_paket_id', $room->firestore_id ?? (string) $room->id)
                ->update(['target_paket_nama' => $room->nama]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Paket room berhasil diperbarui',
            'data' => $room->fresh()
        ]);
    }

    /**
     * Hapus paket. Bila sudah pernah dibooking (tabel bookings), room hanya
     * dinonaktifkan (is_active = false) agar riwayat booking tetap utuh.
     */
    public function destroy($id)
    {
        $room = Room::findByAnyId($id);

        if (!$room || !$room->is_active) {
            return response()->json(['success' => false, 'message' => 'Room tidak ditemukan'], 404);
        }

        if (Booking::where('room_id', $room->id)->exists()) {
            $room->update(['is_active' => false]);
            return response()->json([
                'success' => true,
                'message' => 'Paket room dinonaktifkan (sudah memiliki riwayat booking)'
            ]);
        }

        $room->delete();

        return response()->json([
            'success' => true,
            'message' => 'Paket room berhasil dihapus'
        ]);
    }

    /** Tambah satu penilaian bintang (1-5) ke paket room */
    public function rate(Request $request, $id)
    {
        $validated = $request->validate([
            'rating' => 'required|integer|min:1|max:5',
        ]);

        $room = Room::findByAnyId($id);

        if (!$room) {
            return response()->json(['success' => false, 'message' => 'Room tidak ditemukan'], 404);
        }

        $room->increment('rating_sum', $validated['rating']);
        $room->increment('rating_count');

        return response()->json([
            'success' => true,
            'message' => 'Rating berhasil disimpan',
            'data' => $room->fresh()
        ]);
    }
}
