<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use App\Models\TipeRoom;
use App\Models\Room;
use App\Models\Banner;

class TipeRoomController extends Controller
{
    public function index()
    {
        return response()->json([
            'success' => true,
            'data' => TipeRoom::orderBy('urutan')->orderBy('id')->get()
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255|unique:tipe_rooms,nama',
            'urutan' => 'nullable|integer',
            'color_hex' => 'nullable|string|max:20',
        ]);

        $validated['urutan'] = $validated['urutan'] ?? ((int) TipeRoom::max('urutan') + 1);
        $tipe = TipeRoom::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Tipe room berhasil ditambahkan',
            'data' => $tipe
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $tipe = TipeRoom::findByAnyId($id);

        if (!$tipe) {
            return response()->json(['success' => false, 'message' => 'Tipe room tidak ditemukan'], 404);
        }

        $validated = $request->validate([
            'nama' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('tipe_rooms', 'nama')->ignore($tipe->id)],
            'urutan' => 'sometimes|integer',
            'color_hex' => 'nullable|string|max:20',
        ]);

        $oldNama = $tipe->nama;
        $tipe->update($validated);

        // Ikut ganti nama tipe pada paket room yang memakainya
        if (isset($validated['nama']) && $validated['nama'] !== $oldNama) {
            Room::where('tipe', $oldNama)->update(['tipe' => $validated['nama']]);
            // Banner promo yang menargetkan tipe ini juga ikut diganti
            Banner::where('target_tipe', $oldNama)->update(['target_tipe' => $validated['nama']]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Tipe room berhasil diperbarui',
            'data' => $tipe->fresh()
        ]);
    }

    /** Ditolak (409) bila masih ada paket room aktif dengan tipe ini */
    public function destroy($id)
    {
        $tipe = TipeRoom::findByAnyId($id);

        if (!$tipe) {
            return response()->json(['success' => false, 'message' => 'Tipe room tidak ditemukan'], 404);
        }

        $dipakai = Room::where('tipe', $tipe->nama)->where('is_active', true)->count();
        if ($dipakai > 0) {
            return response()->json([
                'success' => false,
                'message' => "Tipe \"{$tipe->nama}\" masih dipakai oleh {$dipakai} paket room. Pindahkan/hapus paketnya dulu."
            ], 409);
        }

        $tipe->delete();

        return response()->json([
            'success' => true,
            'message' => 'Tipe room berhasil dihapus'
        ]);
    }
}
