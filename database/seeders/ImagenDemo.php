<?php

namespace Database\Seeders;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Dibuja las imágenes PNG de la demostración sin archivos externos ni la extensión GD.
 *
 * El lienzo es una cadena por fila, con un byte (índice de la paleta) por píxel.
 */
final class ImagenDemo
{
    private const LADO = 480;

    private const BLANCO = 0;

    private const TINTA = 1;

    private const FONDO = 2;

    private const COLOR = 3;

    private const SOMBRA = 4;

    /** Letras de 5x7: cinco columnas por letra; el bit menos significativo es la fila superior. */
    private const LETRAS = [
        ' ' => '0000000000', '$' => '242A7F2A12', '-' => '0808080808', '.' => '0060600000', '/' => '2010080402',
        ':' => '0036360000', '0' => '3E5149453E', '1' => '00427F4000', '2' => '4261514946', '3' => '2141454B31',
        '4' => '1814127F10', '5' => '2745454539', '6' => '3C4A494930', '7' => '0171090503', '8' => '3649494936',
        '9' => '064949291E', 'A' => '7E1111117E', 'B' => '7F49494936', 'C' => '3E41414122', 'D' => '7F4141221C',
        'E' => '7F49494941', 'F' => '7F09090901', 'G' => '3E4149497A', 'H' => '7F0808087F', 'I' => '00417F4100',
        'J' => '2040413F01', 'K' => '7F08142241', 'L' => '7F40404040', 'M' => '7F020C027F', 'N' => '7F0408107F',
        'O' => '3E4141413E', 'P' => '7F09090906', 'Q' => '3E4151215E', 'R' => '7F09192946', 'S' => '4649494931',
        'T' => '01017F0101', 'U' => '3F4040403F', 'V' => '1F2040201F', 'W' => '3F4038403F', 'X' => '6314081463',
        'Y' => '0708700807', 'Z' => '6151494543',
    ];

    /** @var list<string> */
    private array $filas;

    /** @param list<string> $paleta Colores "RRGGBB", en el orden de las constantes. */
    private function __construct(private readonly array $paleta, int $fondo)
    {
        $this->filas = array_fill(0, self::LADO, str_repeat(chr($fondo), self::LADO));
    }

    /** Ilustración del producto con su nombre. `$forma`: botella, bolsa, lata, caja, huevos, pan o rollo. */
    public static function producto(string $nombre, string $forma, string $color): UploadedFile
    {
        $imagen = new self(['FFFFFF', '2B2B2B', self::mezclar($color, 'FFFFFF', 0.82), $color, self::mezclar($color, '000000', 0.3)], self::FONDO);
        $imagen->dibujar($forma);
        $imagen->rectangulo(0, 372, self::LADO, 108, self::BLANCO);
        $lineas = explode("\n", wordwrap($nombre, 18, "\n"));
        foreach ($lineas as $i => $linea) {
            $imagen->texto($linea, 426 - count($lineas) * 22 + $i * 44, 4, self::TINTA);
        }

        return $imagen->archivo(Str::slug($nombre).'.png');
    }

    /** Comprobante evidentemente ficticio. */
    public static function comprobante(float $monto, string $cliente, string $fecha): UploadedFile
    {
        $imagen = new self(['FFFFFF', '2B2B2B', 'E8F1EC', '2E7D5B', '8A8A8A'], self::FONDO);
        $imagen->rectangulo(40, 30, 400, 420, self::BLANCO);
        $imagen->rectangulo(40, 30, 400, 70, self::COLOR);
        $imagen->texto('TRANSFERENCIA', 52, 4, self::BLANCO);
        $imagen->circulo(240, 150, 30, self::COLOR);
        $imagen->texto('OK', 140, 3, self::BLANCO);
        $imagen->texto('$'.number_format($monto, 2, '.', ''), 205, 8, self::TINTA);
        $imagen->texto("DE: {$cliente}", 290, 3, self::TINTA);
        $imagen->texto('PARA: MANO PODEROSA', 325, 3, self::TINTA);
        $imagen->texto("FECHA: {$fecha}", 360, 3, self::TINTA);
        $imagen->texto('DOCUMENTO FICTICIO - SIN VALOR', 415, 2, self::SOMBRA);

        return $imagen->archivo('comprobante-demo.png');
    }

    private function dibujar(string $forma): void
    {
        match ($forma) {
            'botella' => $this->botella(),
            'bolsa' => $this->bolsa(),
            'lata' => $this->lata(),
            'caja' => $this->caja(),
            'huevos' => $this->huevos(),
            'pan' => $this->pan(),
            'rollo' => $this->rollo(),
            default => throw new InvalidArgumentException("Forma desconocida: {$forma}"),
        };
    }

    private function botella(): void
    {
        $this->rectangulo(210, 40, 60, 30, self::SOMBRA);
        $this->rectangulo(218, 70, 44, 50, self::COLOR);
        $this->circulo(240, 165, 65, self::COLOR);
        $this->rectangulo(175, 165, 130, 180, self::COLOR);
        $this->rectangulo(175, 205, 130, 80, self::BLANCO);
        $this->rectangulo(195, 235, 90, 20, self::SOMBRA);
    }

    private function bolsa(): void
    {
        $this->rectangulo(140, 50, 200, 295, self::COLOR);
        $this->rectangulo(140, 50, 200, 24, self::SOMBRA);
        $this->rectangulo(140, 321, 200, 24, self::SOMBRA);
        $this->circulo(240, 195, 68, self::BLANCO);
        $this->circulo(240, 195, 40, self::SOMBRA);
    }

    private function lata(): void
    {
        $this->rectangulo(120, 130, 240, 190, self::COLOR);
        $this->rectangulo(110, 115, 260, 22, self::SOMBRA);
        $this->rectangulo(110, 313, 260, 22, self::SOMBRA);
        $this->rectangulo(120, 180, 240, 90, self::BLANCO);
        $this->rectangulo(170, 215, 140, 20, self::SOMBRA);
    }

    private function caja(): void
    {
        $this->rectangulo(120, 110, 240, 235, self::COLOR);
        $this->rectangulo(120, 80, 240, 34, self::SOMBRA);
        $this->rectangulo(150, 165, 180, 110, self::BLANCO);
        $this->rectangulo(180, 210, 120, 20, self::SOMBRA);
    }

    private function huevos(): void
    {
        foreach ([[150, 190], [240, 190], [330, 190], [195, 125], [285, 125]] as [$x, $y]) {
            $this->circulo($x, $y, 46, self::SOMBRA);
            $this->circulo($x, $y, 42, self::BLANCO);
        }
        $this->rectangulo(90, 215, 300, 120, self::COLOR);
        $this->rectangulo(90, 215, 300, 18, self::SOMBRA);
    }

    private function pan(): void
    {
        foreach ([150, 240, 330] as $x) {
            $this->circulo($x, 215, 88, self::SOMBRA);
            $this->circulo($x, 208, 82, self::COLOR);
            $this->rectangulo($x - 30, 170, 60, 12, self::BLANCO);
        }
    }

    private function rollo(): void
    {
        foreach ([[165, 130], [315, 130], [165, 265], [315, 265]] as [$x, $y]) {
            $this->circulo($x, $y, 68, self::SOMBRA);
            $this->circulo($x, $y, 62, self::BLANCO);
            $this->circulo($x, $y, 22, self::COLOR);
        }
    }

    private function rectangulo(int $x, int $y, int $ancho, int $alto, int $color): void
    {
        for ($fila = $y; $fila < $y + $alto; $fila++) {
            $this->filas[$fila] = substr_replace($this->filas[$fila], str_repeat(chr($color), $ancho), $x, $ancho);
        }
    }

    private function circulo(int $x, int $y, int $radio, int $color): void
    {
        for ($dy = -$radio; $dy <= $radio; $dy++) {
            $medio = (int) round(sqrt($radio ** 2 - $dy ** 2));
            $this->rectangulo($x - $medio, $y + $dy, 2 * $medio + 1, 1, $color);
        }
    }

    /** Texto centrado, en mayúsculas y sin tildes; lo que no cabe se recorta. */
    private function texto(string $texto, int $y, int $escala, int $color): void
    {
        $texto = substr(strtoupper(Str::ascii($texto)), 0, intdiv(self::LADO, 6 * $escala));
        $x = intdiv(self::LADO - strlen($texto) * 6 * $escala, 2);
        foreach (str_split($texto) as $letra) {
            foreach (str_split(self::LETRAS[$letra] ?? self::LETRAS[' '], 2) as $columna => $hex) {
                for ($fila = 0; $fila < 7; $fila++) {
                    if (hexdec($hex) >> $fila & 1) {
                        $this->rectangulo($x + $columna * $escala, $y + $fila * $escala, $escala, $escala, $color);
                    }
                }
            }
            $x += 6 * $escala;
        }
    }

    private static function mezclar(string $color, string $con, float $parte): string
    {
        $canales = array_map(
            fn ($a, $b) => (int) round(hexdec($a) * (1 - $parte) + hexdec($b) * $parte),
            str_split($color, 2), str_split($con, 2),
        );

        return vsprintf('%02X%02X%02X', $canales);
    }

    /** PNG de 8 bits con paleta, en un archivo temporal que se borra al terminar el proceso. */
    private function archivo(string $nombre): UploadedFile
    {
        $bloque = fn (string $tipo, string $datos) => pack('N', strlen($datos)).$tipo.$datos.pack('N', crc32($tipo.$datos));
        $png = "\x89PNG\r\n\x1a\n"
            .$bloque('IHDR', pack('NNCCCCC', self::LADO, self::LADO, 8, 3, 0, 0, 0))
            .$bloque('PLTE', hex2bin(implode('', $this->paleta)))
            // Cada fila empieza con el filtro 0 (ninguno).
            .$bloque('IDAT', gzcompress("\0".implode("\0", $this->filas), 9))
            .$bloque('IEND', '');

        return UploadedFile::fake()->createWithContent($nombre, $png)->mimeType('image/png');
    }
}
