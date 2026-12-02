<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\TransactionDocs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * API v2 dokumen pendukung (wajib login Firebase):
 *   notifikasi        -> notifikasi untuk pelanggan (pemilik = field userId)
 *   notifikasi-admin  -> kotak masuk admin (siapa pun yang login boleh MENGIRIM, hanya admin yang membaca)
 *   favorites         -> room favorit pelanggan (pemilik = userId)
 *   ratings           -> penilaian booking (pemilik = userId)
 *
 * Dokumen disimpan utuh (JSON) di kolom `data`; `doc_id` = id dokumen (id Firestore lama / id buatan).
 * Waktu di dalam dokumen berbentuk {"__ts": ISO}; {"__serverTimestamp": true} = waktu server.
 */
class AppDocController extends Controller
{
    private const TABLES = [
        'notifikasi' => 'user_notifications',
        'notifikasi-admin' => 'admin_notifications',
        'favorites' => 'favorites',
        'ratings' => 'ratings',
    ];

    private function table(string $type): string
    {
        abort_unless(isset(self::TABLES[$type]), 404, 'Jenis data tidak dikenal');
        return self::TABLES[$type];
    }

    private function isAdmin(Request $r): bool
    {
        return (bool) $r->attributes->get('is_admin');
    }

    private function uid(Request $r): string
    {
        return (string) $r->attributes->get('firebase_uid');
    }

    private function canRead(Request $r, string $type, object $row): bool
    {
        if ($this->isAdmin($r)) return true;
        if ($type === 'notifikasi-admin') return false;
        return $row->user_uid !== null && $row->user_uid === $this->uid($r);
    }

    private function canWrite(Request $r, string $type, object $row): bool
    {
        return $this->canRead($r, $type, $row);
    }

    private function toDoc(object $row): array
    {
        $doc = json_decode((string) $row->data, true) ?: [];
        $doc['id'] = $row->doc_id;
        if (empty($doc['createdAt']) && $row->created_at) {
            $doc['createdAt'] = ['__ts' => \Illuminate\Support\Carbon::parse($row->created_at, 'UTC')->toISOString()];
        }
        return $doc;
    }

    /** Data baru dari klien: user biasa hanya boleh atas nama dirinya sendiri */
    private function prepareNew(Request $r, string $type, array $data): array
    {
        $data = TransactionDocs::resolveSentinels($data);
        unset($data['id']);
        if (!$this->isAdmin($r) && $type !== 'notifikasi-admin') {
            $data['userId'] = $this->uid($r);
        }
        $data['createdAt'] = $data['createdAt'] ?? ['__ts' => now()->toISOString()];
        return $data;
    }

    private function save(string $table, string $docId, array $data, ?object $existing): object
    {
        $now = now();
        $cols = [
            'user_uid' => isset($data['userId']) && $data['userId'] !== '' ? (string) $data['userId'] : null,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'updated_at' => $now,
        ];
        if ($existing) {
            DB::table($table)->where('id', $existing->id)->update($cols);
        } else {
            $cols['doc_id'] = $docId;
            $cols['created_at'] = $now;
            DB::table($table)->insert($cols);
        }
        return DB::table($table)->where('doc_id', $docId)->first();
    }

    public function index(Request $r, string $type)
    {
        $table = $this->table($type);
        $q = DB::table($table)->orderByDesc('created_at')->orderByDesc('id');

        if (!$this->isAdmin($r)) {
            if ($type === 'notifikasi-admin') {
                return response()->json(['success' => false, 'message' => 'Akses khusus admin'], 403);
            }
            $q->where('user_uid', $this->uid($r));
        }

        $docs = $q->limit(1000)->get()->map(fn ($row) => $this->toDoc($row))->values();
        return response()->json(['success' => true, 'data' => $docs]);
    }

    public function show(Request $r, string $type, string $id)
    {
        $row = DB::table($this->table($type))->where('doc_id', $id)->first();
        if (!$row || !$this->canRead($r, $type, $row)) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }
        return response()->json(['success' => true, 'data' => $this->toDoc($row)]);
    }

    public function store(Request $r, string $type)
    {
        $table = $this->table($type);
        $data = $r->except(['id']);
        if (empty($data)) {
            return response()->json(['success' => false, 'message' => 'Data kosong'], 422);
        }
        $row = $this->save($table, Str::random(20), $this->prepareNew($r, $type, $data), null);

        return response()->json(['success' => true, 'message' => 'Data berhasil disimpan', 'data' => $this->toDoc($row)], 201);
    }

    /** PUT: buat bila belum ada (dengan id yang diberikan), gabungkan bila sudah ada */
    public function upsert(Request $r, string $type, string $id)
    {
        $table = $this->table($type);
        $existing = DB::table($table)->where('doc_id', $id)->first();
        if ($existing && !$this->canWrite($r, $type, $existing)) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }

        $patch = TransactionDocs::resolveSentinels($r->except(['id']));
        if ($existing) {
            if (!$this->isAdmin($r)) unset($patch['userId']);
            $data = array_merge($this->toDoc($existing), $patch);
            unset($data['id']);
        } else {
            $data = $this->prepareNew($r, $type, $patch);
        }

        $row = $this->save($table, $id, $data, $existing);
        return response()->json(['success' => true, 'data' => $this->toDoc($row)], $existing ? 200 : 201);
    }

    /** PATCH: gabungkan field ke dokumen yang sudah ada */
    public function update(Request $r, string $type, string $id)
    {
        $table = $this->table($type);
        $existing = DB::table($table)->where('doc_id', $id)->first();
        if (!$existing || !$this->canWrite($r, $type, $existing)) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }
        $patch = TransactionDocs::resolveSentinels($r->except(['id']));
        if (!$this->isAdmin($r)) unset($patch['userId']);
        $data = array_merge($this->toDoc($existing), $patch);
        unset($data['id']);

        $row = $this->save($table, $id, $data, $existing);
        return response()->json(['success' => true, 'data' => $this->toDoc($row)]);
    }

    /** PATCH tanpa id: ubah banyak dokumen sekaligus. Body: { "ids": [...], "patch": {...} } */
    public function bulkUpdate(Request $r, string $type)
    {
        $table = $this->table($type);
        $validated = $r->validate([
            'ids' => 'required|array|max:500',
            'ids.*' => 'string|max:128',
            'patch' => 'required|array',
        ]);
        $patch = TransactionDocs::resolveSentinels($validated['patch']);
        if (!$this->isAdmin($r)) unset($patch['userId']);

        $count = 0;
        foreach (DB::table($table)->whereIn('doc_id', $validated['ids'])->get() as $row) {
            if (!$this->canWrite($r, $type, $row)) continue;
            $data = array_merge($this->toDoc($row), $patch);
            unset($data['id']);
            $this->save($table, $row->doc_id, $data, $row);
            $count++;
        }
        return response()->json(['success' => true, 'message' => "$count data diperbarui", 'updated' => $count]);
    }

    public function destroy(Request $r, string $type, string $id)
    {
        $table = $this->table($type);
        $row = DB::table($table)->where('doc_id', $id)->first();
        if (!$row || !$this->canWrite($r, $type, $row)) {
            return response()->json(['success' => false, 'message' => 'Data tidak ditemukan'], 404);
        }
        DB::table($table)->where('id', $row->id)->delete();
        return response()->json(['success' => true, 'message' => 'Data berhasil dihapus']);
    }
}
