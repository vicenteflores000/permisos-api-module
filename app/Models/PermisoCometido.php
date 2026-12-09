<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PermisoCometido extends Model
{
    use HasFactory;

    protected $table = 'permiso_cometidos';

    public const VEHICULO_NO = 'no';

    public const VEHICULO_PARTICULAR = 'particular';

    public const VEHICULO_MUNICIPAL = 'municipal';

    protected $fillable = [
        'permiso_id',
        'fecha',
        'localidad_ciudad',
        'pago_viatico',
        'pago_pasajes',
        'uso_vehiculo',
        'patente',
        'evidencia_url',
        'evidencia_nombre',
        'observaciones',
        'registrado_por',
        'registrado_email',
        'registrado_en',
    ];

    protected $casts = [
        'fecha' => 'date:Y-m-d',
        'pago_viatico' => 'boolean',
        'pago_pasajes' => 'boolean',
        'registrado_en' => 'datetime',
    ];

    protected $appends = [
        'url_evidencia',
        'url_pdf',
    ];

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(PermisoSolicitud::class, 'permiso_id');
    }

    public function getUrlEvidenciaAttribute(): ?string
    {
        if (empty($this->evidencia_url)) {
            return null;
        }

        return url("/api/permisos/{$this->permiso_id}/cometidos/{$this->id}/evidencia");
    }

    public function getUrlPdfAttribute(): string
    {
        return url("/api/permisos/{$this->permiso_id}/cometidos/{$this->id}/pdf");
    }
}
