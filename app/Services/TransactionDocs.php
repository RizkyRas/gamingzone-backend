<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Penyimpanan dokumen transaksi (booking room & pesanan cafe) di MySQL.
 *
 * Dokumen lengkap (bentuk yang dipakai web & Flutter, nama field camelCase) disimpan di kolom `extra` (JSON),
 * sedangkan kolom inti (no_invoice, nama_pemesan, tanggal, total_harga, status, ...) selalu diturunkan dari
 * dokumen supaya tetap bisa dipakai untuk laporan SQL & endpoint lama.
 *
 * Nilai waktu di dalam dokumen disimpan sebagai {"__ts": "<ISO-8601>"}.
 * Klien boleh mengirim {"__serverTimestamp": true} untuk "waktu server sekarang".
 */
class TransactionDocs
{
    public const TYPES = [
        'bookings' => ['table' => 'bookings', 'prefix' => 'GZ'],
        'cafe-orders' => ['table' => 'orders', 'prefix' => 'GZC'],
    ];

    public static function table(string $type): string
    {
        return self::TYPES[$type]['table'];
    }

    /** Data pendukung yang dimuat sekaligus untuk banyak baris (menghindari 1 query per baris) */
    private static array $rooms = [];
    private static array $emails = [];
    private static array $items = [];

    /**
     * Muat sekaligus room, email akun, dan item pesanan untuk baris-baris yang belum punya dokumen `extra`
     * (data dari REST API Laravel), sebelum toDoc dipanggil per baris.
     */
    public static function preload(string $type, iterable $rows): void
    {
        $plain = collect($rows)->filter(fn ($r) => empty($r->extra));
        if ($plain->isEmpty()) return;
        if ($type === 'bookings') {
            $ids = $plain->pluck('room_id')->filter()->unique()->all();
            if ($ids) self::$rooms = DB::table('rooms')->whereIn('id', $ids)->get()->keyBy('id')->all() + self::$rooms;
            return;
        }
        $orderIds = $plain->pluck('id')->all();
        foreach ($orderIds as $oid) self::$items[$oid] = [];
        foreach (DB::table('order_items')->whereIn('order_id', $orderIds)->orderBy('id')->get() as $it) {
            self::$items[$it->order_id][] = $it;
        }
        $userIds = $plain->pluck('user_id')->filter()->unique()->all();
        if ($userIds) {
            foreach (DB::table('users')->whereIn('id', $userIds)->pluck('email', 'id') as $uid => $em) self::$emails[$uid] = $em;
        }
    }

    /** Cari baris berdasarkan id dokumen (id Firestore lama) atau id MySQL */
    public static function findRow(string $type, string $id): ?object
    {
        $q = DB::table(self::table($type))->where('firestore_id', $id);
        if (ctype_digit($id)) {
            $q->orWhere('id', (int) $id);
        }
        return $q->first();
    }

    public static function docId(object $row): string
    {
        return $row->firestore_id ?: (string) $row->id;
    }

    /** Baris MySQL -> dokumen (bentuk camelCase yang dipakai aplikasi) */
    public static function toDoc(string $type, object $row): array
    {
        $doc = $row->extra ? (json_decode($row->extra, true) ?: []) : self::docFromColumns($type, $row);

        $doc['id'] = self::docId($row);
        $doc['mysqlId'] = (int) $row->id;
        if (empty($doc['createdAt']) && $row->created_at) {
            $doc['createdAt'] = ['__ts' => self::iso($row->created_at)];
        }
        return $doc;
    }

    /** Untuk baris lama tanpa `extra` (mis. dibuat lewat Postman) */
    private static function docFromColumns(string $type, object $row): array
    {
        $created = $row->created_at ? ['__ts' => self::iso($row->created_at)] : null;

        if ($type === 'bookings') {
            $room = $row->room_id ? (self::$rooms[$row->room_id] ?? DB::table('rooms')->where('id', $row->room_id)->first()) : null;
            return [
                'noInvoice' => $row->no_invoice,
                'invoiceNo' => $row->no_invoice,
                'userId' => $row->firebase_uid,
                'namaUser' => $row->nama_pemesan,
                'emailUser' => $row->email_pemesan,
                'nomorHP' => $row->no_hp_pemesan,
                'namaRoom' => $room->nama ?? 'Room Gaming',
                'namaPaket' => $room->nama ?? 'Room Gaming',
                'type' => $room->tipe ?? null,
                'tipeRoom' => $room->tipe ?? null,
                'paketId' => $room ? ($room->firestore_id ?: (string) $room->id) : null,
                'tanggalBooking' => $row->tanggal_booking,
                'tanggal' => $row->tanggal_booking ? date('d-m-Y', strtotime($row->tanggal_booking)) : null,
                'jamMulai' => $row->jam_mulai ? substr($row->jam_mulai, 0, 5) : null,
                'jamSelesai' => $row->jam_selesai ? substr($row->jam_selesai, 0, 5) : null,
                'durasi' => (int) $row->durasi_jam,
                'totalHarga' => (float) $row->total_harga,
                'dp' => (float) $row->dp_dibayar,
                'sisaBayar' => (float) $row->sisa_bayar,
                'jumlahDiterima' => in_array($row->status_pembayaran, ['lunas'], true) ? (float) $row->total_harga
                    : (in_array($row->status_pembayaran, ['dp'], true) ? (float) $row->dp_dibayar : 0),
                'status' => $row->status,
                'statusBayar' => $row->status_pembayaran,
                'statusPembayaran' => $row->status_pembayaran,
                'catatan' => $row->catatan,
                'midtransOrderId' => $row->midtrans_order_id,
                'source' => 'booking',
                'createdAt' => $created,
            ];
        }

        $items = collect(self::$items[$row->id] ?? DB::table('order_items')->where('order_id', $row->id)->get())->map(fn ($it) => [
            'id' => (string) $it->menu_id,
            'nama' => $it->nama_menu,
            'harga' => (float) $it->harga,
            'qty' => (int) $it->qty,
            'subtotal' => (float) $it->subtotal,
        ])->all();

        $lunas = $row->status !== 'dibatalkan'
            && ($row->status_pembayaran === 'lunas' || in_array($row->status, ['selesai', 'diproses'], true));

        // Pesanan dari REST API Laravel (Postman) dengan akun: ambil email akunnya
        $emailUser = $row->user_id ? (self::$emails[$row->user_id] ?? DB::table('users')->where('id', $row->user_id)->value('email')) : null;

        return [
            'noInvoice' => $row->no_invoice,
            'invoiceNo' => $row->no_invoice,
            'userId' => $row->firebase_uid,
            'emailUser' => $emailUser,
            'namaPemesan' => $row->nama_pemesan,
            'namaUser' => $row->nama_pemesan,
            'nomorMeja' => $row->nomor_meja,
            'items' => $items,
            'totalItem' => array_sum(array_column($items, 'qty')),
            'totalHarga' => (float) $row->total_harga,
            'jumlahDiterima' => $lunas ? (float) $row->total_harga : 0,
            'status' => $row->status,
            'statusBayar' => $row->status_pembayaran,
            'statusPembayaran' => $row->status_pembayaran,
            'midtransOrderId' => $row->midtrans_order_id,
            'source' => 'cafe',
            'createdAt' => $created,
        ];
    }

    /** Ganti sentinel {"__serverTimestamp": true} menjadi {"__ts": now} (rekursif) */
    public static function resolveSentinels($value)
    {
        if (is_array($value)) {
            if (($value['__serverTimestamp'] ?? false) === true) {
                return ['__ts' => now()->toISOString()];
            }
            foreach ($value as $k => $v) {
                $value[$k] = self::resolveSentinels($v);
            }
        }
        return $value;
    }

    /** Kolom inti diturunkan dari dokumen */
    public static function columnsFromDoc(string $type, array $doc, ?object $existing = null): array
    {
        $now = now();
        $created = self::tsToCarbon($doc['createdAt'] ?? null) ?? ($existing->created_at ?? $now);
        $invoice = trim((string) ($doc['noInvoice'] ?? $doc['invoiceNo'] ?? ''))
            ?: ($existing->no_invoice ?? (self::TYPES[$type]['prefix'] . strtoupper(Str::random(10))));

        $common = [
            'no_invoice' => $invoice,
            'firebase_uid' => $doc['userId'] ?? ($existing->firebase_uid ?? null),
            'status' => (string) ($doc['status'] ?? ($existing->status ?? 'pending_payment')),
            'status_pembayaran' => (string) ($doc['statusBayar'] ?? $doc['statusPembayaran'] ?? ($existing->status_pembayaran ?? 'belum_bayar')),
            'total_harga' => (float) ($doc['totalHarga'] ?? 0),
            'midtrans_order_id' => $doc['midtransOrderId'] ?? null,
            'created_at' => $created,
            'updated_at' => $now,
        ];

        if ($type === 'bookings') {
            return $common + [
                'room_id' => self::roomIdFor($doc),
                'nama_pemesan' => mb_substr((string) ($doc['namaUser'] ?? $doc['emailUser'] ?? 'Pelanggan'), 0, 255),
                'email_pemesan' => $doc['emailUser'] ?? null,
                'no_hp_pemesan' => $doc['nomorHP'] ?? null,
                'tanggal_booking' => self::dateFor($doc),
                'jam_mulai' => self::timeFor($doc['jamMulai'] ?? null),
                'jam_selesai' => self::timeFor($doc['jamSelesai'] ?? null),
                'durasi_jam' => max(1, (int) round((float) ($doc['durasi'] ?? 1))),
                'dp_dibayar' => (float) ($doc['dp'] ?? 0),
                'sisa_bayar' => (float) ($doc['sisaBayar'] ?? 0),
                'catatan' => $doc['catatan'] ?? null,
            ];
        }

        return $common + [
            'nama_pemesan' => mb_substr((string) ($doc['namaPemesan'] ?? $doc['namaUser'] ?? $doc['nama'] ?? $doc['emailUser'] ?? 'Pelanggan'), 0, 255),
            'nomor_meja' => mb_substr((string) ($doc['nomorMeja'] ?? $doc['roomMeja'] ?? $doc['antarKe'] ?? '-'), 0, 255),
        ];
    }

    private static function roomIdFor(array $doc): ?int
    {
        if (!empty($doc['paketId'])) {
            $room = DB::table('rooms')->where('firestore_id', (string) $doc['paketId'])
                ->when(ctype_digit((string) $doc['paketId']), fn ($q) => $q->orWhere('id', (int) $doc['paketId']))
                ->first();
            if ($room) return (int) $room->id;
        }
        $nama = trim((string) ($doc['namaRoom'] ?? $doc['namaPaket'] ?? ''));
        if ($nama !== '') {
            $room = DB::table('rooms')->whereRaw('LOWER(TRIM(nama)) = ?', [mb_strtolower($nama)])->first();
            if ($room) return (int) $room->id;
        }
        return null;
    }

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'mei' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7,
        'agu' => 8, 'agt' => 8, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'des' => 12, 'dec' => 12];

    private static function dateFor(array $doc): ?string
    {
        foreach ([$doc['tanggalBooking'] ?? null, $doc['tanggal'] ?? null, $doc['tanggalKey'] ?? null] as $c) {
            if (!$c) continue;
            $s = trim((string) $c);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) return $s;
            if (preg_match('/^(\d{1,2})-(\d{1,2})-(\d{4})$/', $s, $m)) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
            if (preg_match('/(\d{1,2})\s+([A-Za-z]{3})[A-Za-z]*\s+(\d{4})/', $s, $m) && isset(self::MONTHS[strtolower($m[2])])) {
                return sprintf('%04d-%02d-%02d', $m[3], self::MONTHS[strtolower($m[2])], $m[1]);
            }
        }
        return null;
    }

    private static function timeFor($v): ?string
    {
        return preg_match('/^(\d{1,2}):(\d{2})/', (string) $v, $m) ? sprintf('%02d:%02d:00', $m[1], $m[2]) : null;
    }

    private static function tsToCarbon($v): ?\Illuminate\Support\Carbon
    {
        if (is_array($v) && !empty($v['__ts'])) {
            try {
                return \Illuminate\Support\Carbon::parse($v['__ts'])->setTimezone(config('app.timezone'));
            } catch (\Throwable $e) {
            }
        }
        return null;
    }

    private static function iso($dbValue): string
    {
        return \Illuminate\Support\Carbon::parse($dbValue, config('app.timezone'))->toISOString();
    }

    /** Ringkasan tanpa data pribadi, untuk cek jadwal & statistik (endpoint publik) */
    public const PUBLIC_BOOKING_FIELDS = ['namaRoom', 'namaPaket', 'paketId', 'type', 'tipeRoom', 'tanggal', 'tanggalBooking',
        'tanggalKey', 'jamMulai', 'jamSelesai', 'durasi', 'status', 'createdAt', 'expiresAt'];
}
