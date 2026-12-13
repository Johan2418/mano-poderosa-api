<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archivos', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->text('mime');
            $table->integer('tamano');
            $table->text('nombre_original')->nullable();
            $table->binary('datos');
            $table->integer('propietario_id');
            $table->foreign('propietario_id')->references('id')->on('usuarios');
            $table->boolean('publico')->default(false);
            $table->timestampTz('creado_en', 3)->useCurrent();
        });
        DB::statement("ALTER TABLE archivos ADD CONSTRAINT archivos_mime_check CHECK (mime IN ('image/jpeg', 'image/png', 'image/webp', 'application/pdf'))");
        DB::statement('ALTER TABLE archivos ADD CONSTRAINT archivos_tamano_check CHECK (tamano > 0 AND tamano <= 5242880)');
    }

    public function down(): void
    {
        Schema::dropIfExists('archivos');
    }
};
