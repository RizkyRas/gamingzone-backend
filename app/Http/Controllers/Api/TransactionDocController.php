<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TransactionDocs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * API v2 booking room & pesanan cafe (wajib login Firebase).
 *   - Admin  : melihat & mengubah semua dokumen
 *   - User   : hanya dokumen miliknya (userId = uid token, atau email sama)
 *
 * {type} = bookings | cafe-orders
 */
class TransactionDocController extends Controller
{
    private function guardType(string $type): void
    {
        abort_unless(isset(TransactionDocs::TYPES[$type]), 404, 'Jenis data tidak dikenal');
    }

    /** id user MySQL yang TERHUBUNG (lewat /v2/link-account) ke akun Firebase pemanggil */
    private function mysqlUserId(Request $request): ?int
    {
        return AccountLinkController::mysqlUserIdFor($request);
    }

    /** Baris dari REST API Laravel (Postman) milik akun MySQL yang terhubung */
    private function isLinkedLaravelRow(Request $request, object $row): bool
    {
        $mysqlId = $this->mysqlUserId($request);
        return $mysqlId && !$row->firebase_uid && (int) ($row->user_id ?? 0) === $mysqlId;
    }

    private function isOwner(Request $request, object $row): bool
    {
        $uid = $request->attributes->get('firebase_uid');
        $email = $request->attributes->get('firebase_email');
        if ($row->firebase_uid && $row->firebase_uid === $uid) return true;
        // Transaksi yang dibuat lewat REST API Laravel (token Sanctum) oleh akun yang terhubung
        if ($this->isLinkedLaravelRow($request, $row)) return true;
        // Pencocokan email HANYA untuk data dari aplikasi (punya dokumen `extra`).
        // Data dari REST API Laravel tidak dicocokkan lewat email (email bisa didaftarkan orang lain).
        if (!$row->extra) return false;
        $rowEmail = strtolower((string) ($row->email_pemesan ?? ''));
        if ($email && $rowEmail !== '' && $rowEmail === $email) return true;
        $doc = json_decode($row->extra, true) ?: [];
        if (($doc['userId'] ?? null) === $uid) return true;
        if ($email && strtolower((string) ($doc['emailUser'] ?? '')) === $email) return true;
        return false;
    }

    /**
     * Dokumen untuk dikirim ke klien. Transaksi dari REST API Laravel milik akun yang
     * terhubung diberi userId = uid pemanggil, supaya filter riwayat di aplikasi ikut menampilkannya.
     */
    private function docFor(Request $request, string $type, object $row): array
    {
        $doc = TransactionDocs::toDoc($type, $row);
        if (empty($doc['userId']) && $this->isLinkedLaravelRow($request, $row)) {
            $doc['userId'] = $request->attributes->get('firebase_uid');
        }
        return $doc;
    }

    private function canAccess(Request $request, object $row): bool
    {
        return $request->attributes->get('is_admin') || $this->isOwner($request, $row);
    }

    public function index(Request $request, string $type)
    {
        $this->guardType($type);
        $table = TransactionDocs::table($type);
        $q = DB::table($table)->orderByDesc('created_at')->orderByDesc('id');

        if (!$request->attributes->get('is_admin')) {
            $uid = $request->attributes->get('firebase_uid');
            $email = $request->attributes->get('firebase_email');
            $mysqlId = $this->mysqlUserId($request);
            $q->where(function ($w) use ($uid, $email, $type, $mysqlId) {
                $w->where('firebase_uid', $uid);
                // transaksi dari REST API Laravel (Postman) milik akun MySQL yang terhubung
                if ($mysqlId) {
                    $w->orWhere(fn ($x) => $x->whereNull('firebase_uid')->where('user_id', $mysqlId));
                }
                // pencocokan email hanya untuk data dari aplikasi (punya dokumen `extra`)
                if ($email && $type === 'bookings') {
                    $w->orWhere(fn ($x) => $x->whereNotNull('extra')->whereRaw('LOWER(email_pemesan) = ?', [$email]));
                }
                if ($email) {
                    $w->orWhere('extra', 'like', '%"emailUser":"' . addcslashes($email, '%_"\\') . '"%');
                }
            });
        }

        $rows = $q->get();
        TransactionDocs::preload($type, $rows); // muat room/email/item sekaligus, bukan 1 query per baris
        $docs = $rows->map(fn ($row) => $this->docFor($request, $type, $row))->values();

        return response()->json(['success' => true, 'data' => $docs]);
    }

    public function show(Request $request, string $type, string $id)
    {
        $this->guardType($type);
        $row = TransactionDocs::findRow($type, $id);
        if (!$row || !$this->canAccess($request, $row)) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }
        return response()->json(['success' => true, 'data' => $this->docFor($request, $type, $row)]);
    }

    public function store(Request $request, string $type)
    {
        $this->guardType($type);
        $doc = TransactionDocs::resolveSentinels($request->except(['id', 'mysqlId']));

        if (empty($doc) || !is_array($doc)) {
            return response()->json(['success' => false, 'message' => 'Data kosong'], 422);
        }
        if ($type === 'bookings' && (empty($doc['jamMulai']) || empty($doc['namaRoom'] ?? $doc['namaPaket'] ?? null))) {
            return response()->json(['success' => false, 'message' => 'namaRoom dan jamMulai wajib diisi'], 422);
        }
        if ($type === 'cafe-orders' && empty($doc['items'])) {
            return response()->json(['success' => false, 'message' => 'items wajib diisi'], 422);
        }

        // User biasa hanya boleh membuat transaksi atas namanya sendiri
        if (!$request->attributes->get('is_admin') || empty($doc['userId'])) {
            $doc['userId'] = $request->attributes->get('firebase_uid');
        }
        $doc['createdAt'] = $doc['createdAt'] ?? ['__ts' => now()->toISOString()];

        $cols = TransactionDocs::columnsFromDoc($type, $doc);
        if (DB::table(TransactionDocs::table($type))->where('no_invoice', $cols['no_invoice'])->exists()) {
            return response()->json(['success' => false, 'message' => 'Nomor invoice sudah dipakai'], 409);
        }

        $cols['extra'] = json_encode($doc, JSON_UNESCAPED_UNICODE);
        $id = DB::table(TransactionDocs::table($type))->insertGetId($cols);
        $row = DB::table(TransactionDocs::table($type))->where('id', $id)->first();

        return response()->json([
            'success' => true,
            'message' => 'Data berhasil disimpan',
            'data' => TransactionDocs::toDoc($type, $row),
        ], 201);
    }

    /** Menggabungkan (merge) field yang dikirim ke dokumen */
    public function update(Request $request, string $type, string $id)
    {
        $this->guardType($type);
        $row = TransactionDocs::findRow($type, $id);
        if (!$row || !$this->canAccess($request, $row)) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }

        $patch = TransactionDocs::resolveSentinels($request->except(['id', 'mysqlId']));
        if (empty($patch)) {
            return response()->json(['success' => false, 'message' => 'Tidak ada perubahan yang dikirim'], 422);
        }
        if (!$request->attributes->get('is_admin')) {
            unset($patch['userId']); // pemilik tidak bisa dipindah oleh user biasa
        }

        $doc = array_merge(TransactionDocs::toDoc($type, $row), $patch);
        unset($doc['id'], $doc['mysqlId']);
        $doc['updatedAt'] = $doc['updatedAt'] ?? ['__ts' => now()->toISOString()];

        $cols = TransactionDocs::columnsFromDoc($type, $doc, $row);
        if ($cols['no_invoice'] !== $row->no_invoice
            && DB::table(TransactionDocs::table($type))->where('no_invoice', $cols['no_invoice'])->exists()) {
            $cols['no_invoice'] = $row->no_invoice;
        }
        $cols['extra'] = json_encode($doc, JSON_UNESCAPED_UNICODE);
        DB::table(TransactionDocs::table($type))->where('id', $row->id)->update($cols);

        $fresh = DB::table(TransactionDocs::table($type))->where('id', $row->id)->first();
        return response()->json([
            'success' => true,
            'message' => 'Data berhasil diperbarui',
            'data' => $this->docFor($request, $type, $fresh),
        ]);
    }

    /**
     * Hapus. Admin: semua. User: hanya transaksi miliknya yang belum dibayar
     * (dipakai saat pembayaran Midtrans dibatalkan / ditutup).
     */
    public function destroy(Request $request, string $type, string $id)
    {
        $this->guardType($type);
        $row = TransactionDocs::findRow($type, $id);
        if (!$row || !$this->canAccess($request, $row)) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }
        if (!$request->attributes->get('is_admin') && !in_array($row->status, ['pending_payment', 'menunggu'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Transaksi yang sudah diproses tidak bisa dihapus. Gunakan "Batalkan" atau sembunyikan dari riwayat.'
            ], 409);
        }

        if ($type === 'cafe-orders') {
            DB::table('order_items')->where('order_id', $row->id)->delete();
        }
        DB::table(TransactionDocs::table($type))->where('id', $row->id)->delete();

        return response()->json(['success' => true, 'message' => 'Data berhasil dihapus']);
    }

    /** PUBLIK: daftar booking tanpa data pribadi (cek jadwal terisi & statistik room) */
    public function publicBookings()
    {
        $rows = DB::table('bookings')->whereNotIn('status', ['dibatalkan'])
            ->orderByDesc('created_at')->limit(2000)->get();

        $list = $rows->map(function ($row) {
            $doc = TransactionDocs::toDoc('bookings', $row);
            $out = ['id' => $doc['id']];
            foreach (TransactionDocs::PUBLIC_BOOKING_FIELDS as $f) {
                if (array_key_exists($f, $doc)) $out[$f] = $doc[$f];
            }
            return $out;
        })->values();

        return response()->json(['success' => true, 'data' => $list]);
    }

    /**
     * Cek status pembayaran langsung ke Midtrans lalu perbarui dokumen.
     * Body: { "order_id": "BOOKING-<docId>-<timestamp>" | "CAFE-<docId>-<timestamp>" }
     */
    public function syncPayment(Request $request)
    {
        $validated = $request->validate(['order_id' => 'required|string|max:255']);
        $orderId = $validated['order_id'];

        if (!preg_match('/^(BOOKING|CAFE)-(.+)-(\d+)$/', $orderId, $m)) {
            return response()->json(['success' => false, 'message' => 'Format order_id tidak dikenal'], 422);
        }
        $type = $m[1] === 'BOOKING' ? 'bookings' : 'cafe-orders';
        $row = TransactionDocs::findRow($type, $m[2]);
        if (!$row || !$this->canAccess($request, $row)) {
            return response()->json(['success' => false, 'message' => 'Transaksi tidak ditemukan'], 404);
        }

        $serverKey = (string) env('MIDTRANS_SERVER_KEY');
        if ($serverKey === '') {
            return response()->json(['success' => false, 'message' => 'MIDTRANS_SERVER_KEY belum diatur'], 500);
        }
        $base = filter_var(env('MIDTRANS_IS_PRODUCTION', false), FILTER_VALIDATE_BOOLEAN)
            ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';

        $res = Http::timeout(10)->withBasicAuth($serverKey, '')->acceptJson()
            ->get($base . '/v2/' . rawurlencode($orderId) . '/status');
        $mt = $res->json() ?: [];
        $trx = $mt['transaction_status'] ?? null;
        $fraud = $mt['fraud_status'] ?? null;
        error_log('[payments/sync] ' . $orderId . ' http=' . $res->status() . ' code=' . ($mt['status_code'] ?? '-')
            . ' trx=' . ($trx ?? '-') . ' type=' . ($mt['payment_type'] ?? '-') . ' msg=' . ($mt['status_message'] ?? '-'));

        // Pemetaan status sama dengan webhook midtrans-backend (api/notification.js)
        $newStatus = null;
        if ($trx === 'capture' && $fraud === 'accept') $newStatus = 'dikonfirmasi';
        elseif ($trx === 'settlement') $newStatus = 'dikonfirmasi';
        elseif (in_array($trx, ['cancel', 'deny', 'expire'], true)) $newStatus = 'dibatalkan';

        $doc = TransactionDocs::toDoc($type, $row);
        $changed = false;
        if ($newStatus && ($doc['status'] ?? null) !== $newStatus
            && !in_array($doc['status'] ?? '', ['diproses', 'selesai', 'berlangsung'], true)) {
            $doc['status'] = $newStatus;
            $doc['midtransOrderId'] = $orderId;
            $doc['updatedAt'] = ['__ts' => now()->toISOString()];
            unset($doc['id'], $doc['mysqlId']);
            $cols = TransactionDocs::columnsFromDoc($type, $doc, $row);
            $cols['no_invoice'] = $row->no_invoice;
            $cols['extra'] = json_encode($doc, JSON_UNESCAPED_UNICODE);
            DB::table(TransactionDocs::table($type))->where('id', $row->id)->update($cols);
            $changed = true;
        }

        $fresh = DB::table(TransactionDocs::table($type))->where('id', $row->id)->first();
        return response()->json([
            'success' => true,
            'midtrans_status' => $trx,
            'midtrans_status_code' => $mt['status_code'] ?? (string) $res->status(),
            'status_diperbarui' => $changed,
            'data' => $this->docFor($request, $type, $fresh),
        ]);
    }
}
