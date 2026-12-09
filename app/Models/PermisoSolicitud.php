<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PermisoSolicitud extends Model
{
    use HasFactory;

    protected $table = 'permisos_solicitudes';

    public const ESTADO_PENDIENTE_VISATURA = 'pendiente_visatura';

    public const ESTADO_PENDIENTE_DIRECCION = 'pendiente_direccion';

    public const ESTADO_PENDIENTE_ALCALDIA = 'pendiente_alcaldia';

    public const ESTADO_DEVUELTO_OBSERVACIONES = 'devuelto_observaciones';

    public const ESTADO_EN_RRHH = 'en_rrhh';

    public const ESTADO_DECRETADO = 'decretado';

    public const ESTADO_PENDIENTE_ANULACION = 'pendiente_anulacion';

    public const ESTADO_ANULADO = 'anulado';

    public const ESTADO_RECHAZADO = 'rechazado';

    protected $fillable = [
        'insamu_user_id',
        'nombre_solicitante',
        'rut_solicitante',
        'cargo_solicitante',
        'unidad_solicitante',
        'tipo_permiso',
        'fecha_inicio',
        'fecha_fin',
        'fechas_seleccionadas',
        'horarios_por_dia',
        'dias_solicitados',
        'horas_solicitadas',
        'jornada',
        'hora_desde',
        'hora_hasta',
        'parentesco_fallecimiento',
        'estado',
        'motivo',
        'localidad_ciudad',
        'archivo_adjunto_url',
        'archivo_adjunto_nombre',
        'visadores',
        'estado_previo_anulacion',
        'decreto_numero',
        'fecha_decreto',
        'decreto_observaciones',
        'motivo_anulacion',
        'anulado_por',
        'anulado_en',
        'solicitud_anulacion_en',
        'anulacion_rechazada_en',
        'anulacion_rechazo_motivo',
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
    ];

    protected $casts = [
        'fecha_inicio' => 'date:Y-m-d',
        'fecha_fin' => 'date:Y-m-d',
        'fechas_seleccionadas' => 'array',
        'horarios_por_dia' => 'array',
        'fecha_decreto' => 'date:Y-m-d',
        'dias_solicitados' => 'float',
        'horas_solicitadas' => 'float',
        'visadores' => 'array',
        'anulado_en' => 'datetime',
        'solicitud_anulacion_en' => 'datetime',
        'anulacion_rechazada_en' => 'datetime',
        'devuelto_en' => 'datetime',
        'requiere_firma_alcaldia' => 'boolean',
        'alcaldia_resuelto_en' => 'datetime',
    ];

    protected $appends = [
        'url_descarga_adjunto',
        'url_pdf_alcaldia',
    ];

    protected function insamuUserId(): Attribute
    {
        return Attribute::make(
            set: fn (mixed $value): string => strtolower(trim((string) $value)),
        );
    }

    public function getUrlDescargaAdjuntoAttribute(): ?string
    {
        if (empty($this->archivo_adjunto_url)) {
            return null;
        }

        return url("/api/permisos/{$this->id}/adjunto");
    }

    public function getUrlPdfAlcaldiaAttribute(): ?string
    {
        if (empty($this->archivo_alcaldia_url)) {
            return null;
        }

        return url("/api/permisos/{$this->id}/pdf-alcaldia");
    }

    public function cometidos(): HasMany
    {
        return $this->hasMany(PermisoCometido::class, 'permiso_id')
            ->orderBy('fecha', 'asc');
    }

    public function esPorHoras(): bool
    {
        $jornadaLower = mb_strtolower(trim((string) ($this->jornada ?? '')));

        return in_array($jornadaLower, ['horas', 'por horas', 'por_horas'], true)
            || (! empty($this->horas_solicitadas) && (float) $this->horas_solicitadas > 0)
            || ! empty($this->horarios_por_dia);
    }

    public function firmas(): HasMany
    {
        return $this->hasMany(PermisoTrazabilidadFirma::class, 'permiso_id')
            ->orderBy('orden', 'asc')
            ->orderBy('id', 'asc');
    }

    public function firmaPendiente(): HasOne
    {
        return $this->hasOne(PermisoTrazabilidadFirma::class, 'permiso_id')
            ->where('estado_firma', 'pendiente')
            ->orderBy('orden', 'asc')
            ->orderBy('id', 'asc');
    }

    public function firmasAprobadas(): HasMany
    {
        return $this->hasMany(PermisoTrazabilidadFirma::class, 'permiso_id')
            ->where('estado_firma', 'aprobado')
            ->orderBy('orden', 'asc')
            ->orderBy('fecha_accion', 'asc');
    }

    /**
     * Determina si la solicitud está en un estado pendiente de visación (editable para subrogancias).
     */
    public function esPendiente(): bool
    {
        return in_array($this->estado, [
            self::ESTADO_PENDIENTE_VISATURA,
            self::ESTADO_PENDIENTE_DIRECCION,
        ], true);
    }

    /**
     * Comprueba si el PDF puede ser descargado (bloqueado en pendiente_anulacion).
     */
    public function permiteDescargaPdf(): bool
    {
        return $this->estado !== self::ESTADO_PENDIENTE_ANULACION;
    }

    /**
     * Año de imputación del permiso según fecha de inicio.
     */
    public function getAnioImputacionAttribute(): int
    {
        return Carbon::parse($this->fecha_inicio)->year;
    }

    public function getAnioAttribute(): int
    {
        return $this->getAnioImputacionAttribute();
    }

    public function getTipoSaldoAttribute(): ?string
    {
        return PermisoSaldo::normalizarTipoPermiso($this->tipo_permiso);
    }

    public function getCantidadSolicitadaAttribute(): float
    {
        if ($this->tipo_saldo === PermisoSaldo::TIPO_COMPENSACION_TIEMPO) {
            return (float) ($this->horas_solicitadas ?? $this->dias_solicitados ?? 0.0);
        }

        return (float) ($this->dias_solicitados ?? 0.0);
    }
}
