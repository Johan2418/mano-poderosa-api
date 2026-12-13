<?php

namespace Database\Factories;

use App\Models\Cliente;
use App\Models\Reserva;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Reserva> */
class ReservaFactory extends Factory
{
    protected $model = Reserva::class;

    public function definition(): array
    {
        return [
            'cliente_id' => Cliente::factory(),
            'estado' => 'Pendiente',
            'codigo' => fake()->unique()->numerify('####'),
            'vence_en' => now()->addDay(),
        ];
    }
}
