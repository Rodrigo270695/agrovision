<?php

namespace App\Console\Commands;

use App\Models\ChecklistItem;
use App\Models\InspectionBatch;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitMovement;
use App\Models\UnitChecklist;
use App\Models\UnitChecklistAnswer;
use App\Models\UnitChecklistPhoto;
use App\Models\UnitChecklistSignature;
use App\Support\ChecklistPhotoRestamper;
use App\Models\User;
use App\Services\ParetoChecklistSync;
use App\Services\PushNotificationService;
use App\Support\ChecklistTemplateResolver;
use App\Support\ParetoCheckTypes;
use App\Support\ParetoPassThreshold;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SeedInoperativePlateInspectionsCommand extends Command
{
    protected $signature = 'agrovision:seed-inoperative-inspections
                            {--tenant=agrovisio : ID del tenant en central.tenants}
                            {--inspector-id=3 : Usuario inspector (created_by), ej. Stalin}
                            {--approve-ids= : Solo cierra 1ra inspección aprobada (IDs separados por coma)}
                            {--send-package-ids= : Envía inspecciones al paquete del coordinador (por firmar)}
                            {--send-inoperative-packages : Atajo: envía las 7 inspecciones 1412–1418 (coordinador VILLANUEVA + desengancha paquetes firmados)}
                            {--sent-by=3 : Usuario que consta como quien envió el paquete}
                            {--fallback-coordinator-id=0 : Asigna coordinador a la unidad si falta}
                            {--fallback-coordinator-name= : Busca coordinador por nombre (ilike)}
                            {--detach-from-signed-batch : Saca la inspección de un paquete ya firmado y la reenvía}
                            {--reschedule-after-end : Mueve las 7 inspecciones a fecha de fin + 2 días y reenvía paquetes}
                            {--create-before-start : Crea inspecciones sin fecha fin: 2 días antes del inicio (lun–vie)}
                            {--plates= : Solo estas placas (coma), ej. T5K-088 con --create-before-start}
                            {--clone-unit-from-plate= : Si la placa no tiene unidad en BD, usa la de esta placa}
                            {--send-after-create : Tras --create-before-start, envía paquetes al coordinador}
                            {--sign-coordinator-from-latest-batch : Copia firma de coordinador del último paquete firmado (con envío)}
                            {--copy-coordinator-signature-from-batch= : ID de paquete firmado o «latest» para copiar firma}
                            {--fix-exigencias-yes : En todas las inspecciones de placas inoperativo (Excel), ítems exigencias 1–4 en SÍ}
                            {--shift-inspection-years-to= : Pasa inspecciones inoperativo de --shift-inspection-years-from a este año (ej. 2026)}
                            {--shift-inspection-years-from=2025 : Año de first_inspected_on a reemplazar}
                            {--reattach-packages : Tras mover fechas, reenvía paquetes (VILLANUEVA)}
                            {--sync-inoperative-dates : Alinea first_inspected_on al Excel (misma fecha en listado y PDF)}
                            {--backfill-pass-signatures : Copia firma SST (Stalin) y conductor en 1ra ronda si faltan (placas inoperativo)}
                            {--backfill-coordinator-signatures : Paquete firmado Villanueva (misma firma) en todas las inspecciones inoperativo}
                            {--set-first-inspected-on= : Fija fecha 1.ª inspección (con --plates; no toca fotos)}
                            {--from-first-inspected-on= : Solo registros con esta fecha actual (YYYY-MM-DD)}
                            {--restamp-photos : Actualiza captured_at y sello en imagen (con --plates / fecha)}
                            {--restamp-photo-time= : Hora en el sello de fotos (ej. 09:30); con --restamp-photos}
                            {--set-first-inspected-time= : Hora firmas SST/conductor 1ra (ej. 08:25); no cambia fotos}
                            {--dry-run : Solo simula, no crea registros}';

    protected $description = 'Crea inspecciones en fechas de inoperativo (Excel) con firma SST de Stalin y firma de conductor reutilizada';

    /**
     * Fin de inoperativo (Excel). La inspección va 2 días después; si cae sábado o domingo, el lunes siguiente.
     *
     * @var list<array{plate: string, end: string}>
     */
    private const INOPERATIVE_ENDS = [
        ['plate' => 'T5M-156', 'end' => '2026-10-27'],
        ['plate' => 'T5K-362', 'end' => '2026-11-12'],
        ['plate' => 'T5M-120', 'end' => '2026-10-22'],
        ['plate' => 'T5M-111', 'end' => '2026-10-16'],
        ['plate' => 'T5M-111', 'end' => '2026-11-12'],
        ['plate' => 'T5M-359', 'end' => '2026-11-03'],
        ['plate' => 'T5K-099', 'end' => '2026-08-16'],
    ];

    /**
     * IDs de inspección en prod, en el mismo orden que INOPERATIVE_ENDS.
     *
     * @var array<int, array{plate: string, end: string}>
     */
    private const RESCHEDULE_BY_ID = [
        1412 => ['plate' => 'T5M-156', 'end' => '2026-10-27'],
        1413 => ['plate' => 'T5K-362', 'end' => '2026-11-12'],
        1414 => ['plate' => 'T5M-120', 'end' => '2026-10-22'],
        1415 => ['plate' => 'T5M-111', 'end' => '2026-10-16'],
        1416 => ['plate' => 'T5M-111', 'end' => '2026-11-12'],
        1417 => ['plate' => 'T5M-359', 'end' => '2026-11-03'],
        1418 => ['plate' => 'T5K-099', 'end' => '2026-08-16'],
    ];

    /** Inspecciones creadas en prod (dic 2026) para atajo de paquetes. */
    private const DEFAULT_PACKAGE_IDS = [1412, 1413, 1414, 1415, 1416, 1417, 1418];

    /**
     * Sigue inoperativa (sin fin): inspección 2 días antes del inicio; sin sáb/dom.
     *
     * @var list<array{plate: string, start: string}>
     */
    private const INOPERATIVE_START_ONLY = [
        ['plate' => 'T5K-311', 'start' => '2026-10-16'],
        ['plate' => 'T5K-088', 'start' => '2026-02-17'],
    ];

    /**
     * Excel inoperativo completo: con fecha fin → inspección fin+2; solo inicio (sigue) → inicio−2.
     *
     * @var list<array{plate: string, end?: string, start?: string}>
     */
    private const INOPERATIVE_PERIODS = [
        ['plate' => 'T5K-078', 'start' => '2026-10-24'],
        ['plate' => 'T5M-156', 'end' => '2026-10-27'],
        ['plate' => 'T5M-156', 'start' => '2026-11-30'],
        ['plate' => 'T5M-156', 'start' => '2026-12-11'],
        ['plate' => 'T5K-362', 'end' => '2026-11-12'],
        ['plate' => 'T5K-362', 'start' => '2026-11-30'],
        ['plate' => 'T5M-120', 'end' => '2026-10-22'],
        ['plate' => 'T5M-120', 'start' => '2026-12-01'],
        ['plate' => 'T5K-098', 'start' => '2026-10-31'],
        ['plate' => 'T5K-098', 'start' => '2026-12-11'],
        ['plate' => 'T5K-311', 'start' => '2026-10-16'],
        ['plate' => 'T5K-088', 'start' => '2026-02-17'],
        ['plate' => 'T5M-111', 'end' => '2026-10-16'],
        ['plate' => 'T5M-111', 'end' => '2026-11-12'],
        ['plate' => 'T5M-111', 'start' => '2026-12-01'],
        ['plate' => 'T5M-105', 'start' => '2026-10-24'],
        ['plate' => 'T5M-105', 'start' => '2026-12-11'],
        ['plate' => 'T5M-121', 'start' => '2026-10-11'],
        ['plate' => 'T5M-121', 'start' => '2026-12-11'],
        ['plate' => 'T5M-358', 'start' => '2026-12-01'],
        ['plate' => 'T5M-358', 'start' => '2026-12-11'],
        ['plate' => 'T5M-359', 'end' => '2026-11-03'],
        ['plate' => 'T5M-359', 'start' => '2026-12-11'],
        ['plate' => 'T5K-099', 'end' => '2026-08-16'],
    ];

    /**
     * Placas del Excel inoperativo (único por unidad).
     *
     * @var list<string>
     */
    private const INOPERATIVE_PLATES = [
        'T5K-078',
        'T5M-156',
        'T5K-362',
        'T5M-120',
        'T5K-098',
        'T5K-311',
        'T5K-088',
        'T5M-111',
        'T5M-105',
        'T5M-121',
        'T5M-358',
        'T5M-359',
        'T5K-099',
    ];

    /**
     * @var list<string>
     */
    private const EXIGENCIAS_LABEL_PREFIXES = [
        'Tarjeta de propiedad',
        'SOAT vigente',
        'SCTR vigente',
        'Revisión técnica vigente',
    ];

    public function handle(): int
    {
        $tenantId = (string) $this->option('tenant');
        $tenant = Tenant::on('central')->find($tenantId);

        if ($tenant === null) {
            $this->error("No existe el tenant «{$tenantId}» en la BD central.");

            return self::FAILURE;
        }

        tenancy()->initialize($tenant);
        $this->info("Tenant: {$tenant->name} ({$tenant->id})");

        $inspectorId = (int) $this->option('inspector-id');
        $dryRun = (bool) $this->option('dry-run');

        if ($this->option('fix-exigencias-yes')) {
            return $this->fixExigenciasYes($dryRun);
        }

        if ($this->option('sync-inoperative-dates')) {
            return $this->syncInoperativeInspectionDates(
                $dryRun,
                (bool) $this->option('reattach-packages'),
                (int) $this->option('sent-by'),
            );
        }

        if ($this->option('backfill-pass-signatures')) {
            return $this->backfillInoperativePassSignatures($inspectorId, $dryRun);
        }

        if ($this->option('backfill-coordinator-signatures')) {
            return $this->backfillCoordinatorBatchSignatures($dryRun, (int) $this->option('sent-by'));
        }

        if ($this->option('restamp-photos') && trim((string) $this->option('set-first-inspected-on')) === '') {
            return $this->restampPhotosForPlatesOnly(
                trim((string) $this->option('from-first-inspected-on')),
                $dryRun,
            );
        }

        $setInspectedTime = trim((string) $this->option('set-first-inspected-time'));
        $setInspectedOn = trim((string) $this->option('set-first-inspected-on'));

        if ($setInspectedOn !== '') {
            return $this->setFirstInspectedOnForPlates(
                $setInspectedOn,
                trim((string) $this->option('from-first-inspected-on')),
                $dryRun,
                (bool) $this->option('reattach-packages'),
                (bool) $this->option('restamp-photos'),
                (int) $this->option('sent-by'),
                $setInspectedTime !== '' ? $setInspectedTime : null,
            );
        }

        if ($setInspectedTime !== '') {
            return $this->setFirstInspectedTimeForPlates(
                $setInspectedTime,
                trim((string) $this->option('from-first-inspected-on')),
                $dryRun,
            );
        }

        $shiftToYear = trim((string) $this->option('shift-inspection-years-to'));

        if ($shiftToYear !== '' && ctype_digit($shiftToYear)) {
            $fromYear = (int) $this->option('shift-inspection-years-from');

            return $this->shiftInoperativeInspectionYears(
                $fromYear,
                (int) $shiftToYear,
                $dryRun,
                (bool) $this->option('reattach-packages'),
                (int) $this->option('sent-by'),
            );
        }

        if ($this->option('reschedule-after-end')) {
            return $this->rescheduleAfterEnd($dryRun, (int) $this->option('sent-by'));
        }

        if ($this->option('create-before-start')) {
            return $this->createBeforeStartPlates(
                $inspectorId,
                $dryRun,
                (int) $this->option('sent-by'),
                (bool) $this->option('send-after-create'),
            );
        }

        $approveIds = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) $this->option('approve-ids')),
        )));

        if ($approveIds !== []) {
            return $this->approveExisting($approveIds, $dryRun);
        }

        $sendPackageIds = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) $this->option('send-package-ids')),
        )));

        if ($sendPackageIds === [] && $this->option('send-inoperative-packages')) {
            $sendPackageIds = array_map('strval', self::DEFAULT_PACKAGE_IDS);
        }

        if ($sendPackageIds !== []) {
            $fallbackId = (int) $this->option('fallback-coordinator-id');
            $fallbackName = trim((string) $this->option('fallback-coordinator-name'));
            $detachSigned = (bool) $this->option('detach-from-signed-batch');

            if ($this->option('send-inoperative-packages')) {
                $detachSigned = true;
                if ($fallbackId === 0 && $fallbackName === '') {
                    $fallbackName = 'VILLANUEVA';
                }
            }

            return $this->sendPackages(
                $sendPackageIds,
                (int) $this->option('sent-by'),
                $dryRun,
                $detachSigned,
                $fallbackId,
                $fallbackName,
            );
        }

        if ($inspectorId > 0 && ! User::query()->whereKey($inspectorId)->exists()) {
            $this->error("No existe el usuario inspector id={$inspectorId}.");

            return self::FAILURE;
        }

        $stalinSig = $this->resolveStalinSignature($inspectorId);
        $driverSig = UnitChecklistSignature::query()
            ->where('slot', 'driver')
            ->where('inspection_pass', 'first')
            ->whereNotNull('signature_path')
            ->latest('id')
            ->first();

        if ($driverSig === null || ! filled($driverSig->signature_path)) {
            $this->error('No hay firma de conductor guardada en el tenant.');

            return self::FAILURE;
        }

        $this->line('Firma SST: '.($stalinSig->signer_name ?? '—').' → '.$stalinSig->signature_path);
        $this->line('Firma conductor (donante): '.($driverSig->signer_name ?? '—'));

        $rows = [];

        if ($dryRun) {
            foreach ($this->inoperativeJobs() as $job) {
                $rows[] = $this->previewJob($job, $inspectorId);
            }
            $this->table(['Placa', 'Fecha', 'Resultado', 'Detalle'], $rows);

            return self::SUCCESS;
        }

        DB::transaction(function () use ($inspectorId, $stalinSig, $driverSig, &$rows): void {
            foreach ($this->inoperativeJobs() as $job) {
                $rows[] = $this->runJob($job, $inspectorId, $stalinSig, $driverSig);
            }
        });

        $this->table(['Placa', 'Fecha', 'Resultado', 'Detalle'], $rows);

        $jobCount = count($this->inoperativeJobs());
        $created = collect($rows)->filter(fn (array $row) => ($row[2] ?? '') === 'creada')->count();
        $this->info("Listo. Creadas: {$created} / {$jobCount}");

        return self::SUCCESS;
    }

    private function resolveStalinSignature(int $inspectorId): UnitChecklistSignature
    {
        $sig = UnitChecklistSignature::query()
            ->where('slot', 'sst')
            ->where('inspection_pass', 'first')
            ->whereNotNull('signature_path')
            ->where(function ($query) use ($inspectorId): void {
                $query->where('signer_name', 'ilike', '%stalin%');

                if ($inspectorId > 0) {
                    $query->orWhereHas('checklist', fn ($inner) => $inner->where('created_by', $inspectorId));
                }
            })
            ->latest('id')
            ->first();

        if ($sig !== null && filled($sig->signature_path)) {
            return $sig;
        }

        $sample = UnitChecklistSignature::query()
            ->where('slot', 'sst')
            ->whereNotNull('signature_path')
            ->latest('id')
            ->limit(5)
            ->get(['id', 'signer_name', 'signature_path']);

        throw new RuntimeException(
            'Sin firma SST de Stalin. Últimas SST con imagen: '.$sample->toJson()
        );
    }

    /**
     * @param  array{plate: string, on: string}  $job
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function previewJob(array $job, int $inspectorId): array
    {
        $plate = mb_strtoupper(trim($job['plate']));
        $date = $job['on'];
        $unit = $this->resolveUnitForPlate($plate, $unitNote);

        if ($unit === null) {
            return [$plate, $date, 'sin unidad', 'prueba --clone-unit-from-plate= o revisa placa en units'];
        }

        if ($this->existingOnDate($unit, $plate, $date) !== null) {
            return [$plate, $date, 'ya existe', 'id '.$this->existingOnDate($unit, $plate, $date)];
        }

        $template = ChecklistTemplateResolver::forVehicleName($unit->vehicle_type);

        if ($template === null) {
            return [$plate, $date, 'sin plantilla', (string) $unit->vehicle_type];
        }

        return [$plate, $date, 'crearía', "unit #{$unit->id}, inspector #{$inspectorId}".($unitNote !== '' ? ", {$unitNote}" : '')];
    }

    /**
     * @param  array{plate: string, on: string}  $job
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function runJob(
        array $job,
        int $inspectorId,
        UnitChecklistSignature $stalinSig,
        UnitChecklistSignature $driverSig,
    ): array {
        $plate = mb_strtoupper(trim($job['plate']));
        $date = $job['on'];
        $unit = $this->resolveUnitForPlate($plate, $unitNote);

        if ($unit === null) {
            return [$plate, $date, 'sin unidad', 'prueba --clone-unit-from-plate='];
        }

        $existing = $this->existingOnDate($unit, $plate, $date);

        if ($existing !== null) {
            return [$plate, $date, 'ya existe', 'id '.$existing];
        }

        $template = ChecklistTemplateResolver::forVehicleName($unit->vehicle_type);

        if ($template === null) {
            return [$plate, $date, 'sin plantilla', (string) $unit->vehicle_type];
        }

        $lima = Carbon::parse($date.' 09:30:00', 'America/Lima');
        $createdBy = $inspectorId > 0 ? $inspectorId : null;

        $checklist = UnitChecklist::query()->create([
            'unit_id' => $unit->id,
            'period_id' => $unit->period_id,
            'template_id' => $template->id,
            'created_by' => $createdBy,
            'plate_number' => $plate,
            'driver_name' => $unit->driver_name,
            'provider' => $unit->provider,
            'transport_company' => $unit->provider,
            'license_class' => $unit->category,
            'vehicle_info' => $unit->vehicle_type,
            'first_inspected_on' => $date,
            'first_inspected_time' => '09:30:00',
            'started_at' => $lima,
            'status' => 'draft',
        ]);

        $items = app(ParetoChecklistSync::class)->syncForInspection($template->type);

        foreach ($items as $item) {
            UnitChecklistAnswer::query()->create([
                'unit_checklist_id' => $checklist->id,
                'checklist_item_id' => $item->id,
            ]);
        }

        foreach (['first', 'second'] as $pass) {
            foreach (['driver', 'sst'] as $slot) {
                UnitChecklistSignature::query()->firstOrCreate(
                    [
                        'unit_checklist_id' => $checklist->id,
                        'inspection_pass' => $pass,
                        'slot' => $slot,
                    ],
                    [
                        'signer_name' => $slot === 'driver' ? $checklist->driver_name : $stalinSig->signer_name,
                    ],
                );
            }
        }

        $this->applyFirstPassSignatureImages($checklist, $stalinSig, $driverSig, $lima);

        $percent = $this->approveFirstPass($checklist->fresh(['answers.item']), $lima);

        $extra = $unitNote !== '' ? ", {$unitNote}" : '';

        return [$plate, $date, 'creada', "id {$checklist->id}, aprobada {$percent}%{$extra}"];
    }

    /**
     * @param  list<string>  $ids
     */
    private function approveExisting(array $ids, bool $dryRun): int
    {
        $rows = [];

        foreach ($ids as $rawId) {
            $id = (int) $rawId;

            if ($id <= 0) {
                $rows[] = ['—', '—', 'omitido', "id inválido «{$rawId}»"];
                continue;
            }

            $checklist = UnitChecklist::query()->with(['answers.item'])->find($id);

            if ($checklist === null) {
                $rows[] = ['—', '—', 'no existe', "id {$id}"];
                continue;
            }

            $plate = $checklist->plate_number ?? '—';
            $date = $checklist->first_inspected_on?->format('Y-m-d') ?? '—';

            if ($dryRun) {
                $snap = ParetoPassThreshold::snapshot($checklist->answers, 'first_value');
                $rows[] = [$plate, $date, 'aprobaría', "id {$id}, pareto actual {$snap['percent']}%"];

                continue;
            }

            $lima = $this->limaForChecklist($checklist);
            $percent = $this->approveFirstPass($checklist, $lima);
            $rows[] = [$plate, $date, 'aprobada', "id {$id}, {$percent}%"];
        }

        $this->table(['Placa', 'Fecha', 'Resultado', 'Detalle'], $rows);

        $done = collect($rows)->filter(fn (array $row) => ($row[2] ?? '') === 'aprobada')->count();
        $this->info("Listo. Aprobadas: {$done} / ".count($ids));

        return self::SUCCESS;
    }

    private function fixExigenciasYes(bool $dryRun): int
    {
        $normalizedPlates = array_map(
            static fn (string $plate): string => strtoupper(trim($plate)),
            self::INOPERATIVE_PLATES,
        );

        $checklists = UnitChecklist::query()
            ->where(function ($query) use ($normalizedPlates): void {
                foreach ($normalizedPlates as $plate) {
                    $query->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                }
            })
            ->with(['answers.item'])
            ->orderBy('id')
            ->get();

        if ($checklists->isEmpty()) {
            $this->warn('No hay inspecciones para las placas del Excel inoperativo.');

            return self::SUCCESS;
        }

        $rows = [];
        $answersFixed = 0;

        foreach ($checklists as $checklist) {
            $changedOnChecklist = 0;

            foreach ($checklist->answers as $answer) {
                $item = $answer->item;
                if ($item === null || ! $this->isExigenciaRootItem($item)) {
                    continue;
                }

                $updates = [];
                $observations = $answer->observations;

                if ($item->resolvedCheckType() === ParetoCheckTypes::EXPIRY) {
                    $observations = filled($observations)
                        ? $observations
                        : $this->defaultExpiryObservationForChecklist($checklist);
                }

                if (! $this->isAnswerYes($answer->first_value)) {
                    $updates['first_value'] = 'yes';
                }

                if (filled($answer->second_value) && ! $this->isAnswerYes($answer->second_value)) {
                    $updates['second_value'] = 'yes';
                }

                if ($item->resolvedCheckType() === ParetoCheckTypes::EXPIRY && ! filled($answer->observations) && filled($observations)) {
                    $updates['observations'] = $observations;
                }

                if ($updates === []) {
                    continue;
                }

                $changedOnChecklist++;
                $answersFixed++;

                if ($dryRun) {
                    continue;
                }

                $answer->update($updates);
            }

            $working = ($changedOnChecklist > 0 && ! $dryRun)
                ? $checklist->fresh(['answers.item'])
                : $checklist;

            $snap = ParetoPassThreshold::snapshot($working->answers, 'first_value');
            $viewLabel = ParetoPassThreshold::displayLabel(
                $working->first_result,
                $snap['percent'],
                $snap['has_no'],
            );

            $parts = [];
            if ($changedOnChecklist > 0) {
                $parts[] = $dryRun
                    ? "{$changedOnChecklist} exigencia(s) a corregir"
                    : "{$changedOnChecklist} exigencia(s) corregida(s)";
            }

            $parts[] = "{$snap['percent']}% · {$viewLabel}";

            if ($working->first_finished_at !== null) {
                $newStored = ParetoPassThreshold::passes($snap['percent']) ? 'approved' : 'rejected';
                if ($working->first_result !== $newStored) {
                    if ($dryRun) {
                        $parts[] = "1ra pasaría a «{$newStored}»";
                    } else {
                        $working->update(['first_result' => $newStored]);
                        $parts[] = "1ra → «{$newStored}»";
                    }
                }
            }

            $detail = implode(', ', $parts);

            $rows[] = [
                $checklist->plate_number ?? '—',
                $checklist->first_inspected_on?->format('Y-m-d') ?? '—',
                (string) $checklist->id,
                $detail,
            ];
        }

        $this->table(['Placa', 'Fecha 1ra', 'ID', 'Detalle'], $rows);
        $this->info("Inspecciones: {$checklists->count()}. Respuestas exigencias corregidas: {$answersFixed}".($dryRun ? ' (simulación)' : ''));

        return self::SUCCESS;
    }

    private function isExigenciaRootItem(ChecklistItem $item): bool
    {
        if ($item->parent_id !== null) {
            return false;
        }

        foreach (self::EXIGENCIAS_LABEL_PREFIXES as $prefix) {
            if (str_starts_with($item->label, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function isAnswerYes(?string $value): bool
    {
        return strtolower(trim((string) $value)) === 'yes';
    }

    private function defaultExpiryObservationForChecklist(UnitChecklist $checklist): string
    {
        $base = $checklist->first_inspected_on?->copy() ?? now('America/Lima');

        return $base->addYear()->format('d/m/Y');
    }

    private function limaForChecklist(UnitChecklist $checklist): Carbon
    {
        $date = $checklist->first_inspected_on?->format('Y-m-d') ?? now('America/Lima')->format('Y-m-d');
        $time = substr((string) ($checklist->first_inspected_time ?? '09:30:00'), 0, 8);

        return Carbon::parse("{$date} {$time}", 'America/Lima');
    }

    private function approveFirstPass(UnitChecklist $checklist, Carbon $lima): float
    {
        $checklist->loadMissing(['answers.item']);

        foreach ($checklist->answers as $answer) {
            $item = $answer->item;
            $observations = $answer->observations;

            if ($item !== null && $item->resolvedCheckType() === ParetoCheckTypes::EXPIRY) {
                $observations = filled($observations) ? $observations : '31/12/2026';
            }

            $answer->update([
                'first_value' => 'yes',
                'observations' => $observations,
            ]);
        }

        $checklist->update([
            'first_result' => 'approved',
            'first_finished_at' => $lima,
            'status' => 'draft',
        ]);

        $checklist->load(['answers.item']);
        $snap = ParetoPassThreshold::snapshot($checklist->answers, 'first_value');

        return $snap['percent'];
    }

    private function rescheduleAfterEnd(bool $dryRun, int $sentBy): int
    {
        $rows = [];
        $movedIds = [];

        foreach (self::RESCHEDULE_BY_ID as $id => $plan) {
            $target = self::inspectionOnAfterInoperativeEnd($plan['end']);
            $checklist = UnitChecklist::query()->find($id);

            if ($checklist === null) {
                $rows[] = [$plan['plate'], $plan['end'], $target, 'no existe', "id {$id}"];
                continue;
            }

            $plate = mb_strtoupper(trim((string) $checklist->plate_number));
            $current = $checklist->first_inspected_on?->format('Y-m-d') ?? '—';

            if ($plate !== $plan['plate']) {
                $rows[] = [$plate, $plan['end'], $target, 'placa distinta', "id {$id}, esperaba {$plan['plate']}"];
                continue;
            }

            $duplicate = UnitChecklist::query()
                ->whereKeyNot($id)
                ->whereDate('first_inspected_on', $target)
                ->where(function ($query) use ($checklist, $plate): void {
                    $query->where('unit_id', $checklist->unit_id)
                        ->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                })
                ->value('id');

            if ($duplicate !== null) {
                $rows[] = [$plate, $plan['end'], $target, 'conflicto', "ya existe id {$duplicate}"];
                continue;
            }

            if ($current === $target) {
                $rows[] = [$plate, $plan['end'], $target, 'ya en fecha', "id {$id}"];
                $movedIds[] = (string) $id;
                continue;
            }

            if (! $dryRun) {
                $this->moveChecklistDate($checklist, $target);
            }

            $rows[] = [
                $plate,
                $plan['end'],
                $target,
                $dryRun ? 'movería' : 'movida',
                "id {$id}: {$current} → {$target}",
            ];
            $movedIds[] = (string) $id;
        }

        $this->table(['Placa', 'Fin inoperativo', 'Inspección (lun–vie)', 'Estado', 'Detalle'], $rows);

        if ($movedIds === []) {
            $this->warn('No hay inspecciones para reprogramar.');

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->info('Paquetes que se reenviarían (fecha nueva):');
            foreach (self::RESCHEDULE_BY_ID as $id => $plan) {
                if (in_array((string) $id, $movedIds, true)) {
                    $on = self::inspectionOnAfterInoperativeEnd($plan['end']);
                    $this->line("  · {$plan['plate']} fin {$plan['end']} → inspección {$on} (id {$id})");
                }
            }

            return self::SUCCESS;
        }

        $this->info('Reenviando paquetes a las fechas nuevas:');

        return $this->sendPackages(
            $movedIds,
            $sentBy,
            false,
            true,
            0,
            'VILLANUEVA',
        );
    }

    private function setFirstInspectedTimeForPlates(
        string $timeRaw,
        string $onlyFromDate,
        bool $dryRun,
    ): int {
        try {
            $time = Carbon::parse($timeRaw)->format('H:i:s');
        } catch (\Throwable) {
            $this->error('Hora inválida en --set-first-inspected-time (usa 08:25 o 08:25:00).');

            return self::FAILURE;
        }

        $plates = $this->parsePlatesOption();

        if ($plates === null || $plates === []) {
            $this->error('Indica --plates=, por ejemplo T5K-098');

            return self::FAILURE;
        }

        $fromDate = '';

        if ($onlyFromDate !== '') {
            try {
                $fromDate = Carbon::parse($onlyFromDate)->toDateString();
            } catch (\Throwable) {
                $this->error('Fecha inválida en --from-first-inspected-on.');

                return self::FAILURE;
            }
        }

        $rows = [];

        foreach ($plates as $plate) {
            $query = UnitChecklist::query()
                ->whereRaw('upper(trim(plate_number)) = ?', [$plate]);

            if ($fromDate !== '') {
                $query->whereDate('first_inspected_on', $fromDate);
            }

            $checklists = $query->orderBy('id')->get();

            if ($checklists->isEmpty()) {
                $rows[] = [$plate, '—', '—', 'sin coincidencias'];

                continue;
            }

            foreach ($checklists as $checklist) {
                $date = $checklist->first_inspected_on?->format('Y-m-d');

                if ($date === null) {
                    $rows[] = [$plate, (string) $checklist->id, '—', 'sin fecha inspección'];
                    continue;
                }

                $lima = Carbon::parse("{$date} {$time}", config('app.timezone', 'America/Lima'));
                $prevTime = substr((string) ($checklist->first_inspected_time ?? '—'), 0, 8);

                if ($dryRun) {
                    $rows[] = [$plate, (string) $checklist->id, $prevTime, "SST+conductor → {$time}"];
                    continue;
                }

                $checklist->update([
                    'first_inspected_time' => $time,
                    'started_at' => $lima,
                    'first_finished_at' => $checklist->first_finished_at !== null ? $lima : null,
                ]);

                UnitChecklistSignature::query()
                    ->where('unit_checklist_id', $checklist->id)
                    ->where('inspection_pass', 'first')
                    ->whereIn('slot', ['driver', 'sst'])
                    ->update(['signed_at' => $lima]);

                $rows[] = [$plate, (string) $checklist->id, $prevTime, "SST+conductor → {$time}"];
            }
        }

        $this->table(['Placa', 'ID', 'Hora anterior', 'Resultado'], $rows);
        $this->line('Las fotos (captured_at / sello en imagen) no se modifican.');

        return self::SUCCESS;
    }

    private function setFirstInspectedOnForPlates(
        string $targetDate,
        string $onlyFromDate,
        bool $dryRun,
        bool $reattachPackages,
        bool $restampPhotos,
        int $sentBy,
        ?string $inspectedTimeOverride = null,
    ): int {
        $forcedInspectedTime = null;

        if ($inspectedTimeOverride !== null && trim($inspectedTimeOverride) !== '') {
            try {
                $forcedInspectedTime = Carbon::parse($inspectedTimeOverride)->format('H:i:s');
            } catch (\Throwable) {
                $this->error('Hora inválida en --set-first-inspected-time (usa 09:31 o 09:31:00).');

                return self::FAILURE;
            }
        }
        try {
            $targetDate = Carbon::parse($targetDate)->toDateString();
        } catch (\Throwable) {
            $this->error('Fecha inválida en --set-first-inspected-on.');

            return self::FAILURE;
        }

        $plates = $this->parsePlatesOption();

        if ($plates === null || $plates === []) {
            $this->error('Indica --plates=, por ejemplo T5M-121');

            return self::FAILURE;
        }

        $fromDate = '';

        if ($onlyFromDate !== '') {
            try {
                $fromDate = Carbon::parse($onlyFromDate)->toDateString();
            } catch (\Throwable) {
                $this->error('Fecha inválida en --from-first-inspected-on.');

                return self::FAILURE;
            }
        }

        $rows = [];
        $movedIds = [];

        foreach ($plates as $plate) {
            $query = UnitChecklist::query()
                ->whereRaw('upper(trim(plate_number)) = ?', [$plate]);

            if ($fromDate !== '') {
                $query->whereDate('first_inspected_on', $fromDate);
            }

            $checklists = $query->orderBy('id')->get();

            if ($checklists->isEmpty()) {
                $rows[] = [$plate, '—', '—', 'sin coincidencias'];
                continue;
            }

            foreach ($checklists as $checklist) {
                $current = $checklist->first_inspected_on?->format('Y-m-d') ?? '—';

                if ($current === $targetDate) {
                    $resultLabel = 'fecha ok';

                    if (! $dryRun) {
                        if ($forcedInspectedTime !== null) {
                            $this->applyFirstInspectedTime($checklist, $targetDate, $forcedInspectedTime);
                            $resultLabel = "fecha ok, hora → {$forcedInspectedTime}";
                        }

                        if ($restampPhotos) {
                            $photoTime = $this->parseRestampPhotoTime() ?? $forcedInspectedTime;
                            $photoDetail = $this->restampChecklistPhotos($checklist->fresh(), $targetDate, $photoTime);
                            $rows[] = [$plate, (string) $checklist->id, $current, $resultLabel.$photoDetail];

                            continue;
                        }
                    }

                    if ($restampPhotos && $dryRun) {
                        $count = UnitChecklistPhoto::query()
                            ->where('unit_checklist_id', $checklist->id)
                            ->count();
                        $rows[] = [$plate, (string) $checklist->id, $current, $resultLabel.', '.$count.' foto(s) se resellarían'];

                        continue;
                    }

                    $rows[] = [$plate, (string) $checklist->id, $current, $forcedInspectedTime !== null ? $resultLabel : 'ya en fecha'];

                    continue;
                }

                $duplicate = UnitChecklist::query()
                    ->whereKeyNot($checklist->id)
                    ->whereDate('first_inspected_on', $targetDate)
                    ->where(function ($q) use ($checklist, $plate): void {
                        $q->where('unit_id', $checklist->unit_id)
                            ->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                    })
                    ->value('id');

                if ($duplicate !== null) {
                    $rows[] = [$plate, (string) $checklist->id, $current, "conflicto id {$duplicate}"];

                    continue;
                }

                $photoDetail = '';

                if (! $dryRun) {
                    $this->moveChecklistDate($checklist, $targetDate, $forcedInspectedTime);

                    if ($restampPhotos) {
                        $photoTime = $this->parseRestampPhotoTime() ?? $forcedInspectedTime;
                        $photoDetail = $this->restampChecklistPhotos($checklist->fresh(), $targetDate, $photoTime);
                    }
                } elseif ($restampPhotos) {
                    $count = UnitChecklistPhoto::query()
                        ->where('unit_checklist_id', $checklist->id)
                        ->count();
                    $photoDetail = $count > 0 ? ", {$count} foto(s) se resellarían" : ', sin fotos';
                }

                $rows[] = [
                    $plate,
                    (string) $checklist->id,
                    $current,
                    ($dryRun ? "→ {$targetDate}" : "→ {$targetDate} ok").$photoDetail,
                ];
                $movedIds[] = (string) $checklist->id;
            }
        }

        $this->table(['Placa', 'ID', 'Fecha anterior', 'Resultado'], $rows);

        if (! $restampPhotos) {
            $this->line('Las fotos no se modifican (usa --restamp-photos para captured_at y sello en imagen).');
        }

        if ($dryRun || ! $reattachPackages || $movedIds === []) {
            return self::SUCCESS;
        }

        $this->info('Reenviando paquete del coordinador para la fecha nueva:');

        return $this->sendPackages(
            $movedIds,
            $sentBy,
            false,
            true,
            0,
            'VILLANUEVA',
            $this->coordinatorDonorBatchIdForBackfill('VILLANUEVA'),
        );
    }

    private function restampPhotosForPlatesOnly(string $onlyFromDate, bool $dryRun): int
    {
        $plates = $this->parsePlatesOption();

        if ($plates === null || $plates === []) {
            $this->error('Indica --plates=, por ejemplo T5M-111');

            return self::FAILURE;
        }

        $forcedTime = $this->parseRestampPhotoTime();
        $rows = [];

        foreach ($plates as $plate) {
            $query = UnitChecklist::query()
                ->whereRaw('upper(trim(plate_number)) = ?', [$plate]);

            if ($onlyFromDate !== '') {
                try {
                    $query->whereDate('first_inspected_on', Carbon::parse($onlyFromDate)->toDateString());
                } catch (\Throwable) {
                    $this->error('Fecha inválida en --from-first-inspected-on.');

                    return self::FAILURE;
                }
            }

            foreach ($query->orderBy('id')->get() as $checklist) {
                $date = $checklist->first_inspected_on?->format('Y-m-d') ?? '—';

                if ($dryRun) {
                    $count = UnitChecklistPhoto::query()->where('unit_checklist_id', $checklist->id)->count();
                    $rows[] = [$plate, (string) $checklist->id, $date, "resellaría {$count} foto(s)"];
                    continue;
                }

                $detail = $this->restampChecklistPhotos($checklist, (string) $date, $forcedTime);
                $rows[] = [$plate, (string) $checklist->id, $date, trim($detail, ', ')];
            }
        }

        $this->table(['Placa', 'ID', 'Fecha 1ra', 'Resultado'], $rows);

        return self::SUCCESS;
    }

    private function parseRestampPhotoTime(): ?string
    {
        $raw = trim((string) $this->option('restamp-photo-time'));

        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->format('H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    private function restampChecklistPhotos(UnitChecklist $checklist, string $targetDate, ?string $forcedTime = null): string
    {
        $photos = UnitChecklistPhoto::query()
            ->where('unit_checklist_id', $checklist->id)
            ->orderBy('id')
            ->get();

        if ($photos->isEmpty()) {
            return ', sin fotos';
        }

        $defaultTime = substr((string) ($checklist->first_inspected_time ?: '09:30:00'), 0, 8);
        $restamped = 0;

        foreach ($photos as $photo) {
            $time = $forcedTime
                ?? $photo->captured_at?->timezone(config('app.timezone'))->format('H:i:s')
                ?? $defaultTime;
            $lima = Carbon::parse("{$targetDate} {$time}", config('app.timezone', 'America/Lima'));
            $absolute = Storage::disk($photo->disk)->path($photo->path);

            if (! ChecklistPhotoRestamper::restamp(
                $absolute,
                $lima,
                $photo->latitude !== null ? (float) $photo->latitude : null,
                $photo->longitude !== null ? (float) $photo->longitude : null,
                $photo->accuracy !== null ? (float) $photo->accuracy : null,
            )) {
                continue;
            }

            $photo->update(['captured_at' => $lima]);
            $restamped++;
        }

        return ", fotos reselladas: {$restamped}/{$photos->count()}";
    }

    private function backfillCoordinatorBatchSignatures(bool $dryRun, int $sentBy): int
    {
        $donorBatchId = $this->coordinatorDonorBatchIdForBackfill('VILLANUEVA');

        if ($donorBatchId === null) {
            $this->error('No hay paquete firmado de Villanueva. Pásalo con --copy-coordinator-signature-from-batch=94 (o el ID que tenga firma).');

            return self::FAILURE;
        }

        $donor = InspectionBatch::query()->find($donorBatchId);

        if ($donor === null || ! filled($donor->signature_path)) {
            $this->error("Paquete donante #{$donorBatchId} sin firma de coordinador.");

            return self::FAILURE;
        }

        $this->info("Firma donante: paquete #{$donorBatchId} · {$donor->signer_name}");

        $normalizedPlates = array_map(
            static fn (string $plate): string => strtoupper(trim($plate)),
            self::INOPERATIVE_PLATES,
        );

        $checklists = UnitChecklist::query()
            ->where(function ($query) use ($normalizedPlates): void {
                foreach ($normalizedPlates as $plate) {
                    $query->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                }
            })
            ->orderBy('plate_number')
            ->orderBy('id')
            ->get(['id', 'plate_number', 'first_inspected_on', 'first_result', 'inspection_batch_id']);

        if ($checklists->isEmpty()) {
            $this->warn('No hay inspecciones para las placas inoperativo.');

            return self::SUCCESS;
        }

        $readyIds = [];
        $skipped = [];

        foreach ($checklists as $checklist) {
            if (! in_array($checklist->first_result, ['approved', 'rejected'], true)) {
                $skipped[] = "{$checklist->plate_number} id {$checklist->id}: 1ra sin cerrar";
                continue;
            }

            $readyIds[] = (string) $checklist->id;
        }

        foreach ($skipped as $line) {
            $this->warn($line);
        }

        if ($readyIds === []) {
            $this->error('Ninguna inspección con 1ra cerrada para paquete/firma coordinador.');

            return self::FAILURE;
        }

        $this->info('Inspecciones a enganchar y firmar como coordinador: '.count($readyIds));

        return $this->sendPackages(
            $readyIds,
            $sentBy,
            $dryRun,
            true,
            0,
            'VILLANUEVA',
            $donorBatchId,
        );
    }

    private function backfillInoperativePassSignatures(int $inspectorId, bool $dryRun): int
    {
        if ($inspectorId > 0 && ! User::query()->whereKey($inspectorId)->exists()) {
            $this->error("No existe el usuario inspector id={$inspectorId}.");

            return self::FAILURE;
        }

        try {
            $stalinSig = $this->resolveStalinSignature($inspectorId);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $driverSig = UnitChecklistSignature::query()
            ->where('slot', 'driver')
            ->where('inspection_pass', 'first')
            ->whereNotNull('signature_path')
            ->latest('id')
            ->first();

        if ($driverSig === null || ! filled($driverSig->signature_path)) {
            $this->error('No hay firma de conductor guardada en el tenant.');

            return self::FAILURE;
        }

        $normalizedPlates = array_map(
            static fn (string $plate): string => strtoupper(trim($plate)),
            self::INOPERATIVE_PLATES,
        );

        $checklists = UnitChecklist::query()
            ->where(function ($query) use ($normalizedPlates): void {
                foreach ($normalizedPlates as $plate) {
                    $query->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                }
            })
            ->orderBy('plate_number')
            ->orderBy('id')
            ->get();

        $rows = [];
        $updated = 0;

        foreach ($checklists as $checklist) {
            $lima = $this->limaForChecklist($checklist);
            $needs = $this->checklistMissingFirstPassSignatures($checklist);

            if ($needs === []) {
                $rows[] = [
                    $checklist->plate_number ?? '—',
                    (string) $checklist->id,
                    'completo',
                    'SST y conductor con imagen',
                ];

                continue;
            }

            if ($dryRun) {
                $rows[] = [
                    $checklist->plate_number ?? '—',
                    (string) $checklist->id,
                    'corregiría',
                    'Falta: '.implode(', ', $needs),
                ];
                $updated++;

                continue;
            }

            foreach (['first', 'second'] as $pass) {
                foreach (['driver', 'sst'] as $slot) {
                    UnitChecklistSignature::query()->firstOrCreate(
                        [
                            'unit_checklist_id' => $checklist->id,
                            'inspection_pass' => $pass,
                            'slot' => $slot,
                        ],
                        [
                            'signer_name' => $slot === 'driver'
                                ? $checklist->driver_name
                                : $stalinSig->signer_name,
                        ],
                    );
                }
            }

            $this->applyFirstPassSignatureImages($checklist, $stalinSig, $driverSig, $lima);
            $updated++;
            $rows[] = [
                $checklist->plate_number ?? '—',
                (string) $checklist->id,
                'firmas ok',
                'SST + conductor (1ra)',
            ];
        }

        $this->table(['Placa', 'ID', 'Estado', 'Detalle'], $rows);
        $this->info("Inspecciones revisadas: {$checklists->count()}. Con firmas aplicadas o pendientes: {$updated}".($dryRun ? ' (simulación)' : ''));

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function checklistMissingFirstPassSignatures(UnitChecklist $checklist): array
    {
        $missing = [];

        foreach (['sst' => 'Inspector SST', 'driver' => 'Conductor'] as $slot => $label) {
            $signature = UnitChecklistSignature::query()
                ->where('unit_checklist_id', $checklist->id)
                ->where('inspection_pass', 'first')
                ->where('slot', $slot)
                ->first();

            if ($signature === null || $this->signatureFileMissing($signature->signature_path)) {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    private function signatureFileMissing(?string $path): bool
    {
        if (! filled($path)) {
            return true;
        }

        return ! Storage::disk('public')->exists($path);
    }

    private function applyFirstPassSignatureImages(
        UnitChecklist $checklist,
        UnitChecklistSignature $stalinSig,
        UnitChecklistSignature $driverSig,
        Carbon $lima,
    ): void {
        UnitChecklistSignature::query()
            ->where('unit_checklist_id', $checklist->id)
            ->where('inspection_pass', 'first')
            ->where('slot', 'sst')
            ->update([
                'signer_name' => $stalinSig->signer_name,
                'signature_path' => $stalinSig->signature_path,
                'signed_at' => $lima,
            ]);

        UnitChecklistSignature::query()
            ->where('unit_checklist_id', $checklist->id)
            ->where('inspection_pass', 'first')
            ->where('slot', 'driver')
            ->update([
                'signer_name' => $checklist->driver_name ?: $driverSig->signer_name,
                'signature_path' => $driverSig->signature_path,
                'signed_at' => $lima,
            ]);
    }

    private function syncInoperativeInspectionDates(bool $dryRun, bool $reattachPackages, int $sentBy): int
    {
        $expectedByPlate = $this->expectedInspectionDatesByPlate();
        $rows = [];
        $movedIds = [];
        $warnings = [];

        foreach (self::INOPERATIVE_PLATES as $plateRaw) {
            $plate = mb_strtoupper(trim($plateRaw));
            $expected = $expectedByPlate[$plate] ?? [];

            if ($expected === []) {
                $warnings[] = "{$plate}: sin filas en Excel codificado";
                continue;
            }

            $checklists = UnitChecklist::query()
                ->whereRaw('upper(trim(plate_number)) = ?', [$plate])
                ->orderBy('first_inspected_on')
                ->orderBy('id')
                ->get();

            if ($checklists->isEmpty()) {
                $warnings[] = "{$plate}: sin inspecciones en BD";
                continue;
            }

            if ($checklists->count() !== count($expected)) {
                $warnings[] = "{$plate}: BD {$checklists->count()} inspección(es), Excel ".count($expected).' (se empareja por cercanía)';
            }

            $pairs = $this->pairChecklistsToExpectedDates($checklists, $expected);

            foreach ($pairs as [$checklist, $target]) {
                if ($target === null) {
                    $rows[] = [$plate, (string) $checklist->id, $checklist->first_inspected_on?->format('Y-m-d') ?? '—', '—', 'sin fecha Excel'];
                    continue;
                }

                $current = $checklist->first_inspected_on?->format('Y-m-d') ?? '—';

                if ($current === $target) {
                    $rows[] = [$plate, (string) $checklist->id, $current, $target, 'ok'];

                    continue;
                }

                $duplicate = UnitChecklist::query()
                    ->whereKeyNot($checklist->id)
                    ->whereDate('first_inspected_on', $target)
                    ->where(function ($query) use ($checklist, $plate): void {
                        $query->where('unit_id', $checklist->unit_id)
                            ->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                    })
                    ->value('id');

                if ($duplicate !== null) {
                    $rows[] = [$plate, (string) $checklist->id, $current, $target, "conflicto id {$duplicate}"];

                    continue;
                }

                if (! $dryRun) {
                    $this->moveChecklistDate($checklist, $target);
                }

                $rows[] = [
                    $plate,
                    (string) $checklist->id,
                    $current,
                    $target,
                    $dryRun ? 'corregiría' : 'corregida',
                ];
                $movedIds[] = (string) $checklist->id;
            }
        }

        $this->table(['Placa', 'ID', 'Fecha actual', 'Fecha Excel', 'Estado'], $rows);

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }

        $this->line('');
        $this->info('Referencia rápida (Excel → 1.ª inspección):');
        foreach ($expectedByPlate as $plate => $dates) {
            $this->line('  · '.$plate.': '.implode(', ', $dates));
        }

        if ($dryRun || ! $reattachPackages || $movedIds === []) {
            return self::SUCCESS;
        }

        $this->info('Reenviando paquetes tras corregir fechas:');

        return $this->sendPackages(
            $movedIds,
            $sentBy,
            false,
            true,
            0,
            'VILLANUEVA',
            $this->resolveCoordinatorDonorBatchId('VILLANUEVA'),
        );
    }

    /**
     * @return array<string, list<string>>
     */
    private function expectedInspectionDatesByPlate(): array
    {
        /** @var array<string, list<string>> $byPlate */
        $byPlate = [];

        foreach (self::INOPERATIVE_PERIODS as $period) {
            $plate = mb_strtoupper(trim($period['plate']));
            $byPlate[$plate][] = $this->inspectionDateForPeriod($period);
        }

        foreach ($byPlate as $plate => $dates) {
            sort($dates);
            $byPlate[$plate] = array_values(array_unique($dates));
        }

        return $byPlate;
    }

    /**
     * @param  array{plate: string, end?: string, start?: string}  $period
     */
    private function inspectionDateForPeriod(array $period): string
    {
        if (isset($period['end'])) {
            return self::inspectionOnAfterInoperativeEnd($period['end']);
        }

        return self::inspectionBeforeInoperativeStart((string) $period['start']);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, UnitChecklist>  $checklists
     * @param  list<string>  $expectedDates
     * @return list<array{0: UnitChecklist, 1: string|null}>
     */
    private function pairChecklistsToExpectedDates($checklists, array $expectedDates): array
    {
        $checklistList = $checklists->values()->all();
        $remaining = $expectedDates;
        $pairs = [];

        if (count($checklistList) === count($expectedDates)) {
            foreach ($checklistList as $index => $checklist) {
                $pairs[] = [$checklist, $expectedDates[$index]];
            }

            return $pairs;
        }

        foreach ($checklistList as $checklist) {
            $current = $checklist->first_inspected_on?->format('Y-m-d') ?? '1970-01-01';
            $bestIdx = null;
            $bestDist = PHP_INT_MAX;

            foreach ($remaining as $idx => $expected) {
                $dist = abs(Carbon::parse($current)->diffInDays(Carbon::parse($expected)));
                if ($dist < $bestDist) {
                    $bestDist = $dist;
                    $bestIdx = $idx;
                }
            }

            $target = null;
            if ($bestIdx !== null) {
                $target = $remaining[$bestIdx];
                unset($remaining[$bestIdx]);
                $remaining = array_values($remaining);
            }

            $pairs[] = [$checklist, $target];
        }

        return $pairs;
    }

    private function shiftInoperativeInspectionYears(
        int $fromYear,
        int $toYear,
        bool $dryRun,
        bool $reattachPackages,
        int $sentBy,
    ): int {
        if ($fromYear === $toYear) {
            $this->error('El año origen y destino son iguales.');

            return self::FAILURE;
        }

        $normalizedPlates = array_map(
            static fn (string $plate): string => strtoupper(trim($plate)),
            self::INOPERATIVE_PLATES,
        );

        $checklists = UnitChecklist::query()
            ->where(function ($query) use ($normalizedPlates): void {
                foreach ($normalizedPlates as $plate) {
                    $query->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                }
            })
            ->whereYear('first_inspected_on', $fromYear)
            ->orderBy('id')
            ->get();

        if ($checklists->isEmpty()) {
            $this->warn("No hay inspecciones inoperativo con año {$fromYear}.");

            return self::SUCCESS;
        }

        $rows = [];
        $movedIds = [];

        foreach ($checklists as $checklist) {
            $current = $checklist->first_inspected_on?->format('Y-m-d') ?? '—';
            $target = $this->shiftDateToYear($current, $toYear);
            $plate = $checklist->plate_number ?? '—';

            $duplicate = UnitChecklist::query()
                ->whereKeyNot($checklist->id)
                ->whereDate('first_inspected_on', $target)
                ->where(function ($query) use ($checklist, $plate): void {
                    $query->where('unit_id', $checklist->unit_id)
                        ->orWhereRaw('upper(trim(plate_number)) = ?', [mb_strtoupper(trim($plate))]);
                })
                ->value('id');

            if ($duplicate !== null) {
                $rows[] = [$plate, $current, $target, 'conflicto', "id {$checklist->id}, ya existe {$duplicate}"];
                continue;
            }

            if ($current === $target) {
                $rows[] = [$plate, $current, $target, 'sin cambio', "id {$checklist->id}"];
                $movedIds[] = (string) $checklist->id;
                continue;
            }

            if (! $dryRun) {
                $this->moveChecklistDate($checklist, $target);
            }

            $rows[] = [
                $plate,
                $current,
                $target,
                $dryRun ? 'movería' : 'movida',
                "id {$checklist->id}",
            ];
            $movedIds[] = (string) $checklist->id;
        }

        $this->table(['Placa', 'Fecha actual', 'Nueva fecha', 'Estado', 'Detalle'], $rows);

        if ($dryRun || ! $reattachPackages || $movedIds === []) {
            if ($dryRun && $reattachPackages && $movedIds !== []) {
                $this->info('Con --reattach-packages se reenviarían paquetes tras mover fechas.');
            }

            return self::SUCCESS;
        }

        $this->info('Reenviando paquetes a las fechas nuevas:');

        return $this->sendPackages(
            $movedIds,
            $sentBy,
            false,
            true,
            0,
            'VILLANUEVA',
            $this->resolveCoordinatorDonorBatchId('VILLANUEVA'),
        );
    }

    private function shiftDateToYear(string $date, int $toYear): string
    {
        $parsed = Carbon::parse($date)->year($toYear);

        while ($parsed->isWeekend()) {
            $parsed->subDay();
        }

        return $parsed->toDateString();
    }

    private function applyFirstInspectedTime(UnitChecklist $checklist, string $date, string $time): void
    {
        $time = substr($time, 0, 8);
        $lima = Carbon::parse("{$date} {$time}", config('app.timezone', 'America/Lima'));

        $checklist->update([
            'first_inspected_time' => Carbon::parse($time)->format('H:i:s'),
            'started_at' => $lima,
            'first_finished_at' => $checklist->first_finished_at !== null ? $lima : null,
        ]);

        UnitChecklistSignature::query()
            ->where('unit_checklist_id', $checklist->id)
            ->where('inspection_pass', 'first')
            ->whereIn('slot', ['driver', 'sst'])
            ->update(['signed_at' => $lima]);
    }

    private function moveChecklistDate(UnitChecklist $checklist, string $date, ?string $timeOverride = null): void
    {
        $time = $timeOverride !== null
            ? substr($timeOverride, 0, 8)
            : substr((string) ($checklist->first_inspected_time ?: '09:30:00'), 0, 8);

        $lima = Carbon::parse("{$date} {$time}", 'America/Lima');
        $oldBatchId = $checklist->inspection_batch_id;

        $payload = [
            'first_inspected_on' => $date,
            'started_at' => $lima,
            'first_finished_at' => $checklist->first_finished_at ? $lima : null,
            'inspection_batch_id' => null,
        ];

        if ($timeOverride !== null) {
            $payload['first_inspected_time'] = Carbon::parse($time)->format('H:i:s');
        }

        $checklist->update($payload);

        UnitChecklistSignature::query()
            ->where('unit_checklist_id', $checklist->id)
            ->whereNotNull('signed_at')
            ->update(['signed_at' => $lima]);

        if ($oldBatchId) {
            $remaining = UnitChecklist::query()->where('inspection_batch_id', $oldBatchId)->count();

            if ($remaining === 0) {
                InspectionBatch::query()->whereKey($oldBatchId)->delete();
            }
        }
    }

    /**
     * Dos días hábiles calendario después del fin; si cae fin de semana, el lunes siguiente.
     */
    private static function inspectionOnAfterInoperativeEnd(string $endDate): string
    {
        $date = Carbon::parse($endDate)->addDays(2);

        while ($date->isWeekend()) {
            $date->addDay();
        }

        return $date->toDateString();
    }

    /**
     * Dos días antes del inicio; si cae fin de semana, el viernes anterior (o día hábil previo).
     */
    private static function inspectionBeforeInoperativeStart(string $startDate): string
    {
        $date = Carbon::parse($startDate)->subDays(2);

        while ($date->isWeekend()) {
            $date->subDay();
        }

        return $date->toDateString();
    }

    private function createBeforeStartPlates(
        int $inspectorId,
        bool $dryRun,
        int $sentBy,
        bool $sendAfterCreate,
    ): int {
        if ($inspectorId > 0 && ! User::query()->whereKey($inspectorId)->exists()) {
            $this->error("No existe el usuario inspector id={$inspectorId}.");

            return self::FAILURE;
        }

        $onlyPlates = $this->parsePlatesOption();
        $jobs = $this->inoperativeStartOnlyJobs($onlyPlates);

        if ($jobs === []) {
            $hint = $onlyPlates !== null
                ? ' Placas pedidas: '.implode(', ', $onlyPlates).'.'
                : '';
            $this->error('Ninguna fila «sigue inoperativa» coincide.'.$hint);

            return self::FAILURE;
        }

        $previewRows = [];

        foreach ($jobs as $job) {
            $startRow = collect(self::INOPERATIVE_START_ONLY)->first(
                fn (array $row) => $row['plate'] === $job['plate']
                    && self::inspectionBeforeInoperativeStart($row['start']) === $job['on'],
            );
            $start = $startRow['start'] ?? '—';
            $previewRows[] = [$job['plate'], $start, $job['on']];
        }

        $this->info('Inspección = inicio − 2 días (ajustada a lun–vie):');
        $this->table(['Placa', 'Inicio inoperativo', 'Fecha inspección'], $previewRows);

        if ($dryRun) {
            foreach ($jobs as $job) {
                $this->line("  · {$job['plate']} → {$job['on']}");
            }

            return self::SUCCESS;
        }

        $stalinSig = $this->resolveStalinSignature($inspectorId);
        $driverSig = UnitChecklistSignature::query()
            ->where('slot', 'driver')
            ->where('inspection_pass', 'first')
            ->whereNotNull('signature_path')
            ->latest('id')
            ->first();

        if ($driverSig === null || ! filled($driverSig->signature_path)) {
            $this->error('No hay firma de conductor guardada en el tenant.');

            return self::FAILURE;
        }

        $rows = [];
        $createdIds = [];

        DB::transaction(function () use ($jobs, $inspectorId, $stalinSig, $driverSig, &$rows, &$createdIds): void {
            foreach ($jobs as $job) {
                $result = $this->runJob($job, $inspectorId, $stalinSig, $driverSig);
                $rows[] = $result;
                if (($result[2] ?? '') === 'creada' && preg_match('/id (\d+)/', (string) ($result[3] ?? ''), $match)) {
                    $createdIds[] = $match[1];
                }
            }
        });

        $this->table(['Placa', 'Fecha', 'Resultado', 'Detalle'], $rows);

        if ($sendAfterCreate && $createdIds !== []) {
            $this->info('Enviando paquetes de las inspecciones creadas:');

            return $this->sendPackages(
                $createdIds,
                $sentBy,
                false,
                true,
                0,
                'VILLANUEVA',
                $this->resolveCoordinatorDonorBatchId('VILLANUEVA'),
            );
        }

        if ($createdIds !== []) {
            $this->line('IDs creados: '.implode(', ', $createdIds));
            $this->line('Paquete: --send-package-ids='.implode(',', $createdIds).' --fallback-coordinator-name=VILLANUEVA --sent-by='.$sentBy);
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>|null  $onlyPlates
     * @return list<array{plate: string, on: string}>
     */
    private function inoperativeStartOnlyJobs(?array $onlyPlates = null): array
    {
        $jobs = [];

        foreach (self::INOPERATIVE_START_ONLY as $row) {
            $plate = mb_strtoupper(trim($row['plate']));

            if ($onlyPlates !== null && ! in_array($plate, $onlyPlates, true)) {
                continue;
            }

            $jobs[] = [
                'plate' => $row['plate'],
                'on' => self::inspectionBeforeInoperativeStart($row['start']),
            ];
        }

        return $jobs;
    }

    /**
     * @return list<string>|null
     */
    private function parsePlatesOption(): ?array
    {
        $raw = trim((string) $this->option('plates'));

        if ($raw === '') {
            return null;
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (string $part): string => mb_strtoupper(trim($part)),
            explode(',', $raw),
        ))));
    }

    /**
     * @return list<array{plate: string, on: string}>
     */
    private function inoperativeJobs(): array
    {
        $jobs = [];

        foreach (self::INOPERATIVE_ENDS as $row) {
            $jobs[] = [
                'plate' => $row['plate'],
                'on' => self::inspectionOnAfterInoperativeEnd($row['end']),
            ];
        }

        return $jobs;
    }

    private function plateCompact(string $plate): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));
    }

    private function resolveUnitForPlate(string $plate, ?string &$sourceNote = null): ?Unit
    {
        $sourceNote = '';
        $plate = mb_strtoupper(trim($plate));
        $unit = $this->findUnit($plate);

        if ($unit !== null) {
            return $unit;
        }

        $clonePlate = mb_strtoupper(trim((string) $this->option('clone-unit-from-plate')));

        if ($clonePlate !== '') {
            $unit = $this->findUnit($clonePlate);

            if ($unit !== null) {
                $sourceNote = "unidad prestada de {$clonePlate}";

                return $unit;
            }
        }

        $unit = $this->findUnitFromChecklistHistory($plate);

        if ($unit !== null) {
            $sourceNote = 'unidad desde inspección previa de la placa';

            return $unit;
        }

        return null;
    }

    private function findUnit(string $plate): ?Unit
    {
        $plate = mb_strtoupper(trim($plate));
        $compact = $this->plateCompact($plate);

        $scoped = Unit::query()->where(function ($query) use ($plate, $compact): void {
            $query->whereRaw('upper(trim(plate_number)) = ?', [$plate])
                ->orWhereRaw("regexp_replace(upper(trim(plate_number)), '[^A-Z0-9]', '', 'g') = ?", [$compact])
                ->orWhereRaw('upper(trim(correlative)) = ?', [$plate])
                ->orWhereRaw("regexp_replace(upper(trim(correlative)), '[^A-Z0-9]', '', 'g') = ?", [$compact]);
        });

        return (clone $scoped)
            ->whereHas('period', fn ($query) => $query->where('status', 'active'))
            ->orderByDesc('id')
            ->first()
            ?? (clone $scoped)->orderByDesc('id')->first();
    }

    private function findUnitFromChecklistHistory(string $plate): ?Unit
    {
        $plate = mb_strtoupper(trim($plate));
        $compact = $this->plateCompact($plate);

        $unitId = UnitChecklist::query()
            ->whereNotNull('unit_id')
            ->where(function ($query) use ($plate, $compact): void {
                $query->whereRaw('upper(trim(plate_number)) = ?', [$plate])
                    ->orWhereRaw("regexp_replace(upper(trim(plate_number)), '[^A-Z0-9]', '', 'g') = ?", [$compact]);
            })
            ->orderByDesc('id')
            ->value('unit_id');

        if ($unitId === null) {
            return null;
        }

        return Unit::query()->find((int) $unitId);
    }

    private function coordinatorDonorBatchIdForBackfill(string $defaultCoordinatorName): ?int
    {
        $raw = trim((string) $this->option('copy-coordinator-signature-from-batch'));

        if ($raw !== '' && $raw !== 'latest' && ctype_digit($raw)) {
            $batch = InspectionBatch::query()->find((int) $raw);

            return ($batch !== null && filled($batch->signature_path)) ? (int) $raw : null;
        }

        $name = trim((string) $this->option('fallback-coordinator-name'));

        if ($name === '') {
            $name = $defaultCoordinatorName;
        }

        return $this->findCoordinatorSignedBatch($name);
    }

    private function resolveCoordinatorDonorBatchId(string $defaultCoordinatorName = ''): ?int
    {
        $useLatest = (bool) $this->option('sign-coordinator-from-latest-batch');
        $raw = trim((string) $this->option('copy-coordinator-signature-from-batch'));

        if (! $useLatest && $raw === '') {
            return null;
        }

        if ($raw !== '' && $raw !== 'latest' && ctype_digit($raw)) {
            $batch = InspectionBatch::query()->find((int) $raw);

            return ($batch !== null && filled($batch->signature_path)) ? (int) $raw : null;
        }

        $name = trim((string) $this->option('fallback-coordinator-name'));

        if ($name === '') {
            $name = $defaultCoordinatorName;
        }

        return $this->findCoordinatorSignedBatch($name);
    }

    private function findCoordinatorSignedBatch(string $coordinatorName): ?int
    {
        $query = InspectionBatch::query()
            ->where('status', InspectionBatch::STATUS_SIGNED)
            ->whereNotNull('signature_path');

        if ($coordinatorName !== '') {
            $query->whereHas('coordinator', fn ($q) => $q->where('name', 'ilike', '%'.$coordinatorName.'%'));
        }

        $batch = $query->latest('signed_at')->latest('id')->first();

        return $batch?->id;
    }

    private function applyDonorCoordinatorSignature(InspectionBatch $batch, InspectionBatch $donor): void
    {
        if (! filled($donor->signature_path)) {
            return;
        }

        $batch->update([
            'status' => InspectionBatch::STATUS_SIGNED,
            'signer_name' => $donor->signer_name,
            'signature_path' => $donor->signature_path,
            'signed_at' => $donor->signed_at ?? now(),
        ]);
    }

    private function existingOnDate(Unit $unit, string $plate, string $date): ?int
    {
        $row = UnitChecklist::query()
            ->whereDate('first_inspected_on', $date)
            ->where(function ($query) use ($unit, $plate): void {
                $query->where('unit_id', $unit->id)
                    ->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
            })
            ->value('id');

        return $row !== null ? (int) $row : null;
    }

    /**
     * @param  list<string>  $ids
     */
    /**
     * @param  list<string>  $ids
     */
    private function sendPackages(
        array $ids,
        int $sentBy,
        bool $dryRun,
        bool $detachFromSignedBatch,
        int $fallbackCoordinatorId,
        string $fallbackCoordinatorName,
        ?int $copyCoordinatorSignatureFromBatchId = null,
    ): int {
        if ($sentBy > 0 && ! User::query()->whereKey($sentBy)->exists()) {
            $this->error("No existe el usuario sent-by id={$sentBy}.");

            return self::FAILURE;
        }

        $senderId = $sentBy > 0 ? $sentBy : null;
        $rows = [];

        /** @var array<string, array{coordinator_id: int, date: string, coordinator_name: string, checklist_ids: list<int>}> $groups */
        $groups = [];

        foreach ($ids as $rawId) {
            $id = (int) $rawId;

            if ($id <= 0) {
                $rows[] = ['—', '—', '—', 'omitido', "id inválido «{$rawId}»"];
                continue;
            }

            $checklist = UnitChecklist::query()
                ->with(['unit.coordinatorUser', 'inspectionBatch.coordinator'])
                ->find($id);

            if ($checklist === null) {
                $rows[] = ['—', '—', '—', 'no existe', "id {$id}"];
                continue;
            }

            $plate = $checklist->plate_number ?? '—';
            $date = $checklist->first_inspected_on?->format('Y-m-d') ?? '—';

            if (! in_array($checklist->first_result, ['approved', 'rejected'], true)) {
                $rows[] = [$plate, $date, '—', 'sin cerrar 1ra', "id {$id}"];
                continue;
            }

            $detailPrefix = '';

            if ($checklist->inspectionBatch?->isSigned()) {
                if ($detachFromSignedBatch) {
                    $detailPrefix = 'desenganchado batch #'.$checklist->inspection_batch_id.'; ';
                    if (! $dryRun) {
                        $checklist->update(['inspection_batch_id' => null]);
                        $checklist->unsetRelation('inspectionBatch');
                    }
                } else {
                    $rows[] = [$plate, $date, $checklist->inspectionBatch->coordinator?->name ?? '—', 'ya firmado', "batch #{$checklist->inspection_batch_id}; usa --detach-from-signed-batch"];

                    continue;
                }
            }

            $coordinatorId = $this->ensureCoordinatorForSend(
                $checklist,
                $fallbackCoordinatorId,
                $fallbackCoordinatorName,
                $dryRun,
            );

            if ($coordinatorId === 0) {
                $rows[] = [$plate, $date, '—', 'sin coordinador', "id {$id}; usa --fallback-coordinator-name"];
                continue;
            }

            $coordinatorName = $checklist->unit?->coordinatorUser?->name
                ?? User::query()->whereKey($coordinatorId)->value('name')
                ?? "coord #{$coordinatorId}";

            $key = "{$coordinatorId}|{$date}";
            $groups[$key]['coordinator_id'] = $coordinatorId;
            $groups[$key]['date'] = $date;
            $groups[$key]['coordinator_name'] = (string) $coordinatorName;
            $groups[$key]['checklist_ids'][] = $id;

            $status = $dryRun ? 'enviaría' : 'listo';
            if ($detailPrefix !== '' && $dryRun) {
                $status = 'desengancharía y enviaría';
            }

            $rows[] = [$plate, $date, $coordinatorName, $status, $detailPrefix."id {$id}"];
        }

        if ($groups === []) {
            $this->table(['Placa', 'Fecha', 'Coordinador', 'Estado', 'Detalle'], $rows);
            $this->warn('Ninguna inspección lista para paquete. Cierra la 1ra (approve-ids) o revisa coordinador.');

            return self::FAILURE;
        }

        $donorBatch = $copyCoordinatorSignatureFromBatchId !== null
            ? InspectionBatch::query()->find($copyCoordinatorSignatureFromBatchId)
            : null;

        if ($dryRun) {
            $this->table(['Placa', 'Fecha', 'Coordinador', 'Estado', 'Detalle'], $rows);
            $this->info('Paquetes que se crearían / actualizarían:');

            foreach ($groups as $group) {
                $count = count($group['checklist_ids']);
                $this->line("  · {$group['date']} → {$group['coordinator_name']} ({$count} inspección/es)");
            }

            if ($donorBatch !== null && filled($donorBatch->signature_path)) {
                $this->line("  · Copiaría firma coordinador del paquete #{$donorBatch->id} ({$donorBatch->signer_name})");
            } elseif ($copyCoordinatorSignatureFromBatchId !== null) {
                $this->warn("Paquete donante #{$copyCoordinatorSignatureFromBatchId} sin firma o no existe.");
            }

            return self::SUCCESS;
        }

        $packages = 0;
        $attached = 0;
        $batches = [];

        $reopened = [];

        DB::transaction(function () use ($groups, $senderId, $detachFromSignedBatch, &$packages, &$attached, &$batches, &$reopened): void {
            foreach ($groups as $group) {
                $batch = InspectionBatch::query()
                    ->where('coordinator_id', $group['coordinator_id'])
                    ->whereDate('inspected_on', $group['date'])
                    ->lockForUpdate()
                    ->first();

                if ($batch?->isSigned()) {
                    if (! $detachFromSignedBatch) {
                        continue;
                    }

                    $batch->update([
                        'status' => InspectionBatch::STATUS_SENT,
                        'sent_by' => $senderId,
                        'sent_at' => now(),
                        'signer_name' => null,
                        'signature_path' => null,
                        'signed_at' => null,
                    ]);
                    $reopened[] = (int) $batch->id;
                } elseif ($batch === null) {
                    $batch = InspectionBatch::query()->create([
                        'coordinator_id' => $group['coordinator_id'],
                        'inspected_on' => $group['date'],
                        'status' => InspectionBatch::STATUS_SENT,
                        'sent_by' => $senderId,
                        'sent_at' => now(),
                    ]);
                } else {
                    $batch->update([
                        'status' => InspectionBatch::STATUS_SENT,
                        'sent_by' => $senderId,
                        'sent_at' => now(),
                    ]);
                }

                UnitChecklist::query()
                    ->whereIn('id', $group['checklist_ids'])
                    ->update(['inspection_batch_id' => $batch->id]);

                $packages++;
                $attached += count($group['checklist_ids']);
                $batches[] = $batch;
            }
        });

        if ($donorBatch !== null && $batches !== [] && filled($donorBatch->signature_path)) {
            $signedBatchIds = [];

            foreach ($batches as $batch) {
                $fresh = $batch->fresh();

                if ($fresh !== null) {
                    $this->applyDonorCoordinatorSignature($fresh, $donorBatch);
                    $signedBatchIds[] = (int) $fresh->id;
                }
            }

            if ($signedBatchIds !== []) {
                $this->info('Firma de coordinador copiada del paquete #'.$donorBatch->id.' → paquete(s) '.implode(', ', $signedBatchIds).' (firmado).');
            }
        } elseif ($copyCoordinatorSignatureFromBatchId !== null) {
            $this->warn("No se copió firma: paquete donante #{$copyCoordinatorSignatureFromBatchId} sin imagen o inexistente.");
        }

        $push = app(PushNotificationService::class);

        foreach ($batches as $batch) {
            $push->notifyInspectionBatch($batch->fresh(['coordinator']));
        }

        $this->table(['Placa', 'Fecha', 'Coordinador', 'Estado', 'Detalle'], $rows);
        $this->info("Paquetes enviados: {$packages}. Inspecciones en paquete: {$attached}.");

        if ($reopened !== []) {
            $ids = implode(', ', array_unique($reopened));
            $this->warn("Paquetes reabiertos (firma quitada, vuelven a «Por firmar»): {$ids}. El coordinador debe firmar de nuevo todo ese día.");
        }

        return self::SUCCESS;
    }

    private function resolveCoordinatorId(UnitChecklist $checklist): int
    {
        $coordinatorId = (int) ($checklist->unit?->coordinator_id ?? 0);

        if ($coordinatorId !== 0) {
            return $coordinatorId;
        }

        $inspectedOn = $checklist->first_inspected_on?->toDateString();

        if ($inspectedOn !== null) {
            $byDate = (int) UnitMovement::query()
                ->where('unit_id', $checklist->unit_id)
                ->whereNotNull('coordinator_id')
                ->whereDate('service_date', '<=', $inspectedOn)
                ->orderByDesc('service_date')
                ->value('coordinator_id');

            if ($byDate !== 0) {
                return $byDate;
            }
        }

        return (int) UnitMovement::query()
            ->where('unit_id', $checklist->unit_id)
            ->whereNotNull('coordinator_id')
            ->orderByDesc('service_date')
            ->value('coordinator_id');
    }

    private function ensureCoordinatorForSend(
        UnitChecklist $checklist,
        int $fallbackCoordinatorId,
        string $fallbackCoordinatorName,
        bool $dryRun,
    ): int {
        $coordinatorId = $this->resolveCoordinatorId($checklist);

        if ($coordinatorId !== 0) {
            return $coordinatorId;
        }

        if ($fallbackCoordinatorId <= 0 && $fallbackCoordinatorName !== '') {
            $fallbackCoordinatorId = (int) User::query()
                ->role('coordinador')
                ->where('name', 'ilike', '%'.$fallbackCoordinatorName.'%')
                ->value('id');
        }

        if ($fallbackCoordinatorId <= 0) {
            return 0;
        }

        $unit = $checklist->unit;

        if ($unit !== null && (int) $unit->coordinator_id !== $fallbackCoordinatorId) {
            if (! $dryRun) {
                $unit->update(['coordinator_id' => $fallbackCoordinatorId]);
                $unit->refresh();
                $checklist->setRelation('unit', $unit);
            }
        }

        return $fallbackCoordinatorId;
    }
}