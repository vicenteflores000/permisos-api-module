<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('permisos_solicitudes', function (Blueprint $table) {
            $table->string('estado', 40)->default('pendiente_visatura')->change();

            if (! Schema::hasColumn('permisos_solicitudes', 'horarios_por_dia')) {
                $table->json('horarios_por_dia')->nullable()->after('fechas_seleccionadas');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'localidad_ciudad')) {
                $table->string('localidad_ciudad', 255)->nullable()->after('motivo');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'devuelto_por')) {
                $table->string('devuelto_por', 128)->nullable()->after('anulacion_rechazo_motivo');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'devuelto_por_email')) {
                $table->string('devuelto_por_email', 128)->nullable()->after('devuelto_por');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'devuelto_por_cargo')) {
                $table->string('devuelto_por_cargo', 128)->nullable()->after('devuelto_por_email');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'devuelto_en')) {
                $table->timestamp('devuelto_en')->nullable()->after('devuelto_por_cargo');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'observacion_devolucion')) {
                $table->text('observacion_devolucion')->nullable()->after('devuelto_en');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'requiere_firma_alcaldia')) {
                $table->boolean('requiere_firma_alcaldia')->default(false)->after('observacion_devolucion');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'archivo_alcaldia_url')) {
                $table->string('archivo_alcaldia_url', 255)->nullable()->after('requiere_firma_alcaldia');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'archivo_alcaldia_nombre')) {
                $table->string('archivo_alcaldia_nombre', 255)->nullable()->after('archivo_alcaldia_url');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'alcaldia_resuelto_por')) {
                $table->string('alcaldia_resuelto_por', 128)->nullable()->after('archivo_alcaldia_nombre');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'alcaldia_resuelto_email')) {
                $table->string('alcaldia_resuelto_email', 128)->nullable()->after('alcaldia_resuelto_por');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'alcaldia_resuelto_en')) {
                $table->timestamp('alcaldia_resuelto_en')->nullable()->after('alcaldia_resuelto_email');
            }
            if (! Schema::hasColumn('permisos_solicitudes', 'alcaldia_observaciones')) {
                $table->text('alcaldia_observaciones')->nullable()->after('alcaldia_resuelto_en');
            }
        });

        Schema::table('permiso_trazabilidad_firmas', function (Blueprint $table) {
            $table->string('estado_firma', 32)->default('pendiente')->change();
        });

        if (! Schema::hasTable('permiso_cometidos')) {
            Schema::create('permiso_cometidos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('permiso_id')->constrained('permisos_solicitudes')->cascadeOnDelete();
                $table->date('fecha');
                $table->string('localidad_ciudad', 255)->nullable();
                $table->boolean('pago_viatico')->default(false);
                $table->boolean('pago_pasajes')->default(false);
                $table->string('uso_vehiculo', 32)->default('no');
                $table->string('patente', 20)->nullable();
                $table->string('evidencia_url', 255);
                $table->string('evidencia_nombre', 255)->nullable();
                $table->text('observaciones')->nullable();
                $table->string('registrado_por', 128)->nullable();
                $table->string('registrado_email', 128)->nullable();
                $table->timestamp('registrado_en')->nullable();
                $table->timestamps();

                $table->unique(['permiso_id', 'fecha'], 'uq_permiso_cometido_fecha');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('permiso_cometidos');

        Schema::table('permisos_solicitudes', function (Blueprint $table) {
            $cols = array_filter([
                'horarios_por_dia',
                'localidad_ciudad',
                'devuelto_por',
                'devuelto_por_email',
                'devuelto_por_cargo',
                'devuelto_en',
                'observacion_devolucion',
                'requiere_firma_alcaldia',
                'archivo_alcaldia_url',
                'archivo_alcaldia_nombre',
                'alcaldia_resuelto_por',
                'alcaldia_resuelto_email',
                'alcaldia_resuelto_en',
                'alcaldia_observaciones',
            ], fn (string $c): bool => Schema::hasColumn('permisos_solicitudes', $c));

            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
