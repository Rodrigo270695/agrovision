<?php

namespace App\Console\Commands;

use App\Models\InspectionBatch;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitMovement;
use App\Models\UnitChecklist;
use App\Models\UnitChecklistAnswer;
use App\Models\UnitChecklistSignature;
use App\Models\User;
use App\Services\ParetoChecklistSync;
use App\Services\PushNotificationService;
use App\Support\ChecklistTemplateResolver;
use App\Support\ParetoCheckTypes;
use App\Support\ParetoPassThreshold;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
                            {--dry-run : Solo simula, no crea registros}';

    protected $description = 'Crea inspecciones en fechas de inoperativo (Excel) con firma SST de Stalin y firma de conductor reutilizada';

    /**
     * @var list<array{plate: string, on: string}>
     */
    private const JOBS = [
        ['plate' => 'T5M-156', 'on' => '2026-10-29'],
        ['plate' => 'T5K-362', 'on' => '2026-11-14'],
        ['plate' => 'T5M-120', 'on' => '2026-10-24'],
        ['plate' => 'T5M-111', 'on' => '2026-10-18'],
        ['plate' => 'T5M-111', 'on' => '2026-11-14'],
        ['plate' => 'T5M-359', 'on' => '2026-11-05'],
        ['plate' => 'T5K-099', 'on' => '2026-08-18'],
    ];

    /**
     * Fecha de fin del Excel + 2 días. IDs creados en prod.
     *
     * @var array<int, array{plate: string, from: string, to: string}>
     */
    private const RESCHEDULE = [
        1412 => ['plate' => 'T5M-156', 'from' => '2026-10-25', 'to' => '2026-10-29'],
        1413 => ['plate' => 'T5K-362', 'from' => '2026-10-15', 'to' => '2026-11-14'],
        1414 => ['plate' => 'T5M-120', 'from' => '2026-10-19', 'to' => '2026-10-24'],
        1415 => ['plate' => 'T5M-111', 'from' => '2026-09-15', 'to' => '2026-10-18'],
        1416 => ['plate' => 'T5M-111', 'from' => '2026-11-11', 'to' => '2026-11-14'],
        1417 => ['plate' => 'T5M-359', 'from' => '2026-11-02', 'to' => '2026-11-05'],
        1418 => ['plate' => 'T5K-099', 'from' => '2026-08-05', 'to' => '2026-08-18'],
    ];

    /** Inspecciones creadas en prod (dic 2026) para atajo de paquetes. */
    private const DEFAULT_PACKAGE_IDS = [1412, 1413, 1414, 1415, 1416, 1417, 1418];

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

        if ($this->option('reschedule-after-end')) {
            return $this->rescheduleAfterEnd($dryRun, (int) $this->option('sent-by'));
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
            foreach (self::JOBS as $job) {
                $rows[] = $this->previewJob($job, $inspectorId);
            }
            $this->table(['Placa', 'Fecha', 'Resultado', 'Detalle'], $rows);

            return self::SUCCESS;
        }

        DB::transaction(function () use ($inspectorId, $stalinSig, $driverSig, &$rows): void {
            foreach (self::JOBS as $job) {
                $rows[] = $this->runJob($job, $inspectorId, $stalinSig, $driverSig);
            }
        });

        $this->table(['Placa', 'Fecha', 'Resultado', 'Detalle'], $rows);

        $created = collect($rows)->filter(fn (array $row) => ($row[2] ?? '') === 'creada')->count();
        $this->info("Listo. Creadas: {$created} / ".count(self::JOBS));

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
        $unit = $this->findUnit($plate);

        if ($unit === null) {
            return [$plate, $date, 'sin unidad', '—'];
        }

        if ($this->existingOnDate($unit, $plate, $date) !== null) {
            return [$plate, $date, 'ya existe', 'id '.$this->existingOnDate($unit, $plate, $date)];
        }

        $template = ChecklistTemplateResolver::forVehicleName($unit->vehicle_type);

        if ($template === null) {
            return [$plate, $date, 'sin plantilla', (string) $unit->vehicle_type];
        }

        return [$plate, $date, 'crearía', "unit #{$unit->id}, inspector #{$inspectorId}"];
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
        $unit = $this->findUnit($plate);

        if ($unit === null) {
            return [$plate, $date, 'sin unidad', '—'];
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
            'plate_number' => $unit->plate_number ?: $unit->correlative,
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

        $percent = $this->approveFirstPass($checklist->fresh(['answers.item']), $lima);

        return [$plate, $date, 'creada', "id {$checklist->id}, aprobada {$percent}%"];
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

        foreach (self::RESCHEDULE as $id => $plan) {
            $checklist = UnitChecklist::query()->find($id);

            if ($checklist === null) {
                $rows[] = [$plan['plate'], $plan['to'], 'no existe', "id {$id}"];
                continue;
            }

            $plate = mb_strtoupper(trim((string) $checklist->plate_number));
            $current = $checklist->first_inspected_on?->format('Y-m-d') ?? '—';

            if ($plate !== $plan['plate']) {
                $rows[] = [$plate, $current, 'placa distinta', "id {$id}, esperaba {$plan['plate']}"];
                continue;
            }

            $duplicate = UnitChecklist::query()
                ->whereKeyNot($id)
                ->whereDate('first_inspected_on', $plan['to'])
                ->where(function ($query) use ($checklist, $plate): void {
                    $query->where('unit_id', $checklist->unit_id)
                        ->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                })
                ->value('id');

            if ($duplicate !== null) {
                $rows[] = [$plate, $plan['to'], 'conflicto', "ya existe id {$duplicate}"];
                continue;
            }

            if ($current === $plan['to']) {
                $rows[] = [$plate, $plan['to'], 'ya en fecha', "id {$id}"];
                $movedIds[] = (string) $id;
                continue;
            }

            if (! $dryRun) {
                $this->moveChecklistDate($checklist, $plan['to']);
            }

            $rows[] = [$plate, $plan['to'], $dryRun ? 'movería' : 'movida', "id {$id}: {$current} → {$plan['to']}"];
            $movedIds[] = (string) $id;
        }

        $this->table(['Placa', 'Nueva fecha', 'Estado', 'Detalle'], $rows);

        if ($movedIds === []) {
            $this->warn('No hay inspecciones para reprogramar.');

            return self::FAILURE;
        }

        if ($dryRun) {
            $this->info('Paquetes que se reenviarían (fecha nueva):');
            foreach (self::RESCHEDULE as $id => $plan) {
                if (in_array((string) $id, $movedIds, true)) {
                    $this->line("  · {$plan['plate']} → {$plan['to']} (id {$id})");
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

    private function moveChecklistDate(UnitChecklist $checklist, string $date): void
    {
        $time = substr((string) ($checklist->first_inspected_time ?: '09:30:00'), 0, 8);
        $lima = Carbon::parse("{$date} {$time}", 'America/Lima');
        $oldBatchId = $checklist->inspection_batch_id;

        $checklist->update([
            'first_inspected_on' => $date,
            'started_at' => $lima,
            'first_finished_at' => $checklist->first_finished_at ? $lima : null,
            'inspection_batch_id' => null,
        ]);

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

    private function findUnit(string $plate): ?Unit
    {
        return Unit::query()
            ->whereRaw('upper(trim(plate_number)) = ?', [$plate])
            ->whereHas('period', fn ($query) => $query->where('status', 'active'))
            ->first()
            ?? Unit::query()
                ->whereRaw('upper(trim(plate_number)) = ?', [$plate])
                ->orderByDesc('id')
                ->first();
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

        if ($dryRun) {
            $this->table(['Placa', 'Fecha', 'Coordinador', 'Estado', 'Detalle'], $rows);
            $this->info('Paquetes que se crearían / actualizarían:');

            foreach ($groups as $group) {
                $count = count($group['checklist_ids']);
                $this->line("  · {$group['date']} → {$group['coordinator_name']} ({$count} inspección/es)");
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