<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reservas', function (Blueprint $table) {
            $table->uuid('clave_idempotencia')->nullable();
        });
        // Los nulos no chocan entre sí: sin clave, cada petición crea su reserva.
        DB::statement('CREATE UNIQUE INDEX idx_reservas_clave_idempotencia ON reservas (cliente_id, clave_idempotencia)');
    }

    public function down(): void
    {
        // El índice cae junto con la columna.
        Schema::table('reservas', fn (Blueprint $table) => $table->dropColumn('clave_idempotencia'));
    }
};
