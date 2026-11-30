<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Room extends Model
{
    protected $fillable = [
        'firestore_id',
        'nama',
        'tipe',
        'harga_per_jam',
        'kapasitas',
        'deskripsi',
        'fasilitas',
        'image_url',
        'is_active',
        'bisa_booking',
        'rating_sum',
        'rating_count',
    ];

    protected $casts = [
        'fasilitas' => 'array',
        'is_active' => 'boolean',
        'bisa_booking' => 'boolean',
        'harga_per_jam' => 'float',
        'kapasitas' => 'integer',
        'rating_sum' => 'integer',
        'rating_count' => 'integer',
    ];

    /**
     * Cari room berdasarkan id MySQL atau id dokumen Firestore lama
     * (banner, favorit & booking lama masih menyimpan id Firestore).
     */
    public static function findByAnyId($id): ?self
    {
        return static::where('firestore_id', (string) $id)
            ->when(ctype_digit((string) $id), fn ($q) => $q->orWhere('id', (int) $id))
            ->first();
    }
}
