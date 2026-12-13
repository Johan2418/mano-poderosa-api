<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movimientos_stock', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->integer('producto_id');
            $table->foreign('producto_id')->references('id')->on('productos');
            $table->integer('delta');
            $table->integer('stock_resultante');
            $table->text('motivo');
            $table->text('referencia')->nullable();
            $table->integer('usuario_id')->nullable();
            $table->foreign('usuario_id')->references('id')->on('usuarios');
            $table->timestampTz('creado_en', 3)->useCurrent();
        });
        DB::statement("ALTER TABLE movimientos_stock ADD CONSTRAINT movimientos_stock_motivo_check CHECK (motivo IN ('alta', 'reposicion', 'conteo', 'reserva', 'edicion_reserva', 'cancelacion', 'vencimiento', 'ajuste'))");
        DB::statement('CREATE INDEX idx_movimientos_stock_producto ON movimientos_stock (producto_id, creado_en DESC)');
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_stock');
    }
};
