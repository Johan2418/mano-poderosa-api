<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_tokens', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->integer('usuario_id');
            $table->foreign('usuario_id')->references('id')->on('usuarios')->cascadeOnDelete();
            $table->text('token')->unique();
            $table->text('plataforma')->nullable();
            $table->timestampTz('creado_en', 3)->useCurrent();
            $table->timestampTz('actualizado_en', 3)->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_tokens');
    }
};
