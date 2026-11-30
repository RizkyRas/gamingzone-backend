<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Order extends Model
{
    // Data pribadi pelanggan (dokumen lengkap) hanya lewat API v2 yang wajib login
    protected $hidden = ['extra', 'firebase_uid'];

    protected $fillable = [
        'no_invoice',
        'user_id',
        'nama_pemesan',
        'nomor_meja',
        'total_harga',
        'status',
        'status_pembayaran',
        'midtrans_order_id',
    ];

    public function items()
    {
        return $this->hasMany(OrderItem::class);
    }
}

