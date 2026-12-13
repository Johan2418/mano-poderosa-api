<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Libro de movimientos: solo se inserta, nunca se modifica ni se borra.
        // cargo y pago guardan monto positivo; ajuste guarda monto con signo (+ aumenta la deuda).
        Schema::create('movimientos', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->integer('cliente_id');
            $table->foreign('cliente_id')->references('id')->on('clientes');
            $table->text('tipo');
            $table->decimal('monto', 12, 2);
            $table->text('origen');
            $table->text('referencia')->nullable();
            $table->text('descripcion')->nullable();
            $table->integer('creado_por')->nullable();
            $table->foreign('creado_por')->references('id')->on('usuarios');
            $table->timestampTz('creado_en', 3)->useCurrent();
        });
        DB::statement("ALTER TABLE movimientos ADD CONSTRAINT movimientos_tipo_check CHECK (tipo IN ('cargo', 'pago', 'ajuste'))");
        DB::statement("ALTER TABLE movimientos ADD CONSTRAINT movimientos_monto_check CHECK ((tipo = 'ajuste' AND monto <> 0) OR (tipo <> 'ajuste' AND monto > 0))");
        DB::statement("ALTER TABLE movimientos ADD CONSTRAINT movimientos_origen_check CHECK (origen IN ('reserva', 'manual', 'comprobante', 'entrega'))");
        DB::statement('CREATE INDEX idx_movimientos_cliente ON movimientos (cliente_id, creado_en DESC)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION impedir_cambio_movimientos() RETURNS trigger AS $$
            BEGIN
              RAISE EXCEPTION 'El libro de movimientos no admite modificaciones ni borrados';
            END;
            $$ LANGUAGE plpgsql
            SQL);
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER movimientos_solo_insercion
              BEFORE UPDATE OR DELETE ON movimientos
              FOR EACH ROW EXECUTE FUNCTION impedir_cambio_movimientos()
            SQL);
    }

    public function down(): void
    {
        // El trigger cae junto con la tabla.
        Schema::dropIfExists('movimientos');
        DB::unprepared('DROP FUNCTION IF EXISTS impedir_cambio_movimientos()');
    }
};
