<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::statement('UPDATE permisos_solicitudes SET insamu_user_id = LOWER(TRIM(insamu_user_id)) WHERE insamu_user_id IS NOT NULL');

            DB::statement('UPDATE permiso_trazabilidad_firmas SET insamu_visador_id = LOWER(TRIM(insamu_visador_id)) WHERE insamu_visador_id IS NOT NULL');

            // Normalizar permisos_saldos resolviendo posibles duplicados por mayúsculas/minúsculas
            $saldos = DB::table('permisos_saldos')->orderBy('id')->get();
            foreach ($saldos as $saldo) {
                $normalizado = strtolower(trim((string) $saldo->insamu_user_id));
                if ($normalizado === $saldo->insamu_user_id) {
                    continue;
                }

                $existente = DB::table('permisos_saldos')
                    ->where('insamu_user_id', $normalizado)
                    ->where('anio', $saldo->anio)
                    ->where('tipo_permiso', $saldo->tipo_permiso)
                    ->where('id', '!=', $saldo->id)
                    ->first();

                if ($existente) {
                    DB::table('permisos_saldos')
                        ->where('id', $existente->id)
                        ->update([
                            'dias_totales' => max((float) $existente->dias_totales, (float) $saldo->dias_totales),
                            'dias_usados' => max((float) $existente->dias_usados, (float) $saldo->dias_usados),
                        ]);

                    DB::table('permisos_saldos')->where('id', $saldo->id)->delete();
                } else {
                    DB::table('permisos_saldos')
                        ->where('id', $saldo->id)
                        ->update(['insamu_user_id' => $normalizado]);
                }
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Normalización de mayúsculas/minúsculas no reversible.
    }
};
