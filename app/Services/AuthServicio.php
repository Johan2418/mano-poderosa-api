<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\Cliente;
use App\Models\PushToken;
use App\Models\Usuario;
use App\Support\Telefono;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use SensitiveParameter;

/**
 * Inicio y cierre de sesión, y registro de clientes.
 *
 * Registro (flujo 7): si existe un cliente de mostrador sin cuenta con el mismo
 * teléfono, se vincula a la cuenta nueva; si no, se crea un cliente nuevo.
 */
class AuthServicio
{
    /** @return array{token: string, usuario: Usuario} */
    public function iniciarSesion(string $correo, string $clave): array
    {
        $usuario = Usuario::where('correo', mb_strtolower($correo))->first();
        // Una sola operación bcrypt por camino (mismo costo): con un correo inexistente
        // se calcula un hash descartable para no revelar si la cuenta existe.
        if ($usuario) {
            $valida = Hash::check($clave, $usuario->clave_hash);
        } else {
            Hash::make($clave);
            $valida = false;
        }
        if (! $valida) {
            throw ErrorApp::noAutenticado('Correo o clave incorrectos.');
        }
        // Si cambió BCRYPT_ROUNDS, el hash se rehace con la clave que acaba de llegar (una sola vez).
        if (Hash::needsRehash($usuario->clave_hash)) {
            $usuario->update(['clave_hash' => Hash::make($clave)]);
        }

        return ['token' => $this->emitirToken($usuario), 'usuario' => $usuario];
    }

    /** @return array{token: string, usuario: Usuario, clienteVinculado: bool} */
    public function registrar(array $datos): array
    {
        $correo = mb_strtolower($datos['correo']);
        $telefono = Telefono::normalizar($datos['telefono']);
        $claveHash = Hash::make($datos['clave']);

        [$usuario, $vinculado] = DB::transaction(function () use ($datos, $correo, $telefono, $claveHash) {
            if (Usuario::where('correo', $correo)->exists()) {
                throw ErrorApp::conflicto('CORREO_EN_USO', 'Ya existe una cuenta con ese correo.');
            }
            $existente = Cliente::where('telefono', $telefono)->lockForUpdate()->first();
            if ($existente?->usuario_id) {
                throw ErrorApp::conflicto('TELEFONO_EN_USO', 'Ese teléfono ya está vinculado a otra cuenta.');
            }
            $usuario = Usuario::create([
                'correo' => $correo, 'clave_hash' => $claveHash, 'nombre' => $datos['nombre'], 'rol' => 'cliente',
            ]);
            $cliente = $existente ?? new Cliente(['nombre' => $datos['nombre'], 'telefono' => $telefono]);
            $cliente->usuario_id = $usuario->id;
            $cliente->save();
            // El cliente ya está a mano: la respuesta no necesita otra consulta.
            $usuario->setRelation('cliente', $cliente);

            return [$usuario, (bool) $existente];
        });

        return ['token' => $this->emitirToken($usuario), 'usuario' => $usuario, 'clienteVinculado' => $vinculado];
    }

    /** Borra el token de la petición, no los de otros dispositivos, y el registro de avisos si es del usuario. */
    public function cerrarSesion(Usuario $usuario, ?string $pushToken): void
    {
        DB::transaction(function () use ($usuario, $pushToken) {
            if ($pushToken !== null) {
                PushToken::where('usuario_id', $usuario->id)->where('token', $pushToken)->delete();
            }
            $usuario->currentAccessToken()->delete();
        });
    }

    /**
     * Cambia la clave si la actual es correcta y cierra las demás sesiones del usuario.
     *
     * La clave actual incorrecta es un 400 en su campo (el usuario ya inició sesión: no es un 401).
     * El limitador 'clave' cuenta ese rechazo como un intento fallido.
     */
    public function cambiarClave(Usuario $usuario, #[SensitiveParameter] string $actual, #[SensitiveParameter] string $nueva): void
    {
        if (! Hash::check($actual, $usuario->clave_hash)) {
            throw self::claveActualIncorrecta();
        }
        $hash = Hash::make($nueva);

        DB::transaction(function () use ($usuario, $hash) {
            $usuario->update(['clave_hash' => $hash]);
            $actual = $usuario->currentAccessToken();
            $usuario->tokens()
                ->when($actual instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($actual->getKey()))
                ->delete();
        });
    }

    public static function claveActualIncorrecta(): ErrorApp
    {
        return ErrorApp::validacion('Los datos enviados no son válidos.', [
            ['campo' => 'claveActual', 'mensaje' => 'La clave actual no es correcta.'],
        ]);
    }

    private function emitirToken(Usuario $usuario): string
    {
        return $usuario->createToken('app')->plainTextToken;
    }
}
