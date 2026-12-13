<?php

namespace App\Services;

use App\Exceptions\ErrorApp;
use App\Models\MovimientoStock;
use App\Models\Producto;
use App\Models\Usuario;
use App\Support\ErrorBaseDatos;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Catálogo e inventario.
 *
 * Los clientes solo ven productos activos. Eliminar es una baja lógica (activo = false).
 * Toda variación de stock queda registrada en movimientos_stock.
 */
class ProductosServicio
{
    private const INDICE_CODIGO_BARRAS = 'idx_productos_codigo_barras_activo';

    public function __construct(
        private readonly StockServicio $stock,
        private readonly ArchivosServicio $archivos,
    ) {}

    /** @return Collection<int, Producto> */
    public function listar(Usuario $usuario, bool $incluirInactivos = false): Collection
    {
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
