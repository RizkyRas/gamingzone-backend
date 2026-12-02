<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Notifikasi pelanggan & admin, favorit, rating (dipindah dari Firestore).
 * Sudah dibuat langsung di database production (Aiven). Idempotent.
 */
return new class extends Migration
{
    private const TABLES = ['user_notifications', 'admin_notifications', 'favorites', 'ratings'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasTable($name)) continue;
            Schema::create($name, function (Blueprint $table) {
                $table->id();
                $table->string('doc_id', 128)->unique();
                $table->string('user_uid', 128)->nullable()->index();
                $table->longText('data');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::dropIfExists($name);
        }
    }
};
