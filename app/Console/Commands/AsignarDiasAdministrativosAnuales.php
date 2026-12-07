<?php

namespace App\Console\Commands;

use App\Models\LogSistema;
use App\Models\PermisoSaldo;
use App\Models\PermisoSolicitud;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AsignarDiasAdministrativosAnuales extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'permisos:asignar-administrativos-anuales
                            {--anio= : Año calendario para el cual asignar los días administrativos (por defecto el año entrante/actual)}
                            {--user= : ID de un funcionario específico (opcional)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Asigna automáticamente 6 días administrativos a cada funcionario activo cada 1 de enero a las 00:00 (caducidad estricta al 31 de diciembre)';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $anio = (int) ($this->option('anio') ?: now()->year);
        $userFiltro = $this->option('user');

        $this->info("Iniciando asignación automática de días administrativos para el año {$anio}...");

        $userIds = collect();

        if ($userFiltro) {
            $userIds = collect([strtolower(trim((string) $userFiltro))]);
        } else {
            // Obtener funcionarios activos conocidos por el sistema (normalizados a minúsculas)
            $saldosUsers = PermisoSaldo::distinct()->pluck('insamu_user_id');
            $solicitudesUsers = PermisoSolicitud::distinct()->pluck('insamu_user_id');

            $userIds = $saldosUsers
                ->merge($solicitudesUsers)
                ->map(fn ($u) => strtolower(trim((string) $u)))
                ->filter(fn (string $u) => $u !== '')
                ->unique()
                ->values();
        }

        if ($userIds->isEmpty()) {
            $this->warn('No se encontraron funcionarios activos para procesar.');

            return self::SUCCESS;
        }

        $procesados = 0;

        DB::transaction(function () use ($userIds, $anio, &$procesados): void {
            foreach ($userIds as $userId) {
                // Vencimiento estricto: crea el saldo del nuevo año con 6.0 días totales y 0.0 usados.
                // Si el funcionario ya consumió días del año entrante (ej. solicitados en diciembre), se preserva su consumo.
                PermisoSaldo::firstOrCreate(
                    [
                        'insamu_user_id' => $userId,
                        'anio' => $anio,
                        'tipo_permiso' => PermisoSaldo::TIPO_ADMINISTRATIVO,
                    ],
                    [
                        'unidad' => PermisoSaldo::UNIDAD_DIAS,
                        'dias_totales' => 6.0,
                        'dias_usados' => 0.0,
                    ]
                );

                $procesados++;
            }

            LogSistema::registrar(
                'ASIGNACION_AUTOMATICA_ADMINISTRATIVOS_ANUAL',
                'SISTEMA_CRON',
                'permisos_saldos',
                null,
                [
                    'anio' => $anio,
                    'total_funcionarios' => $procesados,
                    'dias_asignados_por_funcionario' => 6.0,
                    'caducidad_estricta' => "31/12/{$anio}",
                ]
            );
        });

        $this->info("✓ Proceso completado exitosamente: Se asignaron 6 días administrativos a {$procesados} funcionarios para el año {$anio}.");

        return self::SUCCESS;
    }
}
