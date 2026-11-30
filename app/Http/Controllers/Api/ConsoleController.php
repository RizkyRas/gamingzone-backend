<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Console;

class ConsoleController extends Controller
{
    public function index()
    {
        return response()->json([
            'success' => true,
            'data' => Console::orderBy('urutan')->orderBy('id')->get()
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'nama' => 'required|string|max:255',
            'image_url' => 'nullable|string',
            'urutan' => 'sometimes|integer',
        ]);
        $validated['urutan'] = $validated['urutan'] ?? ((int) Console::max('urutan') + 1);

        $console = Console::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Console berhasil ditambahkan',
            'data' => $console
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $console = Console::findByAnyId($id);

        if (!$console) {
            return response()->json(['success' => false, 'message' => 'Console tidak ditemukan'], 404);
        }

        $console->update($request->validate([
            'nama' => 'sometimes|required|string|max:255',
            'image_url' => 'nullable|string',
            'urutan' => 'sometimes|integer',
        ]));

        return response()->json([
            'success' => true,
            'message' => 'Console berhasil diperbarui',
            'data' => $console->fresh()
        ]);
    }

    public function destroy($id)
    {
        $console = Console::findByAnyId($id);

        if (!$console) {
            return response()->json(['success' => false, 'message' => 'Console tidak ditemukan'], 404);
        }

        $console->delete();

        return response()->json(['success' => true, 'message' => 'Console berhasil dihapus']);
    }
}
