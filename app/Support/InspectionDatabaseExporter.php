<?php

namespace App\Support;

use App\Models\ChecklistItem;
use App\Models\ChecklistTemplate;
use App\Models\Unit;
use App\Models\UnitChecklist;
use App\Models\UnitChecklistAnswer;
use App\Models\UnitDocument;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class InspectionDatabaseExporter
{
    /**
     * Columnas de la base (mismo orden y títulos que el Excel de inspecciones).
     *
     * @var list<array{header: string, type: string, needles?: list<string>}>
     */
    private const COLUMNS = [
        ['header' => 'N°', 'type' => 'number'],
        ['header' => 'IND', 'type' => 'ind'],
        ['header' => 'PLACA', 'type' => 'plate'],
        ['header' => 'COORDINADOR ', 'type' => 'coordinator'],
        ['header' => 'INSPECTOR', 'type' => 'inspector'],
        ['header' => 'RESPONSABLE TDP', 'type' => 'responsible'],
        ['header' => 'CONDUCTOR', 'type' => 'conductor'],
        ['header' => 'FECHA DE INGRESO', 'type' => 'entry_date'],
        ['header' => 'ESTADO UNIDAD', 'type' => 'status'],
        ['header' => "ESTADO INSPECCIÓN", 'type' => 'checklist_status'],
        ['header' => 'FECHA DE INSPECCION', 'type' => 'inspected_on'],
        ['header' => 'DÍAS DESDE INSPECCIÓN', 'type' => 'days_since_inspection'],
        ['header' => 'SEDE', 'type' => 'sede'],
        ['header' => 'TARJETA DE PROPIEDAD', 'type' => 'mark', 'needles' => ['tarjeta de propiedad']],
        ['header' => 'NUMERO DE LICENCIA', 'type' => 'license_number'],
        ['header' => 'MARCA', 'type' => 'brand'],
        ['header' => 'MODELO', 'type' => 'model'],
        ['header' => 'RUC', 'type' => 'ruc'],
        ['header' => 'PROVEEDOR', 'type' => 'provider'],
        ['header' => 'TIPO DE VEHICULO', 'type' => 'vehicle_type'],
        ['header' => 'CATEGORIA  DE BREVETE ', 'type' => 'license_class'],
        ['header' => "LICENCIA \n(fecha de vencimiento)", 'type' => 'license_date'],
        ['header' => 'DÍAS', 'type' => 'license_days'],
        ['header' => 'VIGENCIA_LICENCIA', 'type' => 'license_text'],
        ['header' => "SOAT \n(fecha de vencimiento)", 'type' => 'soat_date'],
        ['header' => 'DÍAS', 'type' => 'soat_days'],
        ['header' => 'VIGENCIA_SOAT', 'type' => 'soat_text'],
        ['header' => "Revisión técnica \n(fecha de vencimiento)", 'type' => 'itv_date'],
        ['header' => 'DÍAS', 'type' => 'itv_days'],
        ['header' => 'VIGENCIA_REVISIÓN TÉCNICA', 'type' => 'itv_text'],
        ['header' => 'OBSERVACIONES', 'type' => 'nok_count'],
        ['header' => 'Corta', 'type' => 'mark', 'needles' => ['luz corta']],
        ['header' => 'Larga', 'type' => 'mark', 'needles' => ['luz larga']],
        ['header' => 'Intermitente derecho', 'type' => 'mark', 'needles' => ['intermitente derecho']],
        ['header' => ' Intermitente izquierdo', 'type' => 'mark', 'needles' => ['intermitente izquierdo']],
        ['header' => 'Estacionamiento', 'type' => 'mark', 'needles' => ['estacionamiento']],
        ['header' => 'Retroceso', 'type' => 'mark', 'needles' => ['luz de retroceso']],
        ['header' => 'Claxon', 'type' => 'mark', 'needles' => ['claxon']],
        ['header' => 'Alarma retroceso', 'type' => 'mark', 'needles' => ['alarma de retroceso', 'alarma retroceso']],
        ['header' => 'Llantas con cocada mínima de 4 mm', 'type' => 'mark', 'needles' => ['llantas con cocada', 'cocada minima']],
        ['header' => 'Llanta de repuesto', 'type' => 'mark', 'needles' => ['llanta de repuesto']],
        ['header' => 'Gata ', 'type' => 'mark', 'needles' => ['gata']],
        ['header' => 'Llave de ruedas', 'type' => 'mark', 'needles' => ['llave de ruedas']],
        ['header' => 'Estado de ruedas', 'type' => 'mark', 'needles' => ['estado de ruedas']],
        ['header' => ' Estado de lunas generales', 'type' => 'mark', 'needles' => ['lunas generales']],
        ['header' => 'Plumillas operativas', 'type' => 'mark', 'needles' => ['plumillas']],
        ['header' => 'Botiquin', 'type' => 'mark', 'needles' => ['botiquin']],
        ['header' => 'Extintor', 'type' => 'mark', 'needles' => ['extintor']],
        ['header' => 'Conos o Triángulos de Seguridad', 'type' => 'mark', 'needles' => ['conos', 'triangulos de seguridad']],
        ['header' => 'Tacos', 'type' => 'mark', 'needles' => ['tacos']],
        ['header' => 'Espejos laterales operativos', 'type' => 'mark', 'needles' => ['espejos laterales']],
        ['header' => 'Cinturon de seguridad', 'type' => 'mark', 'needles' => ['cinturones de seguridad', 'cinturon de seguridad']],
        ['header' => 'Salidas de Emergencia', 'type' => 'mark', 'needles' => ['salidas de emergencia']],
        ['header' => 'Accesorios de salidas de emergencia', 'type' => 'mark', 'needles' => ['martillos', 'accesorios de salidas']],
        ['header' => 'Ventana de emergencia señalizada', 'type' => 'mark', 'needles' => ['ventanas de emergencia', 'ventana de emergencia']],
        ['header' => 'Cuenta con eslinga tiro o cable de remolque', 'type' => 'mark', 'needles' => ['estrobo', 'eslinga', 'cable de desenganche', 'cable de remolque']],
        ['header' => 'Retro reflectivas', 'type' => 'mark', 'needles' => ['retro reflectivas', 'cintas retro']],
        ['header' => 'Pasos o peldaños en buen estado', 'type' => 'mark', 'needles' => ['pasos o pasadizos', 'pasos o peldanos', 'peldaños']],
        ['header' => 'Aros con esparragos y pernos completos', 'type' => 'mark', 'needles' => ['espaldar y pernos', 'aros con esparragos', 'pernos completos']],
        ['header' => 'Estado de asientos', 'type' => 'mark', 'needles' => ['estado de asientos']],
        ['header' => 'La luna delantera del vehiculo esta libre de obstaculos que permitan la vizualización al conductor', 'type' => 'mark', 'needles' => ['luna delantera']],
        ['header' => 'Estado de pedales', 'type' => 'mark', 'needles' => ['pedales']],
        ['header' => 'Herramientas manuales', 'type' => 'mark', 'needles' => ['herramientas']],
        ['header' => 'Productos químicos', 'type' => 'mark', 'needles' => ['productos quimicos']],
        ['header' => 'Flayer de cinturon de seguridad', 'type' => 'mark', 'needles' => ['flayer de uso de cinturon', 'flayer de cinturon']],
        ['header' => 'Flayer de numero de emergencia', 'type' => 'mark', 'needles' => ['flayer de numeros', 'numeros de emergencia']],
        ['header' => 'PUNTAJE', 'type' => 'score'],
        ['header' => 'Observacion Corta', 'type' => 'note', 'needles' => ['luz corta']],
        ['header' => 'Observacion Larga', 'type' => 'note', 'needles' => ['luz larga']],
        ['header' => 'Observacion Intermitente derecho', 'type' => 'note', 'needles' => ['intermitente derecho']],
        ['header' => 'Observacion Intermitente izquierdo', 'type' => 'note', 'needles' => ['intermitente izquierdo']],
        ['header' => 'Observacion Estacionamiento', 'type' => 'note', 'needles' => ['estacionamiento']],
        ['header' => 'Observacion Retroceso', 'type' => 'note', 'needles' => ['luz de retroceso']],
        ['header' => 'Observacion Claxon', 'type' => 'note', 'needles' => ['claxon']],
        ['header' => 'Observacion Alarma retroceso', 'type' => 'note', 'needles' => ['alarma de retroceso', 'alarma retroceso']],
        ['header' => 'Observacion Llantas con cocada mínima de 4 mm', 'type' => 'note', 'needles' => ['llantas con cocada', 'cocada minima']],
        ['header' => 'Observacion Llanta de repuesto', 'type' => 'note', 'needles' => ['llanta de repuesto']],
        ['header' => 'Estado de ruedas', 'type' => 'note', 'needles' => ['estado de ruedas']],
        ['header' => 'Observacion Gata ', 'type' => 'note', 'needles' => ['gata']],
        ['header' => 'Observacion Llave de ruedas', 'type' => 'note', 'needles' => ['llave de ruedas']],
        ['header' => 'Observacion Estado de lunas generales', 'type' => 'note', 'needles' => ['lunas generales']],
        ['header' => 'Observacion Plumillas operativas', 'type' => 'note', 'needles' => ['plumillas']],
        ['header' => 'Observacion Botiquín', 'type' => 'note', 'needles' => ['botiquin']],
        ['header' => 'Observacion Extintor', 'type' => 'note', 'needles' => ['extintor']],
        ['header' => 'Observacion Conos o Triángulos de Seguridad', 'type' => 'note', 'needles' => ['conos', 'triangulos de seguridad']],
        ['header' => 'Observacion Tacos', 'type' => 'note', 'needles' => ['tacos']],
        ['header' => 'Observacion Espejos laterales operativos', 'type' => 'note', 'needles' => ['espejos laterales']],
        ['header' => 'Observacion de cinturones de seguridad', 'type' => 'note', 'needles' => ['cinturones de seguridad', 'cinturon de seguridad']],
        ['header' => 'Observacion Salidas de Emergencia', 'type' => 'note', 'needles' => ['salidas de emergencia']],
        ['header' => 'Observacion martillos', 'type' => 'note', 'needles' => ['martillos', 'accesorios de salidas']],
        ['header' => 'Observación Ventana de emergencia señalizada', 'type' => 'note', 'needles' => ['ventanas de emergencia', 'ventana de emergencia']],
        ['header' => 'Observación cuenta con eslinga tiro o cable de remolque', 'type' => 'note', 'needles' => ['estrobo', 'eslinga', 'cable de desenganche', 'cable de remolque']],
        ['header' => 'Observación retro reflectivas', 'type' => 'note', 'needles' => ['retro reflectivas', 'cintas retro']],
        ['header' => 'Observación Pasos o peldaños en buen estado', 'type' => 'note', 'needles' => ['pasos o pasadizos', 'pasos o peldanos', 'peldaños']],
        ['header' => 'Observación Aros con esparragos y pernos completos', 'type' => 'note', 'needles' => ['espaldar y pernos', 'aros con esparragos', 'pernos completos']],
        ['header' => 'Observación Estado de asientos', 'type' => 'note', 'needles' => ['estado de asientos']],
        ['header' => 'Observación La luna delantera del vehiculo esta libre de obstaculos que permitan la vizualización al conductor', 'type' => 'note', 'needles' => ['luna delantera']],
        ['header' => 'Observación Estado de pedales', 'type' => 'note', 'needles' => ['pedales']],
        ['header' => 'Observacion Herramientas manuales', 'type' => 'note', 'needles' => ['herramientas']],
        ['header' => 'Flayer de cinturón de seguridad', 'type' => 'note', 'needles' => ['flayer de uso de cinturon', 'flayer de cinturon']],
        ['header' => 'Flayer de números de emergencia', 'type' => 'note', 'needles' => ['flayer de numeros', 'numeros de emergencia']],
        ['header' => 'Observacion Productos químicos', 'type' => 'note', 'needles' => ['productos quimicos']],
    ];

    /**
     * @param  Collection<int, UnitChecklist>  $checklists
     */
    public function download(Collection $checklists, string $filename): StreamedResponse
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setCreator('Agrovision')
            ->setTitle('Inspecciones')
            ->setSubject('Base de datos de unidades de inspecciones');

        $groups = $checklists->groupBy(
            fn (UnitChecklist $checklist) => (int) ($checklist->template_id ?? 0),
        );

        if ($groups->isEmpty()) {
            $this->fillSheet($spreadsheet->getActiveSheet(), collect(), null, collect());
        } else {
            $usedTitles = [];
            $first = true;

            foreach ($groups as $templateId => $rows) {
                $template = ChecklistTemplate::query()->find((int) $templateId);
                $items = $template
                    ? ChecklistItem::query()
                        ->where('template_id', $template->id)
                        ->activePareto()
                        ->orderBy('sort_order')
                        ->orderBy('id')
                        ->get()
                    : collect();
                $sheet = $first
                    ? $spreadsheet->getActiveSheet()
                    : $spreadsheet->createSheet();
                $first = false;
                $sheet->setTitle($this->sheetTitle($template, $usedTitles));
                $this->fillSheet($sheet, $rows, $template, $items);
            }
        }

        $writer = new Xlsx($spreadsheet);

        return response()->streamDownload(function () use ($writer): void {
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * @param  Collection<int, UnitChecklist>  $checklists
     * @param  Collection<int, ChecklistItem>  $items
     */
    private function fillSheet(
        Worksheet $sheet,
        Collection $checklists,
        ?ChecklistTemplate $template,
        Collection $items,
    ): void {
        $columns = $this->columnsFor($items);

        foreach ($columns as $index => $column) {
            $sheet->setCellValue([$index + 1, 1], $column['header']);
        }

        $lastColumn = $this->columnLetter(count($columns));
        $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
            'font' => [
                'bold' => true,
                'size' => 9,
                'color' => ['rgb' => 'FFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '1A2B4C'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(36);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter("A1:{$lastColumn}1");

        $rowNumber = 2;
        $sequence = 1;

        foreach ($checklists as $checklist) {
            foreach (['first', 'second'] as $pass) {
                if (! $this->passInExport($checklist, $pass)) {
                    continue;
                }

                $this->writeRow($sheet, $rowNumber, $checklist, $pass, $sequence, $columns);
                $rowNumber++;
                $sequence++;
            }
        }

        if ($rowNumber === 2) {
            $label = $template?->displayLabel() ?? 'esta plantilla';
            $sheet->setCellValue('A2', "Sin inspecciones de {$label} para los filtros aplicados.");
        }

        $sheet->getStyle("A1:{$lastColumn}".max(1, $rowNumber - 1))->applyFromArray([
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => 'D7E3F0'],
                ],
            ],
        ]);

        for ($index = 1; $index <= count($columns); $index++) {
            $sheet->getColumnDimension($this->columnLetter($index))->setWidth($index <= 16 ? 22 : 18);
        }
    }

    /**
     * Datos fijos de la unidad y, después, cada ítem y su observación
     * de la plantilla elegida.
     *
     * @param  Collection<int, ChecklistItem>  $items
     * @return list<array{header: string, type: string, needles?: list<string>, item_id?: int, check_type?: string}>
     */
    private function columnsFor(Collection $items): array
    {
        $columns = array_values(array_filter(
            self::COLUMNS,
            fn (array $column) => ! in_array($column['type'], ['mark', 'note', 'score', 'nok_count'], true),
        ));

        $columns[] = ['header' => 'OBSERVACIONES', 'type' => 'nok_count'];

        foreach ($items as $item) {
            $columns[] = [
                'header' => $item->label,
                'type' => 'mark',
                'item_id' => $item->id,
                'check_type' => $item->resolvedCheckType(),
            ];
        }

        $columns[] = ['header' => 'PUNTAJE', 'type' => 'score'];
        $columns[] = ['header' => 'RESULTADO PARETO', 'type' => 'pareto_result'];

        foreach ($items as $item) {
            $columns[] = [
                'header' => 'Observación '.$item->label,
                'type' => 'note',
                'item_id' => $item->id,
                'check_type' => $item->resolvedCheckType(),
            ];
        }

        return $columns;
    }

    /**
     * @param  list<string>  $usedTitles
     */
    private function sheetTitle(?ChecklistTemplate $template, array &$usedTitles): string
    {
        $title = mb_strtoupper(trim((string) ($template?->displayLabel() ?? 'Inspecciones')));
        $title = preg_replace('/[\\\\\\/\\?\\*\\:\\[\\]]/u', ' ', $title) ?? $title;
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        $title = $title !== '' ? mb_substr($title, 0, 31) : 'Inspecciones';
        $base = $title;
        $suffix = 2;

        while (in_array($title, $usedTitles, true)) {
            $extra = ' '.$suffix;
            $title = mb_substr($base, 0, 31 - mb_strlen($extra)).$extra;
            $suffix++;
        }

        $usedTitles[] = $title;

        return $title;
    }

    private function passInExport(UnitChecklist $checklist, string $pass): bool
    {
        if ($pass === 'first') {
            return true;
        }

        return $checklist->second_inspected_on !== null
            || $checklist->answers->contains(fn (UnitChecklistAnswer $answer) => filled($answer->second_value));
    }

    /**
     * @param  list<array{header: string, type: string, needles?: list<string>, item_id?: int, check_type?: string}>  $columns
     */
    private function writeRow(
        Worksheet $sheet,
        int $rowNumber,
        UnitChecklist $checklist,
        string $pass,
        int $sequence,
        array $columns,
    ): void {
        $context = $this->context($checklist, $pass, $columns);
        $nokCells = [];

        foreach ($columns as $index => $column) {
            $coordinate = [$index + 1, $rowNumber];
            $value = $this->cellValue($column, $context, $sequence);

            if ($column['type'] === 'mark' && $value === 'NOK') {
                $nokCells[] = $this->columnLetter($index + 1).$rowNumber;
            }

            if ($column['type'] === 'pareto_result' && is_string($value) && $value !== '') {
                $this->styleParetoResultCell(
                    $sheet,
                    $this->columnLetter($index + 1).$rowNumber,
                    $value,
                );
            }

            if ($value instanceof \DateTimeInterface) {
                $sheet->setCellValue($coordinate, ExcelDate::PHPToExcel($value));
                $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode('DD/MM/YYYY');

                continue;
            }

            if ($column['type'] === 'ruc') {
                $sheet->setCellValueExplicit($coordinate, (string) ($value ?? ''), DataType::TYPE_STRING);

                continue;
            }

            $sheet->setCellValue($coordinate, $value);
        }

        foreach ($nokCells as $cell) {
            $sheet->getStyle($cell)->getFont()->getColor()->setRGB('B91C1C');
            $sheet->getStyle($cell)->getFont()->setBold(true);
        }
    }

    /**
     * @param  list<array{header: string, type: string, needles?: list<string>, item_id?: int, check_type?: string}>  $columns
     * @return array<string, mixed>
     */
    private function context(UnitChecklist $checklist, string $pass, array $columns): array
    {
        $answers = $checklist->answers;
        $unit = $checklist->unit;
        $marks = [];
        $nok = 0;
        $ok = 0;
        $scored = 0.0;
        $catalog = 0.0;

        foreach ($columns as $column) {
            if ($column['type'] !== 'mark') {
                continue;
            }

            $answer = isset($column['item_id'])
                ? $this->answerByItem($answers, (int) $column['item_id'])
                : $this->findAnswer($answers, $column['needles'] ?? []);
            $mark = $this->mark($answer, $pass);
            $marks[(string) ($column['item_id'] ?? $column['header'])] = $mark;

            if ($mark === 'NOK') {
                $nok++;
            }

            if ($mark === 'OK') {
                $ok++;
            }

            $weight = (float) ($answer?->item?->weight ?? 0);
            $catalog += $weight;

            if ($mark === 'OK') {
                $scored += $weight;
            }
        }

        $licenseDate = $checklist->license_revalidation_on
            ?? $this->documentExpiry($unit, UnitDocumentTypes::DRIVER_LICENSE);
        $soatDate = $this->answerDate($answers, ['soat'])
            ?? $this->documentExpiry($unit, UnitDocumentTypes::SOAT);
        $itvDate = $this->answerDate($answers, ['revision tecnica'])
            ?? $this->documentExpiry($unit, UnitDocumentTypes::TECHNICAL_INSPECTION);

        $license = $this->vigencia('LICENCIA', $licenseDate);
        $soat = $this->vigencia('SOAT', $soatDate);
        $itv = $this->vigencia('REVISIÓN TÉCNICA', $itvDate);

        $marked = $ok + $nok;
        $score = $catalog > 0
            ? round($scored / $catalog * 100, 2)
            : ($marked > 0 ? round($ok / $marked * 100, 2) : 'Ninguna');

        $valueField = $pass === 'second' ? 'second_value' : 'first_value';
        $paretoSnapshot = ParetoPassThreshold::snapshot($answers, $valueField);
        $storedResult = $pass === 'second' ? $checklist->second_result : $checklist->first_result;
        $paretoLabel = ParetoPassThreshold::displayLabel(
            $storedResult,
            $paretoSnapshot['percent'],
            $paretoSnapshot['has_no'],
        );

        return [
            'checklist' => $checklist,
            'pass' => $pass,
            'answers' => $answers,
            'marks' => $marks,
            'nok' => $nok,
            'score' => $score,
            'pareto_label' => $paretoLabel,
            'license' => $license,
            'soat' => $soat,
            'itv' => $itv,
        ];
    }

    /**
     * @param  array<string, mixed>  $column
     * @param  array<string, mixed>  $context
     */
    private function cellValue(array $column, array $context, int $sequence): mixed
    {
        /** @var UnitChecklist $checklist */
        $checklist = $context['checklist'];
        $unit = $checklist->unit;
        $pass = $context['pass'];

        return match ($column['type']) {
            'number' => $sequence,
            'ind' => $pass === 'second' ? 2 : 1,
            'plate' => $checklist->plate_number,
            'coordinator' => $unit?->coordinatorUser?->name,
            'inspector' => $checklist->creator?->name,
            'responsible' => $unit?->responsible_person,
            'conductor' => $checklist->driver_name ?: $unit?->driver_name,
            'entry_date' => $unit?->service_date,
            'status' => ($unit?->status ?? '') === 'active' ? 'Activo' : 'Inactivo',
            'checklist_status' => $checklist->listingStatusLabel(),
            'inspected_on' => $pass === 'second' ? $checklist->second_inspected_on : $checklist->first_inspected_on,
            'days_since_inspection' => $this->daysSince(
                $pass === 'second'
                    ? ($checklist->second_inspected_on ?? $checklist->first_inspected_on)
                    : ($checklist->first_inspected_on ?? $checklist->created_at),
            ),
            'sede' => $this->sede($checklist),
            'license_number' => $checklist->license_number,
            'brand' => $checklist->vehicle_info,
            'model' => null,
            'ruc' => $unit?->ruc,
            'provider' => $checklist->provider ?: $unit?->provider,
            'vehicle_type' => $unit?->vehicle_type,
            'license_class' => $checklist->license_class,
            'license_date' => $context['license']['date'],
            'license_days' => $context['license']['days'],
            'license_text' => $context['license']['text'],
            'soat_date' => $context['soat']['date'],
            'soat_days' => $context['soat']['days'],
            'soat_text' => $context['soat']['text'],
            'itv_date' => $context['itv']['date'],
            'itv_days' => $context['itv']['days'],
            'itv_text' => $context['itv']['text'],
            'nok_count' => $context['nok'],
            'score' => $context['score'],
            'pareto_result' => $context['pareto_label'],
            'mark' => $context['marks'][(string) ($column['item_id'] ?? $column['header'])] ?? null,
            'note' => $this->note(
                isset($column['item_id'])
                    ? $this->answerByItem($context['answers'], (int) $column['item_id'])
                    : $this->findAnswer($context['answers'], $column['needles'] ?? []),
                ($column['check_type'] ?? '') === ParetoCheckTypes::EXPIRY,
            ),
            default => null,
        };
    }

    /**
     * @param  Collection<int, UnitChecklistAnswer>  $answers
     * @param  list<string>  $needles
     */
    private function findAnswer(Collection $answers, array $needles): ?UnitChecklistAnswer
    {
        $best = null;
        $bestScore = null;

        foreach ($answers as $answer) {
            $label = $this->normalize((string) ($answer->item?->label ?? ''));

            if ($label === '') {
                continue;
            }

            foreach ($needles as $needle) {
                $needle = $this->normalize($needle);

                if ($needle === '' || ! str_contains($label, $needle)) {
                    continue;
                }

                $score = (strlen($needle) * 100) - strlen($label);

                if ($bestScore === null || $score > $bestScore) {
                    $bestScore = $score;
                    $best = $answer;
                }
            }
        }

        return $best;
    }

    private function mark(?UnitChecklistAnswer $answer, string $pass): ?string
    {
        $value = $pass === 'second' ? $answer?->second_value : $answer?->first_value;

        return match ($value) {
            'yes' => 'OK',
            'no' => 'NOK',
            default => null,
        };
    }

    /**
     * @param  Collection<int, UnitChecklistAnswer>  $answers
     */
    private function answerByItem(Collection $answers, int $itemId): ?UnitChecklistAnswer
    {
        return $answers->first(
            fn (UnitChecklistAnswer $answer) => (int) $answer->checklist_item_id === $itemId,
        );
    }

    private function note(?UnitChecklistAnswer $answer, bool $expiry = false): string
    {
        $text = trim((string) ($answer?->observations ?? ''));

        if ($text === '') {
            return '';
        }

        if ($expiry) {
            $date = $this->parseDate($text);

            return $date ? $date->format('d/m/Y') : $text;
        }

        if ($this->isOnlyDate($text)) {
            return '';
        }

        return $text;
    }

    /**
     * @param  Collection<int, UnitChecklistAnswer>  $answers
     * @param  list<string>  $needles
     */
    private function answerDate(Collection $answers, array $needles): ?CarbonInterface
    {
        $text = trim((string) ($this->findAnswer($answers, $needles)?->observations ?? ''));

        return $this->parseDate($text);
    }

    private function documentExpiry(?Unit $unit, string $type): ?CarbonInterface
    {
        if ($unit === null) {
            return null;
        }

        /** @var UnitDocument|null $document */
        $document = $unit->documents
            ->where('type', $type)
            ->sortByDesc(fn (UnitDocument $item) => $item->expires_at?->timestamp ?? 0)
            ->first();

        return $document?->expires_at;
    }

    /**
     * @return array{date: ?CarbonInterface, days: ?int, text: ?string}
     */
    private function vigencia(string $label, ?CarbonInterface $date): array
    {
        if ($date === null) {
            return ['date' => null, 'days' => null, 'text' => null];
        }

        $today = now()->startOfDay();
        $target = $date->copy()->startOfDay();
        $days = (int) $today->diffInDays($target);
        $days = $target->lt($today) ? -$days : $days;

        $text = $days >= 0
            ? "{$label} VENCE EN {$days} DÍAS"
            : "{$label} VENCIÓ HACE {$days} DÍAS";

        return ['date' => $target, 'days' => $days, 'text' => $text];
    }

    private function daysSince(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        $day = Carbon::parse($value)->timezone(config('app.timezone'))->startOfDay();
        $today = now()->timezone(config('app.timezone'))->startOfDay();

        return max(0, (int) $day->diffInDays($today, false));
    }

    private function sede(UnitChecklist $checklist): ?string
    {
        $unit = $checklist->unit;
        if ($unit !== null) {
            $label = UnitSede::label($unit->sede, null, $unit->coordinator_id);

            return $label !== '' ? $label : null;
        }

        return null;
    }

    private function parseDate(string $text): ?CarbonInterface
    {
        try {
            if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $text, $match) === 1) {
                return Carbon::parse($match[1]);
            }

            if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})/', $text, $match) === 1) {
                return Carbon::createFromFormat('d/m/Y', "{$match[1]}/{$match[2]}/{$match[3]}") ?: null;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function isOnlyDate(string $text): bool
    {
        return $this->parseDate($text) !== null
            && preg_match('/^(\d{4}-\d{2}-\d{2}|\d{2}\/\d{2}\/\d{4})$/', $text) === 1;
    }

    private function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace(
            ['á', 'é', 'í', 'ó', 'ú', 'ü', 'ñ'],
            ['a', 'e', 'i', 'o', 'u', 'u', 'n'],
            $value,
        );
        $value = preg_replace('/[^a-z0-9]+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function columnLetter(int $index): string
    {
        $letter = '';

        while ($index > 0) {
            $index--;
            $letter = chr(65 + ($index % 26)).$letter;
            $index = intdiv($index, 26);
        }

        return $letter;
    }

    private function styleParetoResultCell(
        Worksheet $sheet,
        string $cell,
        string $label,
    ): void {
        $style = $sheet->getStyle($cell);
        $style->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $style->getFont()->setBold(true);

        $fill = match ($label) {
            'Desaprobado' => 'FEE2E2',
            'Aprobado c/ obs.' => 'FEF3C7',
            'Aprobado' => 'DCFCE7',
            default => null,
        };

        if ($fill === null) {
            return;
        }

        $style->getFill()->setFillType(Fill::FILL_SOLID);
        $style->getFill()->getStartColor()->setRGB($fill);
    }
}
