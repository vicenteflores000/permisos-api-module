<?php

namespace App\Services;

use App\Models\LogSistema;
use App\Models\PermisoCometido;
use App\Models\PermisoSaldo;
use App\Models\PermisoSolicitud;
use App\Models\PermisoTrazabilidadFirma;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PermisoService
{
    public function __construct(
        protected SolapamientoFechasValidator $solapamientoValidator = new SolapamientoFechasValidator
    ) {}

    /**
     * Determina si el tipo de permiso corresponde a Sin Goce de Remuneraciones.
     */
    public static function esSinGoce(?string $tipoPermiso): bool
    {
        if (empty($tipoPermiso)) {
            return false;
        }

        $lower = mb_strtolower(trim($tipoPermiso));

        return str_contains($lower, 'sin_goce') || str_contains($lower, 'sin goce');
    }

    /**
     * Determina si el tipo de permiso corresponde a Capacitación Auto-Gestionada (tope 5 días/año, jornada completa).
     */
    public static function esCapacitacionAutogestionada(?string $tipoPermiso): bool
    {
        if (empty($tipoPermiso)) {
            return false;
        }

        $slug = Str::slug($tipoPermiso, '_');

        return in_array($slug, ['capacitacion_autogestionada', 'capacitacion_auto_gestionada'], true)
            || (str_contains($slug, 'capacitac') && str_contains($slug, 'auto'));
    }

    /**
     * Determina si el tipo de permiso corresponde a Capacitación / Reunión Comisión de Servicio (sin límite, admite cometido).
     */
    public static function esCapacitacionComisionServicio(?string $tipoPermiso): bool
    {
        if (empty($tipoPermiso)) {
            return false;
        }

        $slug = Str::slug($tipoPermiso, '_');

        return in_array($slug, [
            'capacitacion_reunion_servicio',
            'capacitacion_reunion_de_servicio',
            'capacitacion_reunion_comision_de_servicio',
            'capacitacion_comision_de_servicio',
            'reunion_de_servicio',
        ], true) || (
            (str_contains($slug, 'reunion') || str_contains($slug, 'comision') || str_contains($slug, 'servicio'))
            && ! self::esCapacitacionAutogestionada($tipoPermiso)
        );
    }

    /**
     * Calcula los días usados y disponibles de Capacitación Auto-Gestionada (tope 5 días anuales, jornada completa).
     *
     * @return array{tope_anual: float, usados_anio: float, dias_anio_disponibles: float}
     */
    public static function calcularUsoCapacitacionAutogestionada(string $userId, int $anio, ?int $excluirSolicitudId = null): array
    {
        $userLower = strtolower(trim($userId));

        $query = PermisoSolicitud::query()
            ->where('insamu_user_id', $userLower)
            ->whereYear('fecha_inicio', $anio)
            ->whereNotIn('estado', [
                PermisoSolicitud::ESTADO_RECHAZADO,
                PermisoSolicitud::ESTADO_ANULADO,
            ]);

        if ($excluirSolicitudId !== null && $excluirSolicitudId > 0) {
            $query->where('id', '!=', $excluirSolicitudId);
        }

        $usadosAnio = 0.0;
        foreach ($query->get() as $sol) {
            if (! self::esCapacitacionAutogestionada($sol->tipo_permiso)) {
                continue;
            }
            $usadosAnio += (float) ($sol->dias_solicitados ?? 0.0);
        }

        return [
            'tope_anual' => 5.0,
            'usados_anio' => round($usadosAnio, 1),
            'dias_anio_disponibles' => max(0.0, round(5.0 - $usadosAnio, 1)),
        ];
    }

    /**
     * Calcula los días usados y disponibles de Permiso Sin Goce de Remuneraciones
     * (tope 30 días mensuales y 90 días anuales).
     *
     * @return array{tope_mensual: float, usados_mes: float, dias_mes_disponibles: float, tope_anual: float, usados_anio: float, dias_anio_disponibles: float}
     */
    public static function calcularUsoSinGoce(string $userId, int $anio, ?int $mes = null, ?int $excluirSolicitudId = null): array
    {
        $userLower = strtolower(trim($userId));
        $mesEvaluar = $mes ?? (int) now()->month;

        $query = PermisoSolicitud::query()
            ->where('insamu_user_id', $userLower)
            ->whereYear('fecha_inicio', $anio)
            ->whereNotIn('estado', [
                PermisoSolicitud::ESTADO_RECHAZADO,
                PermisoSolicitud::ESTADO_ANULADO,
            ]);

        if ($excluirSolicitudId !== null && $excluirSolicitudId > 0) {
            $query->where('id', '!=', $excluirSolicitudId);
        }

        $solicitudesActivas = $query->get();

        $usadosMes = 0.0;
        $usadosAnio = 0.0;

        foreach ($solicitudesActivas as $sol) {
            if (! self::esSinGoce($sol->tipo_permiso)) {
                continue;
            }

            $dias = (float) ($sol->dias_solicitados ?? 0.0);
            $fechaInicio = Carbon::parse($sol->fecha_inicio);

            if ((int) $fechaInicio->year === $anio) {
                $usadosAnio += $dias;
                if ((int) $fechaInicio->month === $mesEvaluar) {
                    $usadosMes += $dias;
                }
            }
        }

        return [
            'tope_mensual' => 30.0,
            'usados_mes' => round($usadosMes, 1),
            'dias_mes_disponibles' => max(0.0, round(30.0 - $usadosMes, 1)),
            'tope_anual' => 90.0,
            'usados_anio' => round($usadosAnio, 1),
            'dias_anio_disponibles' => max(0.0, round(90.0 - $usadosAnio, 1)),
        ];
    }

    /**
     * Busca el registro de saldo de un usuario (normalizado a minúsculas) con bloqueo opcional.
     */
    protected function buscarSaldoUsuario(string $userId, int $anio, string $tipoSaldo, bool $forUpdate = false): ?PermisoSaldo
    {
        $userLower = strtolower(trim($userId));

        $query = PermisoSaldo::query()
            ->where('insamu_user_id', $userLower)
            ->where('anio', $anio)
            ->where('tipo_permiso', $tipoSaldo);

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    /**
     * Crear una nueva solicitud de permiso administrativo previa validación de saldo.
     */
    public function crearSolicitud(array $datos): PermisoSolicitud
    {
        $fechasSeleccionadas = $this->solapamientoValidator->normalizarFechas($datos['fechas_seleccionadas'] ?? null);
        if (! empty($fechasSeleccionadas)) {
            $datos['fechas_seleccionadas'] = $fechasSeleccionadas;
            $datos['fecha_inicio'] = $fechasSeleccionadas[0];
            $datos['fecha_fin'] = $fechasSeleccionadas[count($fechasSeleccionadas) - 1];
        }

        $fechaInicio = Carbon::parse($datos['fecha_inicio']);
        $fechaFin = Carbon::parse($datos['fecha_fin']);

        $openFrom = trim((string) config('insamu.submissions_open_from', ''));
        if ($openFrom !== '' && now()->format('Y-m-d') < $openFrom) {
            $openFormatted = Carbon::parse($openFrom)->format('d/m/Y');

            throw ValidationException::withMessages([
                'fecha_inicio' => [
                    "La recepción de solicitudes inicia el {$openFormatted}. Los permisos para este año deben tramitarse manualmente según el flujo actual.",
                ],
            ]);
        }

        $minPermitDate = trim((string) config('insamu.min_permit_date', ''));
        if ($minPermitDate !== '') {
            $fechasAValidar = ! empty($fechasSeleccionadas)
                ? $fechasSeleccionadas
                : [$fechaInicio->format('Y-m-d'), $fechaFin->format('Y-m-d')];

            foreach ($fechasAValidar as $fechaAValidar) {
                if ($fechaAValidar < $minPermitDate) {
                    $minFormatted = Carbon::parse($minPermitDate)->format('d/m/Y');

                    throw ValidationException::withMessages([
                        'fecha_inicio' => [
                            "Solo se reciben solicitudes con fecha desde el {$minFormatted} en adelante. Los permisos para este año deben tramitarse manualmente según el flujo actual.",
                        ],
                    ]);
                }
            }
        }

        $anio = $fechaInicio->year;
        $mes = $fechaInicio->month;
        $userId = strtolower(trim((string) $datos['insamu_user_id']));
        $datos['insamu_user_id'] = $userId;

        $tipoPermisoRaw = (string) ($datos['tipo_permiso'] ?? 'administrativo');
        $tipoSaldo = PermisoSaldo::normalizarTipoPermiso($tipoPermisoRaw);
        $esSinGoce = self::esSinGoce($tipoPermisoRaw);
        $esCapAuto = self::esCapacitacionAutogestionada($tipoPermisoRaw);
        $requiereFirmaAlcaldia = ! empty($datos['requiere_firma_alcaldia']);

        // Vencimiento estricto: Los días administrativos caducan el 31 de diciembre.
        if ($tipoSaldo === PermisoSaldo::TIPO_ADMINISTRATIVO) {
            if ($anio < now()->year) {
                throw ValidationException::withMessages([
                    'fecha_inicio' => [
                        "El saldo de días administrativos del año {$anio} caducó el 31 de diciembre de dicho año. Los días no utilizados no se traspasan ni pueden ser solicitados.",
                    ],
                ]);
            }

            if ($fechaFin->year !== $anio) {
                throw ValidationException::withMessages([
                    'fecha_fin' => [
                        'Los permisos administrativos no pueden extenderse entre distintos años calendario debido al vencimiento estricto al 31 de diciembre.',
                    ],
                ]);
            }
        }

        $diasSolicitados = (float) ($datos['dias_solicitados'] ?? 0.0);
        $horasSolicitadas = isset($datos['horas_solicitadas']) ? (float) $datos['horas_solicitadas'] : null;
        $horariosPorDia = $this->normalizarHorariosPorDia($datos['horarios_por_dia'] ?? null);

        if ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO && $horasSolicitadas === null) {
            $horasSolicitadas = $diasSolicitados;
        }

        $cantidadADescontar = ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO)
            ? ($horasSolicitadas ?? 0.0)
            : $diasSolicitados;

        $unidad = ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO) ? 'horas' : 'días';
        $jornada = (string) ($datos['jornada'] ?? ($diasSolicitados == 0.5 ? 'Mañana' : (! empty($horasSolicitadas) || ! empty($horariosPorDia) ? 'Horas' : 'Completa')));

        if ($esCapAuto) {
            $this->validarReglasCapacitacionAutogestionada($jornada, $diasSolicitados);
        }

        return DB::transaction(function () use ($datos, $userId, $anio, $mes, $tipoSaldo, $esSinGoce, $esCapAuto, $requiereFirmaAlcaldia, $diasSolicitados, $horasSolicitadas, $horariosPorDia, $cantidadADescontar, $unidad, $jornada, $fechasSeleccionadas) {
            // 0. Validar solapamientos dentro de la transacción para evitar condiciones de carrera
            $this->solapamientoValidator->validar(
                $userId,
                $datos['rut_solicitante'] ?? null,
                (string) $datos['fecha_inicio'],
                (string) $datos['fecha_fin'],
                $jornada,
                $diasSolicitados,
                $horasSolicitadas,
                $datos['hora_desde'] ?? null,
                $datos['hora_hasta'] ?? null,
                ! empty($fechasSeleccionadas) ? $fechasSeleccionadas : null,
                null,
                ! empty($horariosPorDia) ? $horariosPorDia : null
            );

            // 1. Validar topes de Permiso Sin Goce de Remuneraciones (30 días/mes, 90 días/año)
            if ($esSinGoce) {
                $usoSinGoce = self::calcularUsoSinGoce($userId, $anio, $mes);

                if ($diasSolicitados > $usoSinGoce['dias_mes_disponibles']) {
                    throw ValidationException::withMessages([
                        'dias_solicitados' => [
                            "Excede el tope mensual de 30 días para Permiso Sin Goce de Remuneraciones. Disponibles este mes: {$usoSinGoce['dias_mes_disponibles']} días.",
                        ],
                    ]);
                }

                if ($diasSolicitados > $usoSinGoce['dias_anio_disponibles']) {
                    throw ValidationException::withMessages([
                        'dias_solicitados' => [
                            "Excede el tope anual de 90 días para Permiso Sin Goce de Remuneraciones. Disponibles este año: {$usoSinGoce['dias_anio_disponibles']} días.",
                        ],
                    ]);
                }
            }

            // 1b. Validar tope anual de Capacitación Auto-Gestionada (máx. 5 días/año, jornada completa)
            if ($esCapAuto) {
                $usoCap = self::calcularUsoCapacitacionAutogestionada($userId, $anio);

                if ($diasSolicitados > $usoCap['dias_anio_disponibles']) {
                    throw ValidationException::withMessages([
                        'dias_solicitados' => [
                            "La Capacitación Auto-Gestionada tiene un límite de 5 días anuales (jornada completa). Disponibles en {$anio}: {$usoCap['dias_anio_disponibles']} días.",
                        ],
                    ]);
                }
            }

            // 2. Validar estrictamente existencia de saldo y cupo disponible si el permiso requiere saldo (con bloqueo de fila)
            if ($tipoSaldo !== null) {
                $saldo = $this->buscarSaldoUsuario($userId, $anio, $tipoSaldo, true);

                // Automatización 1 de enero: Días administrativos siempre disponibles con 6 días por defecto
                if (! $saldo && $tipoSaldo === PermisoSaldo::TIPO_ADMINISTRATIVO) {
                    $saldo = PermisoSaldo::obtenerOCrear($userId, $anio, PermisoSaldo::TIPO_ADMINISTRATIVO, 6.0, true);
                }

                if (! $saldo) {
                    throw ValidationException::withMessages([
                        'saldo' => [
                            'Saldo anual no configurado. Por favor, regularice su situación con Recursos Humanos antes de solicitar este permiso.',
                        ],
                    ]);
                }

                if (! $saldo->tieneSaldoSuficiente($cantidadADescontar)) {
                    $campoError = ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO) ? 'horas_solicitadas' : 'dias_solicitados';
                    throw ValidationException::withMessages([
                        $campoError => [
                            "Saldo insuficiente de {$saldo->tipo_permiso} para el año {$anio}. {$unidad} disponibles: {$saldo->cantidad_disponible}, solicitadas: {$cantidadADescontar}.",
                        ],
                    ]);
                }

                $saldo->descontarCantidad($cantidadADescontar);
            }

            // 3. Normalizar circuito completo de visadores (o flujo Alcaldía para Dirección DESAM)
            $visadoresInput = is_array($datos['visadores'] ?? null) ? array_values($datos['visadores']) : [];
            $tieneCircuitoExplicito = ! $requiereFirmaAlcaldia && ! empty($visadoresInput);
            $visadoresCircuit = [];
            $esDireccionInicial = false;
            $rolFirmaInicial = 'Jefatura';

            if ($requiereFirmaAlcaldia) {
                $estadoInicial = PermisoSolicitud::ESTADO_PENDIENTE_ALCALDIA;
                $visadoresCircuit = [
                    [
                        'orden' => 1,
                        'rol' => 'direccion_desam_solicitante',
                        'rol_label' => 'Dirección DESAM (Solicitante)',
                        'email' => $userId,
                        'nombre' => (string) ($datos['nombre_solicitante'] ?? 'Dirección DESAM'),
                        'rut' => (string) ($datos['rut_solicitante'] ?? ''),
                        'cargo' => (string) ($datos['cargo_solicitante'] ?? 'Dirección DESAM'),
                        'es_subrogante' => (bool) ($datos['es_subrogante'] ?? false),
                        'firmado' => true,
                        'fecha_firma' => now()->toIso8601String(),
                    ],
                ];
            } elseif ($tieneCircuitoExplicito) {
                foreach ($visadoresInput as $idx => $v) {
                    $rol = (string) ($v['rol'] ?? ($idx === 0 ? ($datos['rol_firma'] ?? 'visador') : 'direccion_desam'));
                    $rolLabel = (string) ($v['rol_label'] ?? match ($rol) {
                        'visador_adicional' => 'Visador Adicional',
                        'direccion_cesfam' => 'Dirección CESFAM',
                        'direccion_desam' => 'Dirección DESAM',
                        default => 'Visador',
                    });

                    $visadoresCircuit[] = [
                        'orden' => $idx + 1,
                        'rol' => $rol,
                        'rol_label' => $rolLabel,
                        'email' => trim((string) ($v['email'] ?? '')),
                        'nombre' => (string) ($v['nombre'] ?? 'Visador'),
                        'rut' => (string) ($v['rut'] ?? ''),
                        'cargo' => (string) ($v['cargo'] ?? $rolLabel),
                        'es_subrogante' => (bool) ($v['es_subrogante'] ?? false),
                        'firmado' => false,
                        'fecha_firma' => null,
                    ];
                }

                $primerVisador = $visadoresCircuit[0];
                $totalPasos = count($visadoresCircuit);
                $esUnicoPasoDireccion = ($totalPasos === 1) && (
                    in_array(strtolower($primerVisador['rol']), ['dirección', 'direccion', 'direccion_desam'], true)
                    || str_contains(strtolower($primerVisador['cargo']), 'director')
                );

                $estadoInicial = $esUnicoPasoDireccion
                    ? PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION
                    : PermisoSolicitud::ESTADO_PENDIENTE_VISATURA;
            } else {
                $esDireccionInicial = in_array(strtolower((string) ($datos['rol_firma'] ?? '')), ['dirección', 'direccion', 'direccion_cesfam', 'direccion_desam'], true)
                    || str_contains(strtolower((string) ($datos['cargo_visador'] ?? '')), 'director')
                    || str_contains(strtolower((string) ($datos['cargo_visador'] ?? '')), 'dirección');

                $estadoInicial = $esDireccionInicial ? PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION : PermisoSolicitud::ESTADO_PENDIENTE_VISATURA;
                $rolFirmaInicial = $esDireccionInicial ? 'Dirección' : ($datos['rol_firma'] ?? 'Jefatura');
            }

            // 4. Crear registro de solicitud con todos los metadatos
            $solicitud = PermisoSolicitud::create([
                'insamu_user_id' => $userId,
                'nombre_solicitante' => $datos['nombre_solicitante'] ?? null,
                'rut_solicitante' => $datos['rut_solicitante'] ?? null,
                'cargo_solicitante' => $datos['cargo_solicitante'] ?? null,
                'unidad_solicitante' => $datos['unidad_solicitante'] ?? null,
                'tipo_permiso' => $datos['tipo_permiso'] ?? 'Permiso Administrativo',
                'fecha_inicio' => $datos['fecha_inicio'],
                'fecha_fin' => $datos['fecha_fin'],
                'fechas_seleccionadas' => ! empty($datos['fechas_seleccionadas']) ? $datos['fechas_seleccionadas'] : null,
                'horarios_por_dia' => ! empty($horariosPorDia) ? $horariosPorDia : null,
                'dias_solicitados' => $diasSolicitados,
                'horas_solicitadas' => $horasSolicitadas,
                'jornada' => $jornada,
                'hora_desde' => $datos['hora_desde'] ?? ($horariosPorDia[0]['hora_desde'] ?? null),
                'hora_hasta' => $datos['hora_hasta'] ?? ($horariosPorDia[0]['hora_hasta'] ?? null),
                'parentesco_fallecimiento' => $datos['parentesco_fallecimiento'] ?? null,
                'estado' => $estadoInicial,
                'motivo' => $datos['motivo'] ?? null,
                'localidad_ciudad' => $datos['localidad_ciudad'] ?? null,
                'archivo_adjunto_url' => $datos['archivo_adjunto_url'] ?? null,
                'archivo_adjunto_nombre' => $datos['archivo_adjunto_nombre'] ?? null,
                'visadores' => ($tieneCircuitoExplicito || $requiereFirmaAlcaldia) ? $visadoresCircuit : null,
                'requiere_firma_alcaldia' => $requiereFirmaAlcaldia,
            ]);

            // 5. Crear registros de trazabilidad de firma
            $primeraFirma = null;
            if ($requiereFirmaAlcaldia) {
                $primeraFirma = PermisoTrazabilidadFirma::create([
                    'permiso_id' => $solicitud->id,
                    'orden' => 1,
                    'insamu_visador_id' => $userId,
                    'nombre_visador' => $datos['nombre_solicitante'] ?? 'Dirección DESAM',
                    'rut_visador' => $datos['rut_solicitante'] ?? null,
                    'cargo_visador' => $datos['cargo_solicitante'] ?? 'Dirección DESAM',
                    'rol_firma' => 'Dirección DESAM (Solicitante)',
                    'estado_firma' => 'aprobado',
                    'es_subrogante' => (bool) ($datos['es_subrogante'] ?? false),
                    'observaciones' => 'Firmado con PIN al emitir la solicitud; derivado a Secretaría DESAM para firma física de Alcaldía.',
                    'fecha_accion' => now(),
                    'token_correo' => PermisoTrazabilidadFirma::generarToken(),
                ]);
            } elseif ($tieneCircuitoExplicito) {
                foreach ($visadoresCircuit as $paso) {
                    $firmaCreada = PermisoTrazabilidadFirma::create([
                        'permiso_id' => $solicitud->id,
                        'orden' => (int) $paso['orden'],
                        'insamu_visador_id' => $paso['email'] ?: ($datos['insamu_visador_id'] ?? 'visador'),
                        'nombre_visador' => $paso['nombre'] ?: null,
                        'rut_visador' => $paso['rut'] ?: null,
                        'cargo_visador' => $paso['cargo'] ?: $paso['rol_label'],
                        'rol_firma' => $paso['rol'],
                        'estado_firma' => 'pendiente',
                        'es_subrogante' => (bool) ($paso['es_subrogante'] ?? false),
                        'token_correo' => PermisoTrazabilidadFirma::generarToken(),
                    ]);

                    if ($primeraFirma === null) {
                        $primeraFirma = $firmaCreada;
                    }
                }
            } else {
                $primeraFirma = PermisoTrazabilidadFirma::create([
                    'permiso_id' => $solicitud->id,
                    'orden' => 1,
                    'insamu_visador_id' => trim((string) $datos['insamu_visador_id']),
                    'nombre_visador' => $datos['nombre_visador'] ?? null,
                    'rut_visador' => $datos['rut_visador'] ?? null,
                    'cargo_visador' => $datos['cargo_visador'] ?? ($esDireccionInicial ? 'Dirección' : 'Jefatura Directa'),
                    'rol_firma' => $rolFirmaInicial,
                    'estado_firma' => 'pendiente',
                    'es_subrogante' => (bool) ($datos['es_subrogante'] ?? false),
                    'token_correo' => PermisoTrazabilidadFirma::generarToken(),
                ]);
            }

            // 6. Registrar log de auditoría
            LogSistema::registrar(
                'CREACION_SOLICITUD',
                $solicitud->insamu_user_id,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'dias_solicitados' => $diasSolicitados,
                    'horas_solicitadas' => $horasSolicitadas,
                    'jornada' => $solicitud->jornada,
                    'fecha_inicio' => $solicitud->fecha_inicio,
                    'fecha_fin' => $solicitud->fecha_fin,
                    'fechas_seleccionadas' => $solicitud->fechas_seleccionadas,
                    'horarios_por_dia' => $solicitud->horarios_por_dia,
                    'requiere_firma_alcaldia' => $requiereFirmaAlcaldia,
                    'visador_inicial_id' => $primeraFirma?->insamu_visador_id,
                    'total_visadores' => $tieneCircuitoExplicito ? count($visadoresCircuit) : 1,
                    'token_generado' => ! empty($primeraFirma?->token_correo),
                    'tiene_adjunto' => ! empty($solicitud->archivo_adjunto_url),
                ]
            );

            return $solicitud->load(['firmas', 'cometidos']);
        });
    }

    /**
     * Determina la etapa jerárquica de un rol de firma:
     * Etapa 1: Visadores / Jefaturas directas (pueden firmar en cualquier orden entre sí).
     * Etapa 2: Dirección CESFAM (requiere que toda la Etapa 1 haya firmado).
     * Etapa 3: Dirección DESAM / Dirección General (requiere que Etapas 1 y 2 hayan firmado).
     */
    public static function resolverEtapaRol(?string $rol): int
    {
        $norm = mb_strtolower(trim((string) $rol));

        if (in_array($norm, [
            'direccion_cesfam',
            'direccion_cesfam_donihue',
            'direccion_cesfam_lo_miranda',
            'dirección cesfam',
            'direccion cesfam',
            'dirección cesfam doñihue',
            'dirección cesfam lo miranda',
        ], true)) {
            return 2;
        }

        if (in_array($norm, ['direccion_desam', 'dirección desam', 'direccion desam', 'direccion', 'dirección', 'direccion_general', 'direccion_comunal'], true)) {
            return 3;
        }

        return 1;
    }

    /**
     * Procesar la confirmación de Firma Electrónica Simple (FES) vía PIN validado en INSAMU.
     */
    public function confirmarFirma(array $datos): PermisoSolicitud
    {
        return DB::transaction(function () use ($datos) {
            $firma = null;

            if (! empty($datos['token_correo'])) {
                $firma = PermisoTrazabilidadFirma::query()
                    ->where('estado_firma', 'pendiente')
                    ->where('token_correo', $datos['token_correo'])
                    ->orderBy('orden', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->first();

                if ($firma) {
                    $etapaActivaToken = PermisoTrazabilidadFirma::query()
                        ->where('permiso_id', $firma->permiso_id)
                        ->where('estado_firma', 'pendiente')
                        ->lockForUpdate()
                        ->get()
                        ->map(fn (PermisoTrazabilidadFirma $f) => self::resolverEtapaRol($f->rol_firma))
                        ->min();

                    if ($etapaActivaToken !== null && self::resolverEtapaRol($firma->rol_firma) !== $etapaActivaToken) {
                        throw new Exception('No se puede firmar esta etapa mientras existan visaturas previas pendientes.');
                    }
                }
            }

            if (! $firma && ! empty($datos['permiso_id'])) {
                $permisoId = (int) $datos['permiso_id'];
                $visId = trim((string) ($datos['insamu_visador_id'] ?? ''));
                $visIdLower = strtolower($visId);
                $cleanRut = strtolower(preg_replace('/[^0-9kK]/', '', (string) ($datos['rut_firmante'] ?? $visId)));

                $pendientes = PermisoTrazabilidadFirma::query()
                    ->where('permiso_id', $permisoId)
                    ->where('estado_firma', 'pendiente')
                    ->orderBy('orden', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->get();

                if ($pendientes->isNotEmpty()) {
                    $etapaActiva = $pendientes
                        ->map(fn (PermisoTrazabilidadFirma $f) => self::resolverEtapaRol($f->rol_firma))
                        ->min();

                    $pendientesEtapa = $pendientes->filter(
                        fn (PermisoTrazabilidadFirma $f) => self::resolverEtapaRol($f->rol_firma) === $etapaActiva
                    );

                    $coincideConFirmante = function (PermisoTrazabilidadFirma $f) use ($visId, $visIdLower, $cleanRut): bool {
                        $fVisId = trim((string) $f->insamu_visador_id);
                        $fVisLower = strtolower($fVisId);
                        $fRutClean = strtolower(preg_replace('/[^0-9kK]/', '', (string) $f->rut_visador));

                        if ($visIdLower !== '' && ($fVisId === $visId || $fVisLower === $visIdLower)) {
                            return true;
                        }

                        if ($cleanRut !== '' && $fRutClean !== '' && $fRutClean === $cleanRut) {
                            return true;
                        }

                        if (in_array($fVisLower, ['direccion_general', 'direccion_comunal'], true)) {
                            return true;
                        }

                        return false;
                    };

                    $firma = $pendientesEtapa->first($coincideConFirmante);

                    if (! $firma && ! empty($datos['es_subrogante']) && (bool) $datos['es_subrogante'] === true && $pendientesEtapa->count() === 1) {
                        $firma = $pendientesEtapa->first();
                    }

                    if (! $firma) {
                        $firmaEnEtapaPosterior = $pendientes->first($coincideConFirmante);
                        if ($firmaEnEtapaPosterior) {
                            throw new Exception('No se puede firmar esta etapa mientras existan visaturas previas pendientes.');
                        }

                        throw new Exception('El usuario indicado no corresponde a un visador autorizado en la etapa activa de esta solicitud.');
                    }
                }
            }

            if (! $firma) {
                throw new Exception('No se encontró una firma pendiente válida para esta solicitud.');
            }

            if (in_array($firma->insamu_visador_id, ['direccion_general', 'direccion_comunal'], true) && ! empty($datos['insamu_visador_id'])) {
                $firma->insamu_visador_id = trim((string) $datos['insamu_visador_id']);
            }

            $solicitud = PermisoSolicitud::query()
                ->whereKey($firma->permiso_id)
                ->lockForUpdate()
                ->firstOrFail();

            $solicitanteIdLower = strtolower(trim((string) $solicitud->insamu_user_id));
            $solicitanteRutClean = strtolower(preg_replace('/[^0-9kK]/', '', (string) $solicitud->rut_solicitante));
            $firmanteIdLower = strtolower(trim((string) ($datos['insamu_visador_id'] ?? $firma->insamu_visador_id ?? '')));
            $firmanteRutClean = strtolower(preg_replace('/[^0-9kK]/', '', (string) ($datos['rut_firmante'] ?? $firma->rut_visador ?? '')));

            if (
                ($firmanteIdLower !== '' && $solicitanteIdLower !== '' && $firmanteIdLower === $solicitanteIdLower)
                || ($firmanteRutClean !== '' && $solicitanteRutClean !== '' && $firmanteRutClean === $solicitanteRutClean)
            ) {
                throw new Exception('El funcionario solicitante no puede visar ni firmar su propia solicitud de permiso.');
            }

            if (in_array($solicitud->estado, [
                PermisoSolicitud::ESTADO_ANULADO,
                PermisoSolicitud::ESTADO_RECHAZADO,
                PermisoSolicitud::ESTADO_PENDIENTE_ANULACION,
            ], true)) {
                throw new Exception("La solicitud se encuentra en estado '{$solicitud->estado}' y no permite firmas.");
            }

            $accion = strtolower($datos['accion'] ?? 'aprobar');
            $datosVisador = [
                'nombre' => $datos['nombre_firmante'] ?? $firma->nombre_visador,
                'rut' => $datos['rut_firmante'] ?? $firma->rut_visador,
                'cargo' => $datos['cargo_firmante'] ?? $firma->cargo_visador,
                'observaciones' => $datos['observaciones'] ?? null,
            ];

            if (array_key_exists('es_subrogante', $datos)) {
                $datosVisador['es_subrogante'] = (bool) $datos['es_subrogante'];
            }

            if ($accion === 'aprobar') {
                $firma->registrarAprobacion($datosVisador);

                $visadores = is_array($solicitud->visadores) ? $solicitud->visadores : [];
                $cambiosPaso = [
                    'firmado' => true,
                    'fecha_firma' => ($firma->fecha_accion ?? now())->toIso8601String(),
                    'firmado_por_nombre' => $firma->nombre_visador,
                    'firmado_por_email' => $firma->insamu_visador_id,
                    'firmado_por_rut' => $firma->rut_visador,
                    'es_subrogante' => (bool) $firma->es_subrogante,
                ];
                if (! empty($firma->observaciones)) {
                    $cambiosPaso['observaciones'] = $firma->observaciones;
                }

                $this->actualizarPasoEnVisadores(
                    $solicitud,
                    (int) $firma->orden,
                    $firma->insamu_visador_id,
                    $firma->rol_firma,
                    $cambiosPaso
                );

                // Verificar si quedan más firmas pendientes en el circuito
                $firmasPendientesRestantes = PermisoTrazabilidadFirma::query()
                    ->where('permiso_id', $solicitud->id)
                    ->where('estado_firma', 'pendiente')
                    ->orderBy('orden', 'asc')
                    ->orderBy('id', 'asc')
                    ->get();

                if ($firmasPendientesRestantes->isEmpty()) {
                    $esFirmaDireccion = self::resolverEtapaRol($firma->rol_firma) === 3
                        || in_array(strtolower((string) $firma->insamu_visador_id), ['direccion_general', 'direccion_comunal'], true);

                    if (empty($visadores) && $solicitud->estado === PermisoSolicitud::ESTADO_PENDIENTE_VISATURA && ! $esFirmaDireccion) {
                        $solicitud->estado = PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION;
                        PermisoTrazabilidadFirma::create([
                            'permiso_id' => $solicitud->id,
                            'orden' => ((int) $firma->orden) + 1,
                            'insamu_visador_id' => trim((string) ($datos['siguiente_visador_id'] ?? 'direccion_general')),
                            'nombre_visador' => $datos['siguiente_nombre_visador'] ?? 'Dirección General',
                            'rut_visador' => $datos['siguiente_rut_visador'] ?? null,
                            'cargo_visador' => $datos['siguiente_cargo_visador'] ?? 'Director(a)',
                            'rol_firma' => 'Dirección',
                            'estado_firma' => 'pendiente',
                            'es_subrogante' => false,
                            'token_correo' => PermisoTrazabilidadFirma::generarToken(),
                        ]);
                    } else {
                        $solicitud->estado = PermisoSolicitud::ESTADO_EN_RRHH;
                    }
                } else {
                    $etapaSiguiente = $firmasPendientesRestantes
                        ->map(fn (PermisoTrazabilidadFirma $f) => self::resolverEtapaRol($f->rol_firma))
                        ->min();

                    if ($etapaSiguiente === 3) {
                        $solicitud->estado = PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION;
                    } else {
                        $solicitud->estado = PermisoSolicitud::ESTADO_PENDIENTE_VISATURA;
                    }
                }

                $solicitud->save();

                LogSistema::registrar(
                    'FIRMA_ELECTRONICA_APROBADA',
                    $firma->insamu_visador_id,
                    'permisos_solicitudes',
                    $solicitud->id,
                    [
                        'orden' => $firma->orden,
                        'rol_firma' => $firma->rol_firma,
                        'es_subrogante' => $firma->es_subrogante,
                        'observaciones' => $firma->observaciones,
                        'firmas_pendientes_restantes' => $firmasPendientesRestantes->count(),
                        'nuevo_estado' => $solicitud->estado,
                    ]
                );
            } elseif ($accion === 'rechazar') {
                $motivo = $datos['motivo_rechazo'] ?? 'Rechazado sin motivo especificado';
                $firma->registrarRechazo($motivo, $datosVisador);

                PermisoTrazabilidadFirma::query()
                    ->where('permiso_id', $solicitud->id)
                    ->where('estado_firma', 'pendiente')
                    ->update(['token_correo' => null]);

                $solicitud->estado = PermisoSolicitud::ESTADO_RECHAZADO;
                $solicitud->save();

                $tipoSaldo = $solicitud->tipo_saldo;
                if ($tipoSaldo !== null) {
                    $saldo = $this->buscarSaldoUsuario($solicitud->insamu_user_id, $solicitud->anio_imputacion, $tipoSaldo, true);
                    $saldo?->restituirCantidad($solicitud->cantidad_solicitada);
                }

                LogSistema::registrar(
                    'FIRMA_ELECTRONICA_RECHAZADA',
                    $firma->insamu_visador_id,
                    'permisos_solicitudes',
                    $solicitud->id,
                    [
                        'rol_firma' => $firma->rol_firma,
                        'motivo_rechazo' => $motivo,
                        'cantidad_restituida' => $solicitud->cantidad_solicitada,
                        'tipo_saldo' => $tipoSaldo,
                    ]
                );
            } elseif ($accion === 'devolver') {
                $observacion = trim((string) ($datos['observaciones'] ?? $datos['motivo_rechazo'] ?? ''));
                if ($observacion === '') {
                    throw new Exception('Debe indicar una observación para devolver la solicitud.');
                }

                $firma->registrarDevolucion($observacion, $datosVisador);

                // Invalida firmas previas aprobadas y restantes pendientes (preservando historial)
                PermisoTrazabilidadFirma::query()
                    ->where('permiso_id', $solicitud->id)
                    ->where('id', '!=', $firma->id)
                    ->whereIn('estado_firma', ['aprobado', 'pendiente'])
                    ->update([
                        'estado_firma' => 'invalidado',
                        'token_correo' => null,
                    ]);

                $this->marcarVisadoresComoNoFirmados($solicitud);

                $solicitud->estado = PermisoSolicitud::ESTADO_DEVUELTO_OBSERVACIONES;
                $solicitud->devuelto_por = $datosVisador['nombre'] ?? $firma->nombre_visador ?? $firma->insamu_visador_id;
                $solicitud->devuelto_por_email = $firma->insamu_visador_id;
                $solicitud->devuelto_por_cargo = $datosVisador['cargo'] ?? $firma->cargo_visador ?? $firma->rol_firma;
                $solicitud->devuelto_en = now();
                $solicitud->observacion_devolucion = $observacion;
                $solicitud->save();

                LogSistema::registrar(
                    'PERMISO_DEVUELTO_OBSERVACIONES',
                    $firma->insamu_visador_id,
                    'permisos_solicitudes',
                    $solicitud->id,
                    [
                        'rol_firma' => $firma->rol_firma,
                        'observacion' => $observacion,
                        'saldo_bloqueado' => true,
                    ]
                );
            } else {
                throw new Exception("Acción no reconocida: {$accion}. Use 'aprobar', 'rechazar' o 'devolver'.");
            }

            return $solicitud->fresh(['firmas', 'cometidos']);
        });
    }

    /**
     * Subrogancia autogestionada: cambiar visador de un paso pendiente del circuito.
     * Invalida de inmediato el token_correo original y genera uno nuevo para el subrogante.
     */
    public function subrogarVisador(PermisoSolicitud $solicitud, array $datos): array
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $solicitud->esPendiente()) {
                throw new Exception("Solo se puede asignar subrogante mientras la solicitud esté en estado pendiente ('{$solicitud->estado}').");
            }

            $targetEmail = strtolower(trim((string) ($datos['target_visador_email'] ?? '')));
            $targetRol = trim((string) ($datos['target_rol'] ?? ''));
            $targetOrden = isset($datos['target_orden']) ? (int) $datos['target_orden'] : null;

            $query = PermisoTrazabilidadFirma::query()
                ->where('permiso_id', $solicitud->id)
                ->where('estado_firma', 'pendiente');

            if ($targetOrden !== null && $targetOrden > 0) {
                $query->where('orden', $targetOrden);
            } elseif ($targetRol !== '') {
                $query->where('rol_firma', $targetRol);
            } elseif ($targetEmail !== '') {
                $query->where('insamu_visador_id', $targetEmail);
            }

            /** @var PermisoTrazabilidadFirma|null $firmaPendiente */
            $firmaPendiente = $query->orderBy('orden', 'asc')->orderBy('id', 'asc')->lockForUpdate()->first();

            if (! $firmaPendiente) {
                $firmaPendiente = PermisoTrazabilidadFirma::query()
                    ->where('permiso_id', $solicitud->id)
                    ->where('estado_firma', 'pendiente')
                    ->orderBy('orden', 'asc')
                    ->orderBy('id', 'asc')
                    ->lockForUpdate()
                    ->first();
            }

            if (! $firmaPendiente) {
                throw new Exception('No existe una firma pendiente para subrogar en esta solicitud.');
            }

            $tokenOriginal = $firmaPendiente->token_correo;
            $visadorOriginalId = $firmaPendiente->insamu_visador_id;
            $ordenPaso = (int) ($firmaPendiente->orden ?: 1);
            $rol = $firmaPendiente->rol_firma;
            $cargo = $datos['nuevo_cargo_visador'] ?? $firmaPendiente->cargo_visador ?? $rol;
            $nuevoVisadorEmail = trim((string) $datos['nuevo_visador_id']);
            $nuevoVisadorLower = strtolower($nuevoVisadorEmail);
            $nuevoRutClean = strtolower(preg_replace('/[^0-9kK]/', '', (string) ($datos['nuevo_rut_visador'] ?? '')));
            $esSubrogante = array_key_exists('es_subrogante', $datos) ? (bool) $datos['es_subrogante'] : true;

            $solicitanteIdLower = strtolower(trim((string) $solicitud->insamu_user_id));
            $solicitanteRutClean = strtolower(preg_replace('/[^0-9kK]/', '', (string) $solicitud->rut_solicitante));

            $this->validarPropietario(
                $solicitud,
                $datos,
                'Solo el funcionario creador de la solicitud tiene autorización para modificar los visadores.'
            );

            if (
                ($nuevoVisadorLower !== '' && $solicitanteIdLower !== '' && $nuevoVisadorLower === $solicitanteIdLower)
                || ($nuevoRutClean !== '' && $solicitanteRutClean !== '' && $nuevoRutClean === $solicitanteRutClean)
            ) {
                throw new Exception('El funcionario solicitante no puede asignarse a sí mismo como visador o subrogante.');
            }

            $duplicadoEnOtroPaso = PermisoTrazabilidadFirma::query()
                ->where('permiso_id', $solicitud->id)
                ->whereIn('estado_firma', ['pendiente', 'aprobado'])
                ->where('id', '!=', $firmaPendiente->id)
                ->where('orden', '!=', $ordenPaso)
                ->where(function ($q) use ($nuevoVisadorLower, $nuevoRutClean) {
                    $q->where('insamu_visador_id', $nuevoVisadorLower);
                    if ($nuevoRutClean !== '') {
                        $q->orWhereRaw("REPLACE(REPLACE(LOWER(rut_visador), '.', ''), '-', '') = ?", [$nuevoRutClean]);
                    }
                })
                ->exists();

            if ($duplicadoEnOtroPaso) {
                throw new Exception('El funcionario seleccionado ya forma parte de otra etapa del circuito de firmas de esta solicitud.');
            }

            // Invalida inmediatamente el token_correo del visador original
            $firmaPendiente->token_correo = null;
            $firmaPendiente->estado_firma = 'subrogado';
            $firmaPendiente->motivo_rechazo = 'Subrogado por: '.($datos['nuevo_nombre_visador'] ?? $nuevoVisadorEmail);
            $firmaPendiente->save();

            // Genera nuevo registro para el subrogante conservando el mismo orden del circuito
            $nuevoToken = PermisoTrazabilidadFirma::generarToken();
            $nuevaFirma = PermisoTrazabilidadFirma::create([
                'permiso_id' => $solicitud->id,
                'orden' => $ordenPaso,
                'insamu_visador_id' => $nuevoVisadorEmail,
                'nombre_visador' => $datos['nuevo_nombre_visador'] ?? null,
                'rut_visador' => $datos['nuevo_rut_visador'] ?? null,
                'cargo_visador' => $cargo,
                'rol_firma' => $rol,
                'estado_firma' => 'pendiente',
                'es_subrogante' => $esSubrogante,
                'token_correo' => $nuevoToken,
            ]);

            // Sincronizar el array visadores en la solicitud para mantener coherencia total
            $cambiosSubrogancia = [
                'email' => $nuevoVisadorEmail,
                'cargo' => $cargo,
                'es_subrogante' => $esSubrogante,
            ];
            if (array_key_exists('nuevo_nombre_visador', $datos) && $datos['nuevo_nombre_visador'] !== null) {
                $cambiosSubrogancia['nombre'] = $datos['nuevo_nombre_visador'];
            }
            if (array_key_exists('nuevo_rut_visador', $datos) && $datos['nuevo_rut_visador'] !== null) {
                $cambiosSubrogancia['rut'] = $datos['nuevo_rut_visador'];
            }

            if ($this->actualizarPasoEnVisadores($solicitud, $ordenPaso, $visadorOriginalId, $rol, $cambiosSubrogancia)) {
                $solicitud->save();
            }

            // Auditoría del cambio de subrogancia
            LogSistema::registrar(
                'SUBROGANCIA_VISADOR',
                $solicitud->insamu_user_id,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'orden' => $ordenPaso,
                    'visador_anterior_id' => $visadorOriginalId,
                    'nuevo_visador_subrogante_id' => $nuevaFirma->insamu_visador_id,
                    'es_subrogante' => $esSubrogante,
                    'token_anterior_invalidado' => ! empty($tokenOriginal),
                    'nuevo_token_generado' => true,
                    'rol_firma' => $rol,
                ]
            );

            return [
                'solicitud' => $solicitud->fresh('firmas'),
                'firma_subrogante' => $nuevaFirma,
                'token_invalidado' => $tokenOriginal,
                'nuevo_token' => $nuevoToken,
            ];
        });
    }

    /**
     * Solicitar anulación de un permiso. Pone la solicitud en 'pendiente_anulacion' y bloquea el PDF.
     */
    public function solicitarAnulacion(PermisoSolicitud $solicitud, array $datos = []): PermisoSolicitud
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($solicitud->estado, [
                PermisoSolicitud::ESTADO_ANULADO,
                PermisoSolicitud::ESTADO_RECHAZADO,
                PermisoSolicitud::ESTADO_PENDIENTE_ANULACION,
            ], true)) {
                throw new Exception("La solicitud no puede ser enviada a anulación desde el estado '{$solicitud->estado}'.");
            }

            $this->validarPropietario(
                $solicitud,
                $datos,
                'Solo el funcionario solicitante puede solicitar la anulación de esta solicitud.'
            );

            $solicitud->estado_previo_anulacion = $solicitud->estado;
            $solicitud->estado = PermisoSolicitud::ESTADO_PENDIENTE_ANULACION;
            if (! empty($datos['motivo'])) {
                $solicitud->motivo_anulacion = $datos['motivo'];
            }
            $solicitud->solicitud_anulacion_en = now();
            $solicitud->save();

            LogSistema::registrar(
                'SOLICITUD_ANULACION',
                $datos['insamu_user_id'] ?? $solicitud->insamu_user_id,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'motivo_anulacion' => $solicitud->motivo_anulacion ?? 'Solicitud de anulación enviada por el usuario',
                    'estado_anterior' => $solicitud->estado_previo_anulacion,
                ]
            );

            return $solicitud->fresh(['firmas']);
        });
    }

    /**
     * Anulación directa instantánea de un permiso no decretado por el funcionario solicitante.
     * Restituye saldo inmediatamente y pasa la solicitud a estado 'anulado'.
     */
    public function anularDirecto(PermisoSolicitud $solicitud, array $datos = []): PermisoSolicitud
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($solicitud->estado, [
                PermisoSolicitud::ESTADO_ANULADO,
                PermisoSolicitud::ESTADO_RECHAZADO,
                PermisoSolicitud::ESTADO_PENDIENTE_ANULACION,
            ], true)) {
                throw new Exception("La solicitud ya se encuentra en estado '{$solicitud->estado}' y no admite anulación directa.");
            }

            if ($solicitud->estado === PermisoSolicitud::ESTADO_DECRETADO || ! empty($solicitud->decreto_numero)) {
                throw new Exception('El documento ya se encuentra decretado. Debe solicitar autorización formal a Recursos Humanos para anularlo.');
            }

            $this->validarPropietario(
                $solicitud,
                $datos,
                'Solo el funcionario solicitante puede anular esta solicitud.'
            );

            $solicitud->estado_previo_anulacion = $solicitud->estado;
            $solicitud->estado = PermisoSolicitud::ESTADO_ANULADO;
            if (! empty($datos['motivo'])) {
                $solicitud->motivo_anulacion = $datos['motivo'];
            }
            $solicitud->anulado_por = $datos['anulado_por'] ?? $datos['insamu_user_id'] ?? $solicitud->nombre_solicitante ?? 'Solicitante';
            $solicitud->anulado_en = now();
            $solicitud->save();

            // Restituir saldo inmediatamente (con bloqueo de fila)
            $tipoSaldo = $solicitud->tipo_saldo;
            if ($tipoSaldo !== null) {
                $saldo = $this->buscarSaldoUsuario($solicitud->insamu_user_id, $solicitud->anio_imputacion, $tipoSaldo, true);
                $saldo?->restituirCantidad($solicitud->cantidad_solicitada);
            }

            // Invalidar tokens pendientes de firma
            $solicitud->firmas()->where('estado_firma', 'pendiente')->update([
                'token_correo' => null,
            ]);

            LogSistema::registrar(
                'ANULACION_DIRECTA',
                $datos['insamu_user_id'] ?? $solicitud->insamu_user_id,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'motivo_anulacion' => $solicitud->motivo_anulacion ?? 'Anulación directa con PIN efectuada por el funcionario',
                    'anulado_por' => $solicitud->anulado_por,
                    'estado_anterior' => $solicitud->estado_previo_anulacion,
                    'cantidad_restituida' => $solicitud->cantidad_solicitada,
                    'tipo_saldo' => $tipoSaldo,
                ]
            );

            return $solicitud->fresh(['firmas']);
        });
    }

    /**
     * RRHH: Aprobar anulación de permiso. Restituye saldo y pasa a 'anulado'.
     */
    public function aprobarAnulacion(PermisoSolicitud $solicitud, array $datos = []): PermisoSolicitud
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($solicitud->estado !== PermisoSolicitud::ESTADO_PENDIENTE_ANULACION) {
                throw new Exception("Solo se pueden aprobar anulaciones de solicitudes en estado 'pendiente_anulacion'. Estado actual: '{$solicitud->estado}'.");
            }

            $solicitud->estado = PermisoSolicitud::ESTADO_ANULADO;
            $solicitud->anulado_en = now();
            $solicitud->anulado_por = $datos['insamu_rrhh_user_id'] ?? 'RRHH';
            if (! empty($datos['observaciones']) && empty($solicitud->motivo_anulacion)) {
                $solicitud->motivo_anulacion = $datos['observaciones'];
            }
            $solicitud->save();

            // Restituir el saldo al usuario (si el permiso descuenta saldo, con bloqueo de fila)
            $tipoSaldo = $solicitud->tipo_saldo;
            $saldo = null;
            if ($tipoSaldo !== null) {
                $saldo = $this->buscarSaldoUsuario($solicitud->insamu_user_id, $solicitud->anio_imputacion, $tipoSaldo, true);
                $saldo?->restituirCantidad($solicitud->cantidad_solicitada);
            }

            LogSistema::registrar(
                'APROBACION_ANULACION',
                $datos['insamu_rrhh_user_id'] ?? null,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'cantidad_restituida' => $solicitud->cantidad_solicitada,
                    'tipo_saldo' => $tipoSaldo,
                    'nuevo_saldo_disponible' => $saldo?->cantidad_disponible,
                ]
            );

            return $solicitud->fresh(['firmas']);
        });
    }

    /**
     * RRHH: Rechazar anulación (por ejemplo, si ya fue decretado externamente).
     * Restaura el estado previo.
     */
    public function rechazarAnulacion(PermisoSolicitud $solicitud, array $datos = []): PermisoSolicitud
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($solicitud->estado !== PermisoSolicitud::ESTADO_PENDIENTE_ANULACION) {
                throw new Exception("Solo se pueden rechazar anulaciones de solicitudes en estado 'pendiente_anulacion'. Estado actual: '{$solicitud->estado}'.");
            }

            $estadoPrevio = $solicitud->estado_previo_anulacion ?? PermisoSolicitud::ESTADO_DECRETADO;
            $solicitud->estado = $estadoPrevio;
            $solicitud->anulacion_rechazada_en = now();
            $solicitud->anulacion_rechazo_motivo = $datos['motivo'] ?? null;
            $solicitud->save();

            LogSistema::registrar(
                'RECHAZO_ANULACION',
                $datos['insamu_rrhh_user_id'] ?? null,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'motivo' => $datos['motivo'] ?? 'Anulación rechazada por RRHH (ya decretado externamente u otra razón)',
                    'estado_restaurado' => $estadoPrevio,
                ]
            );

            return $solicitud->fresh(['firmas']);
        });
    }

    /**
     * RRHH: Decretar solicitud directamente.
     */
    public function decretar(PermisoSolicitud $solicitud, array $datos): PermisoSolicitud
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($solicitud->estado, [
                PermisoSolicitud::ESTADO_ANULADO,
                PermisoSolicitud::ESTADO_RECHAZADO,
                PermisoSolicitud::ESTADO_PENDIENTE_ANULACION,
                PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
                PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION,
                PermisoSolicitud::ESTADO_PENDIENTE_ALCALDIA,
                PermisoSolicitud::ESTADO_DEVUELTO_OBSERVACIONES,
            ], true)) {
                throw new Exception("No se puede decretar una solicitud en estado '{$solicitud->estado}'. Solo solicitudes firmadas o en RRHH pueden ser decretadas.");
            }

            $solicitud->estado = PermisoSolicitud::ESTADO_DECRETADO;
            $solicitud->decreto_numero = $datos['decreto_numero'] ?? null;
            $solicitud->fecha_decreto = $datos['fecha_decreto'] ?? now()->toDateString();
            if (array_key_exists('observaciones', $datos)) {
                $solicitud->decreto_observaciones = $datos['observaciones'];
            }
            $solicitud->save();

            LogSistema::registrar(
                'DECRETADO',
                $datos['insamu_user_id'] ?? null,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'decreto_numero' => $solicitud->decreto_numero,
                    'fecha_decreto' => $solicitud->fecha_decreto,
                    'decreto_observaciones' => $solicitud->decreto_observaciones,
                ]
            );

            return $solicitud->fresh(['firmas', 'cometidos']);
        });
    }

    /**
     * RRHH: Devolver un permiso firmado con observaciones antes de decretar.
     * Invalida todas las firmas previas y mantiene bloqueados saldo y fechas.
     */
    public function devolverPorRrhh(PermisoSolicitud $solicitud, array $datos): PermisoSolicitud
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! in_array($solicitud->estado, [
                PermisoSolicitud::ESTADO_EN_RRHH,
                PermisoSolicitud::ESTADO_PENDIENTE_VISATURA,
                PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION,
            ], true)) {
                throw new Exception("No se puede devolver una solicitud en estado '{$solicitud->estado}'.");
            }

            $observacion = trim((string) ($datos['observaciones'] ?? $datos['motivo'] ?? ''));
            if ($observacion === '') {
                throw new Exception('Debe indicar una observación para devolver la solicitud.');
            }

            PermisoTrazabilidadFirma::query()
                ->where('permiso_id', $solicitud->id)
                ->whereIn('estado_firma', ['aprobado', 'pendiente'])
                ->update([
                    'estado_firma' => 'invalidado',
                    'token_correo' => null,
                ]);

            $maxOrden = (int) (PermisoTrazabilidadFirma::where('permiso_id', $solicitud->id)->max('orden') ?? 0);
            $rrhhEmail = strtolower(trim((string) ($datos['insamu_rrhh_user_id'] ?? $datos['insamu_user_id'] ?? 'rrhh')));
            $rrhhNombre = (string) ($datos['nombre_firmante'] ?? 'Recursos Humanos');
            $rrhhCargo = (string) ($datos['cargo_firmante'] ?? 'Recursos Humanos');

            PermisoTrazabilidadFirma::create([
                'permiso_id' => $solicitud->id,
                'orden' => $maxOrden + 1,
                'insamu_visador_id' => $rrhhEmail,
                'nombre_visador' => $rrhhNombre,
                'rut_visador' => $datos['rut_firmante'] ?? null,
                'cargo_visador' => $rrhhCargo,
                'rol_firma' => 'Recursos Humanos',
                'estado_firma' => 'devuelto',
                'es_subrogante' => false,
                'observaciones' => $observacion,
                'fecha_accion' => now(),
                'token_correo' => null,
            ]);

            $this->marcarVisadoresComoNoFirmados($solicitud);

            $solicitud->estado = PermisoSolicitud::ESTADO_DEVUELTO_OBSERVACIONES;
            $solicitud->devuelto_por = $rrhhNombre;
            $solicitud->devuelto_por_email = $rrhhEmail;
            $solicitud->devuelto_por_cargo = $rrhhCargo;
            $solicitud->devuelto_en = now();
            $solicitud->observacion_devolucion = $observacion;
            $solicitud->save();

            LogSistema::registrar(
                'PERMISO_DEVUELTO_RRHH',
                $rrhhEmail,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'observacion' => $observacion,
                    'saldo_bloqueado' => true,
                ]
            );

            return $solicitud->fresh(['firmas', 'cometidos']);
        });
    }

    /**
     * Solicitante: Corregir y reenviar un permiso devuelto con observaciones (mismo folio, sin cambiar tipo_permiso).
     * Ajusta el delta de saldo, valida solapamientos excluyendo el propio folio y reinicia todo el circuito de firmas.
     */
    public function reenviarSolicitud(PermisoSolicitud $solicitud, array $datos): PermisoSolicitud
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($solicitud->estado !== PermisoSolicitud::ESTADO_DEVUELTO_OBSERVACIONES) {
                throw new Exception("Solo se pueden editar y reenviar solicitudes en estado 'devuelto_observaciones'. Estado actual: '{$solicitud->estado}'.");
            }

            $this->validarPropietario(
                $solicitud,
                $datos,
                'Solo el funcionario solicitante puede editar y reenviar esta solicitud.'
            );

            if (! empty($datos['tipo_permiso']) && Str::slug((string) $datos['tipo_permiso'], '_') !== Str::slug((string) $solicitud->tipo_permiso, '_')) {
                throw ValidationException::withMessages([
                    'tipo_permiso' => [
                        'No es posible cambiar el tipo de permiso al editar una solicitud devuelta. Si necesitas otro tipo, anula esta solicitud con tu PIN y crea una nueva.',
                    ],
                ]);
            }

            $fechasSeleccionadas = $this->solapamientoValidator->normalizarFechas($datos['fechas_seleccionadas'] ?? null);
            if (! empty($fechasSeleccionadas)) {
                $datos['fechas_seleccionadas'] = $fechasSeleccionadas;
                $datos['fecha_inicio'] = $fechasSeleccionadas[0];
                $datos['fecha_fin'] = $fechasSeleccionadas[count($fechasSeleccionadas) - 1];
            }

            $fechaInicioStr = (string) ($datos['fecha_inicio'] ?? Carbon::parse($solicitud->fecha_inicio)->format('Y-m-d'));
            $fechaFinStr = (string) ($datos['fecha_fin'] ?? Carbon::parse($solicitud->fecha_fin)->format('Y-m-d'));
            $fechaInicio = Carbon::parse($fechaInicioStr);
            $fechaFin = Carbon::parse($fechaFinStr);

            $minPermitDate = trim((string) config('insamu.min_permit_date', ''));
            if ($minPermitDate !== '') {
                $fechasAValidar = ! empty($fechasSeleccionadas) ? $fechasSeleccionadas : [$fechaInicioStr, $fechaFinStr];
                foreach ($fechasAValidar as $fVal) {
                    if ($fVal < $minPermitDate) {
                        $minFormatted = Carbon::parse($minPermitDate)->format('d/m/Y');
                        throw ValidationException::withMessages([
                            'fecha_inicio' => ["Solo se reciben solicitudes con fecha desde el {$minFormatted} en adelante."],
                        ]);
                    }
                }
            }

            $tipoPermisoRaw = (string) $solicitud->tipo_permiso;
            $tipoSaldo = PermisoSaldo::normalizarTipoPermiso($tipoPermisoRaw);
            $esSinGoce = self::esSinGoce($tipoPermisoRaw);
            $esCapAuto = self::esCapacitacionAutogestionada($tipoPermisoRaw);

            $anioNuevo = $fechaInicio->year;
            $mesNuevo = $fechaInicio->month;
            $anioAnterior = $solicitud->anio_imputacion;
            $cantidadAnterior = $solicitud->cantidad_solicitada;

            if ($tipoSaldo === PermisoSaldo::TIPO_ADMINISTRATIVO) {
                if ($anioNuevo < now()->year) {
                    throw ValidationException::withMessages([
                        'fecha_inicio' => ["El saldo de días administrativos del año {$anioNuevo} caducó el 31 de diciembre."],
                    ]);
                }
                if ($fechaFin->year !== $anioNuevo) {
                    throw ValidationException::withMessages([
                        'fecha_fin' => ['Los permisos administrativos no pueden extenderse entre distintos años calendario.'],
                    ]);
                }
            }

            $diasSolicitados = (float) ($datos['dias_solicitados'] ?? $solicitud->dias_solicitados);
            $horasSolicitadas = array_key_exists('horas_solicitadas', $datos)
                ? ($datos['horas_solicitadas'] !== null ? (float) $datos['horas_solicitadas'] : null)
                : $solicitud->horas_solicitadas;
            $horariosPorDia = array_key_exists('horarios_por_dia', $datos)
                ? $this->normalizarHorariosPorDia($datos['horarios_por_dia'])
                : ($solicitud->horarios_por_dia ?? []);

            if ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO && $horasSolicitadas === null) {
                $horasSolicitadas = $diasSolicitados;
            }

            $cantidadNueva = ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO)
                ? ($horasSolicitadas ?? 0.0)
                : $diasSolicitados;

            $unidad = ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO) ? 'horas' : 'días';
            $jornada = (string) ($datos['jornada'] ?? $solicitud->jornada ?? 'Completa');

            if ($esCapAuto) {
                $this->validarReglasCapacitacionAutogestionada($jornada, $diasSolicitados);
            }

            // 1. Validar solapamientos excluyendo este mismo folio
            $this->solapamientoValidator->validar(
                $solicitud->insamu_user_id,
                $solicitud->rut_solicitante,
                $fechaInicioStr,
                $fechaFinStr,
                $jornada,
                $diasSolicitados,
                $horasSolicitadas,
                $datos['hora_desde'] ?? ($horariosPorDia[0]['hora_desde'] ?? $solicitud->hora_desde),
                $datos['hora_hasta'] ?? ($horariosPorDia[0]['hora_hasta'] ?? $solicitud->hora_hasta),
                ! empty($fechasSeleccionadas) ? $fechasSeleccionadas : null,
                $solicitud->id,
                ! empty($horariosPorDia) ? $horariosPorDia : null
            );

            // 2. Revalidar topes Sin Goce y Capacitación Auto-Gestionada excluyendo este folio
            if ($esSinGoce) {
                $usoSinGoce = self::calcularUsoSinGoce($solicitud->insamu_user_id, $anioNuevo, $mesNuevo, $solicitud->id);
                if ($diasSolicitados > $usoSinGoce['dias_mes_disponibles']) {
                    throw ValidationException::withMessages([
                        'dias_solicitados' => ["Excede el tope mensual de 30 días para Permiso Sin Goce. Disponibles este mes: {$usoSinGoce['dias_mes_disponibles']} días."],
                    ]);
                }
                if ($diasSolicitados > $usoSinGoce['dias_anio_disponibles']) {
                    throw ValidationException::withMessages([
                        'dias_solicitados' => ["Excede el tope anual de 90 días para Permiso Sin Goce. Disponibles este año: {$usoSinGoce['dias_anio_disponibles']} días."],
                    ]);
                }
            }

            if ($esCapAuto) {
                $usoCap = self::calcularUsoCapacitacionAutogestionada($solicitud->insamu_user_id, $anioNuevo, $solicitud->id);
                if ($diasSolicitados > $usoCap['dias_anio_disponibles']) {
                    throw ValidationException::withMessages([
                        'dias_solicitados' => ["La Capacitación Auto-Gestionada tiene un límite de 5 días anuales (jornada completa). Disponibles en {$anioNuevo}: {$usoCap['dias_anio_disponibles']} días."],
                    ]);
                }
            }

            // 3. Ajustar saldo por diferencia (o cambio de año)
            if ($tipoSaldo !== null) {
                if ($anioNuevo === $anioAnterior) {
                    $delta = round($cantidadNueva - $cantidadAnterior, 2);
                    if ($delta !== 0.0) {
                        $saldo = $this->buscarSaldoUsuario($solicitud->insamu_user_id, $anioNuevo, $tipoSaldo, true);
                        if (! $saldo && $tipoSaldo === PermisoSaldo::TIPO_ADMINISTRATIVO) {
                            $saldo = PermisoSaldo::obtenerOCrear($solicitud->insamu_user_id, $anioNuevo, PermisoSaldo::TIPO_ADMINISTRATIVO, 6.0, true);
                        }
                        if ($delta > 0) {
                            if (! $saldo || ! $saldo->tieneSaldoSuficiente($delta)) {
                                $campoError = ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO) ? 'horas_solicitadas' : 'dias_solicitados';
                                $disp = $saldo ? $saldo->cantidad_disponible : 0.0;
                                throw ValidationException::withMessages([
                                    $campoError => ["Saldo insuficiente para aumentar el permiso en {$delta} {$unidad}. Disponible adicional: {$disp} {$unidad}."],
                                ]);
                            }
                            $saldo->descontarCantidad($delta);
                        } else {
                            $saldo?->restituirCantidad(abs($delta));
                        }
                    }
                } else {
                    $saldoAnterior = $this->buscarSaldoUsuario($solicitud->insamu_user_id, $anioAnterior, $tipoSaldo, true);
                    $saldoNuevo = $this->buscarSaldoUsuario($solicitud->insamu_user_id, $anioNuevo, $tipoSaldo, true);
                    if (! $saldoNuevo && $tipoSaldo === PermisoSaldo::TIPO_ADMINISTRATIVO) {
                        $saldoNuevo = PermisoSaldo::obtenerOCrear($solicitud->insamu_user_id, $anioNuevo, PermisoSaldo::TIPO_ADMINISTRATIVO, 6.0, true);
                    }
                    if (! $saldoNuevo || ! $saldoNuevo->tieneSaldoSuficiente($cantidadNueva)) {
                        $campoError = ($tipoSaldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO) ? 'horas_solicitadas' : 'dias_solicitados';
                        $disp = $saldoNuevo ? $saldoNuevo->cantidad_disponible : 0.0;
                        throw ValidationException::withMessages([
                            $campoError => ["Saldo insuficiente para el año {$anioNuevo}. Disponible: {$disp} {$unidad}, solicitado: {$cantidadNueva} {$unidad}."],
                        ]);
                    }
                    $saldoAnterior?->restituirCantidad($cantidadAnterior);
                    $saldoNuevo->descontarCantidad($cantidadNueva);
                }
            }

            // 4. Actualizar datos del permiso
            $solicitud->fecha_inicio = $fechaInicioStr;
            $solicitud->fecha_fin = $fechaFinStr;
            $solicitud->fechas_seleccionadas = ! empty($fechasSeleccionadas) ? $fechasSeleccionadas : null;
            $solicitud->horarios_por_dia = ! empty($horariosPorDia) ? $horariosPorDia : null;
            $solicitud->dias_solicitados = $diasSolicitados;
            $solicitud->horas_solicitadas = $horasSolicitadas;
            $solicitud->jornada = $jornada;
            $solicitud->hora_desde = $datos['hora_desde'] ?? ($horariosPorDia[0]['hora_desde'] ?? null);
            $solicitud->hora_hasta = $datos['hora_hasta'] ?? ($horariosPorDia[0]['hora_hasta'] ?? null);
            if (array_key_exists('parentesco_fallecimiento', $datos)) {
                $solicitud->parentesco_fallecimiento = $datos['parentesco_fallecimiento'];
            }
            if (array_key_exists('motivo', $datos)) {
                $solicitud->motivo = $datos['motivo'];
            }
            if (array_key_exists('localidad_ciudad', $datos)) {
                $solicitud->localidad_ciudad = $datos['localidad_ciudad'];
            }
            if (! empty($datos['unidad_solicitante'])) {
                $solicitud->unidad_solicitante = $datos['unidad_solicitante'];
            }
            if (! empty($datos['archivo_adjunto_url'])) {
                $solicitud->archivo_adjunto_url = $datos['archivo_adjunto_url'];
                $solicitud->archivo_adjunto_nombre = $datos['archivo_adjunto_nombre'] ?? basename((string) $datos['archivo_adjunto_url']);
            }

            // 5. Reiniciar circuito de firmas
            $maxOrdenPrevio = (int) (PermisoTrazabilidadFirma::where('permiso_id', $solicitud->id)->max('orden') ?? 0);

            if ($solicitud->requiere_firma_alcaldia) {
                $solicitud->estado = PermisoSolicitud::ESTADO_PENDIENTE_ALCALDIA;
                $solicitud->archivo_alcaldia_url = null;
                $solicitud->archivo_alcaldia_nombre = null;
                $solicitud->visadores = [
                    [
                        'orden' => 1,
                        'rol' => 'direccion_desam_solicitante',
                        'rol_label' => 'Dirección DESAM (Solicitante)',
                        'email' => $solicitud->insamu_user_id,
                        'nombre' => (string) ($solicitud->nombre_solicitante ?? 'Dirección DESAM'),
                        'rut' => (string) ($solicitud->rut_solicitante ?? ''),
                        'cargo' => (string) ($solicitud->cargo_solicitante ?? 'Dirección DESAM'),
                        'es_subrogante' => (bool) ($datos['es_subrogante'] ?? false),
                        'firmado' => true,
                        'fecha_firma' => now()->toIso8601String(),
                    ],
                ];

                PermisoTrazabilidadFirma::create([
                    'permiso_id' => $solicitud->id,
                    'orden' => $maxOrdenPrevio + 1,
                    'insamu_visador_id' => $solicitud->insamu_user_id,
                    'nombre_visador' => $solicitud->nombre_solicitante,
                    'rut_visador' => $solicitud->rut_solicitante,
                    'cargo_visador' => $solicitud->cargo_solicitante ?? 'Dirección DESAM',
                    'rol_firma' => 'Dirección DESAM (Solicitante)',
                    'estado_firma' => 'aprobado',
                    'es_subrogante' => (bool) ($datos['es_subrogante'] ?? false),
                    'observaciones' => 'Solicitud corregida y reenviada con PIN hacia Secretaría DESAM para firma de Alcaldía.',
                    'fecha_accion' => now(),
                    'token_correo' => PermisoTrazabilidadFirma::generarToken(),
                ]);
            } else {
                $visadoresInput = is_array($datos['visadores'] ?? null) && ! empty($datos['visadores'])
                    ? array_values($datos['visadores'])
                    : (is_array($solicitud->visadores) ? array_values($solicitud->visadores) : []);

                $visadoresCircuit = [];
                foreach ($visadoresInput as $idx => $v) {
                    $rol = (string) ($v['rol'] ?? 'visador');
                    $rolLabel = (string) ($v['rol_label'] ?? match ($rol) {
                        'adicional', 'visador_adicional' => 'Visador Adicional',
                        'direccion_cesfam' => 'Dirección CESFAM',
                        'direccion_desam' => 'Dirección DESAM',
                        default => 'Visador',
                    });

                    $visadoresCircuit[] = [
                        'orden' => $idx + 1,
                        'rol' => $rol,
                        'rol_label' => $rolLabel,
                        'email' => trim((string) ($v['email'] ?? '')),
                        'nombre' => (string) ($v['nombre'] ?? 'Visador'),
                        'rut' => (string) ($v['rut'] ?? ''),
                        'cargo' => (string) ($v['cargo'] ?? $rolLabel),
                        'es_subrogante' => (bool) ($v['es_subrogante'] ?? false),
                        'firmado' => false,
                        'fecha_firma' => null,
                    ];

                    PermisoTrazabilidadFirma::create([
                        'permiso_id' => $solicitud->id,
                        'orden' => $maxOrdenPrevio + $idx + 1,
                        'insamu_visador_id' => trim((string) ($v['email'] ?? 'visador')),
                        'nombre_visador' => (string) ($v['nombre'] ?? 'Visador'),
                        'rut_visador' => ! empty($v['rut']) ? (string) $v['rut'] : null,
                        'cargo_visador' => (string) ($v['cargo'] ?? $rolLabel),
                        'rol_firma' => $rol,
                        'estado_firma' => 'pendiente',
                        'es_subrogante' => (bool) ($v['es_subrogante'] ?? false),
                        'token_correo' => PermisoTrazabilidadFirma::generarToken(),
                    ]);
                }

                $solicitud->visadores = ! empty($visadoresCircuit) ? $visadoresCircuit : $solicitud->visadores;

                $esUnicoPasoDireccion = count($visadoresCircuit) === 1
                    && self::resolverEtapaRol($visadoresCircuit[0]['rol'] ?? '') === 3;

                $solicitud->estado = $esUnicoPasoDireccion
                    ? PermisoSolicitud::ESTADO_PENDIENTE_DIRECCION
                    : PermisoSolicitud::ESTADO_PENDIENTE_VISATURA;
            }

            $solicitud->devuelto_por = null;
            $solicitud->devuelto_por_email = null;
            $solicitud->devuelto_por_cargo = null;
            $solicitud->devuelto_en = null;
            $solicitud->observacion_devolucion = null;
            $solicitud->save();

            LogSistema::registrar(
                'PERMISO_CORREGIDO_Y_REENVIADO',
                $solicitud->insamu_user_id,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'fecha_inicio' => $solicitud->fecha_inicio,
                    'fecha_fin' => $solicitud->fecha_fin,
                    'dias_solicitados' => $solicitud->dias_solicitados,
                    'horas_solicitadas' => $solicitud->horas_solicitadas,
                    'nuevo_estado' => $solicitud->estado,
                ]
            );

            return $solicitud->fresh(['firmas', 'cometidos']);
        });
    }

    /**
     * Secretaría DESAM: Registra el resultado de la firma física del Alcalde con PDF escaneado obligatorio.
     */
    public function resolverAlcaldia(PermisoSolicitud $solicitud, array $datos): PermisoSolicitud
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $solicitud->requiere_firma_alcaldia || $solicitud->estado !== PermisoSolicitud::ESTADO_PENDIENTE_ALCALDIA) {
                throw new Exception("La solicitud #{$solicitud->id} no se encuentra pendiente de resolución de Alcaldía.");
            }

            if (empty($datos['archivo_alcaldia_url'])) {
                throw new Exception('Debe adjuntar el documento PDF escaneado con la respuesta de Alcaldía.');
            }

            $accion = strtolower(trim((string) ($datos['accion'] ?? 'aprobar')));
            $operadorEmail = strtolower(trim((string) ($datos['insamu_user_id'] ?? 'secretaria_desam')));
            $operadorNombre = (string) ($datos['nombre_firmante'] ?? 'Secretaría DESAM');
            $operadorRut = $datos['rut_firmante'] ?? null;
            $observaciones = trim((string) ($datos['observaciones'] ?? ''));

            $solicitud->archivo_alcaldia_url = (string) $datos['archivo_alcaldia_url'];
            $solicitud->archivo_alcaldia_nombre = (string) ($datos['archivo_alcaldia_nombre'] ?? basename((string) $datos['archivo_alcaldia_url']));
            $solicitud->alcaldia_resuelto_por = $operadorNombre;
            $solicitud->alcaldia_resuelto_email = $operadorEmail;
            $solicitud->alcaldia_resuelto_en = now();
            $solicitud->alcaldia_observaciones = $observaciones !== '' ? $observaciones : null;

            $maxOrden = (int) (PermisoTrazabilidadFirma::where('permiso_id', $solicitud->id)->max('orden') ?? 0);

            if ($accion === 'aprobar') {
                PermisoTrazabilidadFirma::create([
                    'permiso_id' => $solicitud->id,
                    'orden' => $maxOrden + 1,
                    'insamu_visador_id' => $operadorEmail,
                    'nombre_visador' => "Alcaldía (Ingresado por {$operadorNombre})",
                    'rut_visador' => $operadorRut,
                    'cargo_visador' => 'Alcalde / Secretaría DESAM',
                    'rol_firma' => 'Alcaldía',
                    'estado_firma' => 'aprobado',
                    'es_subrogante' => false,
                    'observaciones' => $observaciones !== '' ? $observaciones : 'Documento firmado físicamente por Alcaldía y cargado por Secretaría DESAM.',
                    'fecha_accion' => now(),
                    'token_correo' => null,
                ]);

                $solicitud->estado = PermisoSolicitud::ESTADO_EN_RRHH;
                $solicitud->save();

                LogSistema::registrar(
                    'ALCALDIA_APROBADA',
                    $operadorEmail,
                    'permisos_solicitudes',
                    $solicitud->id,
                    ['archivo' => $solicitud->archivo_alcaldia_url, 'observaciones' => $observaciones]
                );
            } elseif ($accion === 'devolver') {
                if ($observaciones === '') {
                    throw new Exception('Debe indicar las observaciones de devolución.');
                }

                PermisoTrazabilidadFirma::query()
                    ->where('permiso_id', $solicitud->id)
                    ->whereIn('estado_firma', ['aprobado', 'pendiente'])
                    ->update(['estado_firma' => 'invalidado', 'token_correo' => null]);

                PermisoTrazabilidadFirma::create([
                    'permiso_id' => $solicitud->id,
                    'orden' => $maxOrden + 1,
                    'insamu_visador_id' => $operadorEmail,
                    'nombre_visador' => "Alcaldía / {$operadorNombre}",
                    'rut_visador' => $operadorRut,
                    'cargo_visador' => 'Secretaría DESAM / Alcaldía',
                    'rol_firma' => 'Alcaldía',
                    'estado_firma' => 'devuelto',
                    'es_subrogante' => false,
                    'observaciones' => $observaciones,
                    'fecha_accion' => now(),
                    'token_correo' => null,
                ]);

                $solicitud->estado = PermisoSolicitud::ESTADO_DEVUELTO_OBSERVACIONES;
                $solicitud->devuelto_por = "Alcaldía ({$operadorNombre})";
                $solicitud->devuelto_por_email = $operadorEmail;
                $solicitud->devuelto_por_cargo = 'Alcaldía / Secretaría DESAM';
                $solicitud->devuelto_en = now();
                $solicitud->observacion_devolucion = $observaciones;
                $solicitud->save();

                LogSistema::registrar(
                    'ALCALDIA_DEVUELTA',
                    $operadorEmail,
                    'permisos_solicitudes',
                    $solicitud->id,
                    ['archivo' => $solicitud->archivo_alcaldia_url, 'observaciones' => $observaciones]
                );
            } elseif ($accion === 'rechazar') {
                $motivo = $observaciones !== '' ? $observaciones : 'Rechazado por Alcaldía';

                PermisoTrazabilidadFirma::create([
                    'permiso_id' => $solicitud->id,
                    'orden' => $maxOrden + 1,
                    'insamu_visador_id' => $operadorEmail,
                    'nombre_visador' => "Alcaldía ({$operadorNombre})",
                    'rut_visador' => $operadorRut,
                    'cargo_visador' => 'Alcaldía / Secretaría DESAM',
                    'rol_firma' => 'Alcaldía',
                    'estado_firma' => 'rechazado',
                    'es_subrogante' => false,
                    'motivo_rechazo' => $motivo,
                    'fecha_accion' => now(),
                    'token_correo' => null,
                ]);

                $solicitud->estado = PermisoSolicitud::ESTADO_RECHAZADO;
                $solicitud->save();

                $tipoSaldo = $solicitud->tipo_saldo;
                if ($tipoSaldo !== null) {
                    $saldo = $this->buscarSaldoUsuario($solicitud->insamu_user_id, $solicitud->anio_imputacion, $tipoSaldo, true);
                    $saldo?->restituirCantidad($solicitud->cantidad_solicitada);
                }

                LogSistema::registrar(
                    'ALCALDIA_RECHAZADA',
                    $operadorEmail,
                    'permisos_solicitudes',
                    $solicitud->id,
                    ['archivo' => $solicitud->archivo_alcaldia_url, 'motivo' => $motivo]
                );
            } else {
                throw new Exception("Acción de Alcaldía no reconocida: {$accion}.");
            }

            return $solicitud->fresh(['firmas', 'cometidos']);
        });
    }

    /**
     * Registra o actualiza el formulario diario de cometido para un permiso de Capacitación / Reunión Comisión de Servicio.
     */
    public function guardarCometido(PermisoSolicitud $solicitud, array $datos): PermisoCometido
    {
        return DB::transaction(function () use ($solicitud, $datos) {
            $solicitud = PermisoSolicitud::query()
                ->whereKey($solicitud->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! self::esCapacitacionComisionServicio($solicitud->tipo_permiso)) {
                throw new Exception('El ingreso de cometido solo aplica para permisos de Capacitación / Reunión Comisión de Servicio.');
            }

            if (in_array($solicitud->estado, [
                PermisoSolicitud::ESTADO_ANULADO,
                PermisoSolicitud::ESTADO_RECHAZADO,
            ], true)) {
                throw new Exception("No se puede ingresar cometido para un permiso en estado '{$solicitud->estado}'.");
            }

            $this->validarPropietario(
                $solicitud,
                $datos,
                'Solo el funcionario solicitante puede registrar el cometido de este permiso.'
            );

            $fecha = Carbon::parse((string) $datos['fecha'])->format('Y-m-d');
            $fechasPermitidas = ! empty($solicitud->fechas_seleccionadas)
                ? array_values((array) $solicitud->fechas_seleccionadas)
                : $this->expandirRangoSimple(
                    Carbon::parse($solicitud->fecha_inicio)->format('Y-m-d'),
                    Carbon::parse($solicitud->fecha_fin)->format('Y-m-d')
                );

            if (! in_array($fecha, $fechasPermitidas, true)) {
                throw ValidationException::withMessages([
                    'fecha' => ["La fecha {$fecha} no corresponde a los días solicitados en este permiso."],
                ]);
            }

            if (now()->format('Y-m-d') < $fecha) {
                $fechaFmt = Carbon::parse($fecha)->format('d/m/Y');
                throw ValidationException::withMessages([
                    'fecha' => ["El formulario de cometido para el {$fechaFmt} se habilitará a partir de esa misma fecha."],
                ]);
            }

            $usoVehiculo = strtolower(trim((string) ($datos['uso_vehiculo'] ?? PermisoCometido::VEHICULO_NO)));
            if (! in_array($usoVehiculo, [PermisoCometido::VEHICULO_NO, PermisoCometido::VEHICULO_PARTICULAR, PermisoCometido::VEHICULO_MUNICIPAL], true)) {
                $usoVehiculo = PermisoCometido::VEHICULO_NO;
            }

            $patente = strtoupper(trim((string) ($datos['patente'] ?? '')));
            if ($usoVehiculo !== PermisoCometido::VEHICULO_NO && $patente === '') {
                throw ValidationException::withMessages([
                    'patente' => ['Debe indicar la patente del vehículo utilizado.'],
                ]);
            }

            $cometido = PermisoCometido::query()
                ->where('permiso_id', $solicitud->id)
                ->whereDate('fecha', $fecha)
                ->first();

            $evidenciaUrl = $datos['evidencia_url'] ?? $cometido?->evidencia_url;
            $evidenciaNombre = $datos['evidencia_nombre'] ?? $cometido?->evidencia_nombre;
            if (empty($evidenciaUrl)) {
                throw ValidationException::withMessages([
                    'evidencia' => ['Debe adjuntar un archivo de evidencia obligatorio para el cometido.'],
                ]);
            }

            if ($cometido) {
                $cometido->fill([
                    'localidad_ciudad' => $datos['localidad_ciudad'] ?? $cometido->localidad_ciudad ?? $solicitud->localidad_ciudad,
                    'pago_viatico' => (bool) ($datos['pago_viatico'] ?? false),
                    'pago_pasajes' => (bool) ($datos['pago_pasajes'] ?? false),
                    'uso_vehiculo' => $usoVehiculo,
                    'patente' => $usoVehiculo !== PermisoCometido::VEHICULO_NO ? $patente : null,
                    'evidencia_url' => $evidenciaUrl,
                    'evidencia_nombre' => $evidenciaNombre,
                    'observaciones' => $datos['observaciones'] ?? null,
                    'registrado_por' => $datos['registrado_por'] ?? $solicitud->nombre_solicitante,
                    'registrado_email' => strtolower(trim((string) ($datos['insamu_user_id'] ?? $solicitud->insamu_user_id))),
                    'registrado_en' => now(),
                ]);
                $cometido->save();
            } else {
                $cometido = PermisoCometido::create([
                    'permiso_id' => $solicitud->id,
                    'fecha' => $fecha,
                    'localidad_ciudad' => $datos['localidad_ciudad'] ?? $solicitud->localidad_ciudad,
                    'pago_viatico' => (bool) ($datos['pago_viatico'] ?? false),
                    'pago_pasajes' => (bool) ($datos['pago_pasajes'] ?? false),
                    'uso_vehiculo' => $usoVehiculo,
                    'patente' => $usoVehiculo !== PermisoCometido::VEHICULO_NO ? $patente : null,
                    'evidencia_url' => $evidenciaUrl,
                    'evidencia_nombre' => $evidenciaNombre,
                    'observaciones' => $datos['observaciones'] ?? null,
                    'registrado_por' => $datos['registrado_por'] ?? $solicitud->nombre_solicitante,
                    'registrado_email' => strtolower(trim((string) ($datos['insamu_user_id'] ?? $solicitud->insamu_user_id))),
                    'registrado_en' => now(),
                ]);
            }

            LogSistema::registrar(
                'COMETIDO_REGISTRADO',
                $datos['insamu_user_id'] ?? $solicitud->insamu_user_id,
                'permiso_cometidos',
                $cometido->id,
                [
                    'permiso_id' => $solicitud->id,
                    'fecha' => $fecha,
                    'pago_viatico' => $cometido->pago_viatico,
                    'pago_pasajes' => $cometido->pago_pasajes,
                    'uso_vehiculo' => $cometido->uso_vehiculo,
                    'patente' => $cometido->patente,
                ]
            );

            return $cometido;
        });
    }

    /**
     * Valida que Capacitación Auto-Gestionada sea siempre jornada completa (sin medias jornadas ni horas).
     */
    protected function validarReglasCapacitacionAutogestionada(string $jornada, float $diasSolicitados): void
    {
        if (mb_strtolower(trim($jornada)) !== 'completa') {
            throw ValidationException::withMessages([
                'jornada' => ['La Capacitación Auto-Gestionada no se puede parcializar: debe solicitarse en jornada completa.'],
            ]);
        }

        if ($diasSolicitados < 1 || fmod($diasSolicitados, 1.0) !== 0.0) {
            throw ValidationException::withMessages([
                'dias_solicitados' => ['La Capacitación Auto-Gestionada solo admite días completos enteros (máximo 5 días anuales).'],
            ]);
        }
    }

    /**
     * Normaliza el arreglo de horarios por día para permisos con modalidad por horas en múltiples días.
     *
     * @return array<int, array{fecha: string, hora_desde: string, hora_hasta: string, horas: float}>
     */
    protected function normalizarHorariosPorDia(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $result = [];
        foreach ($raw as $item) {
            if (! is_array($item) || empty($item['fecha']) || empty($item['hora_desde']) || empty($item['hora_hasta'])) {
                continue;
            }
            $fecha = Carbon::parse((string) $item['fecha'])->format('Y-m-d');
            $desde = substr((string) $item['hora_desde'], 0, 5);
            $hasta = substr((string) $item['hora_hasta'], 0, 5);
            $horas = isset($item['horas']) && is_numeric($item['horas'])
                ? (float) $item['horas']
                : round(max(0, Carbon::createFromFormat('H:i', $desde)->diffInMinutes(Carbon::createFromFormat('H:i', $hasta), false) / 60), 2);

            $result[$fecha] = [
                'fecha' => $fecha,
                'hora_desde' => $desde,
                'hora_hasta' => $hasta,
                'horas' => $horas,
            ];
        }

        ksort($result);

        return array_values($result);
    }

    /**
     * @return array<int, string>
     */
    protected function expandirRangoSimple(string $inicioStr, string $finStr): array
    {
        $inicio = Carbon::parse($inicioStr)->startOfDay();
        $fin = Carbon::parse($finStr)->startOfDay();
        $dates = [];
        for ($i = 0; $i < 366 && $inicio->lessThanOrEqualTo($fin); $i++) {
            $dates[] = $inicio->format('Y-m-d');
            $inicio->addDay();
        }

        return $dates;
    }

    protected function marcarVisadoresComoNoFirmados(PermisoSolicitud $solicitud): void
    {
        $visadores = is_array($solicitud->visadores) ? $solicitud->visadores : [];
        if (empty($visadores)) {
            return;
        }
        foreach ($visadores as &$v) {
            $v['firmado'] = false;
            $v['fecha_firma'] = null;
        }
        unset($v);
        $solicitud->visadores = $visadores;
    }

    /**
     * Valida que el usuario indicado corresponda al creador de la solicitud cuando se provee insamu_user_id.
     */
    protected function validarPropietario(PermisoSolicitud $solicitud, array $datos, string $mensaje): void
    {
        if (empty($datos['insamu_user_id'])) {
            return;
        }

        $editorIdLower = strtolower(trim((string) $datos['insamu_user_id']));
        $solicitanteIdLower = strtolower(trim((string) $solicitud->insamu_user_id));
        $editorRutClean = strtolower((string) preg_replace('/[^0-9kK]/', '', (string) ($datos['insamu_user_rut'] ?? $datos['insamu_user_id'])));
        $solicitanteRutClean = strtolower((string) preg_replace('/[^0-9kK]/', '', (string) $solicitud->rut_solicitante));

        $esOwner = ($editorIdLower !== '' && $editorIdLower === $solicitanteIdLower)
            || ($editorRutClean !== '' && $solicitanteRutClean !== '' && $editorRutClean === $solicitanteRutClean);

        if (! $esOwner) {
            throw new Exception($mensaje);
        }
    }

    /**
     * Sincroniza un paso pendiente dentro del arreglo JSON `visadores` de la solicitud.
     *
     * @param  array<string, mixed>  $cambios
     */
    protected function actualizarPasoEnVisadores(
        PermisoSolicitud $solicitud,
        int $orden,
        ?string $emailReferencia,
        ?string $rol,
        array $cambios
    ): bool {
        $visadores = is_array($solicitud->visadores) ? $solicitud->visadores : [];
        if (empty($visadores)) {
            return false;
        }

        $emailNorm = strtolower(trim((string) $emailReferencia));
        $actualizado = false;

        foreach ($visadores as &$v) {
            $coincideOrden = isset($v['orden']) && (int) $v['orden'] === $orden;
            $coincideEmail = $emailNorm !== '' && ! empty($v['email']) && strtolower(trim((string) $v['email'])) === $emailNorm;
            $coincideRol = ! empty($rol) && ! empty($v['rol']) && $v['rol'] === $rol;

            if (empty($v['firmado']) && ($coincideOrden || $coincideEmail || $coincideRol)) {
                $v = array_merge($v, $cambios);
                $actualizado = true;
                break;
            }
        }
        unset($v);

        if (! $actualizado) {
            foreach ($visadores as &$v) {
                if (empty($v['firmado'])) {
                    $v = array_merge($v, $cambios);
                    $actualizado = true;
                    break;
                }
            }
            unset($v);
        }

        if ($actualizado) {
            $solicitud->visadores = $visadores;
        }

        return $actualizado;
    }
}
