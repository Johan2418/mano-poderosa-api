<?php

namespace Database\Seeders;

use App\Models\Producto;
use App\Models\Usuario;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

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
        if (! $admin['correo'] || ! $admin['clave']) {
            $this->aviso('ADMIN_CORREO/ADMIN_CLAVE no definidos: no se crea administrador.');

            return;
        }

        $correo = mb_strtolower($admin['correo']);
        if (Usuario::where('correo', $correo)->exists()) {
            $this->aviso("Administrador {$correo} ya existe.");

            return;
        }

        $this->crearUsuario($correo, $admin['clave'], $admin['nombre'], 'admin');
        $this->aviso("Administrador creado: {$correo}");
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

    private function crearUsuario(string $correo, string $clave, string $nombre, string $rol): Usuario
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
