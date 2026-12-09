<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Cometido #{{ $cometido->id }} - Permiso #{{ $solicitud->id }}</title>
    <style>
        @page { margin: 20mm 18mm; }
        body {
            font-family: 'Helvetica', 'Arial', sans-serif;
            font-size: 10.5pt;
            color: #1a202c;
            line-height: 1.45;
            margin: 0;
            padding: 0;
        }
        .header {
            border-bottom: 2px solid #2b6cb0;
            padding-bottom: 10px;
            margin-bottom: 16px;
        }
        .header-title {
            text-align: center;
            font-size: 16pt;
            font-weight: bold;
            letter-spacing: 3px;
            color: #1a202c;
            margin-top: 6px;
        }
        .header-sub {
            font-size: 8.5pt;
            color: #4a5568;
            text-align: center;
        }
        table.form-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 14px;
        }
        table.form-table th, table.form-table td {
            border: 1px solid #2d3748;
            padding: 6px 8px;
            font-size: 9.5pt;
            vertical-align: top;
        }
        table.form-table th {
            background-color: #f7fafc;
            font-weight: bold;
            text-align: left;
            color: #2d3748;
        }
        .desc-box {
            padding: 10px 8px;
            min-height: 46px;
        }
        .badge-si {
            display: inline-block;
            padding: 2px 8px;
            background-color: #c6f6d5;
            color: #22543d;
            font-weight: bold;
            border-radius: 3px;
            font-size: 9pt;
        }
        .badge-no {
            display: inline-block;
            padding: 2px 8px;
            background-color: #edf2f7;
            color: #4a5568;
            font-weight: bold;
            border-radius: 3px;
            font-size: 9pt;
        }
        .stamp-box {
            border: 1.5px solid #2b6cb0;
            border-left: 5px solid #2b6cb0;
            background-color: #f7fafc;
            padding: 8px 10px;
            margin-bottom: 8px;
            font-size: 8.5pt;
            page-break-inside: avoid;
        }
        .footer {
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            font-size: 7.5pt;
            color: #718096;
            text-align: center;
            border-top: 1px solid #e2e8f0;
            padding-top: 4px;
        }
    </style>
</head>
<body>
    @php
        $fechaCometido = \Carbon\Carbon::parse($cometido->fecha)->format('d/m/Y');
        $horarioDia = null;
        foreach ((array) ($solicitud->horarios_por_dia ?? []) as $hd) {
            if (($hd['fecha'] ?? '') === \Carbon\Carbon::parse($cometido->fecha)->format('Y-m-d')) {
                $horarioDia = $hd;
                break;
            }
        }
        $vehiculoLabel = match ($cometido->uso_vehiculo) {
            'municipal' => 'Sí — Vehículo Municipal',
            'particular' => 'Sí — Vehículo Particular',
            default => 'No utiliza vehículo',
        };
    @endphp

    <div class="header">
        <div class="header-sub">ILUSTRE MUNICIPALIDAD DE DOÑIHUE — DEPARTAMENTO DE SALUD MUNICIPAL (INSAMU)</div>
        <div class="header-title">COMETIDO</div>
        <div class="header-sub">
            Asociado a Permiso Folio #{{ str_pad($solicitud->id, 6, '0', STR_PAD_LEFT) }} • Fecha Cometido: {{ $fechaCometido }}
        </div>
    </div>

    <table class="form-table">
        <tr>
            <th style="width: 28%;">FECHA DEL COMETIDO</th>
            <td colspan="3"><strong>{{ $fechaCometido }}</strong> (Registrado: {{ $cometido->registrado_en ? $cometido->registrado_en->format('d/m/Y H:i') : now()->format('d/m/Y H:i') }})</td>
        </tr>
        <tr>
            <th>NOMBRE FUNCIONARIO</th>
            <td colspan="3"><strong>{{ $solicitud->nombre_solicitante ?? $solicitud->insamu_user_id }}</strong></td>
        </tr>
        <tr>
            <th>RUT</th>
            <td style="width: 24%;">{{ $solicitud->rut_solicitante ?? 'No registrado' }}</td>
            <th style="width: 22%;">ESTABLECIMIENTO</th>
            <td style="width: 26%;">{{ $solicitud->unidad_solicitante ?? 'Salud Municipal' }}</td>
        </tr>
        <tr>
            <th>CARGO / PROFESIÓN</th>
            <td colspan="3">{{ $solicitud->cargo_solicitante ?? 'Funcionario' }}</td>
        </tr>
        <tr>
            <th>LOCALIDAD O CIUDAD</th>
            <td colspan="3">{{ $cometido->localidad_ciudad ?: ($solicitud->localidad_ciudad ?: 'No especificada') }}</td>
        </tr>
        <tr>
            <td colspan="4" class="desc-box">
                <strong>Actividad / Fundamentación:</strong><br>
                {{ $solicitud->motivo ?? 'Capacitación / Reunión Comisión de Servicio' }}
                @if($horarioDia)
                    <br><strong>Horario del día:</strong> {{ $horarioDia['hora_desde'] ?? '' }} a {{ $horarioDia['hora_hasta'] ?? '' }} hrs
                @elseif($solicitud->esPorHoras() && $solicitud->hora_desde && $solicitud->hora_hasta)
                    <br><strong>Horario:</strong> {{ $solicitud->hora_desde }} a {{ $solicitud->hora_hasta }} hrs
                @else
                    <br><strong>Jornada:</strong> {{ $solicitud->jornada ?? 'Completa' }}
                @endif
            </td>
        </tr>
        <tr>
            <th>Pago de Viático</th>
            <td colspan="3">
                <span class="{{ $cometido->pago_viatico ? 'badge-si' : 'badge-no' }}">{{ $cometido->pago_viatico ? 'SÍ' : 'NO' }}</span>
            </td>
        </tr>
        <tr>
            <th>Capacitación / Comisión de Servicio</th>
            <td colspan="3">{{ $solicitud->tipo_permiso }}</td>
        </tr>
        <tr>
            <th>Pasajes</th>
            <td colspan="3">
                <span class="{{ $cometido->pago_pasajes ? 'badge-si' : 'badge-no' }}">{{ $cometido->pago_pasajes ? 'SÍ' : 'NO' }}</span>
            </td>
        </tr>
        <tr>
            <th>Uso de Vehículo</th>
            <td colspan="3">
                {{ $vehiculoLabel }}
                @if(!empty($cometido->patente))
                    &nbsp;— <strong>Patente:</strong> {{ strtoupper($cometido->patente) }}
                @endif
            </td>
        </tr>
        <tr>
            <th>Evidencia Adjunta</th>
            <td colspan="3">{{ $cometido->evidencia_nombre ?? 'Archivo de evidencia registrado' }}</td>
        </tr>
        @if(!empty($cometido->observaciones))
        <tr>
            <th>Observaciones</th>
            <td colspan="3">{{ $cometido->observaciones }}</td>
        </tr>
        @endif
    </table>

    <div style="font-size: 9.5pt; font-weight: bold; color: #2b6cb0; text-transform: uppercase; margin: 14px 0 8px 0; border-bottom: 1px solid #e2e8f0; padding-bottom: 3px;">
        Respaldo de Firmas Electrónicas (INSAMU)
    </div>

    <div class="stamp-box">
        <strong>[FES-INSAMU] Funcionario Emisor del Cometido:</strong>
        {{ $cometido->registrado_por ?? $solicitud->nombre_solicitante }}
        ({{ $solicitud->rut_solicitante ?? 'S/RUT' }}) — Registrado el {{ $cometido->registrado_en ? $cometido->registrado_en->format('d/m/Y H:i') : now()->format('d/m/Y H:i') }}.
    </div>

    @foreach($solicitud->firmasAprobadas as $firma)
        <div class="stamp-box">
            <strong>[FES-INSAMU] {{ $firma->rol_firma }}:</strong>
            {{ $firma->nombre_visador ?? $firma->insamu_visador_id }}
            @if($firma->rut_visador) (RUT {{ $firma->rut_visador }}) @endif
            — {{ $firma->cargo_visador ?? $firma->rol_firma }}
            @if($firma->fecha_accion) el {{ $firma->fecha_accion->format('d/m/Y H:i') }} @endif
        </div>
    @endforeach

    <div class="footer">
        Documento oficial de Cometido emitido por INSAMU — I. Municipalidad de Doñihue • Permiso Folio #{{ str_pad($solicitud->id, 6, '0', STR_PAD_LEFT) }} • Cometido #{{ $cometido->id }}
    </div>
</body>
</html>
