<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pagos', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->integer('cliente_id');
            $table->foreign('cliente_id')->references('id')->on('clientes');
            $table->decimal('monto', 12, 2);
            $table->integer('archivo_id');
            $table->foreign('archivo_id')->references('id')->on('archivos');
            $table->text('estado')->default('por_aprobar');
            $table->text('nota')->nullable();
            $table->text('motivo_rechazo')->nullable();
            $table->integer('revisado_por')->nullable();
            $table->foreign('revisado_por')->references('id')->on('usuarios');
            $table->timestampTz('revisado_en', 3)->nullable();
            $table->timestampTz('creado_en', 3)->useCurrent();
            $table->timestampTz('actualizado_en', 3)->useCurrent();
        });
        DB::statement('ALTER TABLE pagos ADD CONSTRAINT pagos_monto_check CHECK (monto > 0)');
        DB::statement("ALTER TABLE pagos ADD CONSTRAINT pagos_estado_check CHECK (estado IN ('por_aprobar', 'aprobado', 'rechazado'))");
        DB::statement('CREATE INDEX idx_pagos_cliente ON pagos (cliente_id, creado_en DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos');
    }
};
