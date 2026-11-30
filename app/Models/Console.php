<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Console extends Model
{
    protected $fillable = [
        'firestore_id',
        'nama',
        'image_url',
        'urutan',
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
