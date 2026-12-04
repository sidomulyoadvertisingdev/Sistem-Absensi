<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->date('employment_ended_on')->nullable();
            $table->string('employment_end_reason', 20)->nullable();
        });

        Schema::table('payrolls', function (Blueprint $table) {
            $table->json('details')->nullable();
            $table->unsignedBigInteger('paid_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payrolls', fn (Blueprint $table) => $table->dropColumn(['details', 'paid_by']));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['employment_ended_on', 'employment_end_reason']));
    }
};
