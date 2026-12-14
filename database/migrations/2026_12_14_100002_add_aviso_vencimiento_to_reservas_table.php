<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('reservas', 'aviso_vencimiento_en')) {
            // Cuándo se avisó al cliente que la reserva estaba por vencer: un solo aviso por reserva.
            Schema::table('reservas', fn (Blueprint $table) => $table->timestampTz('aviso_vencimiento_en', 3)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('reservas', 'aviso_vencimiento_en')) {
            Schema::table('reservas', fn (Blueprint $table) => $table->dropColumn('aviso_vencimiento_en'));
        }
    }
};
