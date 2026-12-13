<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clientes', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->text('nombre');
            $table->text('telefono')->unique();
            $table->decimal('limite_credito', 12, 2)->nullable();
            $table->integer('usuario_id')->nullable()->unique();
            $table->foreign('usuario_id')->references('id')->on('usuarios');
            $table->timestampTz('creado_en', 3)->useCurrent();
            $table->timestampTz('actualizado_en', 3)->useCurrent();
        });
        DB::statement('ALTER TABLE clientes ADD CONSTRAINT clientes_limite_credito_check CHECK (limite_credito IS NULL OR limite_credito >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('clientes');
    }
};
