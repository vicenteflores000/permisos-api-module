<?php

namespace App\Services;

use App\Models\PermisoCometido;
use App\Models\PermisoSolicitud;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Log;

class PdfService
{
    /**
     * Generar el PDF inalterable del permiso administrativo con código QR incrustado.
     */
    public function generarPdf(PermisoSolicitud $solicitud, ?string $customValidationUrl = null): \Barryvdh\DomPDF\PDF
    {
        $solicitud->load(['firmasAprobadas', 'cometidos']);

        $insamuUrl = rtrim((string) config('insamu.url', 'https://insamu.mdonihue.cl'), '/');
        $validationUrl = ! empty($customValidationUrl)
            ? $customValidationUrl
            : "{$insamuUrl}/permisos/validar/{$solicitud->id}";

        try {
            $qrDataUri = QrCodeService::dataUri($validationUrl, 100, 'M', 2);
        } catch (\Throwable $e) {
            Log::warning('No se pudo generar QR para PDF: '.$e->getMessage());
            $qrDataUri = null;
        }

        $pdf = Pdf::loadView('pdf.permiso', [
            'solicitud' => $solicitud,
            'validationUrl' => $validationUrl,
            'qrDataUri' => $qrDataUri,
        ]);

        $pdf->setPaper('letter', 'portrait');
        $pdf->setOption([
            'isHtml5ParserEnabled' => true,
            'isRemoteEnabled' => false,
            'defaultFont' => 'Helvetica',
        ]);

        return $pdf;
    }

    /**
     * Generar el PDF oficial del formulario de Cometido diario asociado a una solicitud.
     */
    public function generarCometidoPdf(PermisoSolicitud $solicitud, PermisoCometido $cometido): \Barryvdh\DomPDF\PDF
    {
        $solicitud->load(['firmasAprobadas']);

        $pdf = Pdf::loadView('pdf.cometido', [
            'solicitud' => $solicitud,
            'cometido' => $cometido,
        ]);

        $pdf->setPaper('letter', 'portrait');
        $pdf->setOption([
            'isHtml5ParserEnabled' => true,
            'isRemoteEnabled' => false,
            'defaultFont' => 'Helvetica',
        ]);

        return $pdf;
    }
}
