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
    /**
     * Hashes bcrypt de una clave al azar que nadie conoce, uno por costo. Con un correo inexistente se
     * comprueba la clave contra el del costo configurado: la misma operación, con el mismo costo, que
     * con una cuenta real. Límite: una cuenta cuyo hash tiene otro costo (creada antes de cambiar
     * BCRYPT_ROUNDS y sin iniciar sesión desde entonces) tarda distinto hasta su próximo inicio de sesión.
     */
    private const HASHES_FICTICIOS = [
        4 => '$2y$04$Xk6Dwp3001PAPW.pcQBT4eFTzWNjC8YGv/0U9r4DXMcCgXXRW4QtG',
        10 => '$2y$10$RtG/GYa2bxYHBI7RTpIZT.1obRKeTBJfUSKmhYF94MPO7sT3XN43.',
        11 => '$2y$11$SKAOxGFWNRoiqafkrUffxOjhUsGDh8LtbrndfQmb1Fz2/4MWwG/aC',
        12 => '$2y$12$Un4Z1tm9kbmrQXA4naKIyu9SvGRWUdbaShoASR4dB140jbe.N/qYW',
        13 => '$2y$13$tbS/UDFH7pNfISNVqEO7C.lUSN9z50Mzz0GUo2CxYbgZ4nBYgYMl.',
        14 => '$2y$14$ubBK.j7b2fVhaw4ogYf6aeDqb8eOpAhWPhaSVrSWUqVd.8sXbPa4i',
    ];

    /** @return array{token: string, usuario: Usuario} */
    public function iniciarSesion(#[SensitiveParameter] string $correo, #[SensitiveParameter] string $clave): array
    {
        $usuario = Usuario::where('correo', mb_strtolower($correo))->first();
        if (! $usuario) {
            $this->comprobarSinCuenta($clave);
            throw self::credencialesIncorrectas();
        }
        $leido = $usuario->clave_hash;
        if (! Hash::check($clave, $leido)) {
            throw self::credencialesIncorrectas();
        }
        // Si cambió BCRYPT_ROUNDS, el hash se rehace con la clave que acaba de llegar (fuera de la
        // transacción: bcrypt es lento y no debe retener el bloqueo).
        $rehecho = Hash::needsRehash($leido) ? Hash::make($clave) : null;

        $token = DB::transaction(function () use ($usuario, $leido, $rehecho) {
            // Con la fila bloqueada, un cambio de clave simultáneo espera a que termine este login (y
            // luego revoca el token) o ya terminó: entonces la clave comprobada dejó de valer.
            if (Usuario::whereKey($usuario->id)->lockForUpdate()->value('clave_hash') !== $leido) {
                throw self::credencialesIncorrectas();
            }
            if ($rehecho !== null) {
                Usuario::whereKey($usuario->id)->where('clave_hash', $leido)->update(['clave_hash' => $rehecho]);
                $usuario->setRawAttributes(['clave_hash' => $rehecho] + $usuario->getAttributes(), sync: true);
            }

            return $this->emitirToken($usuario);
        });

        return ['token' => $token, 'usuario' => $usuario];
    }

    /** La misma operación bcrypt que con una cuenta real, para no revelar si el correo existe. */
    private function comprobarSinCuenta(#[SensitiveParameter] string $clave): void
    {
        $costo = (int) config('hashing.bcrypt.rounds');
        if (isset(self::HASHES_FICTICIOS[$costo])) {
            Hash::check($clave, self::HASHES_FICTICIOS[$costo]);
        } else {
            Hash::make($clave); // un costo sin hash ficticio: calcular uno cuesta lo mismo que comprobarlo
        }
    }

    private static function credencialesIncorrectas(): ErrorApp
    {
        return ErrorApp::noAutenticado('Correo o clave incorrectos.');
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
     * Cambia la clave si la actual es correcta y cierra las demás sesiones del usuario: borra sus otros
     * tokens y los registros de avisos de sus otros dispositivos (todos salvo `$pushToken`, el de este).
     *
     * La clave actual incorrecta es un 400 en su campo (el usuario ya inició sesión: no es un 401).
     * El límite de intentos cuenta ese rechazo como un intento fallido.
     */
    public function cambiarClave(
        Usuario $usuario, #[SensitiveParameter] string $actual, #[SensitiveParameter] string $nueva, ?string $pushToken = null,
    ): void {
        $leido = $usuario->clave_hash;
        if (! Hash::check($actual, $leido)) {
            throw self::claveActualIncorrecta();
        }
        $hash = Hash::make($nueva);

        DB::transaction(function () use ($usuario, $leido, $hash, $pushToken) {
            // Si otra petición cambió la clave después de comprobarla, la "actual" ya no lo es.
            if (Usuario::whereKey($usuario->id)->lockForUpdate()->value('clave_hash') !== $leido) {
                throw self::claveActualIncorrecta();
            }
            $usuario->update(['clave_hash' => $hash]);
            $actual = $usuario->currentAccessToken();
            $usuario->tokens()
                ->when($actual instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($actual->getKey()))
                ->delete();
            PushToken::where('usuario_id', $usuario->id)
                ->when($pushToken !== null, fn ($q) => $q->where('token', '!=', $pushToken))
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
