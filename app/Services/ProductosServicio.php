<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\PushToken;
use App\Models\Usuario;
use App\Support\ErrorBaseDatos;
use App\Support\Fecha;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Catálogo e inventario.
 *
 * Los clientes solo ven productos activos. Eliminar es una baja lógica (activo = false).
 * Toda variación de stock queda registrada en movimientos_stock.
 */
class ProductosServicio
{
    private const INDICE_CODIGO_BARRAS = 'idx_productos_codigo_barras_activo';

    public const AVISO_POR_VENCER = 'productos_por_vencer';

    public function __construct(
        private readonly StockServicio $stock,
        private readonly ArchivosServicio $archivos,
        private readonly AvisosServicio $avisos,
    ) {}

    /** @return Collection<int, Producto> */
    public function listar(Usuario $usuario, bool $incluirInactivos = false): Collection
    {
        if ($usuario->rol === 'admin') {
            // Render gratis se duerme y el programador no corre: el aviso del día sale cuando el
            // administrador abre el inventario, después de enviar la respuesta.
            defer(fn () => $this->avisarPorVencerSinFallar(), 'avisar-productos-por-vencer');
        }
        $todos = $usuario->rol === 'admin' && $incluirInactivos;

        return Producto::query()
            ->when(! $todos, fn ($q) => $q->where('activo', true))
            ->orderBy('nombre')->orderBy('id')
            ->get();
    }

    public function obtener(int $id, Usuario $usuario): Producto
    {
        $producto = Producto::find($id);
        if (! $producto || (! $producto->activo && $usuario->rol !== 'admin')) {
            throw $this->noExiste();
        }

        return $producto;
    }

    public function crear(array $datos, Usuario $usuario): Producto
    {
        return $this->conCodigoLibre(function () use ($datos, $usuario) {
            $producto = Producto::create($datos);
            MovimientoStock::create([
                'producto_id' => $producto->id,
                'delta' => $producto->stock,
                'stock_resultante' => $producto->stock,
                'motivo' => 'alta',
                'usuario_id' => $usuario->id,
            ]);

            // Trae los valores por defecto de la base (activo).
            return $producto->refresh();
        });
    }

    /** Solo cambia los campos recibidos; sin campos devuelve el producto como está. */
    public function actualizar(int $id, array $campos): Producto
    {
        return $this->conCodigoLibre(function () use ($id, $campos) {
            $producto = $this->bloquear($id);
            $producto->fill($campos)->save();

            return $producto;
        });
    }

    public function eliminar(int $id): Producto
    {
        return $this->actualizar($id, ['activo' => false]);
    }

    public function reponer(int $id, int $cantidad, ?string $nota, Usuario $usuario): Producto
    {
        return DB::transaction(fn () => $this->stock->aplicarDelta($id, $cantidad, 'reposicion', $nota, $usuario->id));
    }

    /** Salida sin venta (producto dañado, vencido, consumo propio): si no alcanza el stock, no cambia nada. */
    public function retirar(int $id, int $cantidad, ?string $nota, Usuario $usuario): Producto
    {
        return DB::transaction(fn () => $this->stock->aplicarDelta($id, -$cantidad, 'ajuste', $nota, $usuario->id));
    }

    /** Fija el stock contado; la fila se bloquea antes de calcular la diferencia. */
    public function contar(int $id, int $conteo, Usuario $usuario): Producto
    {
        return DB::transaction(function () use ($id, $conteo, $usuario) {
            $producto = $this->bloquear($id);
            $anterior = $producto->stock;
            $producto->update(['stock' => $conteo]);
            MovimientoStock::create([
                'producto_id' => $id,
                'delta' => $conteo - $anterior,
                'stock_resultante' => $conteo,
                'motivo' => 'conteo',
                'usuario_id' => $usuario->id,
            ]);

            return $producto;
        });
    }

    /** Archivo y producto en una sola transacción: si no hay producto, el archivo no queda. */
    public function subirImagen(int $id, ?UploadedFile $archivo, Usuario $usuario): Producto
    {
        return DB::transaction(function () use ($id, $archivo, $usuario) {
            $guardado = $this->archivos->guardar($archivo, $usuario, true, ArchivosServicio::TIPOS_IMAGEN);
            $producto = $this->bloquear($id);
            $producto->update(['imagen_url' => $guardado->url()]);

            return $producto;
        });
    }

    /** @return Collection<int, MovimientoStock> */
    public function historialStock(int $id): Collection
    {
        if (! Producto::whereKey($id)->exists()) {
            throw $this->noExiste();
        }

        return MovimientoStock::where('producto_id', $id)->orderByDesc('creado_en')->orderByDesc('id')->get();
    }

    // ---------- Aviso de productos por vencer ----------

    /**
     * Productos que el administrador debería revisar: activos, con stock y que vencen dentro de
     * DIAS_AVISO_VENCIMIENTO días (o ya vencieron), el más próximo primero.
     *
     * @return Collection<int, Producto>
     */
    public function porVencer(): Collection
    {
        $limite = Fecha::enTienda()->addDays(config('manodura.dias_aviso_vencimiento'))->toDateString();

        return Producto::where('activo', true)
            ->where('stock', '>', 0)
            ->whereNotNull('fecha_vencimiento')
            ->where('fecha_vencimiento', '<=', $limite)
            ->orderBy('fecha_vencimiento')->orderBy('nombre')->orderBy('id')
            ->get();
    }

    /**
     * Avisa a los administradores, como máximo una vez por día de la tienda. Devuelve si avisó.
     *
     * El día se marca antes de enviar con una sola sentencia atómica: si dos procesos llegan a la
     * vez, solo uno la gana. Sin productos que avisar no se marca, así uno que venza más tarde ese
     * mismo día todavía se avisa. Si es seguro que el aviso no llegó a Expo, la marca se deshace y
     * otra pasada lo reintenta.
     *
     * @param  bool  $perezoso  Dentro de una petición: tiempos de envío cortos.
     */
    public function avisarPorVencer(bool $perezoso = false): bool
    {
        $productos = $this->porVencer();
        // Sin un dispositivo de administrador registrado (instalación nueva: la app lista productos antes
        // de registrar el token) no se marca el día: el registro del token dispara otra pasada.
        if ($productos->isEmpty() || ! $this->hayAdminsConAvisos() || ! ($marca = $this->marcarDia(self::AVISO_POR_VENCER))) {
            return false;
        }

        $proximo = $productos->first();
        $cantidad = $productos->count();
        $llego = $this->avisos->avisarAdmins(
            'Productos por vencer',
            "{$cantidad} producto(s) por vencer o vencidos. El más próximo: {$proximo->nombre}, ".self::textoDias(Fecha::diasDesdeHoy($proximo->fecha_vencimiento)).'.',
            ['tipo' => self::AVISO_POR_VENCER, 'cantidad' => $cantidad],
            rapido: $perezoso,
        );
        if (! $llego) {
            // Solo la marca propia: si otro proceso ya la cambió, no se toca.
            DB::table('avisos_diarios')->where($marca)->update(['dia' => DB::raw("dia - interval '1 day'")]);
        }

        return $llego;
    }

    /** Como vencerSinFallar de las reservas: un fallo se registra y nunca llega a la respuesta. */
    public function avisarPorVencerSinFallar(): void
    {
        try {
            $this->avisarPorVencer(perezoso: true);
        } catch (Throwable $e) {
            Log::error('[vencimiento] Falló el aviso de productos por vencer: '.ErrorBaseDatos::ocultarValores($e)->getMessage());
        }
    }

    private function hayAdminsConAvisos(): bool
    {
        return PushToken::whereHas('usuario', fn ($q) => $q->where('rol', 'admin'))->exists();
    }

    public static function textoDias(int $dias): string
    {
        return match (true) {
            $dias < -1 => 'venció hace '.(-$dias).' días',
            $dias === -1 => 'venció ayer',
            $dias === 0 => 'vence hoy',
            $dias === 1 => 'vence mañana',
            default => "vence en {$dias} días",
        };
    }

    /**
     * Reclama el día de hoy para el aviso. Devuelve la marca (para poder deshacerla) o null si otro
     * proceso ya lo envió hoy.
     *
     * @return array{tipo: string, dia: string, enviado_en: string}|null
     */
    private function marcarDia(string $tipo): ?array
    {
        $fila = DB::selectOne(
            'INSERT INTO avisos_diarios (tipo, dia, enviado_en) VALUES (?, ?, ?)
             ON CONFLICT (tipo) DO UPDATE SET dia = EXCLUDED.dia, enviado_en = EXCLUDED.enviado_en
             WHERE avisos_diarios.dia < EXCLUDED.dia
             RETURNING tipo, dia, enviado_en',
            [$tipo, Fecha::hoyEnTienda(), now()],
        );

        return $fila === null ? null : (array) $fila;
    }

    /**
     * Ejecuta la escritura en una transacción y traduce a 409 el código de barras repetido.
     *
     * No hay consulta previa: el índice único decide, también entre peticiones simultáneas. El error
     * se atrapa fuera de la transacción, que ya se revirtió (PostgreSQL no permite seguir usándola).
     */
    private function conCodigoLibre(Closure $escritura): Producto
    {
        try {
            return DB::transaction($escritura);
        } catch (UniqueConstraintViolationException $e) {
            if (ErrorBaseDatos::repiteEnIndice($e, self::INDICE_CODIGO_BARRAS)) {
                throw ErrorApp::conflicto('CODIGO_BARRAS_EN_USO', 'Ya existe un producto con ese código de barras.');
            }
            throw $e;
        }
    }

    private function bloquear(int $id): Producto
    {
        return Producto::lockForUpdate()->find($id) ?? throw $this->noExiste();
    }

    private function noExiste(): ErrorApp
    {
        return ErrorApp::noEncontrado('El producto no existe.');
    }
}
