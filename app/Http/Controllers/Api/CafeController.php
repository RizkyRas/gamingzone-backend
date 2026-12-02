<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Notification;
use Illuminate\Support\Facades\DB;

class CafeController extends Controller
{
    public function getMenus(Request $request)
    {
        $query = Menu::where('is_ready', true);

        if ($request->has('kategori') && $request->kategori != 'Semua') {
            $query->where('kategori', $request->kategori);
        }

        $menus = $query->orderBy('nama', 'asc')->get();

        return response()->json([
            'success' => true,
            'data' => $menus
        ]);
    }

    public function getOrders(Request $request)
    {
        $user = $request->user();
        $query = Order::with('items')->orderBy('id', 'desc');

        // Tanpa login: hanya pesanan tamu (mis. dari Postman). Pesanan pelanggan aplikasi
        // (punya firebase_uid) hanya bisa dilihat lewat /api/v2/cafe-orders yang wajib login.
        if (!$user) {
            $query->whereNull('firebase_uid');
        }

        if ($user && $user->role !== 'admin') {
            $query->where('user_id', $user->id);
        } elseif ($request->filled('nama_pemesan')) {
            $query->where('nama_pemesan', $request->nama_pemesan);
        } elseif ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        return response()->json([
            'success' => true,
            'data' => $query->get()
        ]);
    }

    public function storeOrder(Request $request)
    {
        $validated = $request->validate([
            'nomor_meja' => 'required|string',
            'nama_pemesan' => 'required|string',
            'items' => 'required|array|min:1',
            'items.*.qty' => 'required|integer|min:1',
            'items.*.nama' => 'nullable|string',
            'items.*.nama_menu' => 'nullable|string',
            'items.*.harga' => 'nullable',
            'items.*.menu_id' => 'nullable',
        ]);

        $user = $request->user();

        return DB::transaction(function () use ($validated, $user, $request) {
            $totalHarga = 0;
            $itemsData = [];

            $rawItems = $request->input('items', []);

            foreach ($rawItems as $item) {
                $qty = isset($item['qty']) ? intval($item['qty']) : 1;
                $menuId = isset($item['menu_id']) && is_numeric($item['menu_id']) ? intval($item['menu_id']) : null;
                $menu = $menuId ? Menu::find($menuId) : null;
                $nama = $item['nama'] ?? $item['nama_menu'] ?? ($menu ? $menu->nama : 'Menu');
                $harga = isset($item['harga']) && is_numeric($item['harga']) 
                    ? floatval($item['harga']) 
                    : ($menu ? floatval($menu->harga) : 25000);
                $subtotal = $harga * $qty;
                $totalHarga += $subtotal;

                $itemsData[] = [
                    'menu_id' => $menu ? $menu->id : 1,
                    'nama_menu' => $nama,
                    'harga' => $harga,
                    'qty' => $qty,
                    'subtotal' => $subtotal,
                ];
            }

            $order = Order::create([
                'no_invoice' => $request->input('no_invoice') ?? ('INV-CAFE-' . strtoupper(uniqid())),
                'user_id' => $user ? $user->id : null,
                'nama_pemesan' => $validated['nama_pemesan'],
                'nomor_meja' => $validated['nomor_meja'],
                'total_harga' => $totalHarga,
                'status' => $request->input('status', 'diproses'),
                'status_pembayaran' => $request->input('status_pembayaran', 'lunas'),
            ]);

            foreach ($itemsData as $data) {
                $order->items()->create($data);
            }

            // Notifikasi ke admin (muncul di menu Notifikasi web & mobile)
            $jumlahItem = array_sum(array_column($itemsData, 'qty'));
            \App\Services\AdminNotifier::push([
                'tipe' => 'pesanan_cafe_baru',
                'judul' => '🍽️ Pesanan Cafe Baru (REST API)',
                'pesan' => "{$order->nama_pemesan} memesan {$jumlahItem} item cafe ({$order->nomor_meja}) senilai Rp "
                    . number_format((float) $order->total_harga, 0, ',', '.'),
                'pesananCafeId' => (string) $order->id,
                'namaUser' => $order->nama_pemesan,
                'totalHarga' => (float) $order->total_harga,
                'noInvoice' => $order->no_invoice,
            ]);

            // Notifikasi ke pelanggan pemilik akun (bila memesan dengan token login)
            if ($user) {
                \App\Services\AdminNotifier::pushUser(\Illuminate\Support\Facades\DB::table('users')->where('id', $user->id)->first(), [
                    'tipe' => 'pembayaran_cafe_berhasil',
                    'judul' => 'Pesanan Cafe Diterima ✅',
                    'pesan' => "Pesanan cafe kamu ({$jumlahItem} item, {$order->nomor_meja}) senilai Rp "
                        . number_format((float) $order->total_harga, 0, ',', '.') . ' sedang diproses.',
                    'refId' => (string) $order->id,
                    'source' => 'cafe',
                ]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Pesanan cafe berhasil dibuat',
                'data' => $order->load('items')
            ], 201);
        });
    }

    public function updateOrderStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status' => 'required|string|in:menunggu,menunggu_konfirmasi,pending_payment,dikonfirmasi,diproses,diantar,selesai,dibatalkan',
            'status_pembayaran' => 'nullable|string|in:belum_bayar,dp,lunas,dibatalkan',
        ]);

        $order = Order::with('items')->find($id);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Pesanan cafe tidak ditemukan'
            ], 404);
        }

        $order->status = $validated['status'];
        if (!empty($validated['status_pembayaran'])) {
            $order->status_pembayaran = $validated['status_pembayaran'];
        }
        $order->save();

        // Notifikasi ke pelanggan pemilik pesanan (lonceng Notifikasi di web & HP)
        $pesanStatus = [
            'dikonfirmasi' => ['Pesanan Cafe Dikonfirmasi ✅', 'Pesanan cafe kamu sudah dikonfirmasi dan akan segera disiapkan.'],
            'diproses' => ['Pesanan Sedang Disiapkan 👨‍🍳', 'Pesanan cafe kamu sedang disiapkan.'],
            'diantar' => ['Pesanan Sedang Diantar 🚀', "Pesanan cafe kamu sedang diantar ke {$order->nomor_meja}."],
            'selesai' => ['Pesanan Selesai 🎉', 'Pesanan cafe kamu sudah selesai. Selamat menikmati!'],
            'dibatalkan' => ['Pesanan Dibatalkan ❌', 'Pesanan cafe kamu dibatalkan. Hubungi kasir bila ada pertanyaan.'],
        ];
        if ($order->user_id && isset($pesanStatus[$order->status])) {
            $owner = DB::table('users')->where('id', $order->user_id)->first();
            if ($owner) {
                \App\Services\AdminNotifier::pushUser($owner, [
                    'tipe' => 'status_cafe_' . $order->status,
                    'judul' => $pesanStatus[$order->status][0],
                    'pesan' => $pesanStatus[$order->status][1] . " (Invoice {$order->no_invoice})",
                    'refId' => (string) $order->id,
                    'source' => 'cafe',
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Status pesanan cafe berhasil diperbarui',
            'data' => $order->load('items')
        ]);
    }
}
