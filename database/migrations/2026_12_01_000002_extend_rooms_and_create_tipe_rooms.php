<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sudah diterapkan langsung ke database production (Aiven) dengan ALTER/CREATE.
 * Dibuat idempotent sehingga aman dijalankan di environment yang sudah punya kolomnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rooms', function (Blueprint $table) {
            if (!Schema::hasColumn('rooms', 'firestore_id')) $table->string('firestore_id', 64)->nullable()->unique()->after('id');
            if (!Schema::hasColumn('rooms', 'kapasitas')) $table->integer('kapasitas')->nullable()->after('harga_per_jam');
            if (!Schema::hasColumn('rooms', 'bisa_booking')) $table->boolean('bisa_booking')->default(true)->after('is_active');
            if (!Schema::hasColumn('rooms', 'rating_sum')) $table->integer('rating_sum')->default(0)->after('bisa_booking');
            if (!Schema::hasColumn('rooms', 'rating_count')) $table->integer('rating_count')->default(0)->after('rating_sum');
        });

        if (!Schema::hasTable('tipe_rooms')) {
            Schema::create('tipe_rooms', function (Blueprint $table) {
                $table->id();
                $table->string('firestore_id', 64)->nullable()->unique();
                $table->string('nama')->unique();
                $table->integer('urutan')->default(0);
                $table->string('color_hex', 20)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tipe_rooms');
        Schema::table('rooms', function (Blueprint $table) {
            foreach (['firestore_id', 'kapasitas', 'bisa_booking', 'rating_sum', 'rating_count'] as $col) {
                if (Schema::hasColumn('rooms', $col)) $table->dropColumn($col);
            }
        });
    }
};
