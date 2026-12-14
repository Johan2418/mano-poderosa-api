<?php

namespace Database\Seeders;

use App\Models\Producto;
use App\Models\Reserva;
use App\Models\Usuario;
use App\Services\ArchivosServicio;
use App\Services\AuthServicio;
use App\Services\AvisosServicio;
use App\Services\ClientesServicio;
use App\Services\CuentasServicio;
use App\Services\PagosServicio;
use App\Services\ProductosServicio;
use App\Services\ReservasServicio;
use App\Support\Fecha;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use SensitiveParameter;

/**
 * Datos de demostración, a pedido: `php artisan db:seed --class=DemoSeeder`.
 *
 * Todo se crea con los servicios de la aplicación, en orden cronológico y con el reloj adelantándose
 * desde hace unos días: así el stock y la deuda cuadran con sus movimientos. Corre en una sola
 * transacción (o queda completo o no queda nada), no envía avisos y repetirlo no cambia nada.
 */
class DemoSeeder extends Seeder
{
    private const CORREO_ADMIN = 'admin.demo@example.com';

    /** Nombre, teléfono ficticio y correo. El primero también indica si la demostración ya existe. */
    private const CLIENTES = [
        'maria' => ['María Quishpe', '0990000011', 'maria.demo@example.com'],
        'jose' => ['José Andrade', '0990000012', 'jose.demo@example.com'],
        'rosa' => ['Rosa Cedeño', '0990000013', 'rosa.demo@example.com'],
    ];

    /** Nombre, precio, stock inicial, forma y color de la imagen. El código de barras sale de la posición. */
    private const PRODUCTOS = [
        'leche' => ['Leche entera 1 L', 1.05, 24, 'caja', '3F7FBF'],
        'pan' => ['Pan enrollado', 0.20, 40, 'pan', 'D9A05B'],
        'huevos' => ['Cubeta de 30 huevos', 3.75, 12, 'huevos', 'A98467'],
        'arroz' => ['Arroz flor 2 kg', 2.40, 20, 'bolsa', 'C0392B'],
        'azucar' => ['Azúcar blanca 1 kg', 1.10, 18, 'bolsa', '2E86AB'],
        'aceite' => ['Aceite vegetal 1 L', 2.35, 15, 'botella', 'E0A800'],
        'atun' => ['Atún en aceite 180 g', 1.45, 30, 'lata', '1F618D'],
        'fideo' => ['Fideo tallarín 400 g', 0.85, 22, 'bolsa', 'E67E22'],
        'panela' => ['Panela molida 500 g', 1.20, 6, 'bolsa', '8D5524'],
        'cafe' => ['Café molido 200 g', 2.90, 14, 'lata', '6F4E37'],
        'chifles' => ['Chifles de verde 150 g', 0.75, 25, 'bolsa', '4C9A2A'],
        'queso' => ['Queso fresco 500 g', 2.95, 10, 'caja', 'F2C14E'],
        'avena' => ['Avena en hojuelas 500 g', 0.95, 16, 'bolsa', 'B5651D'],
        'jabon' => ['Jabón de lavar', 0.80, 20, 'caja', '5DADE2'],
        'papel' => ['Papel higiénico x 4', 1.90, 8, 'rollo', '7D9BC1'],
    ];

    /**
     * Días hasta el vencimiento, contados desde hoy en la tienda: uno vencido, dos dentro del plazo
     * de aviso y el resto lejos. Los que no figuran no tienen fecha (jabón, papel...).
     */
    private const VENCIMIENTOS = [
        'queso' => -1,
        'pan' => 1,
        'leche' => 3,
        'huevos' => 45,
        'arroz' => 300,
        'azucar' => 365,
        'aceite' => 240,
        'atun' => 540,
        'fideo' => 330,
        'cafe' => 200,
        'avena' => 180,
        'chifles' => 60,
    ];

    /** Umbral propio de stock bajo: la panela (6 unidades) se ve como baja con un mínimo de 8. */
    private const STOCK_MINIMO = ['panela' => 8];

    private ClientesServicio $clientes;

    private CuentasServicio $cuentas;

    private PagosServicio $pagos;

    private ProductosServicio $productos;

    private ReservasServicio $reservas;

    private Usuario $admin;

    /** @var array<string, Usuario> */
    private array $usuarios = [];

    /** @var array<string, int> Id de cada producto. */
    private array $ids = [];

    private CarbonImmutable $ahora;

    /** EAN-13 del rango de uso interno (20 a 29): nunca coincide con un producto comercial. */
    public static function codigoBarras(int $numero): string
    {
        $codigo = '20'.str_pad((string) $numero, 10, '0', STR_PAD_LEFT);
        $suma = 0;
        foreach (str_split($codigo) as $i => $digito) {
            $suma += (int) $digito * ($i % 2 === 0 ? 1 : 3);
        }

        return $codigo.(10 - $suma % 10) % 10;
    }

    public function run(): void
    {
        $clave = (string) config('manodura.demo_clave');
        if (mb_strlen(trim($clave)) < 8) {
            throw new RuntimeException('Define DEMO_CLAVE, con al menos 8 caracteres: es la clave de las cuentas de demostración.');
        }
        if (Usuario::where('correo', self::CLIENTES['maria'][2])->exists()) {
            $this->command?->info('Los datos de demostración ya existen: no se cambia nada.');

            return;
        }

        $relojAnterior = Carbon::getTestNow();
        $this->ahora = CarbonImmutable::now();
        $this->prepararServicios();
        try {
            DB::transaction(function () use ($clave) {
                $this->prepararAdministrador($clave);
                $this->sembrarCatalogo();
                $this->sembrarClientes($clave);
                $this->sembrarHistorial();
                $this->sembrarActividadReciente();
            });
        } finally {
            Carbon::setTestNow($relojAnterior);
            app()->forgetInstance(AvisosServicio::class);
        }

        $this->command?->info('Demostración creada: '.count(self::PRODUCTOS).' productos y '.(count(self::CLIENTES) + 1).' clientes.');
        $this->command?->info("Administrador: {$this->admin->correo}. Clientes: ".implode(', ', array_column(self::CLIENTES, 2)).'.');
    }

    /** Los servicios se crean con un AvisosServicio mudo: un administrador real podría tener su celular registrado. */
    private function prepararServicios(): void
    {
        app()->instance(AvisosServicio::class, new class extends AvisosServicio
        {
            public function avisarAdmins(string $titulo, string $cuerpo, array $datos, bool $rapido = false): bool
            {
                return true;
            }

            public function avisarCliente(int $clienteId, string $titulo, string $cuerpo, array $datos, bool $rapido = false): bool
            {
                return true;
            }

            public function avisarClientes(array $avisos, bool $rapido = false): array
            {
                return [];
            }
        });
        $this->clientes = app(ClientesServicio::class);
        $this->cuentas = app(CuentasServicio::class);
        $this->pagos = app(PagosServicio::class);
        $this->productos = app(ProductosServicio::class);
        $this->reservas = app(ReservasServicio::class);
    }

    // ---------- Datos ----------

    private function prepararAdministrador(#[SensitiveParameter] string $clave): void
    {
        // Antes que la reserva más antigua, cualquiera sea el plazo de retiro.
        $this->hace(dias: 12, horas: config('manodura.reserva_horas_vencimiento'));
        $existente = Usuario::where('rol', 'admin')->orderBy('id')->first();
        if (! $existente && app()->isProduction()) {
            throw new RuntimeException('No hay un administrador. En producción créalo antes con ADMIN_CORREO, ADMIN_CLAVE y `php artisan db:seed`.');
        }
        $this->admin = $existente ?? Usuario::create([
            'correo' => self::CORREO_ADMIN, 'clave_hash' => Hash::make($clave), 'nombre' => 'Administración', 'rol' => 'admin',
        ]);
    }

    private function sembrarCatalogo(): void
    {
        $numero = 0;
        $hoy = Fecha::enTienda($this->ahora)->startOfDay();
        foreach (self::PRODUCTOS as $clave => [$nombre, $precio, $stock, $forma, $color]) {
            $dias = self::VENCIMIENTOS[$clave] ?? null;
            $producto = $this->productos->crear([
                'nombre' => $nombre, 'precio' => $precio, 'stock' => $stock, 'codigo_barras' => self::codigoBarras(++$numero),
                // Un punto aproximado de Quito, no una tienda real.
                'latitud' => -0.18, 'longitud' => -78.47, 'precision' => 15,
                'fecha_vencimiento' => $dias === null ? null : $hoy->addDays($dias)->toDateString(),
                'stock_minimo' => self::STOCK_MINIMO[$clave] ?? null,
            ], $this->admin);
            $this->productos->subirImagen($producto->id, ImagenDemo::producto($nombre, $forma, $color), $this->admin);
            $this->ids[$clave] = $producto->id;
        }
    }

    private function sembrarClientes(#[SensitiveParameter] string $clave): void
    {
        foreach (self::CLIENTES as $alias => [$nombre, $telefono, $correo]) {
            $usuario = app(AuthServicio::class)->registrar(compact('nombre', 'telefono', 'correo', 'clave'))['usuario'];
            $usuario->tokens()->delete(); // el registro abre una sesión que nadie va a usar
            $this->usuarios[$alias] = $usuario;
        }
        $this->clientes->actualizarLimite($this->clienteDe('maria'), 40);

        $this->hace(dias: 11);
        $mostrador = $this->clientes->registrarMostrador('Don Luis (mostrador)', '0990000014', 25);
        $this->cuentas->anotarCargo($mostrador->id, 6.75, 'Compra fiada en el mostrador', $this->admin);
    }

    private function sembrarHistorial(): void
    {
        // Vencida: se reserva con el plazo completo por delante y se vence cuando ya pasó.
        $this->hace(dias: 10, horas: config('manodura.reserva_horas_vencimiento'));
        $this->reservar('rosa', ['avena' => 2, 'panela' => 1], 'La retiro por la tarde');
        $this->hace(dias: 9);
        $this->reservas->vencerExpiradas();

        $this->hace(dias: 8);
        $this->entregar($this->reservar('jose', ['pan' => 10, 'leche' => 2]), 'efectivo');
        $this->hace(dias: 7);
        $this->entregar($this->reservar('maria', ['aceite' => 2, 'arroz' => 3, 'huevos' => 2]), 'credito');
        $this->cuentas->anotarCargo($this->clienteDe('jose'), 12, 'Compra fiada en el mostrador', $this->admin);

        $this->hace(dias: 6);
        $captura = app(ArchivosServicio::class)->guardar($this->comprobante('jose', 7.15), $this->admin);
        $this->entregar($this->reservar('jose', ['atun' => 3, 'fideo' => 2, 'azucar' => 1]), 'transferencia', comprobanteId: $captura->id);

        $this->hace(dias: 5);
        $this->entregar($this->reservar('maria', ['queso' => 2, 'cafe' => 2, 'leche' => 2]), 'parcial', 5);
        $ilegible = $this->pagos->subir($this->usuarios['jose'], $this->comprobante('jose', 7), 700, null);
        $this->hace(dias: 5, horas: -1);
        $this->pagos->rechazar($ilegible->id, $this->admin, 'La captura no muestra el número de la transferencia.');

        $this->hace(dias: 4);
        $pago = $this->pagos->subir($this->usuarios['jose'], $this->comprobante('jose', 7), 700, 'Ahora sí se ve completo');
        $this->hace(dias: 4, horas: -2);
        $this->pagos->aprobar($pago->id, $this->admin);

        $this->hace(dias: 3);
        $cancelada = $this->reservar('rosa', ['huevos' => 1, 'pan' => 6]);
        $this->hace(dias: 3, horas: -1);
        $this->reservas->cancelar($cancelada->id, $this->usuarios['rosa']);
        $this->productos->reponer($this->ids['pan'], 30, 'Panadería del barrio', $this->admin);

        $this->hace(dias: 2);
        $this->cuentas->anotarCargo($this->clienteDe('maria'), 9, 'Compra fiada en el mostrador', $this->admin);
        $this->cuentas->registrarAjuste($this->clienteDe('maria'), -0.5, 'Se cobró un pan de más', $this->admin);
        $this->productos->contar($this->ids['papel'], 0, $this->admin);
    }

    /** Lo que se usa en la demostración: solicitudes activas y un comprobante por aprobar. */
    private function sembrarActividadReciente(): void
    {
        $this->hace(horas: 20);
        $lista = $this->reservar('rosa', ['leche' => 2, 'pan' => 8, 'queso' => 1], 'Por favor, pan del día', retiroEnDias: 7);
        $preparando = $this->reservar('jose', ['arroz' => 1, 'atun' => 2, 'aceite' => 1], retiroEnDias: 7);

        $this->hace(horas: 5);
        $this->avanzar($lista, 2);
        $this->avanzar($preparando, 1);

        $this->hace(horas: 2);
        $this->pagos->subir($this->usuarios['maria'], $this->comprobante('maria', 15), 1500, 'Abono de la quincena');

        $this->hace(horas: 1);
        $pendiente = $this->reservar('maria', ['cafe' => 1, 'azucar' => 1], 'Sin bolsa plástica', retiroEnDias: 7);
        $this->reservas->editar($pendiente->id, $this->usuarios['maria'], $this->items(['cafe' => 1, 'azucar' => 2, 'chifles' => 3]), []);
        $this->reservar('jose', ['jabon' => 2, 'fideo' => 3], retiroEnDias: 7);
    }

    // ---------- Auxiliares ----------

    /** Mueve el reloj: lo que se cree a continuación queda con esa fecha. Horas negativas lo acercan al presente. */
    private function hace(int $dias = 0, int $horas = 0): void
    {
        Carbon::setTestNow($this->ahora->subDays($dias)->subHours($horas));
    }

    private function clienteDe(string $alias): int
    {
        return $this->usuarios[$alias]->cliente->id;
    }

    /** @param array<string, int> $cantidades */
    private function items(array $cantidades): array
    {
        return array_map(
            fn ($producto, $cantidad) => ['productoId' => $this->ids[$producto], 'cantidad' => $cantidad],
            array_keys($cantidades), $cantidades,
        );
    }

    /** @param array<string, int> $cantidades */
    private function reservar(string $alias, array $cantidades, ?string $nota = null, ?int $retiroEnDias = null): Reserva
    {
        return $this->reservas->crear(
            $this->usuarios[$alias], $this->items($cantidades), $nota,
            $retiroEnDias === null ? null : $this->ahora->addDays($retiroEnDias)->setTime(22, 0), // 17:00 en Ecuador
        );
    }

    private function avanzar(Reserva $reserva, int $pasos): void
    {
        for ($i = 0; $i < $pasos; $i++) {
            $this->reservas->avanzar($reserva->id, $this->admin);
        }
    }

    private function entregar(Reserva $reserva, string $forma, ?float $pagado = null, ?int $comprobanteId = null): void
    {
        $this->avanzar($reserva, 2);
        $this->reservas->entregar($reserva->id, $this->admin, [
            'codigo' => $reserva->codigo, 'formaPago' => $forma, 'montoPagado' => $pagado, 'comprobanteArchivoId' => $comprobanteId,
        ]);
    }

    private function comprobante(string $alias, float $monto): UploadedFile
    {
        return ImagenDemo::comprobante($monto, self::CLIENTES[$alias][0], now()->format('d/m/Y'));
    }
}
