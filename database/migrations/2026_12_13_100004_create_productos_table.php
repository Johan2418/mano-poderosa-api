<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('productos', function (Blueprint $table) {
            // El sembrado inserta ids explícitos, por eso BY DEFAULT.
            $table->integer('id')->generatedAs()->primary();
            $table->text('nombre');
            $table->decimal('precio', 12, 2);
            $table->integer('stock')->default(0);
            $table->text('imagen_url')->nullable();
            $table->double('latitud')->nullable();
            $table->double('longitud')->nullable();
            $table->double('precision')->nullable();
            $table->boolean('activo')->default(true);
            $table->timestampTz('creado_en', 3)->useCurrent();
            $table->timestampTz('actualizado_en', 3)->useCurrent();
        });
        DB::statement('ALTER TABLE productos ADD CONSTRAINT productos_precio_check CHECK (precio > 0)');
        DB::statement('ALTER TABLE productos ADD CONSTRAINT productos_stock_check CHECK (stock >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('productos');
    }
};
