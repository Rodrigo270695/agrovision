<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Inspección {{ strtoupper($checklist->template->type ?? '') }} — {{ $checklist->plate_number }}</title>
    <style>
        @page { margin: 18px 22px; }
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 10px;
            color: #1a2b4c;
            line-height: 1.35;
        }
        h1 { font-size: 15px; margin: 0 0 4px; }
        h2 {
            font-size: 11px;
            margin: 14px 0 6px;
            padding-bottom: 3px;
            border-bottom: 1px solid #c5d5e6;
            color: #1a2b4c;
        }
        .muted { color: #5a7390; }
        .header { width: 100%; margin-bottom: 10px; }
        .header td { vertical-align: middle; }
        @include('pdfs.partials.logo-css')
        .badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 10px;
            font-size: 9px;
            font-weight: bold;
        }
        .badge-ok { background: #e8f7ef; color: #15803d; }
        .badge-no { background: #fef2f2; color: #b91c1c; }
        .badge-seal { background: #e8f1fa; color: #2e5a9e; }
        .meta { width: 100%; border-collapse: collapse; margin-top: 6px; }
        .meta td {
            border: 1px solid #d7e3f0;
            padding: 5px 7px;
            width: 25%;
            vertical-align: top;
        }
        .meta .label {
            display: block;
            font-size: 8px;
            color: #6b8ead;
            text-transform: uppercase;
            margin-bottom: 2px;
        }
        .items { width: 100%; border-collapse: collapse; }
        .items th {
            background: #1a2b4c;
            color: #fff;
            font-size: 8px;
            text-transform: uppercase;
            padding: 5px 6px;
            text-align: left;
        }
        .items td {
            border: 1px solid #e2eaf3;
            padding: 4px 6px;
            vertical-align: top;
        }
        .items tr:nth-child(even) td { background: #f8fafc; }
        .child { padding-left: 14px; color: #5a7390; }
        .num {
            display: inline-block;
            min-width: 18px;
            font-weight: bold;
        }
        .sig-grid { width: 100%; border-collapse: collapse; margin-top: 4px; }
        .sig-grid td {
            width: 50%;
            border: 1px solid #d7e3f0;
            padding: 8px;
            vertical-align: top;
        }
        .sig-label { font-size: 9px; font-weight: bold; margin-bottom: 3px; }
        .sig-name { font-size: 10px; margin-bottom: 6px; }
        .sig-img { max-width: 100%; max-height: 70px; }
        .sig-empty {
            height: 56px;
            border: 1px dashed #c5d5e6;
            color: #94a3b8;
            text-align: center;
            line-height: 56px;
            font-size: 9px;
        }
        .photos { width: 100%; border-collapse: collapse; }
        .photos td {
            width: 50%;
            padding: 6px;
            vertical-align: top;
            border: 1px solid #e2eaf3;
        }
        .photo-img { max-width: 100%; max-height: 160px; }
        .evidence-img { width: 92px; height: 70px; margin: 4px 6px 0 0; }
        .footer {
            margin-top: 14px;
            font-size: 8px;
            color: #6b8ead;
            border-top: 1px solid #e2eaf3;
            padding-top: 6px;
        }
        .badge-obs { background: #fff7ed; color: #c2410c; }
        .badge-rev { background: #ede9fe; color: #6d28d9; }
        .pareto-box {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
            border: 1px solid #d7e3f0;
        }
        .pareto-box td {
            padding: 8px 10px;
            vertical-align: middle;
        }
        .pareto-legend { font-size: 9px; color: #5a7390; line-height: 1.5; }
        .dot {
            display: inline-block;
            width: 8px;
            height: 8px;
            border-radius: 50%;
            margin-right: 4px;
        }
    </style>
</head>
<body>
    @php
        $result = static function (?string $value): string {
            return match ($value) {
                'approved' => 'Aprobado',
                'approved_notes' => 'Aprobado con observaciones',
                'rejected' => 'Desaprobado',
                default => 'Pendiente',
            };
        };
        $fmtDate = static function ($date, $time = null): string {
            if (! $date) {
                return '—';
            }
            $text = $date->format('d/m/Y');
            if ($time) {
                $text .= ' '.substr((string) $time, 0, 5);
            }

            return $text;
        };
        $statusLabel = 'Borrador';
        $statusClass = 'badge-seal';
        if ($checklist->sealed_at) {
            $statusLabel = 'SELLADO';
            $statusClass = 'badge-seal';
        } elseif ($checklist->coordinator_status === 'reviewed') {
            $statusLabel = 'REVISADO';
            $statusClass = 'badge-rev';
        } elseif ($checklist->coordinator_status === 'observed') {
            $statusLabel = 'OBSERVADO';
            $statusClass = 'badge-obs';
        } elseif ($checklist->first_result === 'approved') {
            $statusLabel = '1RA APROBADA';
            $statusClass = 'badge-ok';
        }
        $paretoChart = $paretoChart ?? ['percent' => 0, 'scored' => 0, 'remaining' => 0, 'total' => 0, 'svg' => ''];
        $paretoPercent = (float) ($paretoChart['percent'] ?? 0);
        $firstHasNo = collect($rows ?? [])->contains(fn ($row) => ($row['first_value'] ?? null) === 'no');
        $secondHasNo = collect($rows ?? [])->contains(fn ($row) => ($row['second_value'] ?? null) === 'no');
        $secondCatalog = 0.0;
        $secondScored = 0.0;
        foreach ($rows ?? [] as $row) {
            $weight = (float) ($row['weight'] ?? 0);
            $secondCatalog += $weight;
            if (($row['second_value'] ?? null) === 'yes') {
                $secondScored += $weight;
            }
        }
        $secondPercent = $secondCatalog > 0 ? round(($secondScored / $secondCatalog) * 100, 2) : 0.0;
        $effectiveFirstResult = \App\Support\ParetoPassThreshold::resolveResult(
            $paretoPercent,
            $checklist->first_result,
        );
        $effectiveSecondResult = \App\Support\ParetoPassThreshold::resolveResult(
            $secondPercent,
            $checklist->second_result,
        );
        $firstGrade = $effectiveFirstResult === 'approved'
            ? \App\Support\ParetoPassThreshold::grade($paretoPercent, $firstHasNo)
            : ($effectiveFirstResult ?: 'pending');
        $secondGrade = $effectiveSecondResult === 'approved'
            ? \App\Support\ParetoPassThreshold::grade($secondPercent, $secondHasNo)
            : ($effectiveSecondResult ?: 'pending');
        $passThreshold = \App\Support\ParetoPassThreshold::MIN_PERCENT;
        if (! $checklist->sealed_at && ! in_array($checklist->coordinator_status, ['reviewed', 'observed'], true)) {
            if ($firstGrade === 'approved_notes') {
                $statusLabel = '1RA CON OBSERVACIONES';
                $statusClass = 'badge-obs';
            } elseif ($firstGrade === 'approved') {
                $statusLabel = '1RA APROBADA';
                $statusClass = 'badge-ok';
            } elseif ($firstGrade === 'rejected') {
                $statusLabel = '1RA DESAPROBADA';
                $statusClass = 'badge-no';
            }
        }
    @endphp

    <table class="header">
        <tr>
            <td style="width: 90px;">
                @if (! empty($logoSrc))
                    <img class="logo" src="{{ $logoSrc }}" alt="{{ $companyName ?? 'Logo' }}">
                @elseif (! empty($companyName))
                    <strong>{{ $companyName }}</strong>
                @endif
            </td>
            <td>
                <h1>Informe de inspección {{ strtoupper($checklist->template->type ?? '') }}</h1>
                <div class="muted">
                    {{ $checklist->template->code ?? '' }} · {{ $checklist->template->name ?? '' }}
                </div>
                <div style="margin-top: 4px;">
                    <span class="badge {{ $statusClass }}">{{ $statusLabel }}</span>
                    @if ($checklist->sealed_at)
                        <span class="muted">
                            {{ $checklist->sealed_at->timezone(config('app.timezone'))->format('d/m/Y H:i') }}
                        </span>
                    @endif
                </div>
            </td>
            <td style="text-align: right; width: 160px;">
                <div style="font-size: 16px; font-weight: bold;">{{ $checklist->plate_number }}</div>
                <div class="muted">{{ $checklist->period?->name ?? 'Periodo' }}</div>
            </td>
        </tr>
    </table>

    <table class="pareto-box">
        <tr>
            <td style="width: 130px; text-align: center;">
                {!! $paretoChart['svg'] !!}
            </td>
            <td>
                <div style="font-size: 12px; font-weight: bold; margin-bottom: 4px;">
                    Pareto ({{ count($roundSummaries ?? []) > 1 ? 'última ronda' : 'inspección' }})
                </div>
                <div class="pareto-legend">
                    <div><span class="dot" style="background:#15803d;"></span>Cumple (SÍ): {{ number_format($paretoChart['scored'], 2) }}%</div>
                    <div><span class="dot" style="background:#dbe4ef;"></span>No cumple / pendiente: {{ number_format($paretoChart['remaining'], 2) }}%</div>
                    <div style="margin-top: 4px; color:#1a2b4c;">
                        <strong>Resultado: {{ number_format($paretoPercent, 2) }}%</strong>
                        de {{ number_format($paretoChart['total'], 2) }}%
                        · Umbral {{ number_format($passThreshold, 0) }}%
                        @if ($firstGrade === 'rejected')
                            <span style="color:#b91c1c;">(Desaprobado)</span>
                        @elseif ($firstGrade === 'approved_notes')
                            <span style="color:#b45309;">(Aprobado con observaciones)</span>
                        @elseif ($firstGrade === 'approved')
                            <span style="color:#15803d;">(Aprobado)</span>
                        @endif
                    </div>
                    <div style="margin-top: 6px; font-size: 8px; color:#5a7390;">
                        Leyenda: menor de 85% desaprobado · 85% a 99% o algún ítem en NO: aprobado con observaciones · 100% todos SÍ: aprobado.
                    </div>
                </div>
            </td>
        </tr>
    </table>

    <h2>Datos generales</h2>
    @php
        $pdfRounds = $roundSummaries ?? [];
        $roundDateRows = $pdfRounds === [] ? [] : array_chunk($pdfRounds, 4);
    @endphp
    <table class="meta">
        <tr>
            <td><span class="label">Conductor</span>{{ $checklist->driver_name ?: '—' }}</td>
            <td><span class="label">Proveedor</span>{{ $checklist->provider ?: '—' }}</td>
            <td><span class="label">Empresa transporte</span>{{ $checklist->transport_company ?: '—' }}</td>
            <td><span class="label">Lugar</span>{{ $checklist->location ?: '—' }}</td>
        </tr>
        <tr>
            <td><span class="label">Vehículo</span>{{ $checklist->vehicle_info ?: '—' }}</td>
            <td><span class="label">Licencia</span>{{ $checklist->license_number ?: '—' }}</td>
            <td><span class="label">Clase / categoría</span>{{ $checklist->license_class ?: '—' }}</td>
            <td>
                <span class="label">Revalidación</span>
                {{ $checklist->license_revalidation_on?->format('d/m/Y') ?: '—' }}
            </td>
        </tr>
        @forelse ($roundDateRows as $dateRow)
            <tr>
                @foreach ($dateRow as $summary)
                    <td>
                        <span class="label">Fecha {{ $summary['label'] }} inspección</span>
                        {{ $fmtDate($summary['inspected_on'] ?? null, $summary['inspected_time'] ?? null) }}
                    </td>
                @endforeach
                @for ($pad = count($dateRow); $pad < 4; $pad++)
                    <td></td>
                @endfor
            </tr>
        @empty
            <tr>
                <td colspan="4">
                    <span class="label">Fecha inspección</span>
                    {{ $fmtDate($checklist->first_inspected_on, $checklist->first_inspected_time) }}
                </td>
            </tr>
        @endforelse
        <tr>
            <td colspan="4">
                <span class="label">Inspector</span>
                {{ $checklist->creator?->name ?: '—' }}
            </td>
        </tr>
        <tr>
            <td colspan="4">
                <span class="label">Inspecciones / rondas</span>
                @forelse ($pdfRounds as $summary)
                    <span style="display:inline-block; margin: 2px 10px 2px 0;">
                        <strong>{{ $summary['label'] }}</strong>
                        @if (! empty($summary['inspected_on']))
                            <span class="muted">· {{ $fmtDate($summary['inspected_on'], $summary['inspected_time'] ?? null) }}</span>
                        @endif
                        :
                        {{ $result($summary['grade']) }}
                        ({{ number_format($summary['percent'], 2) }}%)
                    </span>
                @empty
                    <span class="muted">—</span>
                @endforelse
            </td>
        </tr>
    </table>

    <h2>Exigencias</h2>
    @php
        $pdfRoundCount = max(1, count($pdfRounds));
        $pdfRoundWidth = (int) max(8, min(14, floor(40 / $pdfRoundCount)));
        $pdfItemWidth = max(28, 78 - ($pdfRoundWidth * $pdfRoundCount));
    @endphp
    <table class="items">
        <thead>
            <tr>
                <th style="width: {{ $pdfItemWidth }}%;">Ítem</th>
                @forelse ($pdfRounds as $summary)
                    <th style="width: {{ $pdfRoundWidth }}%;">
                        {{ $summary['label'] }}
                        @if (! empty($summary['inspected_on']))
                            <div style="font-weight: normal; text-transform: none; font-size: 7px; color: #dbe4ef; margin-top: 2px; line-height: 1.2;">
                                {{ $fmtDate($summary['inspected_on'], $summary['inspected_time'] ?? null) }}
                            </div>
                        @endif
                    </th>
                @empty
                    <th style="width: 12%;">Inspección</th>
                @endforelse
                <th>Observaciones</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr>
                    <td class="{{ $row['is_child'] ? 'child' : '' }}">
                        <span class="num">{{ $row['item_number'] }}</span>
                        {{ $row['label'] }}
                        @if (! empty($row['evidence_first']) || ! empty($row['evidence_second']))
                            <div>
                                @if (! empty($row['evidence_first']))
                                    <div class="muted">Evidencia</div>
                                    <img class="evidence-img" src="{{ $row['evidence_first'] }}" alt="Evidencia" width="92" height="70">
                                @endif
                                @if (! empty($row['evidence_second']))
                                    <img class="evidence-img" src="{{ $row['evidence_second'] }}" alt="Evidencia" width="92" height="70">
                                @endif
                            </div>
                        @endif
                    </td>
                    @foreach ($row['round_values'] ?? [$row['first_value']] as $roundValue)
                        <td>
                            @if ($roundValue === 'yes')
                                <span class="badge badge-ok">SÍ</span>
                            @elseif ($roundValue === 'no')
                                <span class="badge badge-no">NO</span>
                            @else
                                —
                            @endif
                        </td>
                    @endforeach
                    <td>{{ $row['observations'] ?: '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($checklist->additional_observations)
        <h2>Observaciones adicionales</h2>
        <p>{{ $checklist->additional_observations }}</p>
    @endif

    @if ($photos->isNotEmpty())
        <h2>Evidencias fotográficas</h2>
        <table class="photos">
            @foreach ($photos->chunk(2) as $chunk)
                <tr>
                    @foreach ($chunk as $photo)
                        <td>
                            <div class="muted" style="margin-bottom: 4px;">
                                {{ $photo->inspection_pass === 'second' ? '2da' : '1ra' }} inspección
                                @if ($photo->captured_at)
                                    · {{ $photo->captured_at->timezone(config('app.timezone'))->format('d/m/Y H:i:s') }}
                                @endif
                                @if ($photo->latitude && $photo->longitude)
                                    · GPS {{ number_format((float) $photo->latitude, 5) }},
                                    {{ number_format((float) $photo->longitude, 5) }}
                                @endif
                            </div>
                            @if (! empty($photo->image_src))
                                <img class="photo-img" src="{{ $photo->image_src }}" alt="Foto">
                            @endif
                        </td>
                    @endforeach
                    @if ($chunk->count() === 1)
                        <td></td>
                    @endif
                </tr>
            @endforeach
        </table>
    @endif

    @if ($checklist->coordinator_status)
        <h2>Respuesta del coordinador</h2>
        <table class="meta">
            <tr>
                <td>
                    <span class="label">Estado</span>
                    {{ $checklist->coordinator_status === 'reviewed' ? 'Revisado' : 'Observado' }}
                </td>
                <td>
                    <span class="label">Enviado</span>
                    {{ $checklist->sent_to_coordinator_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?: '—' }}
                </td>
                <td>
                    <span class="label">Recibido por</span>
                    {{ $checklist->coordinator_signer_name ?: '—' }}
                </td>
                <td>
                    <span class="label">Respondido</span>
                    {{ $checklist->coordinator_responded_at?->timezone(config('app.timezone'))->format('d/m/Y H:i') ?: '—' }}
                </td>
            </tr>
        </table>
        @if ($checklist->coordinator_action_plan)
            <p style="margin-top: 6px;"><strong>Plan de acción / descargo:</strong><br>{{ $checklist->coordinator_action_plan }}</p>
        @endif
        @if (! empty($coordinatorSignatureSrc))
            <div style="margin-top: 6px;">
                <div class="muted" style="margin-bottom: 3px;">Firma de recibido</div>
                <img class="sig-img" src="{{ $coordinatorSignatureSrc }}" alt="Firma coordinador">
            </div>
        @endif
    @endif

    <h2>Recepción del coordinador (paquete)</h2>
    @if (! empty($batchReception))
        <table class="meta">
            <tr>
                <td>
                    <span class="label">Coordinador</span>
                    {{ $batchReception['coordinator_name'] ?: '—' }}
                </td>
                <td>
                    <span class="label">Fecha del paquete</span>
                    {{ $batchReception['inspected_on'] ?: '—' }}
                </td>
                <td>
                    <span class="label">Enviado al coordinador</span>
                    {{ $batchReception['sent_at'] ?: '—' }}
                </td>
                <td>
                    <span class="label">Estado</span>
                    @if ($batchReception['is_signed'])
                        Firmado
                    @elseif (($batchReception['status'] ?? '') === 'sent')
                        Pendiente de firma
                    @else
                        En preparación
                    @endif
                </td>
            </tr>
        </table>
        @if ($batchReception['is_signed'])
            <div style="margin-top: 6px;">
                <div class="muted" style="margin-bottom: 3px;">
                    Firma del coordinador
                    @if (! empty($batchReception['signer_name']))
                        · {{ $batchReception['signer_name'] }}
                    @endif
                    @if (! empty($batchReception['signed_at']))
                        · {{ $batchReception['signed_at'] }}
                    @endif
                </div>
                @if (! empty($batchReception['signature_src']))
                    <img class="sig-img" src="{{ $batchReception['signature_src'] }}" alt="Firma coordinador">
                @else
                    <div class="sig-empty">Firma registrada sin imagen</div>
                @endif
            </div>
        @else
            <p class="muted" style="margin-top: 6px;">
                El coordinador aún no firma el paquete del día. La firma masiva del paquete aplica a todas las inspecciones incluidas.
            </p>
        @endif
    @else
        <p class="muted">
            Esta inspección no está en un paquete enviado al coordinador (flujo «Enviar paquete»).
        </p>
    @endif

    <h2>Firmas / responsables</h2>
    <table class="sig-grid">
        @foreach ($signatures->chunk(2) as $chunk)
            <tr>
                @foreach ($chunk as $signature)
                    <td>
                        <div class="sig-label">{{ $signature['label'] }}</div>
                        <div class="sig-name">{{ $signature['signer_name'] ?: '—' }}</div>
                        @if (! empty($signature['image_src']))
                            <img class="sig-img" src="{{ $signature['image_src'] }}" alt="Firma">
                        @else
                            <div class="sig-empty">Sin firma</div>
                        @endif
                        @if (! empty($signature['signed_at']))
                            <div class="muted" style="margin-top: 4px;">Firmado: {{ $signature['signed_at'] }}</div>
                        @endif
                    </td>
                @endforeach
                @if ($chunk->count() === 1)
                    <td></td>
                @endif
            </tr>
        @endforeach
    </table>

    <div class="footer">
        Documento generado automáticamente · Agrovision ·
        {{ now()->timezone(config('app.timezone'))->format('d/m/Y H:i') }}
    </div>
</body>
</html>
