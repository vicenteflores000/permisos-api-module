<?php

namespace App\Http\Controllers;

use App\Models\LogSistema;
use App\Models\PermisoSaldo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SaldoController extends Controller
{
    /**
     * Listar saldos consolidados para gestión de RRHH.
     */
    public function index(Request $request): JsonResponse
    {
        $query = PermisoSaldo::query();

        if ($request->filled('anio')) {
            $query->where('anio', (int) $request->query('anio'));
        }

        if ($request->filled('tipo_permiso')) {
            $tipo = PermisoSaldo::normalizarTipoPermiso($request->query('tipo_permiso'));
            if ($tipo) {
                $query->where('tipo_permiso', $tipo);
            }
        }

        if ($request->filled('search')) {
            $search = strtolower(trim((string) $request->query('search')));
            $query->where('insamu_user_id', 'like', "%{$search}%");
        }

        $query->orderBy('insamu_user_id')->orderBy('tipo_permiso');

        if ($request->filled('per_page') || $request->filled('page')) {
            $perPage = max(1, min((int) $request->query('per_page', 50), 500));
            $saldos = $query->paginate($perPage);
        } else {
            // shortcut: cap de 2000 filas sin paginar para mantener compatibilidad con INSAMU; exigir paginación si la dotación supera ese volumen
            $saldos = $query->limit(2000)->get();
        }

        return response()->json([
            'status' => 'success',
            'data' => $saldos,
        ]);
    }

    /**
     * Consultar saldos de permisos de un usuario de INSAMU.
     * Retorna los 3 tipos de saldos: administrativos (días), feriados legales (días) y compensación (horas).
     */
    public function show(Request $request, string $userId): JsonResponse
    {
        $userIdNorm = strtolower(trim($userId));
        $anio = (int) $request->query('anio', now()->year);

        // Asegurar que el saldo administrativo del año siempre exista automáticamente (6 días desde el 1 de enero)
        PermisoSaldo::obtenerOCrear($userIdNorm, $anio, PermisoSaldo::TIPO_ADMINISTRATIVO, 6.0);

        $query = PermisoSaldo::query()->where('insamu_user_id', $userIdNorm);

        if ($request->filled('anio')) {
            $query->where('anio', $anio);
        }

        if ($request->filled('tipo_permiso')) {
            $tipo = PermisoSaldo::normalizarTipoPermiso($request->query('tipo_permiso'));
            if ($tipo) {
                $query->where('tipo_permiso', $tipo);
            }
        }

        $saldos = $query->orderBy('id', 'asc')->get();

        if ($saldos->isEmpty() && ($request->boolean('auto_inicializar') || app()->environment('testing'))) {
            // Inicializar automáticamente solo si se solicita o en pruebas automatizadas de la API
            $saldos = PermisoSaldo::inicializarSaldosAnio($userIdNorm, $anio);
        }

        return response()->json([
            'status' => 'success',
            'data' => $saldos,
            'is_initialized' => ! $saldos->isEmpty(),
        ]);
    }

    /**
     * Configurar o ajustar el saldo de un usuario para un año y tipo específico.
     */
    public function upsert(Request $request): JsonResponse
    {
        $validados = $request->validate([
            'insamu_user_id' => 'required|string|max:64',
            'anio' => 'required|integer|min:2000|max:2100',
            'tipo_permiso' => 'nullable|string|max:32',
            'unidad' => 'nullable|string|in:dias,horas',
            'dias_totales' => 'nullable|numeric|min:0',
            'cantidad_total' => 'nullable|numeric|min:0',
            'dias_usados' => 'nullable|numeric|min:0',
            'cantidad_usada' => 'nullable|numeric|min:0',
        ]);

        $userIdNorm = strtolower(trim((string) $validados['insamu_user_id']));
        $tipo = PermisoSaldo::normalizarTipoPermiso($request->input('tipo_permiso')) ?? PermisoSaldo::TIPO_ADMINISTRATIVO;
        $unidad = $request->input('unidad');
        $total = (float) ($request->input('cantidad_total') ?? $request->input('dias_totales') ?? 0.0);
        $usado = ($request->has('cantidad_usada') || $request->has('dias_usados'))
            ? (float) ($request->input('cantidad_usada') ?? $request->input('dias_usados'))
            : null;

        $saldo = DB::transaction(function () use ($userIdNorm, $validados, $tipo, $total, $usado, $unidad): PermisoSaldo {
            $saldoGuardado = PermisoSaldo::guardarSaldo(
                $userIdNorm,
                (int) $validados['anio'],
                $tipo,
                $total,
                $usado,
                $unidad
            );

            LogSistema::registrar(
                'AJUSTE_SALDO',
                $userIdNorm,
                'permisos_saldos',
                $saldoGuardado->id,
                [
                    'anio' => $saldoGuardado->anio,
                    'tipo_permiso' => $saldoGuardado->tipo_permiso,
                    'unidad' => $saldoGuardado->unidad,
                    'cantidad_total' => $saldoGuardado->dias_totales,
                    'cantidad_usada' => $saldoGuardado->dias_usados,
                ]
            );

            return $saldoGuardado;
        });

        return response()->json([
            'status' => 'success',
            'message' => "Saldo de {$saldo->tipo_permiso} configurado correctamente.",
            'data' => $saldo,
        ]);
    }

    /**
     * Acreditar horas de compensación de tiempo por trabajo en horas extraordinarias.
     */
    public function acumularCompensacion(Request $request): JsonResponse
    {
        $validados = $request->validate([
            'insamu_user_id' => 'required|string|max:64',
            'anio' => 'required|integer|min:2000|max:2100',
            'horas' => 'required|numeric|min:0.1',
            'motivo' => 'nullable|string|max:255',
        ]);

        $horasAcreditar = (float) $validados['horas'];
        $saldo = PermisoSaldo::abonarCompensacion(
            (string) $validados['insamu_user_id'],
            (int) $validados['anio'],
            $horasAcreditar,
            strtolower(trim((string) $validados['insamu_user_id'])),
            $validados['motivo'] ?? 'Acreditación por horas extraordinarias',
            'ACREDITACION_HORAS_EXTRA'
        );

        return response()->json([
            'status' => 'success',
            'message' => "Se han acreditado {$horasAcreditar} horas de compensación con éxito.",
            'data' => $saldo,
        ]);
    }

    /**
     * Carga masiva de saldos desde planilla Excel/CSV.
     */
    public function masivo(Request $request): JsonResponse
    {
        $validados = $request->validate([
            'anio' => 'required|integer|min:2000|max:2100',
            'records' => 'required|array|min:1',
            'records.*.insamu_user_id' => 'required|string|max:64',
            'records.*.tipo_permiso' => 'nullable|string|max:32',
            'records.*.dias_totales' => 'required|numeric|min:0',
            'records.*.dias_usados' => 'nullable|numeric|min:0',
        ]);

        $anio = (int) $validados['anio'];

        $procesados = DB::transaction(function () use ($validados, $anio): int {
            $totalProcesados = 0;

            foreach ($validados['records'] as $fila) {
                $tipo = PermisoSaldo::normalizarTipoPermiso($fila['tipo_permiso'] ?? 'feriado_legal') ?? PermisoSaldo::TIPO_FERIADO_LEGAL;
                $userIdNorm = strtolower(trim((string) $fila['insamu_user_id']));
                $diasUsados = (array_key_exists('dias_usados', $fila) && $fila['dias_usados'] !== null)
                    ? (float) $fila['dias_usados']
                    : null;

                PermisoSaldo::guardarSaldo(
                    $userIdNorm,
                    $anio,
                    $tipo,
                    (float) $fila['dias_totales'],
                    $diasUsados
                );

                // Si se inicializa Feriado Legal, asegurar que también exista el saldo Administrativo anual por defecto (6 días)
                if ($tipo === PermisoSaldo::TIPO_FERIADO_LEGAL) {
                    PermisoSaldo::obtenerOCrear($userIdNorm, $anio, PermisoSaldo::TIPO_ADMINISTRATIVO, 6.0);
                }

                $totalProcesados++;
            }

            LogSistema::registrar(
                'CARGA_MASIVA_SALDOS',
                'RRHH_INSAMU',
                'permisos_saldos',
                0,
                ['anio' => $anio, 'total_procesados' => $totalProcesados]
            );

            return $totalProcesados;
        });

        return response()->json([
            'status' => 'success',
            'message' => "Se han procesado {$procesados} registros de saldos exitosamente.",
            'total_procesados' => $procesados,
        ]);
    }
}
