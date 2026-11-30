<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Banner extends Model
{
    protected $fillable = [
        'firestore_id',
        'title',
        'subtitle',
        'desc',
        'image_url',
        'urutan',
        'target_type',
        'target_tipe',
        'target_paket_id',
        'target_paket_nama',
        'target_kategori_menu',
    ];

    protected $casts = [
        'urutan' => 'integer',
    ];

    public static function findByAnyId($id): ?self
    {
        return static::where('firestore_id', (string) $id)
            ->when(ctype_digit((string) $id), fn ($q) => $q->orWhere('id', (int) $id))
            ->first();
    }
}
