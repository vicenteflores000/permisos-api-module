<?php

namespace App\Services;

use App\Models\PermisoSolicitud;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

class SolapamientoFechasValidator
{
    /**
     * Valida que no existan solapamientos indebidos de fechas para el mismo funcionario.
     * Reglas:
     * 1. Si la solicitud nueva o la existente es de Día Completo (jornada Completa / días >= 1), no se permite ninguna otra solicitud en esa fecha.
     * 2. Si ambas son parciales (ej. media jornada administrativa + compensación horaria), se permite la concurrencia.
     * 3. Si ambas son media jornada y coinciden en el mismo turno (ej. Mañana con Mañana), se bloquea.
     * 4. Si ambas son por horas en la misma fecha y sus rangos horarios se cruzan, se bloquea (soportando horarios distintos por día).
     *
     * @param  array<int, string>|null  $fechasSeleccionadas
     * @param  array<int, array<string, mixed>>|null  $horariosPorDia
     */
    public function validar(
        string $userId,
        ?string $rutSolicitante,
        string $fechaInicioStr,
        string $fechaFinStr,
        string $jornada,
        float $diasSolicitados,
        ?float $horasSolicitadas,
        ?string $horaDesde,
        ?string $horaHasta,
        ?array $fechasSeleccionadas = null,
        ?int $excluirSolicitudId = null,
        ?array $horariosPorDia = null
    ): void {
        $userIdLower = strtolower(trim($userId));
        $rutClean = strtolower((string) preg_replace('/[^0-9kK]/', '', (string) $rutSolicitante));

        $query = PermisoSolicitud::query()
            ->where(function ($q) use ($userIdLower, $rutClean): void {
                $q->where('insamu_user_id', $userIdLower);
                if ($rutClean !== '') {
                    $q->orWhereRaw("REPLACE(REPLACE(LOWER(rut_solicitante), '.', ''), '-', '') = ?", [$rutClean]);
                }
            })
            ->whereNotIn('estado', [
                PermisoSolicitud::ESTADO_ANULADO,
                PermisoSolicitud::ESTADO_RECHAZADO,
            ])
            ->where(function ($q) use ($fechaInicioStr, $fechaFinStr): void {
                $q->where('fecha_inicio', '<=', $fechaFinStr)
                    ->where('fecha_fin', '>=', $fechaInicioStr);
            });

        if ($excluirSolicitudId !== null && $excluirSolicitudId > 0) {
            $query->where('id', '!=', $excluirSolicitudId);
        }

        $solicitudes = $query->get();

        if ($solicitudes->isEmpty()) {
            return;
        }

        $jornadaLower = mb_strtolower(trim($jornada));
        $esHorasNuevo = ! empty($horasSolicitadas) || in_array($jornadaLower, ['horas', 'por horas', 'por_horas'], true) || ! empty($horariosPorDia);
        $esMediaJornadaNuevo = in_array($jornadaLower, ['mañana', 'tarde'], true) || ($diasSolicitados == 0.5 && ! $esHorasNuevo);
        $esDiaCompletoNuevo = ! $esHorasNuevo && ! $esMediaJornadaNuevo;

        $fechasNuevas = $this->expandirFechas($fechaInicioStr, $fechaFinStr, $fechasSeleccionadas);
        $mapaHorariosNuevo = $this->mapearHorariosPorDia($horariosPorDia, $fechasNuevas, $horaDesde, $horaHasta);

        foreach ($solicitudes as $existente) {
            $fechasExistentes = $this->expandirFechas(
                Carbon::parse($existente->fecha_inicio)->format('Y-m-d'),
                Carbon::parse($existente->fecha_fin)->format('Y-m-d'),
                is_array($existente->fechas_seleccionadas) ? $existente->fechas_seleccionadas : null
            );

            $coincidencias = array_values(array_intersect($fechasNuevas, $fechasExistentes));
            if (empty($coincidencias)) {
                continue;
            }

            $diaSolapado = Carbon::parse($coincidencias[0])->format('d/m/Y');

            $jornadaExistLower = mb_strtolower(trim((string) $existente->jornada));
            $esHorasExistente = ! empty($existente->horas_solicitadas)
                || in_array($jornadaExistLower, ['horas', 'por horas', 'por_horas'], true)
                || ! empty($existente->horarios_por_dia);
            $esMediaJornadaExistente = in_array($jornadaExistLower, ['mañana', 'tarde'], true)
                || ((float) $existente->dias_solicitados == 0.5 && ! $esHorasExistente);
            $esDiaCompletoExistente = ! $esHorasExistente && ! $esMediaJornadaExistente;

            // Regla 1: Si la nueva solicitud es día completo
            if ($esDiaCompletoNuevo) {
                throw ValidationException::withMessages([
                    'fecha_inicio' => [
                        "No es posible solicitar un permiso de jornada completa para el {$diaSolapado}: ya cuenta con una solicitud activa ({$existente->tipo_permiso}, Solicitud #{$existente->id}) para esa misma fecha.",
                    ],
                ]);
            }

            // Regla 2: Si la solicitud existente es día completo
            if ($esDiaCompletoExistente) {
                throw ValidationException::withMessages([
                    'fecha_inicio' => [
                        "No es posible ingresar la solicitud: ya cuenta con un permiso de jornada completa ({$existente->tipo_permiso}, Solicitud #{$existente->id}) para el {$diaSolapado}.",
                    ],
                ]);
            }

            // Regla 3: Si ambas son media jornada y comparten turno (mañana con mañana, o tarde con tarde)
            if ($esMediaJornadaNuevo && $esMediaJornadaExistente) {
                if ($jornadaLower === $jornadaExistLower || empty($jornadaExistLower)) {
                    $turnoTexto = $jornadaLower === 'mañana' ? 'la mañana' : ($jornadaLower === 'tarde' ? 'la tarde' : 'media jornada');
                    throw ValidationException::withMessages([
                        'jornada' => [
                            "Ya registra una solicitud activa de media jornada en {$turnoTexto} ({$existente->tipo_permiso}, Solicitud #{$existente->id}) para el {$diaSolapado}.",
                        ],
                    ]);
                }
            }

            // Regla 4: Si ambas son por horas en alguna fecha coincidente y se cruzan en horario
            if ($esHorasNuevo && $esHorasExistente) {
                $mapaHorariosExist = $this->mapearHorariosPorDia(
                    is_array($existente->horarios_por_dia) ? $existente->horarios_por_dia : null,
                    $fechasExistentes,
                    $existente->hora_desde,
                    $existente->hora_hasta
                );

                foreach ($coincidencias as $fechaCoincidente) {
                    $rangoNuevo = $mapaHorariosNuevo[$fechaCoincidente] ?? null;
                    $rangoExist = $mapaHorariosExist[$fechaCoincidente] ?? null;
                    if (! $rangoNuevo || ! $rangoExist) {
                        continue;
                    }

                    if ($rangoNuevo['desde'] < $rangoExist['hasta'] && $rangoNuevo['hasta'] > $rangoExist['desde']) {
                        $diaFmt = Carbon::parse($fechaCoincidente)->format('d/m/Y');
                        throw ValidationException::withMessages([
                            'hora_desde' => [
                                "El horario solicitado ({$rangoNuevo['desde']} a {$rangoNuevo['hasta']}) se solapa con otro permiso horario activo (#{$existente->id}: {$rangoExist['desde']} a {$rangoExist['hasta']}) para el {$diaFmt}.",
                            ],
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $horariosPorDia
     * @param  array<int, string>  $fechas
     * @return array<string, array{desde: string, hasta: string}>
     */
    protected function mapearHorariosPorDia(?array $horariosPorDia, array $fechas, ?string $horaDesdeDefault, ?string $horaHastaDefault): array
    {
        $mapa = [];

        if (! empty($horariosPorDia)) {
            foreach ($horariosPorDia as $item) {
                if (! is_array($item) || empty($item['fecha']) || empty($item['hora_desde']) || empty($item['hora_hasta'])) {
                    continue;
                }
                $mapa[(string) $item['fecha']] = [
                    'desde' => substr((string) $item['hora_desde'], 0, 5),
                    'hasta' => substr((string) $item['hora_hasta'], 0, 5),
                ];
            }
        }

        if (! empty($horaDesdeDefault) && ! empty($horaHastaDefault)) {
            $d = substr($horaDesdeDefault, 0, 5);
            $h = substr($horaHastaDefault, 0, 5);
            foreach ($fechas as $f) {
                if (! isset($mapa[$f])) {
                    $mapa[$f] = ['desde' => $d, 'hasta' => $h];
                }
            }
        }

        return $mapa;
    }

    /**
     * @return array<int, string>
     */
    public function normalizarFechas(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($raw)) {
            return [];
        }

        $dates = [];
        foreach ($raw as $item) {
            $str = trim((string) $item);
            if ($str !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $str)) {
                $dates[] = $str;
            }
        }
        $dates = array_values(array_unique($dates));
        sort($dates);

        return $dates;
    }

    /**
     * @param  array<int, string>|null  $fechasSeleccionadas
     * @return array<int, string>
     */
    protected function expandirFechas(string $fechaInicioStr, string $fechaFinStr, ?array $fechasSeleccionadas = null): array
    {
        $normalizadas = $this->normalizarFechas($fechasSeleccionadas);
        if (! empty($normalizadas)) {
            return $normalizadas;
        }

        $inicio = Carbon::parse($fechaInicioStr)->startOfDay();
        $fin = Carbon::parse($fechaFinStr)->startOfDay();
        if ($fin->lessThan($inicio)) {
            return [$inicio->format('Y-m-d')];
        }

        $dates = [];
        $cursor = $inicio->copy();
        for ($i = 0; $i < 366 && $cursor->lessThanOrEqualTo($fin); $i++) {
            $dates[] = $cursor->format('Y-m-d');
            $cursor->addDay();
        }

        return $dates;
    }
}
