<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reserva_items', function (Blueprint $table) {
            $table->integer('id')->generatedAs()->always()->primary();
            $table->integer('reserva_id');
            $table->foreign('reserva_id')->references('id')->on('reservas')->cascadeOnDelete();
            $table->integer('producto_id');
            $table->foreign('producto_id')->references('id')->on('productos');
            $table->text('nombre');
            $table->decimal('precio', 12, 2);
            $table->integer('cantidad');
            $table->unique(['reserva_id', 'producto_id']);
        });
        DB::statement('ALTER TABLE reserva_items ADD CONSTRAINT reserva_items_precio_check CHECK (precio > 0)');
        DB::statement('ALTER TABLE reserva_items ADD CONSTRAINT reserva_items_cantidad_check CHECK (cantidad > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('reserva_items');
    }
};
