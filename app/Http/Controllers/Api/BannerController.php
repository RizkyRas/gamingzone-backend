<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Banner;

class BannerController extends Controller
{
    public function index()
    {
        return response()->json([
            'success' => true,
            'data' => Banner::orderBy('urutan')->orderBy('id')->get()
        ]);
    }

    private function rules(): array
    {
        return [
            'title' => 'nullable|string|max:255',
            'subtitle' => 'nullable|string|max:255',
            'desc' => 'nullable|string',
            'image_url' => 'nullable|string',
            'urutan' => 'sometimes|integer',
            'target_type' => 'sometimes|in:semua,tipe,paket,menu',
            'target_tipe' => 'nullable|string|max:255',
            'target_paket_id' => 'nullable|string|max:64',
            'target_paket_nama' => 'nullable|string|max:255',
            'target_kategori_menu' => 'nullable|string|max:100',
        ];
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->rules());
        $validated['target_type'] = $validated['target_type'] ?? 'semua';
        $validated['urutan'] = $validated['urutan'] ?? ((int) Banner::max('urutan') + 1);

        $banner = Banner::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Banner berhasil ditambahkan',
            'data' => $banner
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $banner = Banner::findByAnyId($id);

        if (!$banner) {
            return response()->json(['success' => false, 'message' => 'Banner tidak ditemukan'], 404);
        }

        $banner->update($request->validate($this->rules()));

        return response()->json([
            'success' => true,
            'message' => 'Banner berhasil diperbarui',
            'data' => $banner->fresh()
        ]);
    }

    public function destroy($id)
    {
        $banner = Banner::findByAnyId($id);

        if (!$banner) {
            return response()->json(['success' => false, 'message' => 'Banner tidak ditemukan'], 404);
        }

        $banner->delete();

        return response()->json(['success' => true, 'message' => 'Banner berhasil dihapus']);
    }
}
