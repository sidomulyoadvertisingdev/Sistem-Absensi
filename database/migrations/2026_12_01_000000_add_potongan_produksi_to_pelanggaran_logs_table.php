<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pelanggaran_logs', function (Blueprint $table) {
            $table->unsignedInteger('potongan_produksi')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pelanggaran_logs', function (Blueprint $table) {
            $table->dropColumn('potongan_produksi');
        });
    }
};
