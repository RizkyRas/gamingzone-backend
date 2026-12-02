<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penghubung akun MySQL <-> akun Firebase (diisi lewat POST /api/v2/link-account).
 * Sudah dibuat langsung di database production (Aiven). Idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'firebase_uid')) return;
        Schema::table('users', function (Blueprint $table) {
            $table->string('firebase_uid', 128)->nullable()->unique();
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'firebase_uid')) return;
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('firebase_uid');
        });
    }
};
