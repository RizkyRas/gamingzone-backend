<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('menus', 'sub_judul')) {
            Schema::table('menus', function (Blueprint $table) {
                $table->string('sub_judul')->nullable()->after('nama');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('menus', 'sub_judul')) {
            Schema::table('menus', function (Blueprint $table) {
                $table->dropColumn('sub_judul');
            });
        }
    }
};
