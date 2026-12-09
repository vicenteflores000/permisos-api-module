<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class PermisoTrazabilidadFirma extends Model
{
    use HasFactory;

    protected $table = 'permiso_trazabilidad_firmas';

    protected $fillable = [
        'permiso_id',
        'orden',
        'insamu_visador_id',
        'nombre_visador',
        'rut_visador',
        'cargo_visador',
        'rol_firma',
        'estado_firma',
        'es_subrogante',
        'motivo_rechazo',
        'observaciones',
        'fecha_accion',
        'token_correo',
    ];

    protected $casts = [
        'orden' => 'integer',
        'es_subrogante' => 'boolean',
        'fecha_accion' => 'datetime',
    ];

    protected function insamuVisadorId(): Attribute
    {
        return Attribute::make(
            set: fn (mixed $value): string => strtolower(trim((string) $value)),
        );
    }

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(PermisoSolicitud::class, 'permiso_id');
    }

    /**
     * Genera un token único y seguro para Deep Linking por correo.
     */
    public static function generarToken(): string
    {
        return hash('sha256', Str::random(40).microtime(true));
    }

    /**
     * Registra la aprobación de la firma.
     */
    public function registrarAprobacion(array $datosVisador = []): void
    {
        $this->estado_firma = 'aprobado';
        $this->fecha_accion = now();

        if (! empty($datosVisador['nombre'])) {
            $this->nombre_visador = $datosVisador['nombre'];
        }
        if (! empty($datosVisador['rut'])) {
            $this->rut_visador = $datosVisador['rut'];
        }
        if (! empty($datosVisador['cargo'])) {
            $this->cargo_visador = $datosVisador['cargo'];
        }
        if (array_key_exists('es_subrogante', $datosVisador)) {
            $this->es_subrogante = (bool) $datosVisador['es_subrogante'];
        }
        if (! empty($datosVisador['observaciones'])) {
            $this->observaciones = $datosVisador['observaciones'];
        }

        $this->save();
    }

    /**
     * Registra la devolución con observaciones en la trazabilidad.
     */
    public function registrarDevolucion(string $observacion, array $datosVisador = []): void
    {
        $this->estado_firma = 'devuelto';
        $this->observaciones = $observacion;
        $this->fecha_accion = now();
        $this->token_correo = null;

        if (! empty($datosVisador['nombre'])) {
            $this->nombre_visador = $datosVisador['nombre'];
        }
        if (! empty($datosVisador['rut'])) {
            $this->rut_visador = $datosVisador['rut'];
        }
        if (! empty($datosVisador['cargo'])) {
            $this->cargo_visador = $datosVisador['cargo'];
        }

        $this->save();
    }

    /**
     * Registra el rechazo de la firma.
     */
    public function registrarRechazo(string $motivo, array $datosVisador = []): void
    {
        $this->estado_firma = 'rechazado';
        $this->motivo_rechazo = $motivo;
        $this->fecha_accion = now();

        if (! empty($datosVisador['nombre'])) {
            $this->nombre_visador = $datosVisador['nombre'];
        }
        if (! empty($datosVisador['rut'])) {
            $this->rut_visador = $datosVisador['rut'];
        }
        if (! empty($datosVisador['cargo'])) {
            $this->cargo_visador = $datosVisador['cargo'];
        }

        $this->save();
    }
}
