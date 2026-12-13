<?php

namespace Database\Seeders;

use App\Models\Producto;
use App\Models\Usuario;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use RuntimeException;
use SensitiveParameter;

/** Datos iniciales idempotentes: administrador, productos y (opcional) clientes demo. */
class DatabaseSeeder extends Seeder
{
    private const PRODUCTOS_INICIALES = [
        ['id' => 1, 'nombre' => 'Agua mineral 1L', 'precio' => 1.2, 'stock' => 10],
        ['id' => 2, 'nombre' => 'Gaseosa cola 2L', 'precio' => 2.5, 'stock' => 6],
        ['id' => 3, 'nombre' => 'Papas fritas', 'precio' => 1.75, 'stock' => 4],
        ['id' => 4, 'nombre' => 'Galletas de chocolate', 'precio' => 1.1, 'stock' => 8],
        ['id' => 5, 'nombre' => 'Arroz 1kg', 'precio' => 1.6, 'stock' => 5],
    ];

    private const CLIENTES_DEMO = [
        ['correo' => 'ana@mitienda.com', 'nombre' => 'Ana', 'telefono' => '0990000001'],
        ['correo' => 'luis@mitienda.com', 'nombre' => 'Luis', 'telefono' => '0990000002'],
    ];

    public function run(): void
    {
        if (config('manodura.sembrar_demo') && app()->isProduction()) {
            throw new RuntimeException('SEMBRAR_DEMO no se admite en producción: los clientes demo usan una clave conocida. Cámbiala a false.');
        }

        DB::transaction(function () {
            $this->sembrarAdministrador();
            $this->sembrarProductos();
            if (config('manodura.sembrar_demo')) {
                $this->sembrarClientesDemo();
            }
        });
    }

    private function sembrarAdministrador(): void
    {
        $admin = config('manodura.admin');
        $correo = mb_strtolower((string) $admin['correo']);
        $existente = $correo === '' ? null : Usuario::where('correo', $correo)->first();
        if ($existente) {
            if ($existente->rol !== 'admin') {
                // No se asciende sola: cualquiera pudo registrarse antes con ese correo.
                throw new RuntimeException(
                    "El correo de ADMIN_CORREO ya pertenece a una cuenta con rol \"{$existente->rol}\". No se convierte en administrador: usa otro correo.",
                );
            }
            $this->aviso("Administrador {$correo} ya existe.");

            return;
        }

        if (app()->isProduction()) {
            $this->exigirClaveSegura($correo, $admin['clave']);
        } elseif ($correo === '' || ! $admin['clave']) {
            $this->aviso('ADMIN_CORREO/ADMIN_CLAVE no definidos: no se crea administrador.');

            return;
        }

        $this->crearUsuario($correo, $admin['clave'], $admin['nombre'], 'admin');
        $this->aviso("Administrador creado: {$correo}");
    }

    /** En producción no se arranca sin administrador ni con una clave débil. El mensaje nunca la incluye. */
    private function exigirClaveSegura(string $correo, #[SensitiveParameter] ?string $clave): void
    {
        $validacion = Validator::make(
            ['correo' => $correo, 'clave' => $clave],
            ['correo' => 'required', 'clave' => ['required', 'string', Password::min(12)->letters()->numbers()]],
        );
        if ($validacion->fails()) {
            throw new RuntimeException(
                'ADMIN_CORREO y ADMIN_CLAVE son obligatorios en producción; ADMIN_CLAVE debe tener al menos 12 caracteres, con letras y números.',
            );
        }
    }

    private function sembrarProductos(): void
    {
        if (Producto::count() > 0) {
            return;
        }

        foreach (self::PRODUCTOS_INICIALES as $p) {
            // Id explícito: la secuencia se reajusta al final.
            DB::table('productos')->insert($p);
            DB::table('movimientos_stock')->insert([
                'producto_id' => $p['id'],
                'delta' => $p['stock'],
                'stock_resultante' => $p['stock'],
                'motivo' => 'alta',
                'referencia' => 'sembrado',
            ]);
        }
        DB::statement("SELECT setval(pg_get_serial_sequence('productos', 'id'), (SELECT MAX(id) FROM productos))");
        $this->aviso('Productos iniciales: '.count(self::PRODUCTOS_INICIALES));
    }

    private function sembrarClientesDemo(): void
    {
        foreach (self::CLIENTES_DEMO as $demo) {
            if (Usuario::where('correo', $demo['correo'])->exists()) {
                continue;
            }
            $usuario = $this->crearUsuario($demo['correo'], '123456', $demo['nombre'], 'cliente');
            // Si el teléfono ya existía sin cuenta, se vincula en vez de duplicarlo.
            DB::statement(
                'INSERT INTO clientes (nombre, telefono, usuario_id) VALUES (?, ?, ?)
                 ON CONFLICT (telefono) DO UPDATE SET usuario_id = EXCLUDED.usuario_id WHERE clientes.usuario_id IS NULL',
                [$demo['nombre'], $demo['telefono'], $usuario->id],
            );
            $this->aviso("Cliente demo creado: {$demo['correo']}");
        }
    }

    private function crearUsuario(string $correo, #[SensitiveParameter] string $clave, string $nombre, string $rol): Usuario
    {
        return Usuario::create([
            'correo' => $correo,
            'clave_hash' => Hash::make($clave),
            'nombre' => $nombre,
            'rol' => $rol,
        ]);
    }

    private function aviso(string $mensaje): void
    {
        $this->command?->info($mensaje);
    }
}
