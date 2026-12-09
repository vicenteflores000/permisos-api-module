<?php

namespace App\Http\Controllers;

use App\Models\LogSistema;
use App\Models\PermisoCometido;
use App\Models\PermisoSolicitud;
use App\Services\PdfService;
use App\Services\PermisoArchivoStorageService;
use App\Services\PermisoService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PermisoController extends Controller
{
    public function __construct(
        protected PermisoService $permisoService,
        protected PdfService $pdfService,
        protected PermisoArchivoStorageService $archivoStorage
    ) {}

    /**
     * Listar permisos con filtros opcionales (insamu_user_id, estado, anio, fecha).
     */
    public function index(Request $request): JsonResponse
    {
        $query = PermisoSolicitud::with(['firmas', 'cometidos']);

        if ($request->filled('insamu_user_id') || $request->filled('rut_solicitante') || $request->filled('rut')) {
            $userId = trim((string) $request->query('insamu_user_id', ''));
            $userLower = strtolower($userId);
            $rutParam = trim((string) ($request->query('rut_solicitante') ?? $request->query('rut') ?? ''));
            $cleanRut = strtolower((string) preg_replace('/[^0-9kK]/', '', $rutParam !== '' ? $rutParam : $userId));

            $query->where(function ($q) use ($userId, $userLower, $rutParam, $cleanRut) {
                if ($userId !== '') {
                    $q->where('insamu_user_id', $userLower)
                        ->orWhere('rut_solicitante', $userId);
                }

                if ($rutParam !== '') {
                    $q->orWhere('rut_solicitante', $rutParam)
                        ->orWhere('insamu_user_id', strtolower($rutParam));
                }

                if ($cleanRut !== '') {
                    $q->orWhere('insamu_user_id', $cleanRut)
                        ->orWhereRaw("REPLACE(REPLACE(LOWER(rut_solicitante), '.', ''), '-', '') = ?", [$cleanRut]);
                }
            });
        }

        if ($request->filled('estado')) {
            $query->where('estado', $request->query('estado'));
        }

        if ($request->filled('visador_id')) {
            $visId = strtolower(trim((string) $request->query('visador_id')));
            $query->whereHas('firmas', function ($q) use ($visId) {
                $q->where('insamu_visador_id', $visId);
            });
        }

        if ($request->filled('anio')) {
            $anio = (int) $request->query('anio');
            $query->whereYear('fecha_inicio', $anio);
        }

        if ($request->filled('fecha_inicio')) {
            $query->whereDate('fecha_inicio', '>=', $request->query('fecha_inicio'));
        }

        if ($request->filled('fecha_fin')) {
            $query->whereDate('fecha_fin', '<=', $request->query('fecha_fin'));
        }

        $perPage = (int) $request->query('per_page', 20);
        if ($request->boolean('all')) {
            $perPage = min(max($perPage, 100), 500);
        } else {
            $perPage = max(1, min($perPage, 500));
        }
        $permisos = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json([
            'status' => 'success',
            'data' => $permisos,
        ]);
    }

    /**
     * Crear una nueva solicitud de permiso administrativo.
     */
    public function store(Request $request): JsonResponse
    {
        if (is_string($request->input('visadores'))) {
            $decodedVisadores = json_decode($request->input('visadores'), true);
            if (is_array($decodedVisadores)) {
                $request->merge(['visadores' => $decodedVisadores]);
            }
        }

        if (is_string($request->input('fechas_seleccionadas'))) {
            $decodedFechas = json_decode($request->input('fechas_seleccionadas'), true);
            if (is_array($decodedFechas)) {
                $request->merge(['fechas_seleccionadas' => $decodedFechas]);
            }
        }

        if (is_string($request->input('horarios_por_dia'))) {
            $decodedHorarios = json_decode($request->input('horarios_por_dia'), true);
            if (is_array($decodedHorarios)) {
                $request->merge(['horarios_por_dia' => $decodedHorarios]);
            }
        }

        $requiereFirmaAlcaldia = filter_var($request->input('requiere_firma_alcaldia', false), FILTER_VALIDATE_BOOLEAN);

        // Cálculo Simple de Fechas: Se descarta la integración de calendarios de feriados nacionales.
        // La API confía plenamente en la cantidad enviada por el frontend (dias_solicitados u horas_solicitadas)
        // y los descuenta linealmente del saldo del funcionario.
        $validados = $request->validate([
            'insamu_user_id' => 'required|string|max:64',
            'nombre_solicitante' => 'nullable|string|max:255',
            'rut_solicitante' => 'nullable|string|max:20',
            'cargo_solicitante' => 'nullable|string|max:255',
            'unidad_solicitante' => 'nullable|string|max:255',
            'tipo_permiso' => 'required|string|max:100',
            'fecha_inicio' => 'required_without:fechas_seleccionadas|nullable|date',
            'fecha_fin' => 'required_without:fechas_seleccionadas|nullable|date|after_or_equal:fecha_inicio',
            'fechas_seleccionadas' => 'nullable|array',
            'fechas_seleccionadas.*' => 'date',
            'horarios_por_dia' => 'nullable|array',
            'horarios_por_dia.*.fecha' => 'required_with:horarios_por_dia|date',
            'horarios_por_dia.*.hora_desde' => 'required_with:horarios_por_dia|string|max:16',
            'horarios_por_dia.*.hora_hasta' => 'required_with:horarios_por_dia|string|max:16',
            'horarios_por_dia.*.horas' => 'nullable|numeric|min:0.25',
            'dias_solicitados' => 'nullable|numeric|min:0',
            'horas_solicitadas' => 'nullable|numeric|min:0.25',
            'jornada' => 'nullable|string|max:32',
            'hora_desde' => 'nullable|string|max:16',
            'hora_hasta' => 'nullable|string|max:16',
            'parentesco_fallecimiento' => 'nullable|string|max:64',
            'insamu_visador_id' => [$requiereFirmaAlcaldia ? 'nullable' : 'required', 'string', 'max:64'],
            'nombre_visador' => 'nullable|string|max:255',
            'rut_visador' => 'nullable|string|max:20',
            'cargo_visador' => 'nullable|string|max:255',
            'rol_firma' => 'nullable|string|max:64',
            'es_subrogante' => 'nullable|boolean',
            'requiere_firma_alcaldia' => 'nullable|boolean',
            'motivo' => 'nullable|string|max:1000',
            'localidad_ciudad' => 'nullable|string|max:255',
            'archivo' => [
                Rule::requiredIf(function () use ($request) {
                    $slug = Str::slug($request->input('tipo_permiso', ''), '_');

                    return in_array($slug, [
                        'fallecimiento_familiar',
                        'nacimiento_hijo',
                        'capacitacion_autogestionada',
                        'capacitacion_reunion_servicio',
                        'capacitacion_reunion_comision_de_servicio',
                    ], true) || str_contains($slug, 'fallecimiento')
                      || str_contains($slug, 'nacimiento')
                      || str_contains($slug, 'capacitac')
                      || str_contains($slug, 'reunion')
                      || str_contains($slug, 'comision');
                }),
                'nullable',
                'file',
                'mimes:pdf,jpg,jpeg,png,doc,docx',
                'max:10240',
            ],
            'archivo_adjunto_nombre' => 'nullable|string|max:255',
            'visadores' => 'nullable|array',
        ], [
            'archivo.required' => 'El archivo adjunto es obligatorio para solicitudes de tipo fallecimiento familiar, nacimiento de hijo o capacitación autogestionada.',
            'archivo.mimes' => 'El archivo adjunto debe ser de formato PDF, JPG, PNG, DOC o DOCX.',
            'archivo.max' => 'El archivo adjunto no puede exceder los 10MB.',
        ]);

        $validados['requiere_firma_alcaldia'] = $requiereFirmaAlcaldia;

        if (! empty($validados['horarios_por_dia']) && is_array($validados['horarios_por_dia'])) {
            $fechasFromHorarios = array_values(array_unique(array_map(
                fn (array $h): string => Carbon::parse((string) $h['fecha'])->format('Y-m-d'),
                $validados['horarios_por_dia']
            )));
            sort($fechasFromHorarios);
            if (empty($validados['fechas_seleccionadas']) && ! empty($fechasFromHorarios)) {
                $validados['fechas_seleccionadas'] = $fechasFromHorarios;
            }
            if (empty($validados['horas_solicitadas'])) {
                $totalHoras = 0.0;
                foreach ($validados['horarios_por_dia'] as $h) {
                    if (isset($h['horas']) && is_numeric($h['horas'])) {
                        $totalHoras += (float) $h['horas'];
                    } elseif (! empty($h['hora_desde']) && ! empty($h['hora_hasta'])) {
                        $mins = Carbon::createFromFormat('H:i', substr((string) $h['hora_desde'], 0, 5))
                            ->diffInMinutes(Carbon::createFromFormat('H:i', substr((string) $h['hora_hasta'], 0, 5)), false);
                        $totalHoras += max(0, $mins / 60);
                    }
                }
                if ($totalHoras > 0) {
                    $validados['horas_solicitadas'] = round($totalHoras, 2);
                }
            }
        }

        if (! empty($validados['fechas_seleccionadas']) && is_array($validados['fechas_seleccionadas'])) {
            $fechasNorm = [];
            foreach ($validados['fechas_seleccionadas'] as $rawFecha) {
                $fechasNorm[] = Carbon::parse((string) $rawFecha)->format('Y-m-d');
            }
            $fechasNorm = array_values(array_unique($fechasNorm));
            sort($fechasNorm);

            if (! empty($fechasNorm)) {
                $validados['fechas_seleccionadas'] = $fechasNorm;
                $validados['fecha_inicio'] = $validados['fecha_inicio'] ?? $fechasNorm[0];
                $validados['fecha_fin'] = $validados['fecha_fin'] ?? $fechasNorm[count($fechasNorm) - 1];
                if (! isset($validados['dias_solicitados']) && empty($validados['horas_solicitadas'])) {
                    $validados['dias_solicitados'] = (float) count($fechasNorm);
                }
            }
        }

        if (empty($validados['dias_solicitados']) && empty($validados['horas_solicitadas'])) {
            throw ValidationException::withMessages([
                'dias_solicitados' => ['Debe indicar dias_solicitados o horas_solicitadas mayor a 0.'],
            ]);
        }

        // Si se envió un archivo adjunto, se almacena en SharePoint (chunked) o disco local según configuración
        $archivoAlmacenado = null;
        if ($request->hasFile('archivo')) {
            $archivoSubido = $request->file('archivo');
            $archivoAlmacenado = $this->archivoStorage->almacenar($archivoSubido, [
                'carpeta_local' => 'adjuntos_permisos',
                'prefijo_local' => 'adjunto',
                'categoria' => 'respaldo',
                'fecha' => (string) ($validados['fecha_inicio'] ?? now()->format('Y-m-d')),
                'establecimiento' => $validados['unidad_solicitante'] ?? $request->input('departamento'),
                'nombre' => $validados['nombre_solicitante'] ?? null,
                'rut' => $validados['rut_solicitante'] ?? null,
                'tipo_permiso' => $validados['tipo_permiso'] ?? null,
            ]);
            $validados['archivo_adjunto_url'] = $archivoAlmacenado;
            if (empty($validados['archivo_adjunto_nombre'])) {
                $validados['archivo_adjunto_nombre'] = $archivoSubido->getClientOriginalName();
            }
        }

        try {
            $solicitud = $this->permisoService->crearSolicitud($validados);

            return response()->json([
                'status' => 'success',
                'message' => 'Solicitud de permiso creada con éxito.',
                'data' => $solicitud,
            ], 201);
        } catch (ValidationException $e) {
            if ($archivoAlmacenado !== null) {
                $this->archivoStorage->eliminar($archivoAlmacenado);
            }

            $errores = $e->errors();
            $primerError = ! empty($errores) ? collect($errores)->flatten()->first() : null;
            $mensaje = isset($errores['saldo'])
                ? $errores['saldo'][0]
                : (isset($errores['archivo']) ? $errores['archivo'][0] : ($primerError ?: 'Error de validación de saldo o datos.'));

            return response()->json([
                'status' => 'error',
                'error_code' => isset($errores['saldo']) ? 'SALDO_NO_CONFIGURADO' : 'VALIDATION_ERROR',
                'message' => $mensaje,
                'errors' => $errores,
            ], 422);
        } catch (Exception $e) {
            if ($archivoAlmacenado !== null) {
                $this->archivoStorage->eliminar($archivoAlmacenado);
            }

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Visualizar detalle de una solicitud de permiso y sus firmas.
     */
    public function show(int|string $id): JsonResponse
    {
        $cleanId = (int) preg_replace('/[^0-9]/', '', (string) $id);
        $solicitud = PermisoSolicitud::with(['firmas', 'firmasAprobadas', 'cometidos'])->find($cleanId > 0 ? $cleanId : $id);

        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $solicitud,
        ]);
    }

    /**
     * Subrogancia autogestionada: cambiar de visador en estado 'pendiente'.
     * Invalida de inmediato el token_correo del visador original y genera uno nuevo para el subrogante.
     */
    public function subrogarVisador(Request $request, int $id): JsonResponse
    {
        $solicitud = PermisoSolicitud::with(['firmas'])->find($id);

        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        $validados = $request->validate([
            'insamu_user_id' => 'nullable|string|max:64',
            'nuevo_visador_id' => 'required|string|max:64',
            'nuevo_nombre_visador' => 'nullable|string|max:255',
            'nuevo_rut_visador' => 'nullable|string|max:20',
            'nuevo_cargo_visador' => 'nullable|string|max:255',
            'es_subrogante' => 'nullable|boolean',
            'target_visador_email' => 'nullable|string|max:128',
            'target_rol' => 'nullable|string|max:64',
            'target_orden' => 'nullable|integer',
        ]);

        try {
            $resultado = $this->permisoService->subrogarVisador($solicitud, $validados);

            return response()->json([
                'status' => 'success',
                'message' => 'Visador subrogado correctamente. Token anterior invalidado y nuevo token generado.',
                'data' => $resultado,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Edición general de solicitud en estado pendiente.
     * Si incluye nuevo_visador_id, ejecuta la lógica de subrogancia.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $solicitud = PermisoSolicitud::find($id);

        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        if (! $solicitud->esPendiente()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Solo se pueden editar solicitudes en estado pendiente de visación.',
            ], 422);
        }

        if ($request->filled('nuevo_visador_id')) {
            return $this->subrogarVisador($request, $id);
        }

        $validados = $request->validate([
            'insamu_user_id' => 'nullable|string|max:64',
            'motivo' => 'nullable|string|max:1000',
        ]);

        if (! empty($validados['insamu_user_id'])) {
            $editorIdLower = strtolower(trim((string) $validados['insamu_user_id']));
            $solicitanteIdLower = strtolower(trim((string) $solicitud->insamu_user_id));
            $editorRutClean = strtolower((string) preg_replace('/[^0-9kK]/', '', (string) $validados['insamu_user_id']));
            $solicitanteRutClean = strtolower((string) preg_replace('/[^0-9kK]/', '', (string) $solicitud->rut_solicitante));

            $esOwner = ($editorIdLower !== '' && $editorIdLower === $solicitanteIdLower)
                || ($editorRutClean !== '' && $solicitanteRutClean !== '' && $editorRutClean === $solicitanteRutClean);

            if (! $esOwner) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Solo el funcionario creador de la solicitud puede modificarla.',
                ], 422);
            }
        }

        if (isset($validados['motivo']) && $validados['motivo'] !== '') {
            $motivoAnterior = $solicitud->motivo;
            $solicitud->motivo = $validados['motivo'];
            $solicitud->save();

            LogSistema::registrar(
                'ACTUALIZACION_SOLICITUD',
                $validados['insamu_user_id'] ?? $solicitud->insamu_user_id,
                'permisos_solicitudes',
                $solicitud->id,
                [
                    'motivo_anterior' => $motivoAnterior,
                    'motivo_nuevo' => $solicitud->motivo,
                ]
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Solicitud actualizada.',
            'data' => $solicitud->load('firmas'),
        ]);
    }

    /**
     * Anulación directa instantánea de un permiso no decretado por el funcionario.
     */
    public function anularDirecto(Request $request, int $id): JsonResponse
    {
        $solicitud = PermisoSolicitud::find($id);

        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        $validados = $request->validate([
            'insamu_user_id' => 'nullable|string|max:64',
            'anulado_por' => 'nullable|string|max:128',
            'motivo' => 'nullable|string|max:1000',
        ]);

        try {
            $solicitudActualizada = $this->permisoService->anularDirecto($solicitud, $validados);

            return response()->json([
                'status' => 'success',
                'message' => 'Permiso anulado exitosamente de forma directa e inmediata.',
                'data' => $solicitudActualizada,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Solicitar anulación de la solicitud por parte del usuario.
     * Si no está decretado, se anula de forma directa e inmediata.
     * Si está decretado, cambia a 'pendiente_anulacion' para resolución de RRHH.
     */
    public function solicitarAnulacion(Request $request, int $id): JsonResponse
    {
        $solicitud = PermisoSolicitud::find($id);

        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        $validados = $request->validate([
            'insamu_user_id' => 'nullable|string|max:64',
            'anulado_por' => 'nullable|string|max:128',
            'motivo' => 'nullable|string|max:1000',
            'accion' => 'nullable|string|max:32',
        ]);

        try {
            if (($validados['accion'] ?? '') === 'anular_directo') {
                $solicitudActualizada = $this->permisoService->anularDirecto($solicitud, $validados);

                return response()->json([
                    'status' => 'success',
                    'message' => 'Permiso anulado exitosamente de forma directa e inmediata.',
                    'data' => $solicitudActualizada,
                ]);
            }

            $solicitudActualizada = $this->permisoService->solicitarAnulacion($solicitud, $validados);

            return response()->json([
                'status' => 'success',
                'message' => 'Solicitud de anulación registrada. El permiso ha pasado a estado pendiente_anulacion.',
                'data' => $solicitudActualizada,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Descarga del PDF inalterable del permiso.
     * BLOQUEADO si la solicitud está en estado 'pendiente_anulacion'.
     */
    public function descargarPdf(Request $request, int|string $id)
    {
        $cleanId = (int) preg_replace('/[^0-9]/', '', (string) $id);
        $solicitud = PermisoSolicitud::with(['firmas', 'cometidos'])->find($cleanId ?: $id);

        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        // Regla: Bloquea la descarga del PDF si está en pendiente_anulacion
        if (! $solicitud->permiteDescargaPdf()) {
            return response()->json([
                'status' => 'error',
                'error' => 'Descarga de PDF bloqueada: la solicitud se encuentra en estado pendiente_anulacion.',
                'message' => 'No es posible descargar el certificado mientras la solicitud esté en proceso de anulación.',
            ], 403);
        }

        $validationUrl = trim((string) $request->query('validation_url', ''));
        $pdf = $this->pdfService->generarPdf($solicitud, $validationUrl !== '' ? $validationUrl : null);

        LogSistema::registrar(
            'DESCARGA_PDF',
            request()->header('X-USER-ID') ?? $solicitud->insamu_user_id,
            'permisos_solicitudes',
            $solicitud->id,
            ['estado' => $solicitud->estado]
        );

        $nombreArchivo = sprintf('permiso_insamu_%06d.pdf', $solicitud->id);

        return $pdf->stream($nombreArchivo);
    }

    /**
     * Solicitante: Corregir y reenviar una solicitud en estado 'devuelto_observaciones' (sin cambiar tipo_permiso).
     */
    public function reenviar(Request $request, int $id): JsonResponse
    {
        $solicitud = PermisoSolicitud::find($id);
        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        foreach (['visadores', 'fechas_seleccionadas', 'horarios_por_dia'] as $jsonField) {
            if (is_string($request->input($jsonField))) {
                $decoded = json_decode($request->input($jsonField), true);
                if (is_array($decoded)) {
                    $request->merge([$jsonField => $decoded]);
                }
            }
        }

        $validados = $request->validate([
            'insamu_user_id' => 'required|string|max:64',
            'tipo_permiso' => 'nullable|string|max:100',
            'unidad_solicitante' => 'nullable|string|max:255',
            'fecha_inicio' => 'required_without:fechas_seleccionadas|nullable|date',
            'fecha_fin' => 'required_without:fechas_seleccionadas|nullable|date|after_or_equal:fecha_inicio',
            'fechas_seleccionadas' => 'nullable|array',
            'fechas_seleccionadas.*' => 'date',
            'horarios_por_dia' => 'nullable|array',
            'horarios_por_dia.*.fecha' => 'required_with:horarios_por_dia|date',
            'horarios_por_dia.*.hora_desde' => 'required_with:horarios_por_dia|string|max:16',
            'horarios_por_dia.*.hora_hasta' => 'required_with:horarios_por_dia|string|max:16',
            'horarios_por_dia.*.horas' => 'nullable|numeric|min:0.25',
            'dias_solicitados' => 'nullable|numeric|min:0',
            'horas_solicitadas' => 'nullable|numeric|min:0.25',
            'jornada' => 'nullable|string|max:32',
            'hora_desde' => 'nullable|string|max:16',
            'hora_hasta' => 'nullable|string|max:16',
            'parentesco_fallecimiento' => 'nullable|string|max:64',
            'motivo' => 'nullable|string|max:1000',
            'localidad_ciudad' => 'nullable|string|max:255',
            'es_subrogante' => 'nullable|boolean',
            'visadores' => 'nullable|array',
            'archivo' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:10240',
        ]);

        $archivoAlmacenado = null;
        $archivoAnterior = $solicitud->archivo_adjunto_url;
        if ($request->hasFile('archivo')) {
            $archivoSubido = $request->file('archivo');
            $fechaAplica = (string) ($validados['fecha_inicio'] ?? $solicitud->fecha_inicio?->format('Y-m-d') ?? now()->format('Y-m-d'));
            $archivoAlmacenado = $this->archivoStorage->almacenar($archivoSubido, [
                'carpeta_local' => 'adjuntos_permisos',
                'prefijo_local' => 'adjunto',
                'categoria' => 'respaldo',
                'fecha' => $fechaAplica,
                'establecimiento' => $validados['unidad_solicitante'] ?? $solicitud->unidad_solicitante,
                'nombre' => $solicitud->nombre_solicitante,
                'rut' => $solicitud->rut_solicitante,
                'tipo_permiso' => $solicitud->tipo_permiso,
                'folio' => $solicitud->id,
            ]);
            $validados['archivo_adjunto_url'] = $archivoAlmacenado;
            $validados['archivo_adjunto_nombre'] = $archivoSubido->getClientOriginalName();
        }

        try {
            $actualizada = $this->permisoService->reenviarSolicitud($solicitud, $validados);

            if ($archivoAlmacenado !== null && ! empty($archivoAnterior) && $archivoAnterior !== $archivoAlmacenado && $this->archivoStorage->esReferenciaValida($archivoAnterior, 'adjuntos_permisos/')) {
                $this->archivoStorage->eliminar($archivoAnterior);
            }

            return response()->json([
                'status' => 'success',
                'message' => 'Solicitud corregida y reenviada correctamente.',
                'data' => $actualizada,
            ]);
        } catch (ValidationException $e) {
            if ($archivoAlmacenado !== null) {
                $this->archivoStorage->eliminar($archivoAlmacenado);
            }
            $errores = $e->errors();
            $primerError = ! empty($errores) ? collect($errores)->flatten()->first() : 'Error de validación al reenviar.';

            return response()->json([
                'status' => 'error',
                'message' => $primerError,
                'errors' => $errores,
            ], 422);
        } catch (Exception $e) {
            if ($archivoAlmacenado !== null) {
                $this->archivoStorage->eliminar($archivoAlmacenado);
            }

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Secretaría DESAM: Registra aprobación, devolución o rechazo físico de Alcaldía con PDF escaneado obligatorio.
     */
    public function resolverAlcaldia(Request $request, int $id): JsonResponse
    {
        $solicitud = PermisoSolicitud::find($id);
        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        $validados = $request->validate([
            'accion' => 'required|in:aprobar,devolver,rechazar',
            'insamu_user_id' => 'required|string|max:64',
            'nombre_firmante' => 'nullable|string|max:255',
            'rut_firmante' => 'nullable|string|max:20',
            'observaciones' => 'nullable|string|max:1000|required_if:accion,devolver,rechazar',
            'archivo_alcaldia' => 'required|file|mimes:pdf,jpg,jpeg,png|max:15360',
        ], [
            'archivo_alcaldia.required' => 'Debe adjuntar el documento escaneado firmado o resuelto por Alcaldía.',
        ]);

        $archivo = $request->file('archivo_alcaldia');
        $rutaAlmacenada = $this->archivoStorage->almacenar($archivo, [
            'carpeta_local' => 'alcaldia_permisos',
            'prefijo_local' => 'alcaldia',
            'categoria' => 'alcaldia',
            'fecha' => (string) ($solicitud->fecha_inicio?->format('Y-m-d') ?? now()->format('Y-m-d')),
            'establecimiento' => $solicitud->unidad_solicitante,
            'nombre' => $solicitud->nombre_solicitante,
            'rut' => $solicitud->rut_solicitante,
            'tipo_permiso' => $solicitud->tipo_permiso,
            'folio' => $solicitud->id,
        ]);
        $validados['archivo_alcaldia_url'] = $rutaAlmacenada;
        $validados['archivo_alcaldia_nombre'] = $archivo->getClientOriginalName();

        try {
            $actualizada = $this->permisoService->resolverAlcaldia($solicitud, $validados);

            return response()->json([
                'status' => 'success',
                'message' => 'Resolución de Alcaldía registrada correctamente.',
                'data' => $actualizada,
            ]);
        } catch (Exception $e) {
            $this->archivoStorage->eliminar($rutaAlmacenada);

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Descarga el documento PDF escaneado firmado por Alcaldía.
     */
    public function descargarPdfAlcaldia(Request $request, int $id): Response
    {
        $solicitud = PermisoSolicitud::find($id);
        if (! $solicitud || ! $this->archivoStorage->esReferenciaValida($solicitud->archivo_alcaldia_url, 'alcaldia_permisos/')) {
            return response()->json([
                'status' => 'error',
                'message' => 'El permiso no cuenta con documento escaneado de Alcaldía.',
            ], 404);
        }

        return $this->archivoStorage->descargar(
            (string) $solicitud->archivo_alcaldia_url,
            $solicitud->archivo_alcaldia_nombre ?? "permiso_alcaldia_{$id}.pdf",
            $request->boolean('download')
        );
    }

    /**
     * Funcionario: Guarda o actualiza el cometido diario de un permiso de Capacitación / Reunión Comisión de Servicio.
     */
    public function guardarCometido(Request $request, int $id): JsonResponse
    {
        $solicitud = PermisoSolicitud::find($id);
        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        $validados = $request->validate([
            'insamu_user_id' => 'required|string|max:64',
            'registrado_por' => 'nullable|string|max:128',
            'fecha' => 'required|date',
            'localidad_ciudad' => 'nullable|string|max:255',
            'pago_viatico' => 'nullable|boolean',
            'pago_pasajes' => 'nullable|boolean',
            'uso_vehiculo' => 'required|in:no,particular,municipal',
            'patente' => 'nullable|string|max:20',
            'observaciones' => 'nullable|string|max:1000',
            'evidencia' => 'nullable|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:10240',
        ]);

        $rutaEvidencia = null;
        if ($request->hasFile('evidencia')) {
            $archivo = $request->file('evidencia');
            $rutaEvidencia = $this->archivoStorage->almacenar($archivo, [
                'carpeta_local' => 'cometidos_evidencias',
                'prefijo_local' => 'cometido',
                'categoria' => 'cometido',
                'fecha' => Carbon::parse((string) $validados['fecha'])->format('Y-m-d'),
                'establecimiento' => $solicitud->unidad_solicitante,
                'nombre' => $solicitud->nombre_solicitante,
                'rut' => $solicitud->rut_solicitante,
                'tipo_permiso' => $solicitud->tipo_permiso,
                'folio' => $solicitud->id,
            ]);
            $validados['evidencia_url'] = $rutaEvidencia;
            $validados['evidencia_nombre'] = $archivo->getClientOriginalName();
        }

        try {
            $cometido = $this->permisoService->guardarCometido($solicitud, $validados);

            return response()->json([
                'status' => 'success',
                'message' => 'Cometido registrado correctamente.',
                'data' => $cometido,
            ], 201);
        } catch (ValidationException $e) {
            if ($rutaEvidencia !== null) {
                $this->archivoStorage->eliminar($rutaEvidencia);
            }
            $errores = $e->errors();
            $primerError = ! empty($errores) ? collect($errores)->flatten()->first() : 'Error de validación del cometido.';

            return response()->json([
                'status' => 'error',
                'message' => $primerError,
                'errors' => $errores,
            ], 422);
        } catch (Exception $e) {
            if ($rutaEvidencia !== null) {
                $this->archivoStorage->eliminar($rutaEvidencia);
            }

            return response()->json([
                'status' => 'error',
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Genera y transmite el PDF del formulario de Cometido diario.
     */
    public function descargarCometidoPdf(int $id, int $cometidoId)
    {
        $solicitud = PermisoSolicitud::with(['firmasAprobadas'])->find($id);
        if (! $solicitud) {
            return response()->json(['status' => 'error', 'message' => "Solicitud #{$id} no encontrada."], 404);
        }

        $cometido = PermisoCometido::where('permiso_id', $solicitud->id)->find($cometidoId);
        if (! $cometido) {
            return response()->json(['status' => 'error', 'message' => "Cometido #{$cometidoId} no encontrado."], 404);
        }

        $pdf = $this->pdfService->generarCometidoPdf($solicitud, $cometido);
        $fechaSlug = Carbon::parse($cometido->fecha)->format('Ymd');

        return $pdf->stream(sprintf('cometido_permiso_%06d_%s.pdf', $solicitud->id, $fechaSlug));
    }

    /**
     * Descarga el archivo de evidencia adjunto a un cometido diario.
     */
    public function descargarCometidoEvidencia(Request $request, int $id, int $cometidoId): Response
    {
        $cometido = PermisoCometido::where('permiso_id', $id)->find($cometidoId);
        if (! $cometido || ! $this->archivoStorage->esReferenciaValida($cometido->evidencia_url, 'cometidos_evidencias/')) {
            return response()->json(['status' => 'error', 'message' => 'Evidencia de cometido no encontrada.'], 404);
        }

        return $this->archivoStorage->descargar(
            (string) $cometido->evidencia_url,
            $cometido->evidencia_nombre ?? "evidencia_cometido_{$cometidoId}.pdf",
            $request->boolean('download')
        );
    }

    /**
     * Subir o actualizar el archivo adjunto para una solicitud existente.
     */
    public function subirAdjunto(Request $request, int $id): JsonResponse
    {
        $solicitud = PermisoSolicitud::find($id);

        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        $request->validate([
            'archivo' => 'required|file|mimes:pdf,jpg,jpeg,png,doc,docx|max:10240',
        ], [
            'archivo.required' => 'Debe adjuntar un archivo válido.',
            'archivo.mimes' => 'El archivo adjunto debe ser de formato PDF, JPG, PNG, DOC o DOCX.',
            'archivo.max' => 'El archivo adjunto no puede exceder los 10MB.',
        ]);

        $archivo = $request->file('archivo');
        $archivoAnterior = $solicitud->archivo_adjunto_url;
        $rutaAlmacenada = $this->archivoStorage->almacenar($archivo, [
            'carpeta_local' => 'adjuntos_permisos',
            'prefijo_local' => 'adjunto',
            'categoria' => 'respaldo',
            'fecha' => (string) ($solicitud->fecha_inicio?->format('Y-m-d') ?? now()->format('Y-m-d')),
            'establecimiento' => $solicitud->unidad_solicitante,
            'nombre' => $solicitud->nombre_solicitante,
            'rut' => $solicitud->rut_solicitante,
            'tipo_permiso' => $solicitud->tipo_permiso,
            'folio' => $solicitud->id,
        ]);

        $solicitud->archivo_adjunto_url = $rutaAlmacenada;
        $solicitud->archivo_adjunto_nombre = $archivo->getClientOriginalName();
        $solicitud->save();

        if (! empty($archivoAnterior) && $archivoAnterior !== $rutaAlmacenada && $this->archivoStorage->esReferenciaValida($archivoAnterior, 'adjuntos_permisos/')) {
            $this->archivoStorage->eliminar($archivoAnterior);
        }

        LogSistema::registrar(
            'SUBIDA_ARCHIVO_ADJUNTO',
            $request->input('insamu_user_id', $solicitud->insamu_user_id),
            'permisos_solicitudes',
            $solicitud->id,
            [
                'archivo_url' => $rutaAlmacenada,
                'nombre_original' => $archivo->getClientOriginalName(),
                'tamano_bytes' => $archivo->getSize(),
            ]
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Archivo adjunto subido y almacenado correctamente.',
            'data' => [
                'solicitud_id' => $solicitud->id,
                'archivo_adjunto_url' => $rutaAlmacenada,
                'url_descarga' => url("/api/permisos/{$solicitud->id}/adjunto"),
            ],
        ]);
    }

    /**
     * Descargar o visualizar el archivo adjunto de una solicitud.
     */
    public function descargarAdjunto(Request $request, int $id): Response
    {
        $solicitud = PermisoSolicitud::find($id);

        if (! $solicitud) {
            return response()->json([
                'status' => 'error',
                'message' => "Solicitud #{$id} no encontrada.",
            ], 404);
        }

        if (! $this->archivoStorage->esReferenciaValida($solicitud->archivo_adjunto_url, 'adjuntos_permisos/')) {
            return response()->json([
                'status' => 'error',
                'message' => 'La solicitud no cuenta con un archivo adjunto.',
            ], 404);
        }

        LogSistema::registrar(
            'DESCARGA_ARCHIVO_ADJUNTO',
            $request->input('insamu_user_id', $solicitud->insamu_user_id),
            'permisos_solicitudes',
            $solicitud->id,
            ['archivo' => $solicitud->archivo_adjunto_url]
        );

        return $this->archivoStorage->descargar(
            (string) $solicitud->archivo_adjunto_url,
            $solicitud->archivo_adjunto_nombre,
            $request->boolean('download')
        );
    }
}
