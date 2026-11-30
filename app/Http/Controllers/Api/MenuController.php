<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Menu;
use App\Models\OrderItem;

class MenuController extends Controller
{
    /**
     * Daftar menu cafe.
     * Default hanya menu yang ready (untuk customer); ?all=1 untuk admin (termasuk yang habis).
     */
    public function index(Request $request)
    {
        $query = Menu::query();

        if (!$request->boolean('all')) {
            $query->where('is_ready', true);
        }

        if ($request->filled('kategori') && $request->kategori !== 'Semua') {
            $query->where('kategori', $request->kategori);
        }

        return response()->json([
            'success' => true,
            'data' => $query->orderBy('nama', 'asc')->get()
        ]);
    }

    public function show($id)
    {
        $menu = Menu::find($id);

        if (!$menu) {
            return response()->json(['success' => false, 'message' => 'Menu tidak ditemukan'], 404);
        }

        return response()->json(['success' => true, 'data' => $menu]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'sub_judul' => 'nullable|string|max:255',
            'kategori' => 'required|string|max:100',
            'harga' => 'required|numeric|min:0',
            'deskripsi' => 'nullable|string',
            'image_url' => 'nullable|string|max:255',
            'is_ready' => 'nullable|boolean',
        ]);

        $validated['is_ready'] = $validated['is_ready'] ?? true;
        $menu = Menu::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Menu berhasil ditambahkan',
            'data' => $menu
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $menu = Menu::find($id);

        if (!$menu) {
            return response()->json(['success' => false, 'message' => 'Menu tidak ditemukan'], 404);
        }

        $validated = $request->validate([
            'nama' => 'sometimes|required|string|max:255',
            'sub_judul' => 'nullable|string|max:255',
            'kategori' => 'sometimes|required|string|max:100',
            'harga' => 'sometimes|required|numeric|min:0',
            'deskripsi' => 'nullable|string',
            'image_url' => 'nullable|string|max:255',
            'is_ready' => 'sometimes|boolean',
        ]);

        $menu->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Menu berhasil diperbarui',
            'data' => $menu->fresh()
        ]);
    }

    /**
     * Hapus menu. Ditolak (409) bila menu sudah pernah dipesan, karena
     * order_items.menu_id memakai ON DELETE CASCADE sehingga riwayat pesanan ikut terhapus.
     */
    public function destroy($id)
    {
        $menu = Menu::find($id);

        if (!$menu) {
            return response()->json(['success' => false, 'message' => 'Menu tidak ditemukan'], 404);
        }

        if (OrderItem::where('menu_id', $menu->id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Menu ini sudah pernah dipesan sehingga tidak bisa dihapus (riwayat pesanan akan rusak). Tandai sebagai "Habis" saja.'
            ], 409);
        }

        $menu->delete();

        return response()->json([
            'success' => true,
            'message' => 'Menu berhasil dihapus'
        ]);
    }
}
