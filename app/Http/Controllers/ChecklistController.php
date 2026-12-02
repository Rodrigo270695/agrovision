<?php

namespace App\Http\Controllers;

use App\Exceptions\InspectionExportTooLargeException;
use App\Http\Controllers\Concerns\HandlesSpreadsheetExport;
use App\Http\Requests\StoreUnitChecklistRequest;
use App\Http\Requests\UpdateUnitChecklistRequest;
use App\Models\ChecklistItem;
use App\Models\ChecklistTemplate;
use App\Models\InspectionBatch;
use App\Models\InspectionEditRequest;
use App\Models\Period;
use App\Models\Unit;
use App\Models\ObservationRemediation;
use App\Models\UnitChecklist;
use App\Models\UnitChecklistTransfer;
use App\Models\User;
use App\Models\VehicleType;
use App\Models\UnitChecklistAnswer;
use App\Models\UnitChecklistPhoto;
use App\Models\UnitChecklistSignature;
use App\Models\UnitMovement;
use App\Services\ParetoChecklistSync;
use App\Support\ActivityLogger;
use App\Support\DriverBiometrics;
use App\Support\ImageShrinker;
use App\Support\IndexedRedirect;
use App\Support\InspectionDatabaseExporter;
use App\Support\InspectionExportLimits;
use App\Support\InspectionPlace;
use App\Support\ObservationRemediationSupport;
use App\Support\ParetoCheckTypes;
use App\Support\ChecklistTemplateResolver;
use App\Support\ParetoPassThreshold;
use App\Support\ParetoPieChart;
use App\Support\PdfLogo;
use App\Support\PermissionCatalog;
use App\Support\SignatureImage;
use App\Support\SystemRoles;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ChecklistController extends Controller
{
    use HandlesSpreadsheetExport;

    public function index(Request $request): InertiaResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'template_type' => ['nullable', 'string', 'max:50', Rule::exists('checklist_templates', 'type')],
            'status' => ['nullable', Rule::in(['draft', 'completed', 'pending'])],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'inspector_id' => ['nullable', 'integer'],
            'sort' => ['nullable', Rule::in(['plate_number', 'created_at', 'first_inspected_on', 'status', 'first_result'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'per_page' => ['nullable', Rule::in([5, 10, 25, 50])],
            'batch_id' => ['nullable', 'integer'],
        ]);

        PermissionCatalog::syncToDatabase();
        $this->attachLooseChecklists();

        $search = trim((string) ($validated['search'] ?? ''));
        $templateType = $validated['template_type'] ?? null;
        $status = $validated['status'] ?? null;
        $inspectorId = isset($validated['inspector_id']) ? (int) $validated['inspector_id'] : null;
        [$dateFrom, $dateTo] = $this->inspectionDateRange($validated);

        if ($dateFrom === null && $dateTo === null) {
            $today = now()->timezone(config('app.timezone'))->toDateString();
            $dateFrom = $today;
            $dateTo = $today;
        }

        $sort = $validated['sort'] ?? 'first_inspected_on';
        $direction = $validated['direction'] ?? 'desc';
        $perPage = (int) ($validated['per_page'] ?? 10);

        PermissionCatalog::syncToDatabase();

        $query = UnitChecklist::query()
            ->with([
                'template:id,type,code,name',
                'period:id,name,date,status',
                'creator:id,name',
                'unit:id,correlative,plate_number,driver_name,driver_dni,period_id,coordinator_id,sede,garita',
                'answers:id,unit_checklist_id,checklist_item_id,first_value,second_value,observations',
                'answers.item:id,parent_id,item_number,label,sort_order,weight',
                'answers.item.parent:id,label',
                'observationRemediations.events:id,observation_remediation_id,event,payload',
            ])
            ->whereHas('period', fn ($q) => $q->where('status', 'active'));

        if (SystemRoles::currentIsScopedCoordinator()) {
            $query->whereHas('unit', fn ($q) => $q->where('coordinator_id', Auth::id()));
        }

        if ($search !== '') {
            $query->where(function ($builder) use ($search) {
                $builder
                    ->where('plate_number', 'ilike', "%{$search}%")
                    ->orWhere('driver_name', 'ilike', "%{$search}%")
                    ->orWhere('provider', 'ilike', "%{$search}%");
            });
        }

        if ($templateType) {
            $query->whereHas('template', fn ($q) => $q->where('type', $templateType));
        }

        $this->applyChecklistStatusFilter($query, $status);

        if ($inspectorId) {
            $query->where('created_by', $inspectorId);
        }

        $this->applyInspectionDateRange($query, $dateFrom, $dateTo);

        if ($sort === 'first_inspected_on') {
            $directionSql = $direction === 'asc' ? 'asc' : 'desc';
            $query->orderByRaw("first_inspected_on {$directionSql} nulls last")
                ->orderByRaw("first_inspected_time {$directionSql} nulls last");
        } else {
            $query->orderBy($sort, $direction);
        }

        $query->orderByDesc('id');

        $checklists = $query->paginate($perPage)->withQueryString()
            ->through(function (UnitChecklist $checklist) {
                $place = InspectionPlace::labels(null, null, $checklist->unit);
                $checklist->setAttribute('sede', $place['sede']);
                $checklist->setAttribute('lugar', $place['lugar']);
                $checklist->setAttribute('driver_dni', $checklist->unit?->driver_dni);

                $hasAnswers = $checklist->answers->isNotEmpty();
                $first = ParetoPassThreshold::snapshot($checklist->answers, 'first_value');
                $second = ParetoPassThreshold::snapshot($checklist->answers, 'second_value');
                $checklist->setAttribute('first_pareto_percent', $hasAnswers ? $first['percent'] : null);
                $checklist->setAttribute('first_has_no', $hasAnswers ? $first['has_no'] : null);
                $checklist->setAttribute('second_pareto_percent', $hasAnswers ? $second['percent'] : null);
                $checklist->setAttribute('second_has_no', $hasAnswers ? $second['has_no'] : null);
                $checklist->setAttribute('rounds', max(1, (int) ($checklist->round_number ?? 1)));
                $checklist->setAttribute('items_yes', $checklist->answers->where('first_value', 'yes')->count());
                $checklist->setAttribute('observations', $checklist->answers
                    ->filter(fn ($answer) => $answer->first_value === 'no')
                    ->sortBy(fn ($answer) => sprintf(
                        '%05d-%s',
                        (int) ($answer->item?->sort_order ?? 0),
                        (string) ($answer->item?->item_number ?? ''),
                    ))
                    ->map(fn ($answer) => [
                        'id' => $answer->id,
                        'number' => $answer->item?->item_number,
                        'label' => $answer->item?->label ?: 'Ítem',
                        'group' => $answer->item?->parent?->label,
                        'note' => trim((string) ($answer->observations ?? '')) ?: null,
                    ])
                    ->values()
                    ->all());
                $checklist->setAttribute(
                    'round_history',
                    ObservationRemediationSupport::roundHistory($checklist),
                );
                $checklist->unsetRelation('answers');
                $checklist->unsetRelation('observationRemediations');

                return $checklist;
            });
        $this->attachEditRequestState($checklists);

        $activeUnitsQuery = Unit::query()
            ->with('period:id,name,status,date')
            ->orderBy('plate_number')
            ->orderBy('id');

        $statsQuery = UnitChecklist::query()
            ->whereHas('period', fn ($q) => $q->where('status', 'active'));

        if (SystemRoles::currentIsScopedCoordinator()) {
            $activeUnitsQuery->where('coordinator_id', Auth::id());
            $statsQuery->whereHas('unit', fn ($q) => $q->where('coordinator_id', Auth::id()));
        }

        $this->applyInspectionDateRange($statsQuery, $dateFrom, $dateTo);

        $templates = ChecklistTemplate::query()
            ->where('is_active', true)
            ->with(['items', 'signatureRoles'])
            ->orderBy('type')
            ->get();

        $paretoSync = app(ParetoChecklistSync::class);

        return Inertia::render('checklists/index', [
            'checklists' => $checklists,
            'filters' => [
                'search' => $search,
                'template_type' => $templateType,
                'status' => $status,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'inspector_id' => $inspectorId,
                'sort' => $sort,
                'direction' => $direction,
                'per_page' => $perPage,
            ],
            'templates' => $templates->map(fn (ChecklistTemplate $template) => [
                'id' => $template->id,
                'type' => $template->type,
                'code' => $template->code,
                'name' => $template->name,
                'label' => $template->displayLabel(),
            ])->values(),
            'activeUnits' => $activeUnitsQuery->get([
                'id',
                'period_id',
                'correlative',
                'plate_number',
                'driver_name',
                'provider',
                'category',
                'vehicle_type',
                'coordinator_id',
            ]),
            'vehicleTypes' => VehicleType::query()
                ->orderBy('sort')
                ->orderBy('name')
                ->get(['id', 'name', 'checklist_template_id']),
            'offlineCatalog' => $templates->map(function (ChecklistTemplate $template) use ($paretoSync) {
                $weightTotal = $paretoSync->activeWeightTotal($template->type);

                return [
                    'id' => $template->id,
                    'type' => $template->type,
                    'code' => $template->code,
                    'name' => $template->name,
                    'version' => $template->version,
                    'notes_hint' => $template->notes_hint,
                    'items' => ChecklistItem::sortForDisplay($template->items)
                        ->map(fn (ChecklistItem $item) => [
                            'id' => $item->id,
                            'parent_id' => $item->parent_id,
                            'item_number' => $item->item_number,
                            'label' => $item->label,
                            'sort_order' => $item->sort_order,
                            'has_expiry' => $item->resolvedCheckType() === ParetoCheckTypes::EXPIRY,
                            'check_type' => $item->resolvedCheckType(),
                            'weight' => $item->weight !== null ? (float) $item->weight : null,
                            'allows_photo' => (bool) $item->allows_photo,
                        ]),
                    'signatureRoles' => $template->signatureRoles
                        ->sortBy('sort_order')
                        ->values()
                        ->map(fn ($role) => [
                            'id' => $role->id,
                            'label' => $role->label,
                            'sort_order' => $role->sort_order,
                        ]),
                    'pareto' => [
                        'weight_total' => $weightTotal,
                        'weight_ok' => abs($weightTotal - 100) < 0.01,
                    ],
                ];
            })->values(),
            'stats' => [
                'total' => (clone $statsQuery)->count(),
                'draft' => (clone $statsQuery)->draftWithDecision()->count(),
                'pending' => (clone $statsQuery)->pendingListing()->count(),
                'completed' => (clone $statsQuery)->where('status', 'completed')->count(),
                'page' => $checklists->currentPage().'/'.max($checklists->lastPage(), 1),
                'on_screen' => $checklists->count(),
                ...$this->daysSinceLastInspectionMeta($statsQuery),
            ],
            'inspectors' => SystemRoles::inspectors()
                ->map(fn ($user) => [
                    'id' => $user->id,
                    'name' => $user->name,
                ])
                ->values(),
            'export_max_inspections' => InspectionExportLimits::MAX_ROWS,
        ]);
    }

    public function export(Request $request, InspectionDatabaseExporter $exporter): StreamedResponse|RedirectResponse|Response
    {
        return $this->runSpreadsheetExport($request, function () use ($request, $exporter) {
            $validated = $request->validate([
                'search' => ['nullable', 'string', 'max:255'],
                'template_type' => ['required', 'string', 'max:50', Rule::exists('checklist_templates', 'type')],
                'status' => ['nullable', Rule::in(['draft', 'completed', 'pending'])],
                'date_from' => ['nullable', 'date'],
                'date_to' => ['nullable', 'date'],
                'inspector_id' => ['nullable', 'integer'],
            ]);

            $search = trim((string) ($validated['search'] ?? ''));
            $templateType = $validated['template_type'];
            $status = $validated['status'] ?? null;
            $inspectorId = isset($validated['inspector_id']) ? (int) $validated['inspector_id'] : null;
            [$dateFrom, $dateTo] = $this->inspectionDateRange($validated);

            $query = UnitChecklist::query()
                ->with([
                    'template:id,type',
                    'period:id,name,status',
                    'creator:id,name',
                    'unit.coordinatorUser.place.site',
                    'unit.coordinatorUser.places.site',
                    'unit.documents',
                    'answers.item',
                ])
                ->whereHas('period', fn ($q) => $q->where('status', 'active'));

            if (SystemRoles::currentIsScopedCoordinator()) {
                $query->whereHas('unit', fn ($q) => $q->where('coordinator_id', Auth::id()));
            }

            if ($search !== '') {
                $query->where(function ($builder) use ($search) {
                    $builder
                        ->where('plate_number', 'ilike', "%{$search}%")
                        ->orWhere('driver_name', 'ilike', "%{$search}%")
                        ->orWhere('provider', 'ilike', "%{$search}%");
                });
            }

            if ($templateType) {
                $query->whereHas('template', fn ($q) => $q->where('type', $templateType));
            }

            $this->applyChecklistStatusFilter($query, $status);

            if ($inspectorId) {
                $query->where('created_by', $inspectorId);
            }

            $this->applyInspectionDateRange($query, $dateFrom, $dateTo);

            $count = (clone $query)->count();

            if ($count === 0) {
                throw new HttpException(
                    422,
                    'No hay inspecciones con esos filtros. Revisa plantilla, fechas o estado en el listado.',
                );
            }

            if ($count > InspectionExportLimits::MAX_ROWS) {
                throw InspectionExportTooLargeException::forInspections(
                    $count,
                    InspectionExportLimits::MAX_ROWS,
                );
            }

            $checklists = $query
                ->orderBy('first_inspected_on')
                ->orderBy('id')
                ->get();

            $filename = 'inspecciones-'.$templateType;

            if ($status) {
                $filename .= '-'.$status;
            }

            if ($dateFrom || $dateTo) {
                $filename .= '-'.($dateFrom ?: 'inicio').'_a_'.($dateTo ?: now()->toDateString());
            } else {
                $filename .= '-'.now()->format('Y-m-d_His');
            }

            return $exporter->download($checklists, $filename.'.xlsx');
        });
    }

    public function day(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date'],
        ]);

        $date = Carbon::parse($validated['date'])->toDateString();
        $groups = $this->dayGroups($date)->keyBy('id');
        $people = SystemRoles::coordinators();

        if (SystemRoles::currentIsScopedCoordinator()) {
            $people = $people->where('id', Auth::id())->values();
        }

        $coordinators = $people->map(function ($user) use ($groups) {
            $group = $groups->get($user->id);

            return [
                'id' => $user->id,
                'name' => $user->name,
                'plates' => is_array($group) ? $group['plates'] : [],
            ];
        })->values();

        $dates = UnitMovement::query()
            ->whereNotNull('unit_id')
            ->whereHas('period', fn ($builder) => $builder->where('status', 'active'))
            ->select('service_date')
            ->distinct()
            ->orderByDesc('service_date')
            ->limit(8)
            ->pluck('service_date')
            ->map(fn ($value) => Carbon::parse($value)->toDateString())
            ->values();

        return response()->json([
            'date' => $date,
            'coordinators' => $coordinators,
            'dates' => $dates,
        ]);
    }

    public function storeDay(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date'],
            'coordinator_id' => ['required', 'integer'],
            'unit_ids' => ['required', 'array', 'min:1'],
            'unit_ids.*' => ['integer'],
        ], [
            'date.required' => 'Elige la fecha de la inspección.',
            'coordinator_id.required' => 'Elige el coordinador.',
            'unit_ids.required' => 'Elige al menos una placa.',
            'unit_ids.min' => 'Elige al menos una placa.',
        ]);

        $date = Carbon::parse($validated['date'])->toDateString();
        $coordinatorId = (int) $validated['coordinator_id'];

        if (
            SystemRoles::currentIsScopedCoordinator()
            && $coordinatorId !== (int) Auth::id()
        ) {
            abort(403, 'Solo puedes crear inspecciones de tus unidades.');
        }

        $wanted = collect($validated['unit_ids'])->map(fn ($id) => (int) $id)->unique();
        $group = $this->dayGroups($date)->firstWhere('id', $coordinatorId);
        $plates = collect(is_array($group) ? $group['plates'] : [])
            ->filter(fn (array $plate) => $wanted->contains($plate['unit_id']) && $plate['status'] !== 'exists');

        if ($plates->isEmpty()) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'Esas placas ya tienen inspección en esa fecha.',
            ]);
        }

        $created = 0;
        $attached = 0;
        $batch = null;

        DB::transaction(function () use ($plates, $date, $coordinatorId, &$created, &$attached, &$batch): void {
            foreach ($plates as $plate) {
                $result = $this->ensureChecklistForPlate($plate, $date);

                if ($result === 'created') {
                    $created++;
                } else {
                    $attached++;
                }
            }

            $batch = InspectionBatch::query()->firstOrCreate(
                [
                    'coordinator_id' => $coordinatorId,
                    'inspected_on' => $date,
                ],
                [
                    'status' => InspectionBatch::STATUS_DRAFT,
                    'sent_by' => Auth::id(),
                ],
            );

            UnitChecklist::query()
                ->whereIn('unit_id', $plates->pluck('unit_id'))
                ->whereDate('first_inspected_on', $date)
                ->update(['inspection_batch_id' => $batch->id]);
        });

        $label = Carbon::parse($date)->format('d/m/Y');
        $message = "{$created} inspecciones nuevas del {$label}.";

        if ($attached > 0) {
            $message .= " {$attached} ya existían y quedaron en esa fecha.";
        }

        return redirect()
            ->route('checklists.index', ['batch_id' => $batch?->id])
            ->with('toast', [
                'type' => 'success',
                'message' => $message,
            ]);
    }

    public function store(StoreUnitChecklistRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $unit = Unit::query()->with('period')->findOrFail($data['unit_id']);
        $this->ensureCanAccessUnit($unit);

        $inspectedOn = Carbon::parse($data['inspected_on'])->toDateString();
        $existing = $this->inspectionForPlateOnDate($unit, $inspectedOn);

        if ($existing) {
            return $this->duplicateInspectionResponse($existing, $inspectedOn);
        }

        $resolved = ChecklistTemplateResolver::forVehicleName($unit->vehicle_type);

        if (! $resolved) {
            $label = trim((string) $unit->vehicle_type);

            return back()->with('toast', [
                'type' => 'error',
                'message' => $label === ''
                    ? 'Esta unidad no tiene tipo de vehículo. Asigna uno en Unidades y luego el checklist en Pareto.'
                    : "El tipo {$label} no tiene un checklist asignado. Configúralo en Pareto → Tipos de vehículo.",
            ]);
        }

        $undated = UnitChecklist::query()
            ->where('unit_id', $unit->id)
            ->where('template_id', $resolved->id)
            ->where('period_id', $unit->period_id)
            ->whereNull('first_inspected_on')
            ->first();

        if ($undated) {
            $undated->update(['first_inspected_on' => $inspectedOn]);

            return redirect()
                ->route('checklists.edit', $undated)
                ->with('toast', [
                    'type' => 'success',
                    'message' => 'Se abrió la inspección de esa placa.',
                ]);
        }

        try {
            $checklist = DB::transaction(function () use ($unit, $resolved, $inspectedOn) {
                $template = ChecklistTemplate::query()
                    ->with(['signatureRoles'])
                    ->findOrFail($resolved->id);

                $items = app(ParetoChecklistSync::class)
                    ->syncForInspection($template->type);

                $checklist = UnitChecklist::query()->create([
                    'unit_id' => $unit->id,
                    'period_id' => $unit->period_id,
                    'template_id' => $template->id,
                    'created_by' => Auth::id(),
                    'plate_number' => $unit->plate_number ?: $unit->correlative,
                    'driver_name' => $unit->driver_name,
                    'provider' => $unit->provider,
                    'transport_company' => $unit->provider,
                    'license_class' => $unit->category,
                    'vehicle_info' => $unit->vehicle_type,
                    'first_inspected_on' => $inspectedOn,
                    'status' => 'draft',
                    ...$this->startClock(),
                ]);

                foreach ($items as $item) {
                    UnitChecklistAnswer::query()->create([
                        'unit_checklist_id' => $checklist->id,
                        'checklist_item_id' => $item->id,
                    ]);
                }

                $this->ensurePassSignatures($checklist);

                return $checklist;
            });
        } catch (\RuntimeException $exception) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => $exception->getMessage(),
            ]);
        }

        return redirect()
            ->route('checklists.edit', $checklist)
            ->with('toast', [
                'type' => 'success',
                'message' => 'Checklist creado. Completa la inspección.',
            ]);
    }

    public function edit(Request $request, UnitChecklist $checklist): InertiaResponse|RedirectResponse
    {
        $checklist->load([
            'period:id,name,date,status',
            'unit:id,correlative,plate_number,driver_name,provider,category,period_id,coordinator_id',
            'template.signatureRoles',
            'answers.item',
            'signatures',
            'photos',
            'inspectionBatch:id,inspected_on,status,signer_name,signed_at',
        ]);

        $this->ensureCanAccessChecklist($checklist);

        if ($checklist->period?->status !== 'active') {
            return redirect()
                ->route('checklists.index')
                ->with('toast', [
                    'type' => 'error',
                    'message' => 'Este checklist pertenece a un periodo inactivo y no se puede editar.',
                ]);
        }

        $paretoMeta = [
            'weight_total' => 0.0,
            'weight_ok' => true,
        ];

        if ($checklist->template?->type) {
            $weightTotal = app(ParetoChecklistSync::class)
                ->activeWeightTotal($checklist->template->type);
            $paretoMeta = [
                'weight_total' => $weightTotal,
                'weight_ok' => abs($weightTotal - 100) < 0.01,
            ];
        }

        app(ParetoChecklistSync::class)->nestInspectionItems(
            $checklist->answers->pluck('item'),
            $checklist->template?->type,
        );

        $items = ChecklistItem::sortAnswers($checklist->answers)
            ->map(function (UnitChecklistAnswer $answer) {
                /** @var ChecklistItem $item */
                $item = $answer->item;
                $checkType = $item->resolvedCheckType();

                return [
                    'id' => $item->id,
                    'parent_id' => $item->parent_id,
                    'item_number' => $item->item_number,
                    'label' => $item->label,
                    'sort_order' => $item->sort_order,
                    'has_expiry' => $checkType === ParetoCheckTypes::EXPIRY,
                    'check_type' => $checkType,
                    'weight' => $item->weight !== null ? (float) $item->weight : null,
                    'allows_photo' => (bool) $item->allows_photo,
                    'first_value' => $answer->first_value,
                    'second_value' => $answer->second_value,
                    'observations' => $answer->observations,
                ];
            })
            ->values();

        $this->ensurePassSignatures($checklist);
        $checklist->load(['signatures', 'unit:id,driver_dni,driver_name']);
        $savedDriver = DriverBiometrics::find(
            $checklist->unit?->driver_dni,
            $checklist->driver_name ?: $checklist->unit?->driver_name,
        );

        $signatures = $checklist->signatures
            ->filter(fn (UnitChecklistSignature $signature) => in_array($signature->slot, ['driver', 'sst'], true))
            ->sortBy(fn (UnitChecklistSignature $signature) => sprintf(
                '%s-%02d',
                $signature->inspection_pass === 'second' ? '2' : '1',
                array_search($signature->slot, ['driver', 'sst'], true) ?: 0,
            ))
            ->values()
            ->map(fn (UnitChecklistSignature $signature) => [
                'signature_role_id' => $signature->id,
                'slot' => $signature->slot,
                'inspection_pass' => $signature->inspection_pass,
                'label' => $this->signatureSlotLabel((string) $signature->slot),
                'signer_name' => $signature->signer_name,
                'signature_url' => $signature->signatureUrl(),
                'fingerprint_url' => $signature->fingerprintUrl(),
                'saved_signature_url' => $signature->slot === 'driver' && ! $signature->signature_path
                    ? $savedDriver?->signatureUrl()
                    : null,
                'saved_fingerprint_url' => $signature->slot === 'driver' && ! $signature->fingerprint_path
                    ? $savedDriver?->fingerprintUrl()
                    : null,
                'signed_at' => $signature->signed_at
                    ?->timezone(config('app.timezone'))
                    ->format('d/m/Y H:i'),
            ]);

        $driverOptions = UnitMovement::query()
            ->where('unit_id', $checklist->unit_id)
            ->whereNotNull('driver_name')
            ->where('driver_name', '!=', '')
            ->orderBy('service_date')
            ->orderBy('driver_name')
            ->get(['service_date', 'driver_name'])
            ->unique(fn (UnitMovement $movement) => $movement->service_date->format('Y-m-d').'|'.mb_strtoupper($movement->driver_name))
            ->map(fn (UnitMovement $movement) => [
                'date' => $movement->service_date->format('Y-m-d'),
                'name' => $movement->driver_name,
            ])
            ->values();

        $unlockedPass = $this->unlockedPass($request, $checklist);

        if ($unlockedPass instanceof RedirectResponse) {
            return $unlockedPass;
        }

        $this->ensureInspectionClock($checklist);

        return Inertia::render('checklists/edit', [
            'checklist' => [
                'id' => $checklist->id,
                'status' => $checklist->status,
                'sealed_at' => optional($checklist->sealed_at)?->toIso8601String(),
                'is_sealed' => $checklist->isSealed(),
                'plate_number' => $checklist->plate_number,
                'driver_name' => $checklist->driver_name,
                'driver_options' => $driverOptions,
                'provider' => $checklist->provider,
                'location' => $checklist->location,
                'transport_company' => $checklist->transport_company,
                'vehicle_info' => $checklist->vehicle_info,
                'license_number' => $checklist->license_number,
                'license_class' => $checklist->license_class,
                'license_revalidation_on' => optional($checklist->license_revalidation_on)?->format('Y-m-d'),
                'first_inspected_on' => optional($checklist->first_inspected_on)?->format('Y-m-d'),
                'first_inspected_time' => $checklist->first_inspected_time
                    ? substr((string) $checklist->first_inspected_time, 0, 5)
                    : null,
                'second_inspected_on' => optional($checklist->second_inspected_on)?->format('Y-m-d'),
                'second_inspected_time' => $checklist->second_inspected_time
                    ? substr((string) $checklist->second_inspected_time, 0, 5)
                    : null,
                'first_result' => $checklist->first_result,
                'second_result' => $checklist->second_result,
                'additional_observations' => $checklist->additional_observations,
                'coordinator_status' => $checklist->coordinator_status,
                'sent_to_coordinator_at' => optional($checklist->sent_to_coordinator_at)?->toIso8601String(),
                'coordinator_action_plan' => $checklist->coordinator_action_plan,
                'can_send_to_coordinator' => $checklist->canSendToCoordinator(),
                'can_start_second' => $checklist->canStartSecondInspection(),
                'unlocked_pass' => $unlockedPass,
                'inspection_batch' => $checklist->inspectionBatch ? [
                    'id' => $checklist->inspectionBatch->id,
                    'inspected_on' => $checklist->inspectionBatch->inspected_on->format('Y-m-d'),
                    'status' => $checklist->inspectionBatch->status,
                    'signer_name' => $checklist->inspectionBatch->signer_name,
                    'signed_at' => optional($checklist->inspectionBatch->signed_at)?->toIso8601String(),
                ] : null,
                'period' => $checklist->period,
                'unit' => $checklist->unit,
                'template' => [
                    'id' => $checklist->template->id,
                    'type' => $checklist->template->type,
                    'code' => $checklist->template->code,
                    'name' => $checklist->template->name,
                    'version' => $checklist->template->version,
                    'notes_hint' => $checklist->template->notes_hint,
                ],
                'items' => $items,
                'pareto' => $paretoMeta,
                'signatures' => $signatures,
                'photos' => $checklist->photos->map(fn (UnitChecklistPhoto $photo) => [
                    'id' => $photo->id,
                    'inspection_pass' => $photo->inspection_pass,
                    'checklist_item_id' => $photo->checklist_item_id,
                    'url' => $photo->url(),
                    'captured_at' => optional($photo->captured_at)?->timezone(config('app.timezone'))->format('d/m/Y H:i:s'),
                    'latitude' => $photo->latitude,
                    'longitude' => $photo->longitude,
                    'accuracy' => $photo->accuracy,
                ])->values(),
            ],
        ]);
    }

    public function update(UpdateUnitChecklistRequest $request, UnitChecklist $checklist): RedirectResponse|JsonResponse
    {
        $checklist->loadMissing(['period', 'unit', 'signatures', 'template.signatureRoles']);
        $this->ensureCanAccessChecklist($checklist);
        $this->pinChecklistRedirect($request, $checklist);

        if ($checklist->period?->status !== 'active') {
            return $this->checklistToast(
                $request,
                $checklist,
                'error',
                'No se puede editar un checklist de un periodo inactivo.',
            );
        }

        if ($checklist->isSealed()) {
            return $this->checklistToast(
                $request,
                $checklist,
                'error',
                'Esta inspección ya está sellada y no se puede editar.',
            );
        }

        $data = $request->validated();
        $data['answers'] = $this->forceParentNo($data['answers'] ?? []);
        $shouldSeal = (bool) ($data['seal'] ?? false);
        $firstAlreadyDecided = $checklist->hasFirstInspectionDecision();
        $firstAlreadyApproved = $checklist->first_result === 'approved';
        $secondAlreadyDecided = in_array($checklist->second_result, ['approved', 'rejected'], true);
        $secondAlreadyApproved = $checklist->second_result === 'approved';
        $grant = null;

        try {
            $unlock = $this->resolvePassUnlock($checklist, $data['edit_pass'] ?? null);
            $unlockFirst = $unlock['unlock_first'];
            $unlockSecond = $unlock['unlock_second'];
            $grant = $unlock['grant'];

            $this->assertApprovalPayload(
                $checklist,
                $data,
                $firstAlreadyApproved && ! $unlockFirst,
                $secondAlreadyApproved && ! $unlockSecond,
            );

            DB::transaction(function () use ($checklist, $data, $shouldSeal, $firstAlreadyDecided, $secondAlreadyDecided, $unlockFirst, $unlockSecond): void {
                $incomingFirstResult = $data['first_result'] ?? null;
                $incomingSecondResult = $data['second_result'] ?? null;

                // 1ra bloqueada al aprobar o desaprobar, salvo autorización del superadmin.
                $lockFirst = $firstAlreadyDecided && ! $unlockFirst;
                $firstResult = $lockFirst ? $checklist->first_result : $incomingFirstResult;
                $secondAllowed = in_array($firstResult, ['approved', 'rejected'], true)
                    && ! $checklist->isSealed();
                $touchSecond = $unlockSecond || ($secondAllowed && ! $secondAlreadyDecided && ! $unlockFirst);
                $secondResult = $touchSecond
                    ? $incomingSecondResult
                    : $checklist->second_result;

                if (($incomingSecondResult ?? null) && ! $secondAllowed && ! $unlockSecond) {
                    throw new \RuntimeException(
                        'Cierra la 1ra inspección (aprobar o desaprobar) antes de la 2da.'
                    );
                }

                $incomingTime = $data['first_inspected_time'] ?? null;

                if (! $lockFirst) {
                    $blankTime = $incomingTime === null
                        || $incomingTime === ''
                        || str_starts_with((string) $incomingTime, '00:00');
                    $storedTime = (string) $checklist->first_inspected_time;
                    $storedBlank = $storedTime === '' || str_starts_with($storedTime, '00:00');

                    if ($blankTime) {
                        $incomingTime = $storedBlank
                            ? $this->limaNow()->format('H:i')
                            : substr($storedTime, 0, 5);
                    }
                }

                $firstClosed = in_array($firstResult, ['approved', 'rejected'], true);
                $secondClosed = in_array((string) $secondResult, ['approved', 'rejected'], true);
                $closingNow = ($firstClosed && $secondClosed && ! $checklist->finished_at) || ($shouldSeal && ! $checklist->finished_at)
                    ? $this->limaNow()
                    : null;

                $wasSealed = $checklist->sealed_at !== null;

                $checklist->update([
                    'location' => $data['location'] ?? null,
                    'transport_company' => $data['transport_company'] ?? null,
                    'vehicle_info' => $data['vehicle_info'] ?? null,
                    'license_number' => $data['license_number'] ?? null,
                    'license_class' => $data['license_class'] ?? null,
                    'license_revalidation_on' => $data['license_revalidation_on'] ?? null,
                    'driver_name' => $data['driver_name'] ?? null,
                    'first_inspected_on' => $lockFirst
                        ? $checklist->first_inspected_on
                        : ($data['first_inspected_on'] ?? null),
                    'first_inspected_time' => $lockFirst
                        ? $checklist->first_inspected_time
                        : $incomingTime,
                    'started_at' => $checklist->started_at ?? $checklist->created_at ?? $this->limaNow(),
                    'finished_at' => $closingNow ?? $checklist->finished_at,
                    'first_finished_at' => $firstClosed
                        ? ($checklist->first_finished_at ?? $this->limaNow())
                        : $checklist->first_finished_at,
                    'second_finished_at' => $secondClosed
                        ? ($checklist->second_finished_at ?? $this->limaNow())
                        : $checklist->second_finished_at,
                    'second_inspected_on' => $touchSecond
                        ? ($data['second_inspected_on'] ?? null)
                        : $checklist->second_inspected_on,
                    'second_inspected_time' => $touchSecond
                        ? ($data['second_inspected_time'] ?? null)
                        : $checklist->second_inspected_time,
                    'first_result' => $lockFirst ? $checklist->first_result : $firstResult,
                    'second_result' => $secondResult,
                    'additional_observations' => $data['additional_observations'] ?? null,
                    'status' => $shouldSeal ? 'completed' : ($data['status'] ?? $checklist->status),
                    'sealed_at' => $shouldSeal ? now() : $checklist->sealed_at,
                ]);

                if ($shouldSeal && ! $wasSealed) {
                    ActivityLogger::write([
                        'action' => 'sealed',
                        'module' => 'Inspecciones',
                        'record_type' => 'UnitChecklist',
                        'record_id' => $checklist->id,
                        'record_code' => $checklist->plate_number ?: '#'.$checklist->id,
                        'changes' => [[
                            'field' => 'sello',
                            'before' => 'abierta',
                            'after' => 'sellada',
                        ]],
                    ]);
                }

                foreach ($data['answers'] ?? [] as $answer) {
                    $payload = [];

                    if (! $lockFirst && array_key_exists('first_value', $answer)) {
                        $payload['first_value'] = $answer['first_value'] ?? null;
                        $payload['observations'] = $answer['observations'] ?? null;
                    }

                    if ($touchSecond && array_key_exists('second_value', $answer)) {
                        $payload['second_value'] = $answer['second_value'] ?? null;
                        $payload['observations'] = $answer['observations'] ?? null;
                    }

                    if ($payload === []) {
                        continue;
                    }

                    UnitChecklistAnswer::query()
                        ->where('unit_checklist_id', $checklist->id)
                        ->where('checklist_item_id', $answer['checklist_item_id'])
                        ->update($payload);
                }

                foreach ($data['signatures'] ?? [] as $signatureData) {
                    $signaturePass = $signatureData['inspection_pass'] ?? 'first';

                    if ($signaturePass === 'first' && $lockFirst) {
                        continue;
                    }

                    if ($signaturePass === 'second' && ! $touchSecond) {
                        continue;
                    }

                    $signatureQuery = UnitChecklistSignature::query()
                        ->where('unit_checklist_id', $checklist->id);

                    if (! empty($signatureData['slot'])) {
                        $signature = $signatureQuery
                            ->where('slot', $signatureData['slot'])
                            ->where('inspection_pass', $signatureData['inspection_pass'] ?? 'first')
                            ->first();
                    } else {
                        $signature = $signatureQuery
                            ->where('signature_role_id', $signatureData['signature_role_id'])
                            ->whereNull('slot')
                            ->first();
                    }

                    if (! $signature) {
                        continue;
                    }

                    $updates = [
                        'signer_name' => $signatureData['signer_name'] ?? null,
                    ];

                    if (! empty($signatureData['clear_signature'])) {
                        $signature->deleteSignatureFile();
                        $updates['signature_path'] = null;
                        $updates['signed_at'] = null;
                    } elseif (! empty($signatureData['signature_data_url'])) {
                        $signature->deleteSignatureFile();
                        $updates['signature_path'] = SignatureImage::storeFromDataUrl(
                            $signatureData['signature_data_url'],
                            "checklists/{$checklist->id}/signatures",
                        );
                        $updates['signed_at'] = now();
                    }

                    if (! empty($signatureData['clear_fingerprint'])) {
                        $signature->deleteFingerprintFile();
                        $updates['fingerprint_path'] = null;
                    } elseif (! empty($signatureData['fingerprint_data_url'])) {
                        $signature->deleteFingerprintFile();
                        $updates['fingerprint_path'] = SignatureImage::storeFromDataUrl(
                            $signatureData['fingerprint_data_url'],
                            "checklists/{$checklist->id}/fingerprints",
                        );
                    }

                    $signature->update($updates);

                    if (($signatureData['slot'] ?? '') === 'driver') {
                        $checklist->loadMissing('unit:id,driver_dni,driver_name');
                        $signer = trim((string) ($signatureData['signer_name'] ?? $checklist->driver_name));
                        $unitName = DriverBiometrics::normalize($checklist->unit?->driver_name);
                        $sameDriver = $unitName !== '' && $unitName === DriverBiometrics::normalize($signer);
                        $signaturePath = $updates['signature_path'] ?? $signature->signature_path;
                        $fingerprintPath = array_key_exists('fingerprint_path', $updates)
                            ? $updates['fingerprint_path']
                            : $signature->fingerprint_path;

                        DriverBiometrics::remember(
                            $sameDriver ? $checklist->unit?->driver_dni : null,
                            $signer !== '' ? $signer : $checklist->driver_name,
                            $signaturePath,
                            $fingerprintPath,
                        );
                    }
                }

                if ($shouldSeal) {
                    $checklist->refresh();

                    $sealSnap = ParetoPassThreshold::snapshot($checklist->answers, 'first_value');
                    $sealGrade = ParetoPassThreshold::grade($sealSnap['percent'], $sealSnap['has_no']);

                    if ($checklist->first_result !== 'approved' || $sealGrade !== 'approved') {
                        throw new \RuntimeException('Para sellar, la inspección tiene que estar aprobada al 100 %, sin observaciones.');
                    }
                }
            });
        } catch (\RuntimeException $exception) {
            return $this->checklistToast(
                $request,
                $checklist,
                'error',
                $exception->getMessage(),
            );
        }

        if ($grant) {
            $grant->update(['consumed_at' => now()]);
        }

        return $this->checklistToast(
            $request,
            $checklist,
            'success',
            $shouldSeal
                ? 'Inspección sellada correctamente. Ya no se puede editar.'
                : ($grant
                    ? 'Cambios guardados. Para volver a editar esa inspección hay que pedir otra autorización.'
                    : 'Checklist guardado correctamente.'),
        );
    }

    public function storePhoto(Request $request, UnitChecklist $checklist): JsonResponse|RedirectResponse
    {
        $checklist->loadMissing(['period', 'unit']);
        $this->ensureCanAccessChecklist($checklist);
        $this->pinChecklistRedirect($request, $checklist);

        if ($checklist->period?->status !== 'active') {
            return $this->checklistToast($request, $checklist, 'error', 'No se pueden subir fotos en un periodo inactivo.');
        }

        if ($checklist->isSealed()) {
            return $this->checklistToast($request, $checklist, 'error', 'Esta inspección está sellada. No se pueden agregar fotos.');
        }

        $validated = $request->validate([
            'inspection_pass' => ['required', Rule::in(['first', 'second'])],
            'photo' => ['required', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            'captured_at' => ['nullable', 'date'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
            'checklist_item_id' => ['nullable', 'integer'],
        ], [
            'photo.required' => 'Debes tomar o seleccionar una foto.',
            'photo.image' => 'El archivo debe ser una imagen.',
            'photo.max' => 'La foto no puede superar los 10 MB.',
            'inspection_pass.required' => 'Indica si es 1ra o 2da inspección.',
        ]);

        $file = $request->file('photo');
        $pass = $validated['inspection_pass'];
        $itemId = $this->evidenceItemId($request, $checklist);

        if ($itemId === false) {
            return $this->checklistToast($request, $checklist, 'error', 'Este ítem no admite foto de evidencia.');
        }

        if ($pass === 'second' && ! $checklist->canStartSecondInspection()) {
            return $this->checklistToast($request, $checklist, 'error', 'La 2da inspección se habilita cuando la 1ra está aprobada o desaprobada.');
        }

        if ($itemId !== null) {
            $previous = UnitChecklistPhoto::query()
                ->where('unit_checklist_id', $checklist->id)
                ->where('checklist_item_id', $itemId)
                ->where('inspection_pass', $pass)
                ->get();

            foreach ($previous as $old) {
                Storage::disk($old->disk)->delete($old->path);
                $old->delete();
            }
        }

        $directory = $itemId
            ? "checklists/{$checklist->id}/{$pass}/items/{$itemId}"
            : "checklists/{$checklist->id}/{$pass}";
        $raw = file_get_contents($file->getRealPath());
        $jpeg = is_string($raw) ? ImageShrinker::toJpeg($raw, 1280, 72) : null;
        unset($raw);

        if ($jpeg !== null) {
            $path = trim($directory, '/').'/'.uniqid('foto_', true).'.jpg';
            Storage::disk('public')->put($path, $jpeg);
            $mime = 'image/jpeg';
            $size = strlen($jpeg);
            unset($jpeg);
        } elseif ($file->getSize() > 1_500_000) {
            return $this->checklistToast($request, $checklist, 'error', 'La foto es muy pesada. Tómala de nuevo con la cámara.');
        } else {
            $path = $file->store($directory, 'public');
            $mime = $file->getMimeType() ?: 'image/jpeg';
            $size = (int) $file->getSize();
        }

        $photo = UnitChecklistPhoto::query()->create([
            'unit_checklist_id' => $checklist->id,
            'checklist_item_id' => $itemId,
            'inspection_pass' => $pass,
            'path' => $path,
            'disk' => 'public',
            'mime_type' => $mime,
            'size' => $size,
            'captured_at' => $validated['captured_at'] ?? now(),
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'accuracy' => $validated['accuracy'] ?? null,
            'uploaded_by' => Auth::id(),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Foto subida.',
                'photo' => [
                    'id' => $photo->id,
                    'checklist_item_id' => $photo->checklist_item_id,
                    'inspection_pass' => $photo->inspection_pass,
                    'url' => $photo->url(),
                ],
            ]);
        }

        return $this->checklistToast(
            $request,
            $checklist,
            'success',
            $pass === 'first'
                ? 'Foto de la 1ra inspección subida.'
                : 'Foto de la 2da inspección subida.',
        );
    }

    public function destroyPhoto(UnitChecklist $checklist, UnitChecklistPhoto $photo): JsonResponse|RedirectResponse
    {
        if ($photo->unit_checklist_id !== $checklist->id) {
            abort(404);
        }

        $checklist->loadMissing(['period', 'unit']);
        $this->ensureCanAccessChecklist($checklist);
        $this->pinChecklistRedirect(request(), $checklist);

        if ($checklist->period?->status !== 'active') {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'No se pueden eliminar fotos de un periodo inactivo.',
            ]);
        }

        if ($checklist->isSealed()) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'Esta inspección está sellada. No se pueden eliminar fotos.',
            ]);
        }

        Storage::disk($photo->disk)->delete($photo->path);
        $photo->delete();

        if (request()->expectsJson()) {
            return response()->json([
                'message' => 'Foto eliminada correctamente.',
            ]);
        }

        return back()->with('toast', [
            'type' => 'success',
            'message' => 'Foto eliminada correctamente.',
        ]);
    }

    /**
     * @return int|null|false null cuando no es evidencia, false si el ítem no está permitido
     */
    private function evidenceItemId(Request $request, UnitChecklist $checklist): int|null|false
    {
        if (! $request->filled('checklist_item_id')) {
            return null;
        }

        $item = ChecklistItem::query()->find($request->integer('checklist_item_id'));

        if (
            ! $item
            || (int) $item->template_id !== (int) $checklist->template_id
            || ! $item->allows_photo
        ) {
            return false;
        }

        return $item->id;
    }

    public function pdf(Request $request, UnitChecklist $checklist): Response|RedirectResponse
    {
        $checklist->loadMissing('unit');
        $this->ensureCanAccessChecklist($checklist);

        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        if (! $checklist->canPreviewConsolidatedPdf()) {
            return redirect()
                ->route('checklists.index')
                ->with('toast', [
                    'type' => 'error',
                    'message' => 'El PDF consolidado está disponible cuando la 1ra inspección está aprobada o desaprobada.',
                ]);
        }

        $checklist->load([
            'period:id,name,date,status',
            'template.signatureRoles',
            'answers.item.parent',
            'observationRemediations.events:id,observation_remediation_id,event,payload',
            'signatures',
            'photos',
            'inspectionBatch.coordinator:id,name',
            'creator:id,name',
        ]);

        $scored = 0.0;
        $catalog = 0.0;

        app(ParetoChecklistSync::class)->nestInspectionItems(
            $checklist->answers->pluck('item'),
            $checklist->template?->type,
        );

        $rows = ChecklistItem::sortAnswers($checklist->answers)
            ->map(function (UnitChecklistAnswer $answer) use (&$scored, &$catalog) {
                $item = $answer->item;
                $weight = (float) ($item->weight ?? 0);
                $catalog += $weight;

                if ($answer->first_value === 'yes') {
                    $scored += $weight;
                }

                return [
                    'checklist_item_id' => $item->id,
                    'item_number' => $item->item_number,
                    'label' => $item->label,
                    'is_child' => $item->parent_id !== null,
                    'first_value' => $answer->first_value,
                    'second_value' => $answer->second_value,
                    'observations' => $answer->observations,
                    'weight' => $weight,
                ];
            });

        $toDataUri = static function (?string $absolute): ?string {
            if (! $absolute || ! is_file($absolute)) {
                return null;
            }

            $binary = file_get_contents($absolute);

            if ($binary === false || $binary === '') {
                return null;
            }

            $jpeg = ImageShrinker::toJpeg($binary, 1200, 68);
            unset($binary);

            if ($jpeg === null) {
                return null;
            }

            return 'data:image/jpeg;base64,'.base64_encode($jpeg);
        };

        $this->ensurePassSignatures($checklist);
        $checklist->unsetRelation('signatures');
        $checklist->load('signatures');

        $signatures = $checklist->signatures
            ->filter(fn (UnitChecklistSignature $signature) => in_array($signature->slot, ['driver', 'sst'], true)
                && filled($signature->signature_path))
            ->sortBy(fn (UnitChecklistSignature $signature) => sprintf(
                '%02d-%02d',
                $this->signaturePassOrder((string) $signature->inspection_pass),
                array_search($signature->slot, ['driver', 'sst'], true) ?: 0,
            ))
            ->values()
            ->map(function (UnitChecklistSignature $signature) use ($toDataUri) {
                $image = $signature->signature_path
                    ? $toDataUri(Storage::disk('public')->path($signature->signature_path))
                    : null;
                $pass = $this->signaturePassLabel((string) $signature->inspection_pass);

                return [
                    'label' => $pass.' · '.$this->signatureSlotLabel((string) $signature->slot),
                    'signer_name' => $signature->signer_name,
                    'image_src' => $image,
                    'signed_at' => $signature->signed_at
                        ?->timezone(config('app.timezone'))
                        ->format('d/m/Y H:i'),
                ];
            });

        $evidenceByItem = [];
        $photos = collect();

        foreach ($checklist->photos as $photo) {
            $absolute = Storage::disk($photo->disk)->path($photo->path);
            $imageSrc = $toDataUri($absolute);

            if ($photo->checklist_item_id) {
                $pass = $photo->inspection_pass === 'second' ? 'second' : 'first';
                $evidenceByItem[$photo->checklist_item_id][$pass] = $imageSrc;

                continue;
            }

            $photos->push((object) [
                'inspection_pass' => $photo->inspection_pass,
                'captured_at' => $photo->captured_at,
                'latitude' => $photo->latitude,
                'longitude' => $photo->longitude,
                'image_src' => $imageSrc,
            ]);
        }

        $history = ObservationRemediationSupport::roundHistory($checklist);
        $roundDates = ObservationRemediationSupport::roundInspectionDates($checklist);
        $valuesByItem = [];
        foreach ($history as $round) {
            foreach ($round['items'] as $item) {
                $valuesByItem[$item['id']][] = $item['value'];
            }
        }

        $rows = $rows->map(function (array $row) use ($evidenceByItem, $valuesByItem, $history) {
            $evidence = $evidenceByItem[$row['checklist_item_id']] ?? [];
            $row['evidence_first'] = $evidence['first'] ?? null;
            $row['evidence_second'] = $evidence['second'] ?? null;
            $row['round_values'] = $valuesByItem[$row['checklist_item_id']]
                ?? array_fill(0, max(1, count($history)), $row['first_value']);

            return $row;
        });

        $roundSummaries = [];
        foreach ($history as $index => $round) {
            $roundScored = 0.0;
            $roundCatalog = 0.0;
            $roundHasNo = false;

            foreach ($rows as $row) {
                $weight = (float) ($row['weight'] ?? 0);
                $roundCatalog += $weight;
                $value = $row['round_values'][$index] ?? '';
                if ($value === 'yes') {
                    $roundScored += $weight;
                }
                if ($value === 'no') {
                    $roundHasNo = true;
                }
            }

            $roundPercent = $roundCatalog > 0 ? round(($roundScored / $roundCatalog) * 100, 2) : 0.0;
            $roundNumber = (int) $round['number'];
            $dateMeta = $roundDates[$roundNumber] ?? null;

            $roundSummaries[] = [
                'number' => $roundNumber,
                'label' => self::roundColumnLabel($roundNumber),
                'percent' => $roundPercent,
                'grade' => ParetoPassThreshold::grade($roundPercent, $roundHasNo),
                'inspected_on' => $dateMeta['on'] ?? null,
                'inspected_time' => $dateMeta['time'] ?? null,
            ];
        }

        $paretoChart = ParetoPieChart::build($scored, $catalog > 0 ? $catalog : 100);

        $coordinatorSignatureSrc = $checklist->coordinator_signature_path
            ? $toDataUri(Storage::disk('public')->path($checklist->coordinator_signature_path))
            : null;

        $batchReception = null;
        if ($checklist->inspectionBatch) {
            $batch = $checklist->inspectionBatch;
            $batchImage = $batch->isSigned() && $batch->signature_path
                ? $toDataUri(Storage::disk('public')->path($batch->signature_path))
                : null;

            $batchReception = [
                'coordinator_name' => $batch->coordinator?->name,
                'inspected_on' => $batch->inspected_on?->format('d/m/Y'),
                'sent_at' => $batch->sent_at
                    ?->timezone(config('app.timezone'))
                    ->format('d/m/Y H:i'),
                'status' => $batch->status,
                'is_signed' => $batch->isSigned(),
                'signer_name' => $batch->signer_name,
                'signed_at' => $batch->signed_at
                    ?->timezone(config('app.timezone'))
                    ->format('d/m/Y H:i'),
                'signature_src' => $batchImage,
            ];
        }

        $type = strtoupper((string) ($checklist->template->type ?? 'INS'));
        $plate = preg_replace('/[^A-Za-z0-9\-_]/', '', (string) $checklist->plate_number) ?: 'placa';
        $filename = "inspeccion-{$type}-{$plate}-{$checklist->id}.pdf";

        $pdf = Pdf::loadView('pdfs.checklist-report', [
            'checklist' => $checklist,
            'rows' => $rows,
            'signatures' => $signatures,
            'photos' => $photos,
            'logoSrc' => PdfLogo::dataUri(),
            'paretoChart' => $paretoChart,
            'coordinatorSignatureSrc' => $coordinatorSignatureSrc,
            'batchReception' => $batchReception,
            'roundSummaries' => $roundSummaries,
        ])->setPaper('a4', 'portrait');

        ActivityLogger::write([
            'action' => 'pdf',
            'module' => 'Inspecciones',
            'record_type' => 'UnitChecklist',
            'record_id' => $checklist->id,
            'record_code' => $checklist->plate_number ?: '#'.$checklist->id,
        ]);

        if ($request->boolean('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    public function destroy(Request $request, UnitChecklist $checklist): RedirectResponse
    {
        $checklist->loadMissing('unit');
        $this->ensureCanAccessChecklist($checklist);

        if ($checklist->isSealed()) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'No se puede eliminar una inspección sellada.',
            ]);
        }

        $checklist->load('photos');

        foreach ($checklist->photos as $photo) {
            Storage::disk($photo->disk)->delete($photo->path);
        }

        $checklist->delete();

        return IndexedRedirect::toIndex($request, 'checklists.index', [
            'type' => 'success',
            'message' => 'Checklist eliminado correctamente.',
        ]);
    }

    /**
     * Valida respuestas al aprobar 1ra/2da (completas, SÍ, observação en expiry).
     *
     * @param  array<string, mixed>  $data
     */
    private function assertApprovalPayload(
        UnitChecklist $checklist,
        array $data,
        bool $firstAlreadyApproved,
        bool $secondAlreadyApproved,
    ): void {
        $incomingFirst = $data['first_result'] ?? null;
        $incomingSecond = $data['second_result'] ?? null;
        $answers = collect($data['answers'] ?? []);

        $closingFirst = in_array($incomingFirst, ['approved', 'rejected'], true)
            && $checklist->first_result !== $incomingFirst;
        $closingSecond = in_array($incomingSecond, ['approved', 'rejected'], true)
            && $checklist->second_result !== $incomingSecond;

        if ($closingFirst) {
            $this->assertPassSignaturesReady($checklist, $data, 'first');
        }

        if ($incomingFirst === 'rejected' && $closingFirst) {
            $this->assertPassAnswersReady($checklist, $answers, 'first', false);
        }

        if ($incomingFirst === 'approved' && ! $firstAlreadyApproved) {
            $this->assertPassAnswersReady($checklist, $answers, 'first');
        }

        if ($closingSecond) {
            $firstReady = $checklist->hasFirstInspectionDecision()
                || in_array($incomingFirst, ['approved', 'rejected'], true);

            if (! $firstReady) {
                throw new \RuntimeException('Debes cerrar la 1ra inspección (aprobar o desaprobar) antes de la 2da.');
            }

            $this->assertPassSignaturesReady($checklist, $data, 'second');
        }

        if ($incomingSecond === 'approved' && ! $secondAlreadyApproved) {
            $firstReady = $checklist->hasFirstInspectionDecision()
                || in_array($incomingFirst, ['approved', 'rejected'], true);

            if (! $firstReady) {
                throw new \RuntimeException('Debes cerrar la 1ra inspección (aprobar o desaprobar) antes de la 2da.');
            }

            $this->assertPassAnswersReady($checklist, $answers, 'second');
        }
    }

    public function sendToCoordinator(Request $request, UnitChecklist $checklist): RedirectResponse
    {
        return back()->with('toast', [
            'type' => 'error',
            'message' => 'El coordinador recibe el paquete del día. Ciérralo en Inspecciones → Enviar paquete.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertPassSignaturesReady(UnitChecklist $checklist, array $data, string $pass): void
    {
        $passLabel = $pass === 'first' ? '1ra' : '2da';
        $incoming = collect($data['signatures'] ?? []);

        foreach (['driver' => 'conductor', 'sst' => 'inspector (V°B° SST)'] as $slot => $label) {
            $row = $incoming->first(
                fn (array $signature): bool => ($signature['slot'] ?? '') === $slot
                    && ($signature['inspection_pass'] ?? 'first') === $pass
            );
            $existing = $checklist->signatures->first(
                fn (UnitChecklistSignature $signature): bool => $signature->slot === $slot
                    && $signature->inspection_pass === $pass
            );

            $name = trim((string) (($row['signer_name'] ?? null) ?: ($existing?->signer_name ?? '')));
            $cleared = (bool) ($row['clear_signature'] ?? false);
            $hasImage = ! empty($row['signature_data_url'])
                || (filled($existing?->signature_path) && ! $cleared);

            if ($name === '' || ! $hasImage) {
                throw new \RuntimeException(
                    "Para cerrar la {$passLabel} inspección hacen falta el nombre y la firma del {$label}."
                );
            }
        }
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $answers
     */
    private function assertPassAnswersReady(
        UnitChecklist $checklist,
        $answers,
        string $pass,
        bool $requireThreshold = true,
    ): void {
        $valueKey = $pass === 'first' ? 'first_value' : 'second_value';
        $passLabel = $pass === 'first' ? 'inspección' : '2da inspección';

        $expectedIds = $checklist->answers()->pluck('checklist_item_id')->all();
        $byItem = $answers->keyBy('checklist_item_id');

        $items = ChecklistItem::query()
            ->whereIn('id', $expectedIds)
            ->get()
            ->keyBy('id');

        $scored = 0.0;
        $catalog = 0.0;

        foreach ($expectedIds as $itemId) {
            $answer = $byItem->get($itemId);
            $item = $items->get($itemId);
            $label = $item?->item_number
                ? "{$item->item_number}. {$item->label}"
                : "Ítem #{$itemId}";

            $value = $answer[$valueKey] ?? null;
            $weight = (float) ($item?->weight ?? 0);
            $catalog += $weight;

            if ($value === null || $value === '') {
                throw new \RuntimeException(
                    "Para cerrar la {$passLabel} debes marcar SÍ o NO en todos los ítems. Falta: {$label}."
                );
            }

            if ($value === 'yes') {
                $scored += $weight;
            }

            $checkType = $item?->resolvedCheckType() ?? ParetoCheckTypes::OBSERVATION;
            $observation = trim((string) ($answer['observations'] ?? ''));

            if ($checkType === ParetoCheckTypes::EXPIRY && $value === 'yes' && $observation === '') {
                throw new \RuntimeException(
                    "El ítem «{$label}» requiere vencimiento / observación antes de aprobar."
                );
            }
        }

        $total = $catalog > 0 ? $catalog : 100.0;
        $percent = $total > 0 ? round(($scored / $total) * 100, 2) : 0.0;

        if ($requireThreshold && ! ParetoPassThreshold::passes($percent)) {
            $min = ParetoPassThreshold::MIN_PERCENT;
            throw new \RuntimeException(
                "Para dejar la {$passLabel} aprobada el Pareto debe ser ≥ {$min}% (actual: {$percent}%)."
            );
        }
    }

    /**
     * Si un subítem está en NO, el ítem padre también queda en NO.
     *
     * @param  list<array<string, mixed>>  $answers
     * @return list<array<string, mixed>>
     */
    private function forceParentNo(array $answers): array
    {
        if ($answers === []) {
            return $answers;
        }

        $ids = collect($answers)->pluck('checklist_item_id')->filter()->map(fn ($id) => (int) $id)->all();
        $parents = ChecklistItem::query()->whereIn('id', $ids)->pluck('parent_id', 'id');
        $indexByItem = [];

        foreach ($answers as $index => $answer) {
            $indexByItem[(int) ($answer['checklist_item_id'] ?? 0)] = $index;
        }

        foreach (['first_value', 'second_value'] as $key) {
            $pending = [];

            foreach ($answers as $answer) {
                if (($answer[$key] ?? null) === 'no') {
                    $pending[] = (int) ($answer['checklist_item_id'] ?? 0);
                }
            }

            $guard = 0;

            while ($pending !== [] && $guard < 30) {
                $guard++;
                $itemId = array_shift($pending);
                $parentId = (int) ($parents[$itemId] ?? 0);

                if ($parentId === 0 || ! isset($indexByItem[$parentId])) {
                    continue;
                }

                $index = $indexByItem[$parentId];

                if (($answers[$index][$key] ?? null) === 'no') {
                    continue;
                }

                $answers[$index][$key] = 'no';
                $pending[] = $parentId;
            }
        }

        return $answers;
    }

    private function inspectionForPlateOnDate(Unit $unit, string $date): ?UnitChecklist
    {
        $plate = mb_strtoupper(trim((string) ($unit->plate_number ?: '')));

        return UnitChecklist::query()
            ->with('creator:id,name')
            ->whereDate('first_inspected_on', $date)
            ->where(function ($query) use ($unit, $plate): void {
                $query->where('unit_id', $unit->id);

                if ($plate !== '') {
                    $query->orWhereRaw('upper(trim(plate_number)) = ?', [$plate]);
                }
            })
            ->orderBy('id')
            ->first();
    }

    private function duplicateInspectionResponse(UnitChecklist $existing, string $date): RedirectResponse
    {
        $when = Carbon::parse($date)->format('d/m/Y');
        $plate = $existing->plate_number ?: 'esta placa';

        if ((int) $existing->created_by === (int) Auth::id()) {
            return redirect()
                ->route('checklists.edit', $existing)
                ->with('toast', [
                    'type' => 'success',
                    'message' => "La placa {$plate} ya tiene inspección el {$when}. Se abrió la tuya.",
                ]);
        }

        $inspector = $existing->creator?->name ?: 'otro inspector';

        return back()->with('toast', [
            'type' => 'error',
            'message' => "La placa {$plate} ya tiene una inspección el {$when}, registrada por {$inspector}.",
        ]);
    }

    /**
     * @return Collection<int, array{id: int, name: string, plates: list<array<string, mixed>>}>
     */
    private function dayGroups(string $date): Collection
    {
        $query = Unit::query()
            ->with('coordinatorUser:id,name')
            ->whereNotNull('coordinator_id')
            ->whereHas('period', fn ($builder) => $builder->where('status', 'active'));

        if (SystemRoles::currentIsScopedCoordinator()) {
            $query->where('coordinator_id', Auth::id());
        }

        $units = $query
            ->orderBy('plate_number')
            ->orderBy('id')
            ->get();

        $movements = UnitMovement::query()
            ->whereDate('service_date', $date)
            ->whereIn('unit_id', $units->pluck('id'))
            ->orderByDesc('id')
            ->get()
            ->unique('unit_id')
            ->keyBy('unit_id');

        $byCoordinator = [];

        foreach ($units as $unit) {
            $coordinatorId = (int) $unit->coordinator_id;

            if ($coordinatorId === 0) {
                continue;
            }

            if (! isset($byCoordinator[$coordinatorId])) {
                $byCoordinator[$coordinatorId] = [
                    'id' => $coordinatorId,
                    'name' => (string) ($unit->coordinatorUser?->name ?? 'Coordinador'),
                    'rows' => [],
                ];
            }

            $byCoordinator[$coordinatorId]['rows'][$unit->id] = $unit;
        }

        $existing = UnitChecklist::query()
            ->where(function ($query) use ($units, $date): void {
                $query->whereIn('unit_id', $units->pluck('id'))
                    ->orWhereDate('first_inspected_on', $date);
            })
            ->get(['id', 'unit_id', 'template_id', 'period_id', 'first_inspected_on', 'plate_number']);

        return collect($byCoordinator)
            ->sortBy('name')
            ->map(function (array $group) use ($existing, $movements, $date) {
                $plates = [];

                foreach ($group['rows'] as $unit) {
                    $movement = $movements->get($unit->id);
                    $template = ChecklistTemplateResolver::forVehicleName(
                        $movement?->vehicle_type ?: $unit->vehicle_type,
                    );

                    if (! $template) {
                        continue;
                    }

                    $type = $template->type;

                    $periodId = (int) $unit->period_id;
                    $plateKey = mb_strtoupper(trim((string) ($movement?->plate_number ?: $unit->plate_number ?: '')));
                    $sameDay = $existing->first(function (UnitChecklist $checklist) use ($unit, $template, $periodId, $date, $plateKey) {
                        $samePlate = $plateKey !== ''
                            && mb_strtoupper(trim((string) $checklist->plate_number)) === $plateKey;

                        return $checklist->first_inspected_on?->toDateString() === $date
                            && (
                                $samePlate
                                || (
                                    (int) $checklist->unit_id === (int) $unit->id
                                    && (int) $checklist->template_id === (int) $template->id
                                    && (int) $checklist->period_id === $periodId
                                )
                            );
                    });

                    $plates[] = [
                        'unit_id' => (int) $unit->id,
                        'period_id' => $periodId,
                        'plate' => (string) ($movement?->plate_number ?: $unit->plate_number ?: $unit->correlative),
                        'driver' => $movement?->driver_name ?: $unit->driver_name,
                        'provider' => $movement?->provider ?: $unit->provider,
                        'vehicle_type' => $movement?->vehicle_type ?: $unit->vehicle_type,
                        'category' => $movement?->category ?: $unit->category,
                        'template_type' => $type,
                        'template_id' => (int) $template->id,
                        'status' => $sameDay ? 'exists' : 'new',
                    ];
                }

                return [
                    'id' => $group['id'],
                    'name' => $group['name'],
                    'plates' => $plates,
                ];
            })
            ->filter(fn (array $group) => $group['plates'] !== [])
            ->values();
    }

    /**
     * @param  array<string, mixed>  $plate
     */
    private function ensureChecklistForPlate(array $plate, string $date): string
    {
        $plateKey = mb_strtoupper(trim((string) ($plate['plate'] ?? '')));
        $existing = UnitChecklist::query()
            ->whereDate('first_inspected_on', $date)
            ->where(function ($query) use ($plate, $plateKey): void {
                $query->where('unit_id', $plate['unit_id']);

                if ($plateKey !== '') {
                    $query->orWhereRaw('upper(trim(plate_number)) = ?', [$plateKey]);
                }
            })
            ->first();

        if ($existing) {
            return 'exists';
        }

        $undated = UnitChecklist::query()
            ->where('unit_id', $plate['unit_id'])
            ->where('template_id', $plate['template_id'])
            ->where('period_id', $plate['period_id'])
            ->whereNull('first_inspected_on')
            ->first();

        if ($undated) {
            $clock = $this->blankInspectionClock($undated);

            $undated->update([
                'first_inspected_on' => $date,
                'driver_name' => $undated->driver_name ?: $plate['driver'],
                'provider' => $undated->provider ?: $plate['provider'],
                'vehicle_info' => $undated->vehicle_info ?: $plate['vehicle_type'],
                ...$clock,
            ]);

            return 'attached';
        }

        $unit = Unit::query()->findOrFail($plate['unit_id']);
        $template = ChecklistTemplate::query()
            ->with('signatureRoles')
            ->findOrFail($plate['template_id']);
        $items = app(ParetoChecklistSync::class)->syncForInspection($template->type);

        $checklist = UnitChecklist::query()->create([
            'unit_id' => $unit->id,
            'period_id' => $plate['period_id'],
            'template_id' => $template->id,
            'created_by' => Auth::id(),
            'plate_number' => $plate['plate'],
            'driver_name' => $plate['driver'],
            'provider' => $plate['provider'],
            'transport_company' => $plate['provider'],
            'vehicle_info' => $plate['vehicle_type'],
            'license_class' => $plate['category'],
            'first_inspected_on' => $date,
            'status' => 'draft',
            ...$this->startClock(),
        ]);

        foreach ($items as $item) {
            UnitChecklistAnswer::query()->create([
                'unit_checklist_id' => $checklist->id,
                'checklist_item_id' => $item->id,
            ]);
        }

        $this->ensurePassSignatures($checklist);

        return 'created';
    }

    /**
     * @return array{started_at: \Carbon\CarbonInterface, first_inspected_time: string}
     */
    private function startClock(): array
    {
        $now = $this->limaNow();

        return [
            'started_at' => $now,
            'first_inspected_time' => $now->format('H:i:s'),
        ];
    }

    private function limaNow(): \Carbon\CarbonInterface
    {
        return now()->timezone('America/Lima');
    }

    /**
     * @return array<string, mixed>
     */
    private function blankInspectionClock(UnitChecklist $checklist): array
    {
        $updates = [];
        $time = (string) $checklist->first_inspected_time;

        if ($time === '' || str_starts_with($time, '00:00')) {
            $updates['first_inspected_time'] = $this->limaNow()->format('H:i:s');
        }

        if (! $checklist->started_at) {
            $updates['started_at'] = $checklist->created_at ?? $this->limaNow();
        }

        return $updates;
    }

    private function ensureInspectionClock(UnitChecklist $checklist): void
    {
        $updates = [];
        $source = ($checklist->created_at ?? $this->limaNow())->timezone('America/Lima');
        $time = (string) $checklist->first_inspected_time;

        if (! $checklist->started_at) {
            $updates['started_at'] = $source;
        }

        if (($time === '' || str_starts_with($time, '00:00')) && ! str_starts_with($source->format('H:i:s'), '00:00')) {
            $updates['first_inspected_time'] = $source->format('H:i:s');
        }

        if ($updates !== []) {
            $checklist->update($updates);
        }
    }

    /**
     * @return array<string, string>
     */
    private function signatureSlots(): array
    {
        return [
            'driver' => 'Firma del conductor',
            'sst' => 'V°B° SST',
        ];
    }

    private static function roundColumnLabel(int $number): string
    {
        return match ($number) {
            1 => '1ra',
            2 => '2da',
            3 => '3ra',
            4 => '4ta',
            default => 'Ronda '.$number,
        };
    }

    private function signaturePassOrder(string $pass): int
    {
        if ($pass === 'first') {
            return 1;
        }

        if ($pass === 'second') {
            return 2;
        }

        if (preg_match('/^r(\d+)$/', $pass, $matches) === 1) {
            return (int) $matches[1];
        }

        return 90;
    }

    private function signaturePassLabel(string $pass): string
    {
        $order = $this->signaturePassOrder($pass);

        return $order < 90 ? self::roundColumnLabel($order) : $pass;
    }

    private function signatureSlotLabel(string $slot): string
    {
        return $this->signatureSlots()[$slot] ?? $slot;
    }

    private function ensurePassSignatures(UnitChecklist $checklist): void
    {
        foreach (['first', 'second'] as $pass) {
            foreach (array_keys($this->signatureSlots()) as $slot) {
                UnitChecklistSignature::query()->firstOrCreate(
                    [
                        'unit_checklist_id' => $checklist->id,
                        'inspection_pass' => $pass,
                        'slot' => $slot,
                    ],
                    [
                        'signer_name' => $slot === 'driver' ? $checklist->driver_name : null,
                    ],
                );
            }
        }
    }

    private function attachLooseChecklists(): void
    {
        $loose = UnitChecklist::query()
            ->with('unit:id,coordinator_id')
            ->whereNull('inspection_batch_id')
            ->get();

        foreach ($loose as $checklist) {
            $coordinatorId = (int) ($checklist->unit?->coordinator_id ?? 0);

            if ($coordinatorId === 0) {
                $coordinatorId = (int) UnitMovement::query()
                    ->where('unit_id', $checklist->unit_id)
                    ->whereNotNull('coordinator_id')
                    ->orderByDesc('service_date')
                    ->value('coordinator_id');
            }

            if ($coordinatorId === 0) {
                continue;
            }

            $date = $checklist->first_inspected_on?->toDateString();

            if ($date === null) {
                $movementDate = UnitMovement::query()
                    ->where('unit_id', $checklist->unit_id)
                    ->orderByDesc('service_date')
                    ->value('service_date');
                $date = $movementDate
                    ? Carbon::parse($movementDate)->toDateString()
                    : $checklist->created_at?->toDateString();
            }

            if ($date === null) {
                continue;
            }

            $batch = InspectionBatch::query()->firstOrCreate(
                [
                    'coordinator_id' => $coordinatorId,
                    'inspected_on' => $date,
                ],
                [
                    'status' => InspectionBatch::STATUS_DRAFT,
                ],
            );

            $checklist->update(['inspection_batch_id' => $batch->id]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: ?string, 1: ?string}
     */
    private function inspectionDateRange(array $validated): array
    {
        $from = isset($validated['date_from']) ? (string) $validated['date_from'] : null;
        $to = isset($validated['date_to']) ? (string) $validated['date_to'] : null;

        if ($from === '') {
            $from = null;
        }

        if ($to === '') {
            $to = null;
        }

        if ($from !== null && $to !== null && $from > $to) {
            return [$to, $from];
        }

        return [$from, $to];
    }

    private function applyChecklistStatusFilter(mixed $query, ?string $status): void
    {
        if ($status === 'pending') {
            $query->pendingListing();

            return;
        }

        if ($status === 'draft') {
            $query->draftWithDecision();

            return;
        }

        if ($status) {
            $query->where('status', $status);
        }
    }

    private function applyInspectionDateRange(mixed $query, ?string $from, ?string $to): void
    {
        if ($from) {
            $query->whereDate('first_inspected_on', '>=', $from);
        }

        if ($to) {
            $query->whereDate('first_inspected_on', '<=', $to);
        }
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\App\Models\UnitChecklist>  $statsQuery
     * @return array{last_inspection_on: string|null, days_since_last_inspection: int|null}
     */
    private function daysSinceLastInspectionMeta(mixed $statsQuery): array
    {
        $lastOn = (clone $statsQuery)->max('first_inspected_on');

        if ($lastOn === null || $lastOn === '') {
            return [
                'last_inspection_on' => null,
                'days_since_last_inspection' => null,
            ];
        }

        $day = Carbon::parse($lastOn)->timezone(config('app.timezone'))->startOfDay();
        $today = now()->timezone(config('app.timezone'))->startOfDay();

        return [
            'last_inspection_on' => $day->toDateString(),
            'days_since_last_inspection' => max(0, (int) $day->diffInDays($today, false)),
        ];
    }

    private function pinChecklistRedirect(Request $request, UnitChecklist $checklist): void
    {
        $request->headers->set('referer', route('checklists.edit', $checklist));
    }

    private function checklistToast(Request $request, UnitChecklist $checklist, string $type, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(
                ['message' => $message],
                $type === 'success' ? 200 : 422,
            );
        }

        $this->pinChecklistRedirect($request, $checklist);

        return back()->with('toast', [
            'type' => $type,
            'message' => $message,
        ]);
    }

    public function transfer(Request $request, UnitChecklist $checklist): RedirectResponse
    {
        PermissionCatalog::syncToDatabase();

        $checklist->loadMissing(['unit', 'creator:id,name']);
        $this->ensureCanAccessChecklist($checklist);
        $this->ensureCanTransferChecklist($checklist);

        $validated = $request->validate([
            'to_user_id' => ['required', 'integer', 'exists:users,id'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $toUser = User::query()->findOrFail((int) $validated['to_user_id']);

        if (! $toUser->hasRole(SystemRoles::INSPECTOR)) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'El destino debe ser un inspector.',
            ]);
        }

        $fromUserId = $checklist->created_by ? (int) $checklist->created_by : null;

        if ($fromUserId === (int) $toUser->id) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'La inspección ya pertenece a ese inspector.',
            ]);
        }

        $fromName = $checklist->creator?->name;
        $actor = Auth::user();

        DB::transaction(function () use ($checklist, $toUser, $fromUserId, $fromName, $validated, $actor): void {
            $checklist->update([
                'created_by' => $toUser->id,
            ]);

            ObservationRemediation::query()
                ->where('unit_checklist_id', $checklist->id)
                ->update([
                    'inspector_id' => $toUser->id,
                ]);

            UnitChecklistTransfer::query()->create([
                'unit_checklist_id' => $checklist->id,
                'from_user_id' => $fromUserId,
                'to_user_id' => $toUser->id,
                'transferred_by' => $actor?->id,
                'note' => filled($validated['note'] ?? null)
                    ? trim((string) $validated['note'])
                    : null,
                'payload' => [
                    'from_user_name' => $fromName,
                    'to_user_name' => $toUser->name,
                    'transferred_by_name' => $actor?->name,
                    'plate_number' => $checklist->plate_number,
                ],
            ]);
        });

        return back()->with('toast', [
            'type' => 'success',
            'message' => "Inspección traspasada a {$toUser->name}.",
        ]);
    }

    public function requestEdit(Request $request, UnitChecklist $checklist): RedirectResponse
    {
        $checklist->loadMissing('unit');
        $this->ensureCanAccessChecklist($checklist);

        $validated = $request->validate([
            'inspection_pass' => ['required', Rule::in(['first', 'second'])],
        ]);

        $pass = $validated['inspection_pass'];

        if ($checklist->isSealed()) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'La inspección está sellada. No se puede pedir edición.',
            ]);
        }

        $decided = $pass === 'first'
            ? $checklist->hasFirstInspectionDecision()
            : in_array($checklist->second_result, ['approved', 'rejected'], true);

        if (! $decided) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => $pass === 'first'
                    ? 'La 1ra inspección sigue abierta. Entra a editarla directo.'
                    : 'La 2da inspección sigue abierta. Complétala desde el menú.',
            ]);
        }

        $existing = InspectionEditRequest::query()
            ->where('unit_checklist_id', $checklist->id)
            ->where('inspection_pass', $pass)
            ->where('requested_by', Auth::id())
            ->whereIn('status', [InspectionEditRequest::PENDING, InspectionEditRequest::APPROVED])
            ->whereNull('consumed_at')
            ->exists();

        if ($existing) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'Ya hay una solicitud pendiente o autorizada para esa inspección.',
            ]);
        }

        InspectionEditRequest::query()->create([
            'unit_checklist_id' => $checklist->id,
            'inspection_pass' => $pass,
            'requested_by' => Auth::id(),
            'status' => InspectionEditRequest::PENDING,
        ]);

        $label = $pass === 'first' ? '1ra' : '2da';

        return back()->with('toast', [
            'type' => 'success',
            'message' => "Solicitud enviada. Quien tenga permiso debe autorizar la edición de la {$label} inspección.",
        ]);
    }

    public function approveEdit(InspectionEditRequest $editRequest): RedirectResponse
    {
        $this->ensureCanAuthorizeEdit();

        if ($editRequest->status !== InspectionEditRequest::PENDING) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'Esa solicitud ya fue revisada.',
            ]);
        }

        $editRequest->update([
            'status' => InspectionEditRequest::APPROVED,
            'reviewed_by' => Auth::id(),
            'reviewed_at' => now(),
        ]);

        $label = $editRequest->inspection_pass === 'second' ? '2da' : '1ra';

        return back()->with('toast', [
            'type' => 'success',
            'message' => "Autorizada la edición de la {$label} inspección. El inspector ya puede modificarla.",
        ]);
    }

    public function rejectEdit(InspectionEditRequest $editRequest): RedirectResponse
    {
        $this->ensureCanAuthorizeEdit();

        if ($editRequest->status !== InspectionEditRequest::PENDING) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'Esa solicitud ya fue revisada.',
            ]);
        }

        $editRequest->update([
            'status' => InspectionEditRequest::REJECTED,
            'reviewed_by' => Auth::id(),
            'reviewed_at' => now(),
        ]);

        return back()->with('toast', [
            'type' => 'success',
            'message' => 'Solicitud de edición rechazada.',
        ]);
    }

    private function ensureCanAccessUnit(Unit $unit): void
    {
        if (
            SystemRoles::currentIsScopedCoordinator()
            && (int) $unit->coordinator_id !== (int) Auth::id()
        ) {
            abort(403, 'No tienes acceso a esta unidad.');
        }
    }

    private function ensureCanAuthorizeEdit(): void
    {
        $user = Auth::user();

        if (! $user || ! $user->can('checklists.authorize_edit')) {
            abort(403, 'No tienes permiso para autorizar la edición.');
        }
    }

    /**
     * @return array{unlock_first: bool, unlock_second: bool, grant: InspectionEditRequest|null}
     */
    private function resolvePassUnlock(UnitChecklist $checklist, mixed $editPass): array
    {
        $empty = [
            'unlock_first' => false,
            'unlock_second' => false,
            'grant' => null,
        ];

        if (! in_array($editPass, ['first', 'second'], true)) {
            return $empty;
        }

        $user = Auth::user();
        $isSuperadmin = $user && method_exists($user, 'hasRole') && $user->hasRole(SystemRoles::SUPERADMIN);

        if ($isSuperadmin) {
            return [
                'unlock_first' => $editPass === 'first',
                'unlock_second' => $editPass === 'second',
                'grant' => null,
            ];
        }

        $grant = InspectionEditRequest::openGrant($checklist->id, $editPass, (int) Auth::id());

        if (! $grant) {
            throw new \RuntimeException(
                $editPass === 'first'
                    ? 'La 1ra inspección está cerrada. Alguien con permiso debe autorizar la edición.'
                    : 'La 2da inspección está cerrada. Alguien con permiso debe autorizar la edición.',
            );
        }

        return [
            'unlock_first' => $editPass === 'first',
            'unlock_second' => $editPass === 'second',
            'grant' => $grant,
        ];
    }

    private function passIsWritable(UnitChecklist $checklist, string $pass): bool
    {
        $decided = $pass === 'first'
            ? $checklist->hasFirstInspectionDecision()
            : in_array($checklist->second_result, ['approved', 'rejected'], true);

        if (! $decided || $checklist->isSealed()) {
            return ! $checklist->isSealed();
        }

        $user = Auth::user();

        if ($user && method_exists($user, 'hasRole') && $user->hasRole(SystemRoles::SUPERADMIN)) {
            return true;
        }

        return InspectionEditRequest::openGrant($checklist->id, $pass, (int) Auth::id()) !== null;
    }

    private function unlockedPass(Request $request, UnitChecklist $checklist): string|RedirectResponse|null
    {
        $pass = $request->query('pass');

        if (! in_array($pass, ['first', 'second'], true)) {
            return null;
        }

        $decided = $pass === 'first'
            ? $checklist->hasFirstInspectionDecision()
            : in_array($checklist->second_result, ['approved', 'rejected'], true);

        if (! $decided) {
            return null;
        }

        if ($checklist->isSealed()) {
            return redirect()
                ->route('checklists.index')
                ->with('toast', [
                    'type' => 'error',
                    'message' => 'La inspección está sellada y no se puede editar.',
                ]);
        }

        if (! $this->passIsWritable($checklist, $pass)) {
            $label = $pass === 'first' ? '1ra' : '2da';

            return redirect()
                ->route('checklists.index')
                ->with('toast', [
                    'type' => 'error',
                    'message' => "La {$label} inspección está cerrada. Pide autorización para editarla.",
                ]);
        }

        return $pass;
    }

    private function attachEditRequestState(LengthAwarePaginator $checklists): void
    {
        if (! Schema::hasTable('inspection_edit_requests')) {
            return;
        }

        $ids = $checklists->getCollection()->pluck('id')->filter()->all();

        if ($ids === []) {
            return;
        }

        $rows = InspectionEditRequest::query()
            ->whereIn('unit_checklist_id', $ids)
            ->where('requested_by', Auth::id())
            ->whereIn('status', [InspectionEditRequest::PENDING, InspectionEditRequest::APPROVED])
            ->whereNull('consumed_at')
            ->orderBy('id')
            ->get()
            ->keyBy(fn (InspectionEditRequest $row) => $row->unit_checklist_id.'|'.$row->inspection_pass);

        foreach ($checklists->getCollection() as $checklist) {
            $first = $rows->get($checklist->id.'|first');
            $second = $rows->get($checklist->id.'|second');
            $checklist->setAttribute('edit_first', $first?->status);
            $checklist->setAttribute('edit_second', $second?->status);
        }
    }

    private function ensureCanAccessChecklist(UnitChecklist $checklist): void
    {
        if (! SystemRoles::currentIsScopedCoordinator()) {
            return;
        }

        $coordinatorId = $checklist->unit?->coordinator_id
            ?? Unit::query()->whereKey($checklist->unit_id)->value('coordinator_id');

        if ((int) $coordinatorId !== (int) Auth::id()) {
            abort(403, 'No tienes acceso a esta inspección.');
        }
    }

    private function ensureCanTransferChecklist(UnitChecklist $checklist): void
    {
        $user = Auth::user();

        if (! $user) {
            abort(403, 'No puedes traspasar esta inspección.');
        }

        if ($user->hasRole(SystemRoles::SUPERADMIN) || (bool) ($user->is_support ?? false)) {
            return;
        }

        if (SystemRoles::currentIsScopedCoordinator()) {
            return;
        }

        if ((int) $checklist->created_by === (int) $user->id) {
            return;
        }

        abort(403, 'Solo el inspector dueño puede traspasar esta inspección.');
    }
}
