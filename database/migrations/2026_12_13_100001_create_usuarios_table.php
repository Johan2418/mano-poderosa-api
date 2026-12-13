<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usuarios', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->text('correo')->unique();
            $table->text('clave_hash');
            $table->text('nombre');
            $table->text('rol');
            $table->timestampTz('creado_en', 3)->useCurrent();
        });
        DB::statement("ALTER TABLE usuarios ADD CONSTRAINT usuarios_rol_check CHECK (rol IN ('admin', 'cliente'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('usuarios');
    }
};
