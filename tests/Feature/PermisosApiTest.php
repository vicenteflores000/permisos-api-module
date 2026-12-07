<?php

namespace Tests\Feature;

use App\Models\LogSistema;
use App\Models\PermisoSaldo;
use App\Models\PermisoSolicitud;
use App\Models\PermisoTrazabilidadFirma;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PermisosApiTest extends TestCase
{
    use RefreshDatabase;

    protected string $apiKey = 'test_api_secret_key_insamu';

    protected function headers(): array
    {
        return [
            'X-API-SECRET-KEY' => $this->apiKey,
            'Accept' => 'application/json',
        ];
    }

    /**
     * Valida que la API esté protegida con la clave simétrica compartida API_SECRET_KEY.
     */
    public function test_autenticacion_requiere_clave_simetrica(): void
    {
        // 1. Sin cabecera -> 401
        $response = $this->getJson('/api/ping');
        $response->assertStatus(401);

        // 2. Con clave errónea -> 401
        $response = $this->withHeaders(['X-API-SECRET-KEY' => 'clave_incorrecta'])
            ->getJson('/api/ping');
        $response->assertStatus(401);

        // 3. Con cabecera X-API-SECRET-KEY válida -> 200
        $response = $this->withHeaders(['X-API-SECRET-KEY' => $this->apiKey])
            ->getJson('/api/ping');
        $response->assertStatus(200)
            ->assertJsonPath('status', 'online');

        // 4. Con Authorization Bearer válido -> 200
        $response = $this->withHeaders(['Authorization' => 'Bearer '.$this->apiKey])
            ->getJson('/api/ping');
        $response->assertStatus(200);
    }

    /**
     * Valida la creación de solicitud, verificación y descuento de saldo,
     * generación de trazabilidad con token de deep linking y auditoría.
     */
    public function test_creacion_solicitud_y_descuento_de_saldo(): void
    {
        // Inicializar saldo de 6 días para el año 2026
        PermisoSaldo::create([
            'insamu_user_id' => 'USR_100',
            'anio' => 2026,
            'dias_totales' => 6.0,
            'dias_usados' => 0.0,
        ]);

        $payload = [
            'insamu_user_id' => 'USR_100',
            'nombre_solicitante' => 'Juan Pérez',
            'rut_solicitante' => '12.345.678-9',
            'cargo_solicitante' => 'Analista Clínico',
            'unidad_solicitante' => 'Laboratorio Central',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-05-10',
            'fecha_fin' => '2026-05-11',
            'dias_solicitados' => 2.0,
            'insamu_visador_id' => 'VIS_JEFE_01',
            'nombre_visador' => 'Dra. María González',
            'rut_visador' => '9.876.543-2',
            'cargo_visador' => 'Jefa de Laboratorio',
            'motivo' => 'Asuntos personales familiares',
        ];

        $response = $this->withHeaders($this->headers())->postJson('/api/permisos', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.estado', 'pendiente_visatura')
            ->assertJsonPath('data.dias_solicitados', 2);

        $solicitudId = $response->json('data.id');

        // Verificar descuento en saldo
        $saldo = PermisoSaldo::where('insamu_user_id', 'usr_100')->where('anio', 2026)->first();
        $this->assertEquals(2.0, $saldo->dias_usados);
        $this->assertEquals(4.0, $saldo->dias_disponibles);

        // Verificar creación de firma inicial
        $this->assertDatabaseHas('permiso_trazabilidad_firmas', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'vis_jefe_01',
            'rol_firma' => 'Jefatura',
            'estado_firma' => 'pendiente',
            'es_subrogante' => 0,
        ]);

        $firma = PermisoTrazabilidadFirma::where('permiso_id', $solicitudId)->first();
        $this->assertNotEmpty($firma->token_correo);

        // Verificar log de auditoría
        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'CREACION_SOLICITUD',
            'entidad_id' => $solicitudId,
            'insamu_user_id' => 'usr_100',
        ]);
    }

    /**
     * Valida que no se pueda solicitar más días de los disponibles.
     */
    public function test_creacion_falla_por_saldo_insuficiente(): void
    {
        PermisoSaldo::create([
            'insamu_user_id' => 'USR_200',
            'anio' => 2026,
            'dias_totales' => 6.0,
            'dias_usados' => 5.0, // Solo queda 1 día
        ]);

        $payload = [
            'insamu_user_id' => 'USR_200',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-06-01',
            'fecha_fin' => '2026-06-02',
            'dias_solicitados' => 2.0, // Pide 2
            'insamu_visador_id' => 'VIS_01',
        ];

        $response = $this->withHeaders($this->headers())->postJson('/api/permisos', $payload);

        $response->assertStatus(422)
            ->assertJsonStructure(['errors' => ['dias_solicitados']]);
    }

    /**
     * Valida el flujo completo de Firma Electrónica Simple (FES):
     * Aprobación de Jefatura y avance a Dirección.
     */
    public function test_firma_fes_aprobacion_y_avance_de_estado(): void
    {
        PermisoSaldo::create([
            'insamu_user_id' => 'USR_300',
            'anio' => 2026,
            'dias_totales' => 6.0,
            'dias_usados' => 1.0,
        ]);

        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_300',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-07-01',
            'fecha_fin' => '2026-07-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        $tokenJefe = PermisoTrazabilidadFirma::generarToken();
        $firmaJefe = PermisoTrazabilidadFirma::create([
            'permiso_id' => $solicitud->id,
            'insamu_visador_id' => 'VIS_JEFE_02',
            'rol_firma' => 'Jefatura',
            'estado_firma' => 'pendiente',
            'es_subrogante' => false,
            'token_correo' => $tokenJefe,
        ]);

        // Jefatura confirma PIN en INSAMU -> INSAMU llama a la API
        $payload = [
            'token_correo' => $tokenJefe,
            'accion' => 'aprobar',
            'nombre_firmante' => 'Dra. María González',
            'rut_firmante' => '9.876.543-2',
            'cargo_firmante' => 'Jefa de Departamento',
            'siguiente_visador_id' => 'VIS_DIR_01',
            'siguiente_nombre_visador' => 'Dr. Carlos Director',
            'siguiente_cargo_visador' => 'Director de Hospital',
        ];

        $response = $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', $payload);

        $response->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'pendiente_direccion');

        // La firma de Jefatura quedó aprobada
        $firmaJefe->refresh();
        $this->assertEquals('aprobado', $firmaJefe->estado_firma);
        $this->assertNotNull($firmaJefe->fecha_accion);

        // Se creó la firma para Dirección en estado pendiente
        $this->assertDatabaseHas('permiso_trazabilidad_firmas', [
            'permiso_id' => $solicitud->id,
            'insamu_visador_id' => 'vis_dir_01',
            'rol_firma' => 'Dirección',
            'estado_firma' => 'pendiente',
        ]);

        // Ahora Dirección aprueba su firma
        $firmaDir = PermisoTrazabilidadFirma::where('permiso_id', $solicitud->id)
            ->where('rol_firma', 'Dirección')
            ->first();

        $payloadDir = [
            'token_correo' => $firmaDir->token_correo,
            'accion' => 'aprobar',
            'nombre_firmante' => 'Dr. Carlos Director',
            'rut_firmante' => '8.765.432-1',
            'cargo_firmante' => 'Director de Hospital',
        ];

        $responseDir = $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', $payloadDir);
        $responseDir->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'en_rrhh');
    }

    /**
     * Valida que el rechazo de la firma FES pase la solicitud a 'rechazado'
     * y restituya automáticamente los días al usuario.
     */
    public function test_firma_fes_rechazo_restituye_saldo(): void
    {
        $saldo = PermisoSaldo::create([
            'insamu_user_id' => 'USR_400',
            'anio' => 2026,
            'dias_totales' => 6.0,
            'dias_usados' => 3.0,
        ]);

        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_400',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-08-01',
            'fecha_fin' => '2026-08-03',
            'dias_solicitados' => 3.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        $token = PermisoTrazabilidadFirma::generarToken();
        PermisoTrazabilidadFirma::create([
            'permiso_id' => $solicitud->id,
            'insamu_visador_id' => 'VIS_JEFE_03',
            'rol_firma' => 'Jefatura',
            'estado_firma' => 'pendiente',
            'es_subrogante' => false,
            'token_correo' => $token,
        ]);

        $payload = [
            'token_correo' => $token,
            'accion' => 'rechazar',
            'motivo_rechazo' => 'Falta de cobertura médica en el turno solicitado',
            'nombre_firmante' => 'Dra. María González',
            'rut_firmante' => '9.876.543-2',
        ];

        $response = $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', $payload);

        $response->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'rechazado');

        // Verificar restitución de saldo
        $saldo->refresh();
        $this->assertEquals(0.0, $saldo->dias_usados);
        $this->assertEquals(6.0, $saldo->dias_disponibles);

        // Verificar auditoría
        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'FIRMA_ELECTRONICA_RECHAZADA',
            'entidad_id' => $solicitud->id,
        ]);
    }

    /**
     * Subrogancia Autogestionada:
     * Al cambiar de visador en estado pendiente, el token original debe quedar
     * inmediatamente invalidado y generarse un nuevo token para el subrogante con es_subrogante = true.
     */
    public function test_subrogancia_autogestionada_invalida_token_original(): void
    {
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_500',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-09-01',
            'fecha_fin' => '2026-09-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        $tokenOriginal = PermisoTrazabilidadFirma::generarToken();
        $firmaOriginal = PermisoTrazabilidadFirma::create([
            'permiso_id' => $solicitud->id,
            'insamu_visador_id' => 'VIS_TITULAR',
            'nombre_visador' => 'Dr. Titular Ausente',
            'cargo_visador' => 'Jefe de Servicio',
            'rol_firma' => 'Jefatura',
            'estado_firma' => 'pendiente',
            'es_subrogante' => false,
            'token_correo' => $tokenOriginal,
        ]);

        // El funcionario edita la solicitud para asignar subrogante
        $subroganciaPayload = [
            'nuevo_visador_id' => 'VIS_SUBROGANTE',
            'nuevo_nombre_visador' => 'Dra. Reemplazo Subrogante',
            'nuevo_rut_visador' => '11.222.333-4',
            'nuevo_cargo_visador' => 'Jefa de Servicio',
        ];

        $response = $this->withHeaders($this->headers())
            ->postJson("/api/permisos/{$solicitud->id}/subrogar-visador", $subroganciaPayload);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.firma_subrogante.es_subrogante', true)
            ->assertJsonPath('data.firma_subrogante.insamu_visador_id', 'vis_subrogante');

        $nuevoToken = $response->json('data.nuevo_token');
        $this->assertNotEmpty($nuevoToken);
        $this->assertNotEquals($tokenOriginal, $nuevoToken);

        // 1. El token del visador titular DEBE estar invalidado (null o estado subrogado)
        $firmaOriginal->refresh();
        $this->assertNull($firmaOriginal->token_correo);
        $this->assertEquals('subrogado', $firmaOriginal->estado_firma);

        // 2. Intentar usar el token original mediante Deep Linking DEBE fallar
        $verifyOld = $this->withHeaders($this->headers())
            ->getJson("/api/firmas/verificar-token/{$tokenOriginal}");
        $verifyOld->assertStatus(404);

        // 3. Intentar firmar con el token original DEBE fallar
        $signOld = $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'token_correo' => $tokenOriginal,
            'accion' => 'aprobar',
        ]);
        $signOld->assertStatus(422);

        // 4. Verificar el nuevo token del subrogante DEBE tener éxito
        $verifyNew = $this->withHeaders($this->headers())
            ->getJson("/api/firmas/verificar-token/{$nuevoToken}");
        $verifyNew->assertStatus(200)
            ->assertJsonPath('valido', true)
            ->assertJsonPath('data.es_subrogante', true);

        // 5. El subrogante puede firmar con su nuevo token
        $signNew = $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'token_correo' => $nuevoToken,
            'accion' => 'aprobar',
            'nombre_firmante' => 'Dra. Reemplazo Subrogante',
            'rut_firmante' => '11.222.333-4',
            'cargo_firmante' => 'Jefa de Servicio',
        ]);
        $signNew->assertStatus(200);

        // Verificar que la firma del subrogante tiene es_subrogante = true y estado aprobado
        $this->assertDatabaseHas('permiso_trazabilidad_firmas', [
            'permiso_id' => $solicitud->id,
            'insamu_visador_id' => 'vis_subrogante',
            'es_subrogante' => 1,
            'estado_firma' => 'aprobado',
        ]);
    }

    /**
     * Lógica de Anulación y Bloqueo de PDF:
     * El usuario solicita anulación -> cambia a pendiente_anulacion y BLOQUEA la descarga de PDF.
     */
    public function test_solicitud_anulacion_y_bloqueo_de_pdf(): void
    {
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_600',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-10-01',
            'fecha_fin' => '2026-10-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_EN_RRHH,
        ]);

        // Solicitar anulación
        $response = $this->withHeaders($this->headers())
            ->postJson("/api/permisos/{$solicitud->id}/solicitar-anulacion", [
                'motivo' => 'Ya no requiero el día administrativo',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.estado', 'pendiente_anulacion');

        $solicitud->refresh();
        $this->assertEquals(PermisoSolicitud::ESTADO_PENDIENTE_ANULACION, $solicitud->estado);
        $this->assertEquals(PermisoSolicitud::ESTADO_EN_RRHH, $solicitud->estado_previo_anulacion);

        // Intentar descargar el PDF DEBE ESTAR BLOQUEADO con 403 Forbidden
        $pdfResponse = $this->withHeaders($this->headers())
            ->getJson("/api/permisos/{$solicitud->id}/pdf");

        $pdfResponse->assertStatus(403)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('error', 'Descarga de PDF bloqueada: la solicitud se encuentra en estado pendiente_anulacion.');
    }

    /**
     * Anulación directa instantánea: Un documento no decretado se anula de inmediato y restituye saldo.
     */
    public function test_anulacion_directa_instantanea_sin_decreto_restituye_saldo(): void
    {
        $saldo = PermisoSaldo::create([
            'insamu_user_id' => 'USR_DIRECTO_1',
            'anio' => 2026,
            'dias_totales' => 6.0,
            'dias_usados' => 1.0,
        ]);

        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_DIRECTO_1',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-10-15',
            'fecha_fin' => '2026-10-15',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION,
        ]);

        $response = $this->withHeaders($this->headers())
            ->postJson("/api/permisos/{$solicitud->id}/anular", [
                'motivo' => 'Anulación inmediata por funcionario',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.estado', 'anulado');

        $solicitud->refresh();
        $this->assertEquals(PermisoSolicitud::ESTADO_ANULADO, $solicitud->estado);

        // El saldo debe restituirse automáticamente
        $saldo->refresh();
        $this->assertEquals(0.0, (float) $saldo->dias_usados);
        $this->assertEquals(6.0, (float) $saldo->dias_disponibles);
    }

    /**
     * Dirección firma con su propio email cuando en trazabilidad estaba como 'direccion_general'
     * y la solicitud avanza exitosamente a 'en_rrhh'.
     */
    public function test_direccion_firma_con_su_email_y_pasa_a_en_rrhh(): void
    {
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_DIR_TEST',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-10-20',
            'fecha_fin' => '2026-10-20',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION,
        ]);

        PermisoTrazabilidadFirma::create([
            'permiso_id' => $solicitud->id,
            'insamu_visador_id' => 'direccion_general',
            'nombre_visador' => 'Dirección General',
            'rol_firma' => 'Dirección',
            'estado_firma' => 'pendiente',
        ]);

        $response = $this->withHeaders($this->headers())
            ->postJson('/api/firmas/confirmar', [
                'permiso_id' => $solicitud->id,
                'insamu_visador_id' => 'director@mdonihue.cl',
                'accion' => 'aprobar',
                'nombre_firmante' => 'Dr. Director',
                'rut_firmante' => '12.345.678-9',
                'cargo_firmante' => 'Director Comunal de Salud',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'en_rrhh');

        $solicitud->refresh();
        $this->assertEquals(PermisoSolicitud::ESTADO_EN_RRHH, $solicitud->estado);
    }

    /**
     * RRHH: Aprobar anulación restituye el saldo en permisos_saldos y pasa a 'anulado'.
     */
    public function test_rrhh_aprueba_anulacion_y_restituye_saldo(): void
    {
        $saldo = PermisoSaldo::create([
            'insamu_user_id' => 'USR_700',
            'anio' => 2026,
            'dias_totales' => 6.0,
            'dias_usados' => 2.0,
        ]);

        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_700',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-10-15',
            'fecha_fin' => '2026-10-16',
            'dias_solicitados' => 2.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_ANULACION,
            'estado_previo_anulacion' => PermisoSolicitud::ESTADO_DECRETADO,
        ]);

        $response = $this->withHeaders($this->headers())
            ->postJson("/api/rrhh/permisos/{$solicitud->id}/aprobar-anulacion", [
                'insamu_rrhh_user_id' => 'RRHH_01',
                'observaciones' => 'Anulación confirmada y saldo revertido.',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.estado', 'anulado');

        $saldo->refresh();
        $this->assertEquals(0.0, $saldo->dias_usados);
        $this->assertEquals(6.0, $saldo->dias_disponibles);

        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'APROBACION_ANULACION',
            'entidad_id' => $solicitud->id,
        ]);
    }

    /**
     * RRHH: Rechazar anulación (si ya fue decretado en otra plataforma externa) restaura el estado previo.
     */
    public function test_rrhh_rechaza_anulacion_restaura_estado(): void
    {
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_800',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_ANULACION,
            'estado_previo_anulacion' => PermisoSolicitud::ESTADO_DECRETADO,
        ]);

        $response = $this->withHeaders($this->headers())
            ->postJson("/api/rrhh/permisos/{$solicitud->id}/rechazar-anulacion", [
                'insamu_rrhh_user_id' => 'RRHH_01',
                'motivo' => 'Ya fue decretado en plataforma externa SIRH',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.estado', 'decretado');

        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'RECHAZO_ANULACION',
            'entidad_id' => $solicitud->id,
        ]);
    }

    /**
     * Generación de PDF:
     * Genera PDF inalterable e incluye la estampilla visual con la glosa requerida:
     * "Documento firmado electrónicamente mediante autenticación de PIN en INSAMU por [Nombre], RUT [RUT] con fecha [DD/MM/AAAA] a las [HH:MM]."
     * Y si el visador era subrogante, debe decir explícitamente "[Cargo] Subrogante".
     */
    public function test_generacion_pdf_con_estampilla_y_glosa_exacta(): void
    {
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_900',
            'nombre_solicitante' => 'Pedro Pascal',
            'rut_solicitante' => '15.987.654-3',
            'cargo_solicitante' => 'Médico Cirujano',
            'unidad_solicitante' => 'Urgencias',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-12-01',
            'fecha_fin' => '2026-12-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_DECRETADO,
            'decreto_numero' => 'DEC-2026-445',
            'fecha_decreto' => '2026-12-01',
        ]);

        // Firma 1: Jefatura (no subrogante)
        PermisoTrazabilidadFirma::create([
            'permiso_id' => $solicitud->id,
            'insamu_visador_id' => 'VIS_JEFE_99',
            'nombre_visador' => 'Dra. Andrea Jefa',
            'rut_visador' => '10.111.222-3',
            'cargo_visador' => 'Jefa de Urgencias',
            'rol_firma' => 'Jefatura',
            'estado_firma' => 'aprobado',
            'es_subrogante' => false,
            'fecha_accion' => '2026-12-01 10:15:00',
        ]);

        // Firma 2: Dirección (SUBROGANTE)
        PermisoTrazabilidadFirma::create([
            'permiso_id' => $solicitud->id,
            'insamu_visador_id' => 'VIS_DIR_SUB',
            'nombre_visador' => 'Dr. Roberto Subrogante',
            'rut_visador' => '12.333.444-5',
            'cargo_visador' => 'Director de Hospital',
            'rol_firma' => 'Dirección',
            'estado_firma' => 'aprobado',
            'es_subrogante' => true,
            'fecha_accion' => '2026-12-01 11:30:00',
        ]);

        // 1. Validar descarga del PDF vía endpoint
        $response = $this->withHeaders($this->headers())
            ->get("/api/permisos/{$solicitud->id}/pdf");

        $response->assertStatus(200);
        $this->assertEquals('application/pdf', $response->headers->get('content-type'));

        // 2. Renderizar la vista Blade directamente y comprobar el texto y glosa exacta
        $solicitud->load(['firmasAprobadas']);
        $html = view('pdf.permiso', ['solicitud' => $solicitud])->render();

        // Verificar glosa para firma 1
        $glosaEsperada1 = 'Documento firmado electrónicamente mediante autenticación de PIN en INSAMU por Dra. Andrea Jefa, RUT 10.111.222-3 con fecha 01/12/2026 a las 10:15.';
        $this->assertStringContainsString($glosaEsperada1, $html);
        $this->assertStringContainsString('Jefa de Urgencias', $html);

        // Verificar glosa para firma 2 (Subrogante)
        $glosaEsperada2 = 'Documento firmado electrónicamente mediante autenticación de PIN en INSAMU por Dr. Roberto Subrogante, RUT 12.333.444-5 con fecha 01/12/2026 a las 11:30.';
        $this->assertStringContainsString($glosaEsperada2, $html);

        // Verificar que diga explícitamente "[Cargo] Subrogante"
        $this->assertStringContainsString('Director de Hospital Subrogante', $html);

        // Verificar que incluya el Código QR y la sección de validación de autenticidad
        $this->assertStringContainsString('Validación de Autenticidad (Código QR)', $html);
        $this->assertTrue(str_contains($html, 'data:image/png;base64,') || str_contains($html, 'data:image/svg+xml;base64,'));
        $this->assertStringContainsString('/permisos/validar/', $html);

        // Verificar que se haya registrado el log de descarga
        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'DESCARGA_PDF',
            'entidad_id' => $solicitud->id,
        ]);
    }

    /**
     * Valida el listado y filtrado de permisos.
     */
    public function test_listado_y_filtrado_de_permisos(): void
    {
        PermisoSolicitud::create([
            'insamu_user_id' => 'USR_FILTER_1',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-03-01',
            'fecha_fin' => '2026-03-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        PermisoSolicitud::create([
            'insamu_user_id' => 'USR_FILTER_2',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-04-01',
            'fecha_fin' => '2026-04-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_DECRETADO,
        ]);

        // Filtrar por usuario
        $resUser = $this->withHeaders($this->headers())
            ->getJson('/api/permisos?insamu_user_id=USR_FILTER_1');
        $resUser->assertStatus(200)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.insamu_user_id', 'usr_filter_1');

        // Filtrar por estado
        $resEstado = $this->withHeaders($this->headers())
            ->getJson('/api/permisos?estado=decretado');
        $resEstado->assertStatus(200)
            ->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.estado', 'decretado');
    }

    /**
     * Valida la gestión de saldos y decreto por parte de RRHH.
     */
    public function test_saldos_y_decreto_rrhh(): void
    {
        // 1. Configurar saldo inicial
        $saldoRes = $this->withHeaders($this->headers())->postJson('/api/saldos', [
            'insamu_user_id' => 'USR_DECRETO',
            'anio' => 2026,
            'dias_totales' => 6.0,
        ]);
        $saldoRes->assertStatus(200)
            ->assertJsonPath('data.dias_totales', 6);

        // 2. Consultar saldo
        $queryRes = $this->withHeaders($this->headers())
            ->getJson('/api/saldos/USR_DECRETO?anio=2026');
        $queryRes->assertStatus(200)
            ->assertJsonPath('data.0.dias_disponibles', 6);

        // 3. Crear solicitud
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_DECRETO',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-05-01',
            'fecha_fin' => '2026-05-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_EN_RRHH,
        ]);

        // 4. Decretar solicitud por RRHH
        $decretoRes = $this->withHeaders($this->headers())
            ->postJson("/api/rrhh/permisos/{$solicitud->id}/decretar", [
                'decreto_numero' => 'DEC-EXENTO-999',
                'fecha_decreto' => '2026-05-02',
                'insamu_user_id' => 'RRHH_OFFICER',
            ]);
        $decretoRes->assertStatus(200)
            ->assertJsonPath('data.estado', 'decretado')
            ->assertJsonPath('data.decreto_numero', 'DEC-EXENTO-999');

        // 5. Consultar logs de auditoría
        $logsRes = $this->withHeaders($this->headers())
            ->getJson("/api/logs?entidad_id={$solicitud->id}");
        $logsRes->assertStatus(200)
            ->assertJsonPath('status', 'success');
    }

    /**
     * Valida la inicialización individual de saldos por RRHH (Feriado Legal y opcional Compensación).
     */
    public function test_rrhh_inicializacion_individual_de_saldos(): void
    {
        $payload = [
            'insamu_user_id' => 'USR_RRHH_INDIV',
            'anio' => 2026,
            'dias_feriado_legal' => 20.0,
            'horas_compensacion' => 8.5,
            'insamu_rrhh_user_id' => 'RRHH_OFFICER_01',
        ];

        $response = $this->withHeaders($this->headers())
            ->postJson('/api/rrhh/saldos/inicializar', $payload);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseHas('permisos_saldos', [
            'insamu_user_id' => 'usr_rrhh_indiv',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_FERIADO_LEGAL,
            'dias_totales' => 20.0,
            'unidad' => PermisoSaldo::UNIDAD_DIAS,
        ]);

        $this->assertDatabaseHas('permisos_saldos', [
            'insamu_user_id' => 'usr_rrhh_indiv',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_COMPENSACION_TIEMPO,
            'dias_totales' => 8.5,
            'unidad' => PermisoSaldo::UNIDAD_HORAS,
        ]);

        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'INICIALIZACION_SALDOS_INDIVIDUAL',
            'insamu_user_id' => 'RRHH_OFFICER_01',
        ]);
    }

    /**
     * Valida la carga masiva de saldos por RRHH vía JSON y archivo CSV.
     */
    public function test_rrhh_carga_masiva_via_json_y_csv(): void
    {
        // 1. Carga masiva mediante JSON
        $payloadJson = [
            'insamu_rrhh_user_id' => 'RRHH_BULK',
            'saldos' => [
                [
                    'insamu_user_id' => 'USR_MASS_1',
                    'anio' => 2026,
                    'dias_feriado_legal' => 15.0,
                    'horas_compensacion' => 4.0,
                ],
                [
                    'insamu_user_id' => 'USR_MASS_2',
                    'anio' => 2026,
                    'dias_feriado_legal' => 25.0,
                    'horas_compensacion' => 0.0,
                ],
            ],
        ];

        $resJson = $this->withHeaders($this->headers())
            ->postJson('/api/rrhh/saldos/carga-masiva', $payloadJson);

        $resJson->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('resumen.total_procesados', 2);

        $this->assertDatabaseHas('permisos_saldos', [
            'insamu_user_id' => 'usr_mass_1',
            'tipo_permiso' => PermisoSaldo::TIPO_FERIADO_LEGAL,
            'dias_totales' => 15.0,
        ]);
        $this->assertDatabaseHas('permisos_saldos', [
            'insamu_user_id' => 'usr_mass_2',
            'tipo_permiso' => PermisoSaldo::TIPO_FERIADO_LEGAL,
            'dias_totales' => 25.0,
        ]);

        // 2. Carga masiva mediante archivo CSV
        $csvContent = "insamu_user_id,anio,dias_feriado_legal,horas_compensacion\n"
                    ."CSV_USER_A,2026,15.0,2.5\n"
                    ."CSV_USER_B,2026,20.0,6.0\n";

        $csvFile = UploadedFile::fake()->createWithContent('planilla_saldos.csv', $csvContent);

        $resCsv = $this->withHeaders($this->headers())
            ->post('/api/rrhh/saldos/carga-masiva', [
                'archivo_csv' => $csvFile,
                'anio_defecto' => 2026,
                'insamu_rrhh_user_id' => 'RRHH_CSV_ADMIN',
            ]);

        $resCsv->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('resumen.total_procesados', 2);

        $this->assertDatabaseHas('permisos_saldos', [
            'insamu_user_id' => 'csv_user_a',
            'tipo_permiso' => PermisoSaldo::TIPO_FERIADO_LEGAL,
            'dias_totales' => 15.0,
        ]);
        $this->assertDatabaseHas('permisos_saldos', [
            'insamu_user_id' => 'csv_user_b',
            'tipo_permiso' => PermisoSaldo::TIPO_COMPENSACION_TIEMPO,
            'dias_totales' => 6.0,
        ]);
    }

    /**
     * Valida la inyección mensual transaccional de compensación de tiempo (acumulativo).
     */
    public function test_rrhh_inyectar_compensacion_transaccional(): void
    {
        $payload1 = [
            'insamu_user_id' => 'USR_COMP_EXTRA',
            'anio' => 2026,
            'horas' => 5.5,
            'motivo' => 'Turno de noche sábado',
            'insamu_rrhh_user_id' => 'RRHH_JEFE_TURNO',
        ];

        $res1 = $this->withHeaders($this->headers())
            ->postJson('/api/rrhh/saldos/inyectar-compensacion', $payload1);

        $res1->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.dias_totales', 5.5);

        // Segunda inyección mensual debe sumarse transaccionalmente sin sobrescribir
        $payload2 = [
            'insamu_user_id' => 'USR_COMP_EXTRA',
            'anio' => 2026,
            'horas' => 3.0,
            'motivo' => 'Turno de refuerzo festivo',
            'insamu_rrhh_user_id' => 'RRHH_JEFE_TURNO',
        ];

        $res2 = $this->withHeaders($this->headers())
            ->postJson('/api/rrhh/saldos/inyectar-compensacion', $payload2);

        $res2->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.dias_totales', 8.5)
            ->assertJsonPath('data.dias_disponibles', 8.5);

        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'INYECCION_COMPENSACION_RRHH',
            'insamu_user_id' => 'RRHH_JEFE_TURNO',
        ]);
    }

    /**
     * Valida el bloqueo preventivo y la validación estricta de cupo sin valores fijos.
     */
    public function test_bloqueo_preventivo_y_validacion_estricta_de_cupo(): void
    {
        // 1. Consultar estado sin haber inicializado el saldo
        $verificarRes = $this->withHeaders($this->headers())
            ->getJson('/api/saldos/USR_BLOQUEO/verificar?anio=2026&tipo_permiso=feriado_legal');

        $verificarRes->assertStatus(200)
            ->assertJsonPath('data.configurado', false)
            ->assertJsonPath('data.bloqueo_preventivo', true)
            ->assertJsonPath('data.mensaje', 'Saldo anual no configurado. Por favor, regularice su situación con Recursos Humanos antes de solicitar este permiso.');

        // 2. Intentar solicitar permiso sin tener saldo configurado debe ser bloqueado con 422
        $solicitudPayload = [
            'insamu_user_id' => 'USR_BLOQUEO',
            'tipo_permiso' => 'Feriado Legal',
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-05',
            'dias_solicitados' => 5.0,
            'insamu_visador_id' => 'VIS_01',
        ];

        $crearRes = $this->withHeaders($this->headers())
            ->postJson('/api/permisos', $solicitudPayload);

        $crearRes->assertStatus(422)
            ->assertJsonPath('errors.saldo.0', 'Saldo anual no configurado. Por favor, regularice su situación con Recursos Humanos antes de solicitar este permiso.');

        // 3. Inicializar saldo por RRHH y comprobar que el bloqueo preventivo se desactiva
        $this->withHeaders($this->headers())
            ->postJson('/api/rrhh/saldos/inicializar', [
                'insamu_user_id' => 'USR_BLOQUEO',
                'anio' => 2026,
                'dias_feriado_legal' => 15.0,
            ]);

        $verificarPostRes = $this->withHeaders($this->headers())
            ->getJson('/api/saldos/USR_BLOQUEO/verificar?anio=2026&tipo_permiso=feriado_legal');

        $verificarPostRes->assertStatus(200)
            ->assertJsonPath('data.configurado', true)
            ->assertJsonPath('data.bloqueo_preventivo', false)
            ->assertJsonPath('data.mensaje', null);
        $this->assertEquals(15.0, $verificarPostRes->json('data.cantidad_disponible'));

        // 4. Ahora sí permite crear la solicitud y descuenta el saldo
        $crearExitoRes = $this->withHeaders($this->headers())
            ->postJson('/api/permisos', $solicitudPayload);

        $crearExitoRes->assertStatus(201);
        $this->assertEquals(10.0, PermisoSaldo::where('insamu_user_id', 'usr_bloqueo')->where('anio', 2026)->where('tipo_permiso', PermisoSaldo::TIPO_FERIADO_LEGAL)->first()->cantidad_disponible);
    }

    /**
     * Valida el Cron Job de asignación anual de días administrativos (yearlyOn(1, 1, '00:00'))
     * y el vencimiento estricto al 31 de diciembre sin acumulación ni traspaso.
     */
    public function test_cron_asignar_administrativos_anuales_y_vencimiento_estricto(): void
    {
        // 1. Verificar configuración del Task Scheduler: yearlyOn(1, 1, '00:00') -> '0 0 1 1 *'
        $schedule = app(Schedule::class);
        $eventos = collect($schedule->events());
        $eventoCron = $eventos->first(fn ($e) => str_contains($e->command, 'permisos:asignar-administrativos-anuales'));

        $this->assertNotNull($eventoCron, 'El comando permisos:asignar-administrativos-anuales debe estar programado en el Scheduler');
        $this->assertEquals('0 0 1 1 *', $eventoCron->expression);

        // 2. Simular funcionarios activos en el sistema
        PermisoSaldo::create([
            'insamu_user_id' => 'DOC_ACTIVO_1',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_FERIADO_LEGAL,
            'dias_totales' => 15.0,
        ]);
        PermisoSaldo::create([
            'insamu_user_id' => 'DOC_ACTIVO_2',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'dias_totales' => 6.0,
            'dias_usados' => 2.0, // le sobraron 4 días en 2026
        ]);

        // 3. Ejecutar comando de asignación anual automática para el año 2027
        $exitCode = Artisan::call('permisos:asignar-administrativos-anuales', [
            '--anio' => 2027,
        ]);
        $this->assertEquals(0, $exitCode);

        // 4. Verificar que se crearon registros de saldo para 2027 con exactamente 6 días totales y 0 usados
        $saldo2027User1 = PermisoSaldo::where('insamu_user_id', 'doc_activo_1')
            ->where('anio', 2027)
            ->where('tipo_permiso', PermisoSaldo::TIPO_ADMINISTRATIVO)
            ->first();

        $this->assertNotNull($saldo2027User1);
        $this->assertEquals(6.0, $saldo2027User1->dias_totales);
        $this->assertEquals(0.0, $saldo2027User1->dias_usados);
        $this->assertEquals(6.0, $saldo2027User1->dias_disponibles);

        // 5. Vencimiento estricto: Los 4 días sobrantes de 2026 de DOC_ACTIVO_2 NO se traspasan ni se suman a 2027
        $saldo2027User2 = PermisoSaldo::where('insamu_user_id', 'doc_activo_2')
            ->where('anio', 2027)
            ->where('tipo_permiso', PermisoSaldo::TIPO_ADMINISTRATIVO)
            ->first();

        $this->assertNotNull($saldo2027User2);
        $this->assertEquals(6.0, $saldo2027User2->dias_totales, 'Los días del año anterior no se suman a los 6 nuevos');
        $this->assertEquals(0.0, $saldo2027User2->dias_usados);

        // 6. Auditoría generada por el Cron Job
        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'ASIGNACION_AUTOMATICA_ADMINISTRATIVOS_ANUAL',
            'insamu_user_id' => 'SISTEMA_CRON',
        ]);

        // 7. Vencimiento estricto en solicitudes: Intentar solicitar permiso administrativo para un año concluido falla
        $resVencido = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => 'DOC_ACTIVO_2',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2025-11-10',
            'fecha_fin' => '2025-11-10',
            'dias_solicitados' => 1.0,
            'insamu_visador_id' => 'VIS_01',
        ]);

        $resVencido->assertStatus(422)
            ->assertJsonPath('errors.fecha_inicio.0', 'El saldo de días administrativos del año 2025 caducó el 31 de diciembre de dicho año. Los días no utilizados no se traspasan ni pueden ser solicitados.');
    }

    /**
     * Cálculo Simple de Fechas: Se descarta la integración de calendarios de feriados nacionales.
     * La API confía plenamente en la cantidad enviada por el frontend (dias_solicitados)
     * y los descuenta linealmente del saldo del funcionario.
     */
    public function test_calculo_simple_de_fechas_descuento_lineal(): void
    {
        PermisoSaldo::create([
            'insamu_user_id' => 'USR_CALC_FECHAS',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'dias_totales' => 6.0,
            'dias_usados' => 0.0,
        ]);

        // Solicita 3 días en un rango que abarca fin de semana; la API no altera los días solicitados
        $payload = [
            'insamu_user_id' => 'USR_CALC_FECHAS',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-05-15',
            'fecha_fin' => '2026-05-18',
            'dias_solicitados' => 3.0,
            'insamu_visador_id' => 'VIS_01',
        ];

        $response = $this->withHeaders($this->headers())->postJson('/api/permisos', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.dias_solicitados', 3);

        $saldo = PermisoSaldo::where('insamu_user_id', 'usr_calc_fechas')->where('anio', 2026)->first();
        $this->assertEquals(3.0, $saldo->dias_usados);
        $this->assertEquals(3.0, $saldo->dias_disponibles);
    }

    /**
     * Validación Condicional de Adjuntos:
     * El campo 'archivo' es required si tipo_permiso es:
     * fallecimiento_familiar, nacimiento_hijo o capacitacion_autogestionada.
     * Para otros tipos (como administrativo o feriado legal) es nullable.
     */
    public function test_validacion_condicional_de_adjuntos_obligatorios(): void
    {
        // 1. Fallecimiento familiar sin archivo -> 422 con error en 'archivo'
        $resFallecimiento = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => 'USR_ADJUNTO_TEST',
            'tipo_permiso' => 'fallecimiento_familiar',
            'fecha_inicio' => '2026-06-10',
            'fecha_fin' => '2026-06-12',
            'dias_solicitados' => 3.0,
            'insamu_visador_id' => 'VIS_01',
        ]);
        $resFallecimiento->assertStatus(422)
            ->assertJsonPath('errors.archivo.0', 'El archivo adjunto es obligatorio para solicitudes de tipo fallecimiento familiar, nacimiento de hijo o capacitación autogestionada.');

        // 2. Nacimiento de hijo sin archivo -> 422
        $resNacimiento = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => 'USR_ADJUNTO_TEST',
            'tipo_permiso' => 'nacimiento_hijo',
            'fecha_inicio' => '2026-06-10',
            'fecha_fin' => '2026-06-15',
            'dias_solicitados' => 5.0,
            'insamu_visador_id' => 'VIS_01',
        ]);
        $resNacimiento->assertStatus(422)
            ->assertJsonPath('errors.archivo.0', 'El archivo adjunto es obligatorio para solicitudes de tipo fallecimiento familiar, nacimiento de hijo o capacitación autogestionada.');

        // 3. Capacitación autogestionada sin archivo -> 422
        $resCapacitacion = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => 'USR_ADJUNTO_TEST',
            'tipo_permiso' => 'capacitacion_autogestionada',
            'fecha_inicio' => '2026-07-01',
            'fecha_fin' => '2026-07-02',
            'dias_solicitados' => 2.0,
            'insamu_visador_id' => 'VIS_01',
        ]);
        $resCapacitacion->assertStatus(422)
            ->assertJsonPath('errors.archivo.0', 'El archivo adjunto es obligatorio para solicitudes de tipo fallecimiento familiar, nacimiento de hijo o capacitación autogestionada.');

        // 4. Permiso Administrativo sin archivo -> Pasa validación sin error (nullable)
        PermisoSaldo::create([
            'insamu_user_id' => 'USR_ADJUNTO_TEST',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'dias_totales' => 6.0,
            'dias_usados' => 0.0,
        ]);

        $resAdmin = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => 'USR_ADJUNTO_TEST',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-08-01',
            'fecha_fin' => '2026-08-01',
            'dias_solicitados' => 1.0,
            'insamu_visador_id' => 'VIS_01',
        ]);
        $resAdmin->assertStatus(201);
    }

    /**
     * Endpoint de Archivos (Storage):
     * Recepción, renombrado seguro (UUID) para evitar path traversal, almacenamiento y descarga.
     */
    public function test_almacenamiento_seguro_y_endpoint_archivos_adjuntos(): void
    {
        $disco = config('filesystems.default', 'local');
        Storage::fake($disco);

        // 1. Crear permiso obligatorio con archivo adjunto (fallecimiento_familiar con certificado de defunción)
        $archivoCertificado = UploadedFile::fake()->create('certificado_defuncion_peligroso_../evil.pdf', 150, 'application/pdf');

        $response = $this->withHeaders($this->headers())->post('/api/permisos', [
            'insamu_user_id' => 'USR_STORAGE_TEST',
            'tipo_permiso' => 'fallecimiento_familiar',
            'fecha_inicio' => '2026-09-01',
            'fecha_fin' => '2026-09-03',
            'dias_solicitados' => 3.0,
            'insamu_visador_id' => 'VIS_JEFE_01',
            'archivo' => $archivoCertificado,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success');

        $solicitudId = $response->json('data.id');
        $solicitud = PermisoSolicitud::findOrFail($solicitudId);

        // Verificar que archivo_adjunto_url existe y NO contiene el nombre malicioso del cliente
        $this->assertNotNull($solicitud->archivo_adjunto_url);
        $this->assertStringNotContainsString('evil.pdf', $solicitud->archivo_adjunto_url);
        $this->assertStringStartsWith('adjuntos_permisos/', $solicitud->archivo_adjunto_url);
        $this->assertStringContainsString('adjunto_', $solicitud->archivo_adjunto_url);

        // Verificar existencia física en el disco seguro
        Storage::disk($disco)->assertExists($solicitud->archivo_adjunto_url);

        // 2. Descargar archivo adjunto mediante endpoint GET /api/permisos/{id}/adjunto
        $resDescarga = $this->withHeaders($this->headers())
            ->get("/api/permisos/{$solicitud->id}/adjunto");

        $resDescarga->assertStatus(200);
        $this->assertStringContainsString('pdf', $resDescarga->headers->get('content-type'));

        // 3. Subir / actualizar archivo adjunto mediante endpoint dedicado POST /api/permisos/{id}/adjunto
        $nuevoArchivo = UploadedFile::fake()->image('constancia_adicional.png');
        $resSubida = $this->withHeaders($this->headers())
            ->post("/api/permisos/{$solicitud->id}/adjunto", [
                'archivo' => $nuevoArchivo,
            ]);

        $resSubida->assertStatus(200)
            ->assertJsonPath('status', 'success');

        $solicitud->refresh();
        $this->assertStringEndsWith('.png', $solicitud->archivo_adjunto_url);
        Storage::disk($disco)->assertExists($solicitud->archivo_adjunto_url);

        // 4. Intentar descargar adjunto de una solicitud que no tiene archivo
        $solicitudSinAdjunto = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_SIN_ADJUNTO',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-10-01',
            'fecha_fin' => '2026-10-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        $res404 = $this->withHeaders($this->headers())
            ->getJson("/api/permisos/{$solicitudSinAdjunto->id}/adjunto");
        $res404->assertStatus(404)
            ->assertJsonPath('message', 'La solicitud no cuenta con un archivo adjunto.');
    }

    /**
     * Valida que una solicitud creada solo con Dirección como visador
     * inicia en pendiente_direccion y al firmar pasa directamente a en_rrhh.
     */
    public function test_solicitud_solo_con_direccion_inicia_pendiente_direccion_y_pasa_directo_a_rrhh(): void
    {
        PermisoSaldo::create([
            'insamu_user_id' => 'USR_DIRECTO_DIR',
            'anio' => 2026,
            'dias_totales' => 6.0,
            'dias_usados' => 0.0,
        ]);

        $payload = [
            'insamu_user_id' => 'USR_DIRECTO_DIR',
            'nombre_solicitante' => 'Carlos Funcionario',
            'rut_solicitante' => '11.222.333-4',
            'cargo_solicitante' => 'TENS',
            'unidad_solicitante' => 'CESFAM Doñihue',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-11-01',
            'dias_solicitados' => 1.0,
            'insamu_visador_id' => 'director@salud.cl',
            'nombre_visador' => 'Dr. Director',
            'rut_visador' => '7.888.999-0',
            'cargo_visador' => 'Director/a CESFAM',
            'rol_firma' => 'Dirección',
            'motivo' => 'Trámite personal',
        ];

        $response = $this->withHeaders($this->headers())->postJson('/api/permisos', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.estado', 'pendiente_direccion');

        $solicitudId = $response->json('data.id');
        $solicitud = PermisoSolicitud::findOrFail($solicitudId);
        $this->assertEquals(PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION, $solicitud->estado);

        // Director firma la solicitud
        $firma = $solicitud->firmas()->where('estado_firma', 'pendiente')->first();
        $this->assertNotNull($firma);
        $this->assertEquals('Dirección', $firma->rol_firma);

        $resFirma = $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'token_correo' => $firma->token_correo,
            'accion' => 'aprobar',
            'nombre_firmante' => 'Dr. Director',
            'rut_firmante' => '7.888.999-0',
            'cargo_firmante' => 'Director CESFAM',
            'observaciones' => 'Aprobado sin reparos',
        ]);

        $resFirma->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.nuevo_estado', 'en_rrhh');

        $solicitud->refresh();
        $this->assertEquals(PermisoSolicitud::ESTADO_EN_RRHH, $solicitud->estado);

        // Verificar que no se generó una segunda firma pendiente para direccion_general
        $firmasPendientes = $solicitud->firmas()->where('estado_firma', 'pendiente')->count();
        $this->assertEquals(0, $firmasPendientes);
    }

    /**
     * Valida que el circuito de múltiples visadores (Adicional -> CESFAM -> DESAM)
     * no se salte etapas cuando firma el Director CESFAM y conserve jornada, horario y motivo original.
     */
    public function test_circuito_multiple_visadores_no_salta_etapas_y_persiste_metadatos(): void
    {
        $payload = [
            'insamu_user_id' => 'func.circuito@salud.cl',
            'nombre_solicitante' => 'María Circuito',
            'rut_solicitante' => '15.444.555-6',
            'cargo_solicitante' => 'Enfermera',
            'unidad_solicitante' => 'CESFAM Doñihue',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-10',
            'fecha_fin' => '2026-11-10',
            'dias_solicitados' => 0.5,
            'jornada' => 'Tarde',
            'insamu_visador_id' => 'jefe.some@salud.cl',
            'nombre_visador' => 'Jefe SOME',
            'cargo_visador' => 'Jefe Unidad',
            'rol_firma' => 'visador_adicional',
            'motivo' => 'Consulta médica especialista en la tarde',
            'visadores' => [
                [
                    'rol' => 'visador_adicional',
                    'rol_label' => 'Visador Adicional',
                    'email' => 'jefe.some@salud.cl',
                    'nombre' => 'Jefe SOME',
                    'rut' => '10.111.222-3',
                    'cargo' => 'Jefe Unidad',
                    'es_subrogante' => false,
                ],
                [
                    'rol' => 'direccion_cesfam',
                    'rol_label' => 'Dirección CESFAM',
                    'email' => 'director.cesfam@salud.cl',
                    'nombre' => 'Directora CESFAM',
                    'rut' => '12.222.333-4',
                    'cargo' => 'Director/a CESFAM',
                    'es_subrogante' => false,
                ],
                [
                    'rol' => 'direccion_desam',
                    'rol_label' => 'Dirección DESAM',
                    'email' => 'director.desam@salud.cl',
                    'nombre' => 'Director DESAM',
                    'rut' => '13.333.444-5',
                    'cargo' => 'Director/a DESAM',
                    'es_subrogante' => false,
                ],
            ],
        ];

        $res = $this->withHeaders($this->headers())->postJson('/api/permisos', $payload);
        $res->assertStatus(201)
            ->assertJsonPath('data.jornada', 'Tarde')
            ->assertJsonPath('data.estado', 'pendiente_visatura');

        $solicitudId = $res->json('data.id');
        $solicitud = PermisoSolicitud::with('firmas')->findOrFail($solicitudId);
        $this->assertCount(3, $solicitud->firmas);
        $this->assertCount(3, $solicitud->visadores);

        // Paso 1: Firma Visador Adicional
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'jefe.some@salud.cl',
            'accion' => 'aprobar',
            'observaciones' => 'Visado por jefatura directa',
        ])->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'pendiente_visatura');

        // Paso 2: Firma Dirección CESFAM (NO debe saltar a en_rrhh porque falta Dirección DESAM)
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'director.cesfam@salud.cl',
            'accion' => 'aprobar',
            'observaciones' => 'Visado por dirección CESFAM',
        ])->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'pendiente_direccion');

        // Subrogar el 3er paso pendiente (Dirección DESAM) antes de la firma final
        $this->withHeaders($this->headers())->putJson("/api/permisos/{$solicitudId}", [
            'nuevo_visador_id' => 'subrogante.desam@salud.cl',
            'nuevo_nombre_visador' => 'Subrogante DESAM',
            'nuevo_rut_visador' => '14.555.666-7',
            'nuevo_cargo_visador' => 'Director/a DESAM (S)',
            'es_subrogante' => true,
            'target_rol' => 'direccion_desam',
        ])->assertStatus(200);

        $solicitud->refresh();
        $this->assertEquals('subrogante.desam@salud.cl', $solicitud->visadores[2]['email']);
        $this->assertTrue($solicitud->visadores[2]['es_subrogante']);

        // Paso 3: Firma Subrogante DESAM -> Ahora sí pasa a en_rrhh
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'subrogante.desam@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'en_rrhh');

        // Anulación directa no debe sobrescribir el motivo original del permiso
        $this->withHeaders($this->headers())->postJson("/api/permisos/{$solicitudId}/anular-directo", [
            'insamu_user_id' => 'func.circuito@salud.cl',
            'anulado_por' => 'María Circuito',
            'motivo' => 'Se suspendió la hora médica',
        ])->assertStatus(200)
            ->assertJsonPath('data.estado', 'anulado')
            ->assertJsonPath('data.motivo', 'Consulta médica especialista en la tarde')
            ->assertJsonPath('data.motivo_anulacion', 'Se suspendió la hora médica');
    }

    /**
     * Valida los topes de 30 días mensuales y 90 días anuales para Permiso Sin Goce de Remuneraciones.
     */
    public function test_topes_permiso_sin_goce_mensual_y_anual(): void
    {
        $verifInicial = $this->withHeaders($this->headers())
            ->getJson('/api/saldos/func.singoce@salud.cl/verificar?anio=2026&mes=11&tipo_permiso=sin_goce');

        $verifInicial->assertStatus(200)
            ->assertJsonPath('data.dias_mes_disponibles', 30)
            ->assertJsonPath('data.dias_anio_disponibles', 90);

        // Solicitar 31 días en un mismo mes debe ser rechazado con 422
        $resExcesoMes = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => 'func.singoce@salud.cl',
            'tipo_permiso' => 'Permiso Sin Goce de Remuneraciones',
            'fecha_inicio' => '2026-11-01',
            'fecha_fin' => '2026-12-01',
            'dias_solicitados' => 31.0,
            'insamu_visador_id' => 'director@salud.cl',
            'motivo' => 'Viaje personal',
        ]);

        $resExcesoMes->assertStatus(422);
    }

    /**
     * Valida que dentro del Paso 1 (visadores directos) puedan firmar en cualquier orden,
     * pero Dirección CESFAM (Paso 2) y Dirección DESAM (Paso 3) no puedan firmar antes de su etapa,
     * ni el propio solicitante pueda auto-visar o auto-subrogarse.
     */
    public function test_etapas_jerarquicas_permiten_visadores_paso_1_en_cualquier_orden_y_bloquean_adelanto_de_direccion(): void
    {
        $payload = [
            'insamu_user_id' => 'solicitante.etapas@salud.cl',
            'nombre_solicitante' => 'Funcionario Etapas',
            'rut_solicitante' => '18.111.222-3',
            'cargo_solicitante' => 'Kinesiólogo',
            'unidad_solicitante' => 'CESFAM Lo Miranda',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-15',
            'fecha_fin' => '2026-11-15',
            'dias_solicitados' => 1.0,
            'insamu_visador_id' => 'visador1@salud.cl',
            'rol_firma' => 'visador',
            'motivo' => 'Trámite personal',
            'visadores' => [
                [
                    'rol' => 'visador',
                    'rol_label' => 'Visador 1',
                    'email' => 'visador1@salud.cl',
                    'nombre' => 'Jefe Directo 1',
                    'rut' => '11.111.111-1',
                    'cargo' => 'Jefe Programa',
                ],
                [
                    'rol' => 'visador_adicional',
                    'rol_label' => 'Visador 2',
                    'email' => 'visador2@salud.cl',
                    'nombre' => 'Jefe Directo 2',
                    'rut' => '12.222.222-2',
                    'cargo' => 'Coordinador Sector',
                ],
                [
                    'rol' => 'direccion_cesfam',
                    'rol_label' => 'Dirección CESFAM',
                    'email' => 'dir.cesfam@salud.cl',
                    'nombre' => 'Director CESFAM',
                    'rut' => '13.333.333-3',
                    'cargo' => 'Director CESFAM',
                ],
                [
                    'rol' => 'direccion_desam',
                    'rol_label' => 'Dirección DESAM',
                    'email' => 'dir.desam@salud.cl',
                    'nombre' => 'Director DESAM',
                    'rut' => '14.444.444-4',
                    'cargo' => 'Director DESAM',
                ],
            ],
        ];

        $res = $this->withHeaders($this->headers())->postJson('/api/permisos', $payload);
        $res->assertStatus(201);
        $solicitudId = $res->json('data.id');

        // 1. Dirección CESFAM (Etapa 2) intenta firmar antes de que firmen los visadores de Etapa 1 -> Bloqueado (422)
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'dir.cesfam@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(422);

        // 2. Dirección DESAM (Etapa 3) intenta firmar antes de Etapas 1 y 2 -> Bloqueado (422)
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'dir.desam@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(422);

        // 3. Usuario ajeno al circuito intenta firmar -> Bloqueado (422)
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'intruso@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(422);

        // 4. El solicitante intenta subrogar un paso poniéndose a sí mismo o a otro visador ya presente -> Bloqueado (422)
        $this->withHeaders($this->headers())->putJson("/api/permisos/{$solicitudId}", [
            'nuevo_visador_id' => 'solicitante.etapas@salud.cl',
            'target_orden' => 1,
        ])->assertStatus(422);

        $this->withHeaders($this->headers())->putJson("/api/permisos/{$solicitudId}", [
            'nuevo_visador_id' => 'visador2@salud.cl',
            'target_orden' => 1,
        ])->assertStatus(422);

        // 5. Visador 2 (orden 2, Etapa 1) firma PRIMERO que Visador 1 -> Permitido y sigue en pendiente_visatura
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'visador2@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'pendiente_visatura');

        // Dirección CESFAM aún no puede firmar porque falta Visador 1 de la Etapa 1
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'dir.cesfam@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(422);

        // 6. Ahora firma Visador 1 (Etapa 1 completa) -> Avanza a Etapa 2 (Dirección CESFAM), sigue en pendiente_visatura
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'visador1@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'pendiente_visatura');

        // Dirección DESAM aún no puede firmar porque falta Etapa 2 (Dirección CESFAM)
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'dir.desam@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(422);

        // 7. Firma Dirección CESFAM (Etapa 2 completa) -> Ahora pasa a pendiente_direccion (Etapa 3 activa)
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'dir.cesfam@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'pendiente_direccion');

        // 8. Firma Dirección DESAM (Etapa 3 completa) -> Pasa a en_rrhh
        $this->withHeaders($this->headers())->postJson('/api/firmas/confirmar', [
            'permiso_id' => $solicitudId,
            'insamu_visador_id' => 'dir.desam@salud.cl',
            'accion' => 'aprobar',
        ])->assertStatus(200)
            ->assertJsonPath('data.nuevo_estado', 'en_rrhh');
    }

    /**
     * Valida que actualizar los topes de saldos desde RRHH nunca sobrescriba dias_usados.
     */
    public function test_actualizar_topes_saldos_no_sobrescribe_dias_usados(): void
    {
        PermisoSaldo::create([
            'insamu_user_id' => 'func.saldos@salud.cl',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_FERIADO_LEGAL,
            'unidad' => PermisoSaldo::UNIDAD_DIAS,
            'dias_totales' => 15.0,
            'dias_usados' => 5.0,
        ]);

        PermisoSaldo::create([
            'insamu_user_id' => 'func.saldos@salud.cl',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'unidad' => PermisoSaldo::UNIDAD_DIAS,
            'dias_totales' => 6.0,
            'dias_usados' => 2.5,
        ]);

        $this->withHeaders($this->headers())->postJson('/api/rrhh/saldos/inicializar', [
            'insamu_user_id' => 'func.saldos@salud.cl',
            'anio' => 2026,
            'dias_feriado_legal' => 20.0,
            'dias_administrativos' => 5.0,
        ])->assertStatus(200);

        $feriado = PermisoSaldo::where('insamu_user_id', 'func.saldos@salud.cl')
            ->where('anio', 2026)
            ->where('tipo_permiso', PermisoSaldo::TIPO_FERIADO_LEGAL)
            ->firstOrFail();

        $admin = PermisoSaldo::where('insamu_user_id', 'func.saldos@salud.cl')
            ->where('anio', 2026)
            ->where('tipo_permiso', PermisoSaldo::TIPO_ADMINISTRATIVO)
            ->firstOrFail();

        $this->assertEquals(20.0, (float) $feriado->dias_totales);
        $this->assertEquals(5.0, (float) $feriado->dias_usados);
        $this->assertEquals(15.0, (float) $feriado->cantidad_disponible);

        $this->assertEquals(5.0, (float) $admin->dias_totales);
        $this->assertEquals(2.5, (float) $admin->dias_usados);
        $this->assertEquals(2.5, (float) $admin->cantidad_disponible);
    }

    /**
     * Verificar que no se puede decretar una solicitud si se encuentra en estado pendiente, anulado o rechazado.
     */
    public function test_no_se_puede_decretar_solicitud_en_estado_invalido(): void
    {
        $solicitudPendiente = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_DECRETO_TEST',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-06-01',
            'fecha_fin' => '2026-06-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        $resPendiente = $this->withHeaders($this->headers())
            ->postJson("/api/rrhh/permisos/{$solicitudPendiente->id}/decretar", [
                'decreto_numero' => 'DEC-INVALID-1',
            ]);
        $resPendiente->assertStatus(422)
            ->assertJsonPath('status', 'error');

        $solicitudAnulada = PermisoSolicitud::create([
            'insamu_user_id' => 'USR_DECRETO_TEST_2',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-06-02',
            'fecha_fin' => '2026-06-02',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_ANULADO,
        ]);

        $resAnulada = $this->withHeaders($this->headers())
            ->postJson("/api/rrhh/permisos/{$solicitudAnulada->id}/decretar", [
                'decreto_numero' => 'DEC-INVALID-2',
            ]);
        $resAnulada->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    /**
     * Verificar que SaldoController::upsert y masivo preservan días usados existentes si no se especifican.
     */
    public function test_saldo_upsert_y_masivo_preservan_dias_usados_si_no_se_especifican(): void
    {
        PermisoSaldo::create([
            'insamu_user_id' => 'preservar.usados@salud.cl',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_FERIADO_LEGAL,
            'unidad' => PermisoSaldo::UNIDAD_DIAS,
            'dias_totales' => 15.0,
            'dias_usados' => 4.0,
        ]);

        // Upsert sin enviar dias_usados
        $this->withHeaders($this->headers())->postJson('/api/saldos', [
            'insamu_user_id' => 'preservar.usados@salud.cl',
            'anio' => 2026,
            'tipo_permiso' => 'feriado_legal',
            'dias_totales' => 20.0,
        ])->assertStatus(200);

        $saldo = PermisoSaldo::where('insamu_user_id', 'preservar.usados@salud.cl')
            ->where('anio', 2026)
            ->where('tipo_permiso', PermisoSaldo::TIPO_FERIADO_LEGAL)
            ->firstOrFail();

        $this->assertEquals(20.0, (float) $saldo->dias_totales);
        $this->assertEquals(4.0, (float) $saldo->dias_usados);

        // Masivo sin enviar dias_usados
        $this->withHeaders($this->headers())->postJson('/api/saldos/masivo', [
            'anio' => 2026,
            'records' => [
                [
                    'insamu_user_id' => 'preservar.usados@salud.cl',
                    'tipo_permiso' => 'feriado_legal',
                    'dias_totales' => 25.0,
                ],
            ],
        ])->assertStatus(200);

        $saldo->refresh();
        $this->assertEquals(25.0, (float) $saldo->dias_totales);
        $this->assertEquals(4.0, (float) $saldo->dias_usados);
    }

    /**
     * Verificar que solo el funcionario solicitante puede subrogar o anular cuando se provee insamu_user_id.
     */
    public function test_subrogar_y_anular_validan_funcionario_creador(): void
    {
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'funcionario.legitimo@salud.cl',
            'nombre_solicitante' => 'Funcionario Legítimo',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-07-01',
            'fecha_fin' => '2026-07-01',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        PermisoTrazabilidadFirma::create([
            'permiso_id' => $solicitud->id,
            'orden' => 1,
            'insamu_visador_id' => 'visador1@salud.cl',
            'nombre_visador' => 'Visador 1',
            'cargo_visador' => 'Jefe',
            'rol_firma' => 'Visador',
            'estado_firma' => 'pendiente',
            'token_correo' => PermisoTrazabilidadFirma::generarToken(),
        ]);

        // Intento de subrogar por otro usuario no dueño
        $resSubrog = $this->withHeaders($this->headers())
            ->postJson("/api/permisos/{$solicitud->id}/subrogar-visador", [
                'insamu_user_id' => 'impostor@salud.cl',
                'nuevo_visador_id' => 'nuevo.visador@salud.cl',
            ]);
        $resSubrog->assertStatus(422)
            ->assertJsonPath('status', 'error');

        // Intento de anular por otro usuario no dueño
        $resAnular = $this->withHeaders($this->headers())
            ->postJson("/api/permisos/{$solicitud->id}/anular-directo", [
                'insamu_user_id' => 'impostor@salud.cl',
                'motivo' => 'Anulación fraudulenta',
            ]);
        $resAnular->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    /**
     * Valida reglas de solapamiento:
     * - Si se pide día completo, no se puede combinar con nada en la misma fecha.
     * - Si ya existe día completo, no se puede pedir nada adicional en esa fecha.
     * - Si son parciales (medio día + horas compensadas), sí se permite la combinación para salir más temprano.
     * - No se pueden pedir dos medios días del mismo turno (ej. mañana + mañana).
     * - Los permisos anulados o rechazados no bloquean nuevas solicitudes.
     */
    public function test_solapamiento_de_fechas_reglas_de_jornada_completa_y_combinatoria_parcial(): void
    {
        $userId = 'funcionario.solap@salud.cl';

        // 1. Inicializar saldos para las pruebas
        PermisoSaldo::create([
            'insamu_user_id' => $userId,
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'unidad' => PermisoSaldo::UNIDAD_DIAS,
            'dias_totales' => 6.0,
            'dias_usados' => 0.0,
        ]);

        PermisoSaldo::create([
            'insamu_user_id' => $userId,
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_COMPENSACION_TIEMPO,
            'unidad' => PermisoSaldo::UNIDAD_HORAS,
            'dias_totales' => 10.0,
            'dias_usados' => 0.0,
        ]);

        // A: Crear medio día administrativo en la mañana para el 2026-11-10
        $resMedioDia = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-10',
            'fecha_fin' => '2026-11-10',
            'dias_solicitados' => 0.5,
            'jornada' => 'Mañana',
            'motivo' => 'Trámite médico en la mañana',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resMedioDia->assertStatus(201);

        // B: Intentar solicitar día completo el mismo 2026-11-10 -> DEBE BLOQUEARSE
        $resDiaCompletoFallo = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-10',
            'fecha_fin' => '2026-11-10',
            'dias_solicitados' => 1.0,
            'jornada' => 'Completa',
            'motivo' => 'Día completo no compatible con medio día',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resDiaCompletoFallo->assertStatus(422)
            ->assertJsonPath('status', 'error');

        // C: Solicitar compensación de horas para la tarde del mismo día (ej. 15:00 a 17:00) -> DEBE PERMITIRSE
        $resHorasExito = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Compensación de Tiempo',
            'fecha_inicio' => '2026-11-10',
            'fecha_fin' => '2026-11-10',
            'dias_solicitados' => 0.0,
            'horas_solicitadas' => 2.0,
            'jornada' => 'Horas',
            'hora_desde' => '15:00',
            'hora_hasta' => '17:00',
            'motivo' => 'Compensación para salir aún más temprano',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resHorasExito->assertStatus(201);

        // D: Intentar pedir otro medio día en la mañana para el mismo día -> DEBE BLOQUEARSE
        $resOtroMananaFallo = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-10',
            'fecha_fin' => '2026-11-10',
            'dias_solicitados' => 0.5,
            'jornada' => 'Mañana',
            'motivo' => 'Otra mañana en el mismo día',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resOtroMananaFallo->assertStatus(422);

        // E: Crear día completo el 2026-11-20
        $resDiaCompleto = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-20',
            'fecha_fin' => '2026-11-20',
            'dias_solicitados' => 1.0,
            'jornada' => 'Completa',
            'motivo' => 'Día completo de asuntos personales',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resDiaCompleto->assertStatus(201);

        // F: Intentar pedir horas compensadas en el día 2026-11-20 que ya tiene día completo -> DEBE BLOQUEARSE
        $resHorasSobreDiaCompleto = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Compensación de Tiempo',
            'fecha_inicio' => '2026-11-20',
            'fecha_fin' => '2026-11-20',
            'dias_solicitados' => 0.0,
            'horas_solicitadas' => 1.0,
            'jornada' => 'Horas',
            'hora_desde' => '14:00',
            'hora_hasta' => '15:00',
            'motivo' => 'Horas sobre día completo',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resHorasSobreDiaCompleto->assertStatus(422);

        // G: Si anulamos el día completo del 2026-11-20, entonces SÍ debe permitir solicitarlo nuevamente
        $diaCompletoId = $resDiaCompleto->json('data.id');
        $this->withHeaders($this->headers())->postJson("/api/permisos/{$diaCompletoId}/anular-directo", [
            'insamu_user_id' => $userId,
            'motivo' => 'Anulación voluntaria',
        ])->assertStatus(200);

        // Ahora el 2026-11-20 está libre y debe permitir crearlo
        $resRecreado = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-20',
            'fecha_fin' => '2026-11-20',
            'dias_solicitados' => 1.0,
            'jornada' => 'Completa',
            'motivo' => 'Recreando en fecha liberada tras anulación',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resRecreado->assertStatus(201);
    }

    public function test_fechas_seleccionadas_discontinuas_y_solapamiento_exacto(): void
    {
        $userId = 'USR_CALENDARIO_DISCONTINUO';
        PermisoSaldo::create([
            'insamu_user_id' => $userId,
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'dias_totales' => 6.0,
            'dias_usados' => 0.0,
        ]);

        // Pedir Viernes (2026-12-04) y Lunes (2026-12-07) sin incluir sábado/domingo
        $resCreate = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Permiso Administrativo',
            'fechas_seleccionadas' => ['2026-12-07', '2026-12-04'],
            'jornada' => 'Completa',
            'motivo' => 'Viernes y lunes desde calendario',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);

        $resCreate->assertStatus(201)
            ->assertJsonPath('data.fecha_inicio', '2026-12-04')
            ->assertJsonPath('data.fecha_fin', '2026-12-07')
            ->assertJsonPath('data.dias_solicitados', 2)
            ->assertJsonPath('data.fechas_seleccionadas.0', '2026-12-04')
            ->assertJsonPath('data.fechas_seleccionadas.1', '2026-12-07');

        $solicitud = PermisoSolicitud::findOrFail($resCreate->json('data.id'));
        $htmlPdf = view('pdf.permiso', ['solicitud' => $solicitud])->render();
        $this->assertStringContainsString('04/12/2026, 07/12/2026', $htmlPdf);

        // Descontó exactamente 2 días del saldo
        $saldo = PermisoSaldo::where('insamu_user_id', strtolower($userId))->where('anio', 2026)->first();
        $this->assertEquals(2.0, $saldo->dias_usados);

        // Solicitar el Sábado 2026-12-05 (día no elegido entre medio) NO debe generar falso solapamiento
        $resSabado = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Permiso Administrativo',
            'fechas_seleccionadas' => ['2026-12-05'],
            'jornada' => 'Completa',
            'motivo' => 'Turno sábado',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resSabado->assertStatus(201);

        // Intentar pedir de nuevo Lunes 2026-12-07 SÍ debe bloquearse por solapamiento
        $resDuplicado = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => $userId,
            'tipo_permiso' => 'Permiso Administrativo',
            'fechas_seleccionadas' => ['2026-12-07'],
            'jornada' => 'Completa',
            'motivo' => 'Repetido lunes',
            'insamu_visador_id' => 'jefe@salud.cl',
        ]);
        $resDuplicado->assertStatus(422);
    }

    public function test_ventana_apertura_y_fecha_minima_2027(): void
    {
        $userId = 'USR_VENTANA_2027';

        config([
            'insamu.submissions_open_from' => '2026-12-14',
            'insamu.min_permit_date' => '2027-01-01',
        ]);

        try {
            // 1. Antes del 14/12/2026 bloquea incluso fechas 2027
            Carbon::setTestNow('2026-11-19 12:00:00');
            $resAntes = $this->withHeaders($this->headers())->postJson('/api/permisos', [
                'insamu_user_id' => $userId,
                'tipo_permiso' => 'Permiso Administrativo',
                'fechas_seleccionadas' => ['2027-01-04'],
                'jornada' => 'Completa',
                'motivo' => 'Solicitud previa a apertura',
                'insamu_visador_id' => 'jefe@salud.cl',
            ]);
            $resAntes->assertStatus(422)->assertJsonValidationErrors(['fecha_inicio']);

            // 2. El 14/12/2026 rechaza fechas 2026 y acepta fechas desde 2027-01-01
            Carbon::setTestNow('2026-12-14 09:00:00');
            $res2026 = $this->withHeaders($this->headers())->postJson('/api/permisos', [
                'insamu_user_id' => $userId,
                'tipo_permiso' => 'Permiso Administrativo',
                'fechas_seleccionadas' => ['2026-12-21'],
                'jornada' => 'Completa',
                'motivo' => 'Permiso para diciembre 2026',
                'insamu_visador_id' => 'jefe@salud.cl',
            ]);
            $res2026->assertStatus(422)->assertJsonValidationErrors(['fecha_inicio']);

            $res2027 = $this->withHeaders($this->headers())->postJson('/api/permisos', [
                'insamu_user_id' => $userId,
                'tipo_permiso' => 'Permiso Administrativo',
                'fechas_seleccionadas' => ['2027-01-04'],
                'jornada' => 'Completa',
                'motivo' => 'Permiso enero 2027',
                'insamu_visador_id' => 'jefe@salud.cl',
            ]);
            $res2027->assertStatus(201)->assertJsonPath('data.fecha_inicio', '2027-01-04');

            $saldo2027 = PermisoSaldo::where('insamu_user_id', strtolower($userId))
                ->where('anio', 2027)
                ->first();
            $this->assertNotNull($saldo2027);
            $this->assertEquals(1.0, (float) $saldo2027->dias_usados);

            // 3. En 2027 opera normalmente
            Carbon::setTestNow('2027-01-10 10:00:00');
            $resEn2027 = $this->withHeaders($this->headers())->postJson('/api/permisos', [
                'insamu_user_id' => $userId,
                'tipo_permiso' => 'Permiso Administrativo',
                'fechas_seleccionadas' => ['2027-01-15'],
                'jornada' => 'Completa',
                'motivo' => 'Solicitud regular en 2027',
                'insamu_visador_id' => 'jefe@salud.cl',
            ]);
            $resEn2027->assertStatus(201)->assertJsonPath('data.fecha_inicio', '2027-01-15');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_api_rechaza_clave_defecto_cuando_api_secret_key_no_esta_configurada(): void
    {
        config(['insamu.api_secret_key' => null]);

        $this->withHeaders(['X-API-SECRET-KEY' => 'default_insamu_secret_change_me'])
            ->getJson('/api/ping')
            ->assertStatus(500);
    }

    public function test_verificar_token_invalido_con_id_numerico_no_filtra_solicitud(): void
    {
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'func.token@salud.cl',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-10-10',
            'fecha_fin' => '2026-10-10',
            'dias_solicitados' => 1.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        $this->withHeaders($this->headers())
            ->getJson("/api/firmas/verificar-token/revocado-{$solicitud->id}")
            ->assertStatus(404)
            ->assertJsonPath('valido', false);
    }

    public function test_adjuntos_bloquean_bypass_y_path_traversal_y_limpian_huerfanos(): void
    {
        $disco = config('filesystems.default', 'local');
        Storage::fake($disco);

        // 1. Enviar archivo_adjunto_url desde cliente NO salta archivo obligatorio
        $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => 'usr.adjunto@salud.cl',
            'tipo_permiso' => 'fallecimiento_familiar',
            'fecha_inicio' => '2026-10-12',
            'fecha_fin' => '2026-10-14',
            'dias_solicitados' => 3.0,
            'insamu_visador_id' => 'jefe@salud.cl',
            'archivo_adjunto_url' => 'adjuntos_permisos/ajeno.pdf',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['archivo']);

        // 2. Si falla crearSolicitud (ej. saldo insuficiente), borra el archivo subido
        PermisoSaldo::create([
            'insamu_user_id' => 'usr.adjunto@salud.cl',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'dias_totales' => 6.0,
            'dias_usados' => 6.0,
        ]);

        $this->withHeaders($this->headers())->post('/api/permisos', [
            'insamu_user_id' => 'usr.adjunto@salud.cl',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-10-15',
            'fecha_fin' => '2026-10-15',
            'dias_solicitados' => 1.0,
            'insamu_visador_id' => 'jefe@salud.cl',
            'archivo' => UploadedFile::fake()->create('no_debe_quedar.pdf', 50, 'application/pdf'),
        ])->assertStatus(422);

        $this->assertEmpty(Storage::disk($disco)->allFiles('adjuntos_permisos'));

        // 3. Al reemplazar adjunto, borra el anterior y actualiza archivo_adjunto_nombre
        $solicitud = PermisoSolicitud::create([
            'insamu_user_id' => 'usr.adjunto@salud.cl',
            'tipo_permiso' => 'fallecimiento_familiar',
            'fecha_inicio' => '2026-10-18',
            'fecha_fin' => '2026-10-19',
            'dias_solicitados' => 2.0,
            'estado' => PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
        ]);

        $this->withHeaders($this->headers())
            ->post("/api/permisos/{$solicitud->id}/adjunto", [
                'archivo' => UploadedFile::fake()->create('primero.pdf', 50, 'application/pdf'),
            ])->assertStatus(200);

        $solicitud->refresh();
        $primeraRuta = $solicitud->archivo_adjunto_url;
        $this->assertEquals('primero.pdf', $solicitud->archivo_adjunto_nombre);

        $this->withHeaders($this->headers())
            ->post("/api/permisos/{$solicitud->id}/adjunto", [
                'archivo' => UploadedFile::fake()->create('segundo.pdf', 50, 'application/pdf'),
            ])->assertStatus(200);

        $solicitud->refresh();
        $this->assertEquals('segundo.pdf', $solicitud->archivo_adjunto_nombre);
        Storage::disk($disco)->assertMissing($primeraRuta);
        Storage::disk($disco)->assertExists($solicitud->archivo_adjunto_url);

        // 4. Ruta manipulada fuera de adjuntos_permisos/ devuelve 404
        $solicitud->archivo_adjunto_url = '../.env';
        $solicitud->save();

        $this->withHeaders($this->headers())
            ->getJson("/api/permisos/{$solicitud->id}/adjunto")
            ->assertStatus(404);
    }

    public function test_saldos_normalizan_mayusculas_sin_duplicar_y_csv_rechaza_valores_invalidos(): void
    {
        PermisoSaldo::create([
            'insamu_user_id' => 'juan@salud.cl',
            'anio' => 2026,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'dias_totales' => 6.0,
            'dias_usados' => 2.0,
        ]);

        // Masivo con mayúsculas no revienta por unique ni duplica fila
        $this->withHeaders($this->headers())->postJson('/api/saldos/masivo', [
            'anio' => 2026,
            'records' => [
                [
                    'insamu_user_id' => 'Juan@Salud.CL',
                    'tipo_permiso' => 'feriado_legal',
                    'dias_totales' => 20.0,
                ],
            ],
        ])->assertStatus(200);

        $this->assertEquals(1, PermisoSaldo::where('insamu_user_id', 'juan@salud.cl')
            ->where('anio', 2026)
            ->where('tipo_permiso', PermisoSaldo::TIPO_ADMINISTRATIVO)
            ->count());

        // CSV con filas negativas o fuera de tope registra errores y no guarda basura
        $csvContent = "insamu_user_id,anio,dias_feriado_legal,dias_administrativos,horas_compensacion\n"
            ."BAD_NEG,2026,-5,6,0\n"
            ."BAD_ADMIN,2026,15,99,0\n"
            ."OK_USER,2026,15,6,4\n";

        $csvFile = UploadedFile::fake()->createWithContent('saldos_mix.csv', $csvContent);

        $resCsv = $this->withHeaders($this->headers())
            ->post('/api/rrhh/saldos/carga-masiva', [
                'archivo_csv' => $csvFile,
                'anio_defecto' => 2026,
            ]);

        $resCsv->assertStatus(200)
            ->assertJsonPath('resumen.total_procesados', 1)
            ->assertJsonCount(2, 'resumen.errores');

        $this->assertDatabaseMissing('permisos_saldos', ['insamu_user_id' => 'bad_neg']);
        $this->assertDatabaseMissing('permisos_saldos', ['insamu_user_id' => 'bad_admin']);
        $this->assertDatabaseHas('permisos_saldos', ['insamu_user_id' => 'ok_user', 'tipo_permiso' => PermisoSaldo::TIPO_FERIADO_LEGAL]);
    }

    public function test_logs_no_exponen_tokens_paginacion_acotada_y_update_o_anulacion_protegidos(): void
    {
        $resCreate = $this->withHeaders($this->headers())->postJson('/api/permisos', [
            'insamu_user_id' => 'auditoria@salud.cl',
            'tipo_permiso' => 'Permiso Administrativo',
            'fecha_inicio' => '2026-11-05',
            'fecha_fin' => '2026-11-05',
            'dias_solicitados' => 1.0,
            'insamu_visador_id' => 'jefe.audit@salud.cl',
            'motivo' => 'Motivo inicial',
        ]);
        $resCreate->assertStatus(201);
        $solicitudId = $resCreate->json('data.id');

        // 1. El log de creación no guarda el token_correo en texto plano
        $logCreacion = LogSistema::where('accion', 'CREACION_SOLICITUD')->where('entidad_id', $solicitudId)->firstOrFail();
        $this->assertArrayNotHasKey('token_correo', $logCreacion->detalles);
        $this->assertTrue($logCreacion->detalles['token_generado']);

        // 2. PUT update bloquea a otro usuario y audita cuando lo hace el dueño
        $this->withHeaders($this->headers())->putJson("/api/permisos/{$solicitudId}", [
            'insamu_user_id' => 'otro@salud.cl',
            'motivo' => 'Intento ajeno',
        ])->assertStatus(422);

        $this->withHeaders($this->headers())->putJson("/api/permisos/{$solicitudId}", [
            'insamu_user_id' => 'auditoria@salud.cl',
            'motivo' => 'Motivo actualizado',
        ])->assertStatus(200);

        $this->assertDatabaseHas('logs_sistema', [
            'accion' => 'ACTUALIZACION_SOLICITUD',
            'entidad_id' => $solicitudId,
        ]);

        // 3. anularDirecto no permite anular una solicitud en pendiente_anulacion
        PermisoSolicitud::whereKey($solicitudId)->update(['estado' => PermisoSolicitud::ESTADO_PENDIENTE_ANULACION]);
        $this->withHeaders($this->headers())->postJson("/api/permisos/{$solicitudId}/anular-directo", [
            'insamu_user_id' => 'auditoria@salud.cl',
        ])->assertStatus(422);

        // 4. Paginación respeta per_page=25 en permisos y acota per_page=99999 en logs
        $this->withHeaders($this->headers())
            ->getJson('/api/permisos?per_page=25')
            ->assertStatus(200)
            ->assertJsonPath('data.per_page', 25);

        $this->withHeaders($this->headers())
            ->getJson('/api/logs?per_page=99999')
            ->assertStatus(200)
            ->assertJsonPath('data.per_page', 200);
    }

    public function test_cron_anual_preserva_dias_usados_anticipados_y_no_crea_saldos_desde_tabla_users(): void
    {
        // Funcionario pidió 2 días de enero 2027 en diciembre 2026
        PermisoSaldo::create([
            'insamu_user_id' => 'anticipado@salud.cl',
            'anio' => 2027,
            'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
            'dias_totales' => 6.0,
            'dias_usados' => 2.0,
        ]);

        // Registro residual en tabla users que no debe recibir saldo
        User::factory()->create(['name' => 'Test User']);

        $exitCode = Artisan::call('permisos:asignar-administrativos-anuales', [
            '--anio' => 2027,
        ]);
        $this->assertEquals(0, $exitCode);

        $saldo2027 = PermisoSaldo::where('insamu_user_id', 'anticipado@salud.cl')
            ->where('anio', 2027)
            ->where('tipo_permiso', PermisoSaldo::TIPO_ADMINISTRATIVO)
            ->firstOrFail();

        $this->assertEquals(6.0, $saldo2027->dias_totales);
        $this->assertEquals(2.0, $saldo2027->dias_usados);
        $this->assertEquals(4.0, $saldo2027->dias_disponibles);

        $this->assertDatabaseMissing('permisos_saldos', [
            'insamu_user_id' => 'test user',
            'anio' => 2027,
        ]);
    }
}
