<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sudah dibuat langsung di database production (Aiven). Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('banners')) {
            Schema::create('banners', function (Blueprint $table) {
                $table->id();
                $table->string('firestore_id', 64)->nullable()->unique();
                $table->string('title')->nullable();
                $table->string('subtitle')->nullable();
                $table->text('desc')->nullable();
                $table->text('image_url')->nullable();
                $table->integer('urutan')->default(0);
                $table->string('target_type', 20)->default('semua');
                $table->string('target_tipe')->nullable();
                $table->string('target_paket_id', 64)->nullable();
                $table->string('target_paket_nama')->nullable();
                $table->string('target_kategori_menu', 100)->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('consoles')) {
            Schema::create('consoles', function (Blueprint $table) {
                $table->id();
                $table->string('firestore_id', 64)->nullable()->unique();
                $table->string('nama');
                $table->text('image_url')->nullable();
                $table->integer('urutan')->default(0);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('app_settings')) {
            Schema::create('app_settings', function (Blueprint $table) {
                $table->string('key', 64)->primary();
                $table->longText('value')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('consoles');
        Schema::dropIfExists('banners');
    }
};
