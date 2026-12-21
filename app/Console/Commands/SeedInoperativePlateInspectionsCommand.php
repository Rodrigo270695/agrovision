<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitChecklist;
use App\Models\UnitChecklistAnswer;
use App\Models\UnitChecklistSignature;
use App\Models\User;
use App\Services\ParetoChecklistSync;
use App\Support\ChecklistTemplateResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SeedInoperativePlateInspectionsCommand extends Command
{
    protected $signature = 'agrovision:seed-inoperative-inspections
                            {--tenant=agrovisio : ID del tenant en central.tenants}
                            {--inspector-id=3 : Usuario inspector (created_by), ej. Stalin}
                            {--dry-run : Solo simula, no crea registros}';

    protected $description = 'Crea inspecciones en fechas de inoperativo (Excel) con firma SST de Stalin y firma de conductor reutilizada';

    /**
     * @var list<array{plate: string, on: string}>
     */
    private const JOBS = [
        ['plate' => 'T5M-156', 'on' => '2026-10-25'],
        ['plate' => 'T5K-362', 'on' => '2026-10-15'],
        ['plate' => 'T5M-120', 'on' => '2026-10-19'],
        ['plate' => 'T5M-111', 'on' => '2026-09-15'],
        ['plate' => 'T5M-111', 'on' => '2026-11-11'],
        ['plate' => 'T5M-359', 'on' => '2026-11-02'],
        ['plate' => 'T5K-099', 'on' => '2026-08-05'],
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

        return [$plate, $date, 'creada', 'id '.$checklist->id];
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
}