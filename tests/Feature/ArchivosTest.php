<?php

namespace Tests\Feature;

use App\Exceptions\ErrorApp;
use App\Models\Archivo;
use App\Models\Usuario;
use App\Services\ArchivosServicio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ArchivosTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = "\x89PNG\r\n\x1a\n";

    private const MAXIMO = 5 * 1024 * 1024;

    /** PNG de prueba: firma válida y luego todos los bytes 0x00-0xFF, comillas y barras invertidas. */
    private function bytesBinarios(): string
    {
        $todos = implode('', array_map('chr', range(0, 255)));

        return self::PNG.$todos."'\"\\\\'\\x00 \\u0000".strrev($todos);
    }

    /** Archivo subido con el tipo declarado indicado (sin adivinarlo por el contenido). */
    private function subido(string $contenido, string $nombre = 'foto.png', string $mime = 'image/png', int $error = UPLOAD_ERR_OK): UploadedFile
    {
        $ruta = tempnam(sys_get_temp_dir(), 'arc');
        file_put_contents($ruta, $contenido);

        return new UploadedFile($ruta, $nombre, $mime, $error, true);
    }

    /** PDF válido de exactamente $tamano bytes. */
    private function pdf(int $tamano): string
    {
        return '%PDF-'.str_repeat('a', $tamano - 5);
    }

    private function subir(UploadedFile $archivo): \Illuminate\Testing\TestResponse
    {
        return $this->enviar(['archivo' => $archivo]);
    }

    /** POST multipart con la cabecera de token (call() no usa withToken por sí solo). */
    private function enviar(array $archivos, array $campos = []): \Illuminate\Testing\TestResponse
    {
        $servidor = array_merge($this->serverVariables, $this->transformHeadersToServerVars($this->defaultHeaders), ['HTTP_ACCEPT' => 'application/json']);

        return $this->call('POST', '/api/v1/archivos', $campos, [], $archivos, $servidor);
    }

    // --- subida y descarga ---

    public function test_sube_y_descarga_los_mismos_bytes(): void
    {
        $bytes = $this->bytesBinarios();

        $r = $this->comoAdmin()->subir($this->subido($bytes, 'captura.png'))
            ->assertCreated()
            ->assertJsonPath('archivo.mime', 'image/png')
            ->assertJsonPath('archivo.tamano', strlen($bytes))
            ->assertJsonPath('archivo.nombreOriginal', 'captura.png')
            ->assertJsonPath('archivo.publico', false)
            ->assertJsonMissingPath('archivo.datos');
        $id = $r->json('archivo.id');
        $r->assertJsonPath('archivo.url', "/api/v1/archivos/$id");
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $r->json('archivo.creadoEn'));

        $descarga = $this->comoAdmin()->get("/api/v1/archivos/$id")
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cross-Origin-Resource-Policy', 'cross-origin')
            ->assertHeader('Content-Disposition', "inline; filename=\"archivo-$id\"")
            ->assertHeader('Content-Length', (string) strlen($bytes));
        $this->assertSame($bytes, $descarga->baseResponse->getContent());
        $this->assertStringContainsString('no-store', $descarga->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $descarga->headers->get('Cache-Control'));
    }

    public function test_exige_autenticacion_para_subir(): void
    {
        $this->subir($this->subido(self::PNG.'x'))->assertUnauthorized()->assertJsonPath('error.codigo', 'NO_AUTENTICADO');
    }

    // --- visibilidad ---

    public function test_privado_solo_dueno_o_admin(): void
    {
        $dueno = Usuario::factory()->create();
        $archivo = app(ArchivosServicio::class)->guardar($this->subido(self::PNG.'x'), $dueno);

        $this->comoAdmin()->get("/api/v1/archivos/$archivo->id")->assertOk();
        $this->comoCliente()->get("/api/v1/archivos/$archivo->id")
            ->assertNotFound()->assertJsonPath('error.codigo', 'NO_ENCONTRADO')
            ->assertJsonPath('error.mensaje', 'El archivo no existe.');
        $this->getJson("/api/v1/archivos/$archivo->id")->assertNotFound();

        // El dueño, con su propio token (el guard recuerda al usuario anterior).
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->withToken($dueno->createToken('app')->plainTextToken)->get("/api/v1/archivos/$archivo->id")->assertOk();
    }

    public function test_publico_sin_token(): void
    {
        $bytes = self::PNG.'publico';
        $archivo = app(ArchivosServicio::class)->guardar($this->subido($bytes), Usuario::factory()->create(), publico: true);

        $r = $this->get("/api/v1/archivos/$archivo->id")->assertOk();
        $this->assertSame($bytes, $r->baseResponse->getContent());
        $this->assertStringContainsString('public', $r->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=86400', $r->headers->get('Cache-Control'));
        $r->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_token_invalido_se_trata_como_anonimo(): void
    {
        $dueno = Usuario::factory()->create();
        $privado = app(ArchivosServicio::class)->guardar($this->subido(self::PNG.'x'), $dueno);
        $publico = app(ArchivosServicio::class)->guardar($this->subido(self::PNG.'y'), $dueno, publico: true);

        $this->withToken('basura')->get("/api/v1/archivos/$privado->id")->assertNotFound();
        $this->withToken('999999|noexiste')->get("/api/v1/archivos/$privado->id")->assertNotFound();
        $this->withToken('basura')->get("/api/v1/archivos/$publico->id")->assertOk();
    }

    // --- ids ---

    public function test_ids_invalidos_o_fuera_de_rango_son_ruta_no_encontrada(): void
    {
        foreach (['abc', '1.5', '-1', '1234567890', '99999999999999999999'] as $id) {
            $this->getJson("/api/v1/archivos/$id")->assertNotFound()->assertJsonPath('error.codigo', 'RUTA_NO_ENCONTRADA');
        }
        $this->getJson('/api/v1/archivos/999999999')->assertNotFound()->assertJsonPath('error.codigo', 'NO_ENCONTRADO');
    }

    // --- validaciones ---

    public function test_sin_archivo(): void
    {
        $this->comoAdmin()->postJson('/api/v1/archivos')
            ->assertStatus(400)->assertJsonPath('error.codigo', 'ARCHIVO_REQUERIDO')
            ->assertJsonPath('error.mensaje', 'Falta el archivo (campo "archivo").');
    }

    public function test_archivo_enviado_como_texto_es_requerido(): void
    {
        $this->comoAdmin()->enviar([], ['archivo' => 'hola'])
            ->assertStatus(400)->assertJsonPath('error.codigo', 'ARCHIVO_REQUERIDO');
    }

    public function test_varios_archivos_o_campo_ajeno_son_archivo_invalido(): void
    {
        $dos = [$this->subido(self::PNG.'a'), $this->subido(self::PNG.'b')];
        $this->comoAdmin()->enviar(['archivo' => $dos])
            ->assertStatus(400)->assertJsonPath('error.codigo', 'ARCHIVO_INVALIDO');

        $this->comoAdmin()->enviar(['otro' => $this->subido(self::PNG.'a')])
            ->assertStatus(400)->assertJsonPath('error.codigo', 'ARCHIVO_INVALIDO');
    }

    public function test_contenido_no_coincide_con_el_tipo(): void
    {
        $this->comoAdmin()->subir($this->subido('esto es solo texto', 'falso.png', 'image/png'))
            ->assertStatus(400)->assertJsonPath('error.codigo', 'TIPO_ARCHIVO_NO_PERMITIDO')
            ->assertJsonPath('error.mensaje', 'Tipo de archivo no permitido. Se aceptan: image/jpeg, image/png, image/webp, application/pdf.');
        $this->assertSame(0, Archivo::count());
    }

    public function test_tipo_declarado_no_permitido_aunque_la_firma_sea_valida(): void
    {
        $this->comoAdmin()->subir($this->subido(self::PNG.'x', 'a.gif', 'image/gif'))
            ->assertStatus(400)->assertJsonPath('error.codigo', 'TIPO_ARCHIVO_NO_PERMITIDO');
        // Firma de PNG declarada como PDF.
        $this->comoAdmin()->subir($this->subido(self::PNG.'x', 'a.pdf', 'application/pdf'))
            ->assertStatus(400)->assertJsonPath('error.codigo', 'TIPO_ARCHIVO_NO_PERMITIDO');
    }

    public function test_archivo_vacio_no_es_permitido(): void
    {
        $this->comoAdmin()->subir($this->subido('', 'vacio.png'))
            ->assertStatus(400)->assertJsonPath('error.codigo', 'TIPO_ARCHIVO_NO_PERMITIDO');
    }

    public function test_acepta_cada_tipo_con_su_firma(): void
    {
        $casos = [
            'image/jpeg' => "\xff\xd8\xff\xe0abc",
            'image/png' => self::PNG.'abc',
            'image/webp' => "RIFF\x01\x02\x03\x04WEBPabc",
            'application/pdf' => '%PDF-1.4 abc',
        ];
        foreach ($casos as $mime => $contenido) {
            $this->comoAdmin()->subir($this->subido($contenido, 'a', $mime))
                ->assertCreated()->assertJsonPath('archivo.mime', $mime);
        }
    }

    public function test_el_servicio_respeta_la_lista_de_tipos(): void
    {
        $servicio = app(ArchivosServicio::class);
        $usuario = Usuario::factory()->create();

        try {
            $servicio->guardar($this->subido('%PDF-1.4', 'a.pdf', 'application/pdf'), $usuario, false, ArchivosServicio::TIPOS_IMAGEN);
            $this->fail('Debía rechazar el PDF.');
        } catch (ErrorApp $e) {
            $this->assertSame('TIPO_ARCHIVO_NO_PERMITIDO', $e->codigo);
            $this->assertSame('Tipo de archivo no permitido. Se aceptan: image/jpeg, image/png, image/webp.', $e->getMessage());
        }
        $this->assertNotContains('application/pdf', ArchivosServicio::TIPOS_IMAGEN);
        $this->assertContains('application/pdf', ArchivosServicio::TIPOS_PERMITIDOS);
    }

    public function test_sin_archivo_en_el_servicio(): void
    {
        $this->expectException(ErrorApp::class);
        $this->expectExceptionMessage('Falta el archivo (campo "archivo").');
        app(ArchivosServicio::class)->guardar(null, Usuario::factory()->create());
    }

    // --- tamaño ---

    public function test_acepta_4_mb(): void
    {
        $this->comoAdmin()->subir($this->subido($this->pdf(4 * 1024 * 1024), 'a.pdf', 'application/pdf'))->assertCreated();
    }

    public function test_acepta_exactamente_5_mb_y_rechaza_un_byte_mas(): void
    {
        $r = $this->comoAdmin()->subir($this->subido($this->pdf(self::MAXIMO), 'a.pdf', 'application/pdf'))
            ->assertCreated()->assertJsonPath('archivo.tamano', self::MAXIMO);
        $this->assertSame(self::MAXIMO, DB::table('archivos')->where('id', $r->json('archivo.id'))->value(DB::raw('length(datos)')));

        $this->comoAdmin()->subir($this->subido($this->pdf(self::MAXIMO + 1), 'a.pdf', 'application/pdf'))
            ->assertStatus(413)->assertJsonPath('error.codigo', 'ARCHIVO_DEMASIADO_GRANDE')
            ->assertJsonPath('error.mensaje', 'El archivo supera el máximo de 5 MB.');
        $this->assertSame(1, Archivo::count());
    }

    public function test_rechaza_mas_de_5_mb(): void
    {
        $this->comoAdmin()->subir($this->subido($this->pdf(6 * 1024 * 1024), 'a.pdf', 'application/pdf'))
            ->assertStatus(413)->assertJsonPath('error.codigo', 'ARCHIVO_DEMASIADO_GRANDE');
    }

    public function test_errores_de_subida_de_php(): void
    {
        $this->comoAdmin()->subir($this->subido('', 'a.pdf', 'application/pdf', UPLOAD_ERR_INI_SIZE))
            ->assertStatus(413)->assertJsonPath('error.codigo', 'ARCHIVO_DEMASIADO_GRANDE');
        $this->comoAdmin()->subir($this->subido('', 'a.pdf', 'application/pdf', UPLOAD_ERR_FORM_SIZE))
            ->assertStatus(413)->assertJsonPath('error.codigo', 'ARCHIVO_DEMASIADO_GRANDE');
        $this->comoAdmin()->subir($this->subido('%PDF-', 'a.pdf', 'application/pdf', UPLOAD_ERR_PARTIAL))
            ->assertStatus(400)->assertJsonPath('error.codigo', 'ARCHIVO_INVALIDO')
            ->assertJsonPath('error.mensaje', 'El archivo enviado no es válido.');
    }

    // --- nombre original ---

    public function test_nombre_original_se_corta_a_200_caracteres(): void
    {
        $nombre = str_repeat('ñ', 250).'.png';

        $r = $this->comoAdmin()->subir($this->subido(self::PNG.'x', $nombre))->assertCreated();

        $this->assertSame(str_repeat('ñ', 200), $r->json('archivo.nombreOriginal'));
    }

    public function test_nombre_con_utf8_invalido_no_causa_500(): void
    {
        $r = $this->comoAdmin()->subir($this->subido(self::PNG.'x', "foto\xff\xfe\0.png"))->assertCreated();

        $this->assertTrue(mb_check_encoding($r->json('archivo.nombreOriginal'), 'UTF-8'));
        $this->assertStringStartsWith('foto', $r->json('archivo.nombreOriginal'));
    }

    // --- modelo ---

    public function test_el_modelo_no_carga_datos_y_admite_joins(): void
    {
        $dueno = Usuario::factory()->create();
        $archivo = app(ArchivosServicio::class)->guardar($this->subido(self::PNG.'x'), $dueno);

        $this->assertArrayNotHasKey('datos', Archivo::find($archivo->id)->getAttributes());
        $unido = Archivo::join('usuarios', 'usuarios.id', '=', 'archivos.propietario_id')->first();
        $this->assertSame($archivo->id, $unido->id);
    }

    public function test_verificar_acceso(): void
    {
        $servicio = app(ArchivosServicio::class);
        $dueno = Usuario::factory()->create();
        $archivo = $servicio->guardar($this->subido(self::PNG.'x'), $dueno);

        $this->assertSame($archivo->id, $servicio->verificarAcceso($archivo->id, $dueno)->id);
        $this->assertSame($archivo->id, $servicio->verificarAcceso($archivo->id, Usuario::factory()->admin()->create())->id);
        foreach ([Usuario::factory()->create(), null] as $otro) {
            try {
                $servicio->verificarAcceso($archivo->id, $otro);
                $this->fail('Debía responder 404.');
            } catch (ErrorApp $e) {
                $this->assertSame(404, $e->estado);
            }
        }
    }
}
