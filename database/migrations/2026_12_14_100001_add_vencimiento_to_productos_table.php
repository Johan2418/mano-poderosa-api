<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Comprobaciones previas: si un arranque anterior quedó a medias, repetirlo no falla.
        if (! Schema::hasColumn('productos', 'fecha_vencimiento')) {
            Schema::table('productos', fn (Blueprint $table) => $table->date('fecha_vencimiento')->nullable());
        }
        if (! Schema::hasColumn('productos', 'stock_minimo')) {
            // Null = la app usa su umbral por defecto de stock bajo.
            Schema::table('productos', fn (Blueprint $table) => $table->integer('stock_minimo')->nullable());
        }
        DB::statement('ALTER TABLE productos DROP CONSTRAINT IF EXISTS productos_stock_minimo_check');
        DB::statement('ALTER TABLE productos ADD CONSTRAINT productos_stock_minimo_check CHECK (stock_minimo BETWEEN 0 AND 100000)');
        DB::statement('CREATE INDEX IF NOT EXISTS idx_productos_vencimiento ON productos (fecha_vencimiento) WHERE activo AND fecha_vencimiento IS NOT NULL');
    }

    public function down(): void
    {
        // El índice y la restricción caen junto con las columnas.
        Schema::table('productos', function (Blueprint $table) {
            foreach (['fecha_vencimiento', 'stock_minimo'] as $columna) {
                if (Schema::hasColumn('productos', $columna)) {
                    $table->dropColumn($columna);
                }
            }
        });
    }
};
