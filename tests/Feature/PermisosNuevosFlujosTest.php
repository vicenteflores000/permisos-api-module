<?php

namespace Tests\Feature;

use App\Models\PermisoSaldo;
use App\Models\PermisoSolicitud;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PermisosNuevosFlujosTest extends TestCase
{
    use RefreshDatabase;

    protected array $headers;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'insamu.api_secret_key' => 'test-secret-key',
            'insamu.submissions_open_from' => '',
            'insamu.min_permit_date' => '',
        ]);

        $this->headers = [
            'X-API-SECRET-KEY' => 'test-secret-key',
            'Accept' => 'application/json',
        ];

        Storage::fake('local');
    }

    public function test_capacitacion_autogestionada_exige_jornada_completa_y_tope_5_dias_anuales(): void
    {
        $file = UploadedFile::fake()->create('invitacion.pdf', 100, 'application/pdf');

        // Media jornada bloqueada
        $respMedia = $this->withHeaders($this->headers)->post('/api/permisos', [
            'insamu_user_id' => 'func@salud.mdonihue.cl',
            'tipo_permiso' => 'capacitacion_autogestionada',
            'fecha_inicio' => '2027-02-01',
            'fecha_fin' => '2027-02-01',
            'dias_solicitados' => 0.5,
            'jornada' => 'Mañana',
            'insamu_visador_id' => 'jefe@salud.mdonihue.cl',
            'archivo' => $file,
        ]);
        $respMedia->assertStatus(422);

        // 3 días completos OK
        $respOk = $this->withHeaders($this->headers)->post('/api/permisos', [
            'insamu_user_id' => 'func@salud.mdonihue.cl',
            'tipo_permiso' => 'capacitacion_autogestionada',
            'fecha_inicio' => '2027-02-01',
            'fecha_fin' => '2027-02-03',
            'dias_solicitados' => 3,
            'jornada' => 'Completa',
            'insamu_visador_id' => 'jefe@salud.mdonihue.cl',
            'archivo' => UploadedFile::fake()->create('inv2.pdf', 100, 'application/pdf'),
        ]);
        $respOk->assertStatus(201);

        // Verificar saldo devuelve 2 días disponibles
        $saldoResp = $this->withHeaders($this->headers)
            ->get('/api/saldos/func@salud.mdonihue.cl/verificar?tipo_permiso=capacitacion_autogestionada&anio=2027');
        $saldoResp->assertOk()
            ->assertJsonPath('data.cantidad_disponible', 2);

        // Pedir 3 días adicionales excede los 5 anuales -> 422
        $respExcede = $this->withHeaders($this->headers)->post('/api/permisos', [
            'insamu_user_id' => 'func@salud.mdonihue.cl',
            'tipo_permiso' => 'capacitacion_autogestionada',
            'fecha_inicio' => '2027-03-01',
            'fecha_fin' => '2027-03-03',
            'dias_solicitados' => 3,
            'jornada' => 'Completa',
            'insamu_visador_id' => 'jefe@salud.mdonihue.cl',
            'archivo' => UploadedFile::fake()->create('inv3.pdf', 100, 'application/pdf'),
        ]);
        $respExcede->assertStatus(422);
    }

    public function test_capacitacion_comision_servicio_multidia_por_horas_y_cometido_diario_con_pdf(): void
    {
        $hoy = now()->format('Y-m-d');
        $manana = now()->addDay()->format('Y-m-d');

        $horarios = [
            ['fecha' => $hoy, 'hora_desde' => '09:00', 'hora_hasta' => '13:00', 'horas' => 4],
            ['fecha' => $manana, 'hora_desde' => '14:00', 'hora_hasta' => '17:00', 'horas' => 3],
        ];

        $resp = $this->withHeaders($this->headers)->post('/api/permisos', [
            'insamu_user_id' => 'medico@salud.mdonihue.cl',
            'nombre_solicitante' => 'Karen Andrade',
            'rut_solicitante' => '13.459.088-2',
            'tipo_permiso' => 'capacitacion_reunion_servicio',
            'fechas_seleccionadas' => json_encode([$hoy, $manana]),
            'horarios_por_dia' => json_encode($horarios),
            'jornada' => 'Por Horas',
            'localidad_ciudad' => 'Rancagua',
            'motivo' => 'Jornada regional de salud',
            'insamu_visador_id' => 'dir@salud.mdonihue.cl',
            'archivo' => UploadedFile::fake()->create('citacion.pdf', 100, 'application/pdf'),
        ]);

        $resp->assertStatus(201)
            ->assertJsonPath('data.horas_solicitadas', 7)
            ->assertJsonPath('data.localidad_ciudad', 'Rancagua');

        $permisoId = $resp->json('data.id');

        // Intentar llenar cometido de mañana antes de la fecha -> 422
        $respFuturo = $this->withHeaders($this->headers)->post("/api/permisos/{$permisoId}/cometidos", [
            'insamu_user_id' => 'medico@salud.mdonihue.cl',
            'fecha' => $manana,
            'uso_vehiculo' => 'no',
            'evidencia' => UploadedFile::fake()->create('ev.pdf', 50, 'application/pdf'),
        ]);
        $respFuturo->assertStatus(422);

        // Uso de vehículo sin patente -> 422
        $respSinPatente = $this->withHeaders($this->headers)->post("/api/permisos/{$permisoId}/cometidos", [
            'insamu_user_id' => 'medico@salud.mdonihue.cl',
            'fecha' => $hoy,
            'uso_vehiculo' => 'municipal',
            'evidencia' => UploadedFile::fake()->create('ev.pdf', 50, 'application/pdf'),
        ]);
        $respSinPatente->assertStatus(422);

        // Cometido del día de hoy (aún en pendiente_visatura) -> 201 OK
        $respCometido = $this->withHeaders($this->headers)->post("/api/permisos/{$permisoId}/cometidos", [
            'insamu_user_id' => 'medico@salud.mdonihue.cl',
            'fecha' => $hoy,
            'localidad_ciudad' => 'Rancagua',
            'pago_viatico' => 1,
            'pago_pasajes' => 0,
            'uso_vehiculo' => 'municipal',
            'patente' => 'ABCD-12',
            'observaciones' => 'Salida desde CESFAM Doñihue',
            'evidencia' => UploadedFile::fake()->create('evidencia.pdf', 80, 'application/pdf'),
        ]);
        $respCometido->assertStatus(201)
            ->assertJsonPath('data.patente', 'ABCD-12')
            ->assertJsonPath('data.pago_viatico', true);

        $cometidoId = $respCometido->json('data.id');

        // Descargar PDF y evidencia del cometido
        $pdfResp = $this->withHeaders($this->headers)->get("/api/permisos/{$permisoId}/cometidos/{$cometidoId}/pdf");
        $pdfResp->assertOk();
        $this->assertStringContainsString('%PDF', $pdfResp->getContent());

        $evResp = $this->withHeaders($this->headers)->get("/api/permisos/{$permisoId}/cometidos/{$cometidoId}/evidencia");
        $evResp->assertOk();
    }

    public function test_devolver_por_visador_y_rrhh_invalida_firmas_bloquea_saldo_y_permite_reenviar_sin_cambiar_tipo(): void
    {
        PermisoSaldo::guardarSaldo('func@salud.mdonihue.cl', 2027, PermisoSaldo::TIPO_ADMINISTRATIVO, 6.0, 0.0);

        $create = $this->withHeaders($this->headers)->post('/api/permisos', [
            'insamu_user_id' => 'func@salud.mdonihue.cl',
            'nombre_solicitante' => 'Funcionario Test',
            'tipo_permiso' => 'administrativo',
            'fecha_inicio' => '2027-04-05',
            'fecha_fin' => '2027-04-06',
            'fechas_seleccionadas' => ['2027-04-05', '2027-04-06'],
            'dias_solicitados' => 2,
            'jornada' => 'Completa',
            'motivo' => 'Trámite personal',
            'insamu_visador_id' => 'cesfam@salud.mdonihue.cl',
            'visadores' => [
                ['rol' => 'direccion_cesfam', 'email' => 'cesfam@salud.mdonihue.cl', 'nombre' => 'Dir CESFAM'],
                ['rol' => 'direccion_desam', 'email' => 'desam@salud.mdonihue.cl', 'nombre' => 'Dir DESAM'],
            ],
        ]);
        $create->assertStatus(201);
        $permisoId = $create->json('data.id');

        // Saldo quedó en 4 disponibles (2 usados)
        $saldo = PermisoSaldo::where('insamu_user_id', 'func@salud.mdonihue.cl')->where('anio', 2027)->first();
        $this->assertEquals(2.0, $saldo->dias_usados);

        // Etapa 1 aprueba
        $this->withHeaders($this->headers)->post('/api/firmas/confirmar', [
            'permiso_id' => $permisoId,
            'insamu_visador_id' => 'cesfam@salud.mdonihue.cl',
            'accion' => 'aprobar',
            'nombre_firmante' => 'Dir CESFAM',
        ])->assertOk();

        // Etapa 2 DEVUELVE con observaciones
        $devolver = $this->withHeaders($this->headers)->post('/api/firmas/confirmar', [
            'permiso_id' => $permisoId,
            'insamu_visador_id' => 'desam@salud.mdonihue.cl',
            'accion' => 'devolver',
            'nombre_firmante' => 'Dir DESAM',
            'observaciones' => 'Falta aclarar cobertura de turno',
        ]);
        $devolver->assertOk()
            ->assertJsonPath('data.nuevo_estado', PermisoSolicitud::ESTADO_DEVUELTO_OBSERVACIONES);

        // Saldo sigue bloqueado en 2.0 y la firma de Etapa 1 pasó a invalidado
        $saldo->refresh();
        $this->assertEquals(2.0, $saldo->dias_usados);
        $this->assertDatabaseHas('permiso_trazabilidad_firmas', [
            'permiso_id' => $permisoId,
            'insamu_visador_id' => 'cesfam@salud.mdonihue.cl',
            'estado_firma' => 'invalidado',
        ]);

        // Intentar cambiar tipo_permiso al reenviar -> 422
        $this->withHeaders($this->headers)->post("/api/permisos/{$permisoId}/reenviar", [
            'insamu_user_id' => 'func@salud.mdonihue.cl',
            'tipo_permiso' => 'feriado_legal',
            'fecha_inicio' => '2027-04-05',
            'fecha_fin' => '2027-04-07',
            'dias_solicitados' => 3,
            'jornada' => 'Completa',
        ])->assertStatus(422);

        // Reenviar aumentando de 2 a 3 días (excluyendo propio folio de solapamiento y descontando +1 día delta)
        $reenviar = $this->withHeaders($this->headers)->post("/api/permisos/{$permisoId}/reenviar", [
            'insamu_user_id' => 'func@salud.mdonihue.cl',
            'fecha_inicio' => '2027-04-05',
            'fecha_fin' => '2027-04-07',
            'fechas_seleccionadas' => ['2027-04-05', '2027-04-06', '2027-04-07'],
            'dias_solicitados' => 3,
            'jornada' => 'Completa',
            'motivo' => 'Trámite personal con cobertura confirmada',
        ]);
        $reenviar->assertOk()
            ->assertJsonPath('data.estado', PermisoSolicitud::ESTADO_PENDIENTE_VISATURA)
            ->assertJsonPath('data.dias_solicitados', 3);

        $saldo->refresh();
        $this->assertEquals(3.0, $saldo->dias_usados);

        // Ambas etapas aprueban -> en_rrhh
        $this->withHeaders($this->headers)->post('/api/firmas/confirmar', [
            'permiso_id' => $permisoId,
            'insamu_visador_id' => 'cesfam@salud.mdonihue.cl',
            'accion' => 'aprobar',
        ])->assertOk();
        $this->withHeaders($this->headers)->post('/api/firmas/confirmar', [
            'permiso_id' => $permisoId,
            'insamu_visador_id' => 'desam@salud.mdonihue.cl',
            'accion' => 'aprobar',
        ])->assertOk()
            ->assertJsonPath('data.nuevo_estado', PermisoSolicitud::ESTADO_EN_RRHH);

        // RRHH devuelve con observaciones antes de decretar
        $devRrhh = $this->withHeaders($this->headers)->post("/api/rrhh/permisos/{$permisoId}/devolver", [
            'insamu_rrhh_user_id' => 'rrhh@salud.mdonihue.cl',
            'nombre_firmante' => 'Encargada RRHH',
            'observaciones' => 'Revisar fechas antes de emitir decreto',
        ]);
        $devRrhh->assertOk()
            ->assertJsonPath('data.estado', PermisoSolicitud::ESTADO_DEVUELTO_OBSERVACIONES);
    }

    public function test_flujo_jefa_de_jefas_pendiente_alcaldia_y_resolucion_secretaria_desam(): void
    {
        PermisoSaldo::guardarSaldo('jefa@salud.mdonihue.cl', 2027, PermisoSaldo::TIPO_ADMINISTRATIVO, 6.0, 0.0);

        $create = $this->withHeaders($this->headers)->post('/api/permisos', [
            'insamu_user_id' => 'jefa@salud.mdonihue.cl',
            'nombre_solicitante' => 'Directora DESAM',
            'rut_solicitante' => '11.222.333-4',
            'cargo_solicitante' => 'Directora Comunal DESAM',
            'unidad_solicitante' => 'DESAM',
            'tipo_permiso' => 'administrativo',
            'fecha_inicio' => '2027-05-10',
            'fecha_fin' => '2027-05-10',
            'dias_solicitados' => 1,
            'jornada' => 'Completa',
            'motivo' => 'Gestión personal',
            'requiere_firma_alcaldia' => true,
        ]);

        $create->assertStatus(201)
            ->assertJsonPath('data.estado', PermisoSolicitud::ESTADO_PENDIENTE_ALCALDIA)
            ->assertJsonPath('data.requiere_firma_alcaldia', true);

        $permisoId = $create->json('data.id');

        // PDF imprimible con placeholder de Alcalde
        $pdf = $this->withHeaders($this->headers)->get("/api/permisos/{$permisoId}/pdf?validation_url=https://insamu.mdonihue.cl/permisos/validar/tok123");
        $pdf->assertOk();
        $this->assertStringContainsString('%PDF', $pdf->getContent());

        // No se puede decretar mientras está pendiente_alcaldia
        $this->withHeaders($this->headers)->post("/api/rrhh/permisos/{$permisoId}/decretar", [
            'decreto_numero' => '100',
        ])->assertStatus(422);

        // Secretaría DESAM sube escaneo aprobado -> pasa a en_rrhh
        $resAlcaldia = $this->withHeaders($this->headers)->post("/api/permisos/{$permisoId}/resolucion-alcaldia", [
            'accion' => 'aprobar',
            'insamu_user_id' => 'sec.desam@salud.mdonihue.cl',
            'nombre_firmante' => 'Secretaria DESAM',
            'observaciones' => 'Firmado por Alcalde',
            'archivo_alcaldia' => UploadedFile::fake()->create('firmado_alcalde.pdf', 120, 'application/pdf'),
        ]);

        $resAlcaldia->assertOk()
            ->assertJsonPath('data.estado', PermisoSolicitud::ESTADO_EN_RRHH);

        // Descargar PDF escaneado firmado por Alcaldía
        $this->withHeaders($this->headers)
            ->get("/api/permisos/{$permisoId}/pdf-alcaldia")
            ->assertOk();

        // Ahora sí RRHH puede decretarlo
        $this->withHeaders($this->headers)->post("/api/rrhh/permisos/{$permisoId}/decretar", [
            'decreto_numero' => 'DEC-2027-01',
            'fecha_decreto' => Carbon::now()->format('Y-m-d'),
        ])->assertOk()
            ->assertJsonPath('data.estado', PermisoSolicitud::ESTADO_DECRETADO);
    }
}
