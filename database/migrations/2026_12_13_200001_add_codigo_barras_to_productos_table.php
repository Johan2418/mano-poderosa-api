<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table) {
            // Texto: un número perdería los ceros a la izquierda.
            $table->text('codigo_barras')->nullable();
        });
        DB::statement("ALTER TABLE productos ADD CONSTRAINT productos_codigo_barras_check CHECK (codigo_barras ~ '^[0-9]{8,14}\$')");
        // Parcial: un producto dado de baja no ocupa su código.
        DB::statement('CREATE UNIQUE INDEX idx_productos_codigo_barras_activo ON productos (codigo_barras) WHERE activo AND codigo_barras IS NOT NULL');
    }

    public function down(): void
    {
        // El índice y la restricción caen junto con la columna.
        Schema::table('productos', fn (Blueprint $table) => $table->dropColumn('codigo_barras'));
    }
};
