<?php

namespace Database\Factories;

use App\Models\Usuario;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Usuario> */
class UsuarioFactory extends Factory
{
    protected $model = Usuario::class;

    public function definition(): array
    {
        return [
            'correo' => fake()->unique()->safeEmail(),
            'clave_hash' => '$2y$04$usesomesillystringforsaltuOtgYOr.uBsjkNjtGmJAKq3eqz0q',
            'nombre' => fake()->firstName(),
            'rol' => 'cliente',
        ];
    }

    public function admin(): static
    {
        return $this->state(['rol' => 'admin']);
    }
}
