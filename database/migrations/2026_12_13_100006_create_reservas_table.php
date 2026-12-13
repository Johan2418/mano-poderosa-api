<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservas', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->integer('cliente_id');
            $table->foreign('cliente_id')->references('id')->on('clientes');
            $table->text('estado')->default('Pendiente');
            $table->char('codigo', 4);
            $table->text('nota')->nullable();
            $table->timestampTz('hora_retiro', 3)->nullable();
            $table->timestampTz('vence_en', 3);
            $table->text('forma_pago')->nullable();
            $table->decimal('monto_pagado', 12, 2)->nullable();
            $table->integer('comprobante_archivo_id')->nullable();
            $table->foreign('comprobante_archivo_id')->references('id')->on('archivos');
            $table->integer('entregada_por')->nullable();
            $table->foreign('entregada_por')->references('id')->on('usuarios');
            $table->timestampTz('entregada_en', 3)->nullable();
            $table->integer('cancelada_por')->nullable();
            $table->foreign('cancelada_por')->references('id')->on('usuarios');
            $table->timestampTz('creada_en', 3)->useCurrent();
            $table->timestampTz('actualizada_en', 3)->useCurrent();
        });
        DB::statement("ALTER TABLE reservas ADD CONSTRAINT reservas_estado_check CHECK (estado IN ('Pendiente', 'En preparación', 'Lista para retirar', 'Entregada', 'Cancelada', 'Vencida'))");
        DB::statement("ALTER TABLE reservas ADD CONSTRAINT reservas_codigo_check CHECK (codigo ~ '^[0-9]{4}\$')");
        DB::statement("ALTER TABLE reservas ADD CONSTRAINT reservas_forma_pago_check CHECK (forma_pago IN ('efectivo', 'transferencia', 'credito', 'parcial'))");
        DB::statement("CREATE UNIQUE INDEX idx_reservas_codigo_activo ON reservas (codigo) WHERE estado IN ('Pendiente', 'En preparación', 'Lista para retirar')");
        DB::statement('CREATE INDEX idx_reservas_cliente ON reservas (cliente_id, creada_en DESC)');
        DB::statement("CREATE INDEX idx_reservas_vencimiento ON reservas (vence_en) WHERE estado IN ('Pendiente', 'En preparación', 'Lista para retirar')");
    }

    public function down(): void
    {
        Schema::dropIfExists('reservas');
    }
};
