<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('avisos_diarios')) {
            return;
        }
        // Una fila por tipo de aviso con el último día (de la tienda) en que se envió.
        Schema::create('avisos_diarios', function (Blueprint $table) {
            $table->text('tipo')->primary();
            $table->date('dia');
            $table->timestampTz('enviado_en', 3)->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avisos_diarios');
    }
};
