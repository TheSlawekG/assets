<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/bootstrap.php';

const IMPORTER_VERSION = '2.1';
const OPERATIONAL_SHEETS = ['Live Asset list' => 1, 'Decommissioned' => 5, 'F Gas Register' => 1, 'Hoses' => 1, 'Inspection Defects' => 1];
const INSPECTIONS = [
    'Lifting' => ['Lifting', 'Lifting Last Inspec', 'Lifting Next Inspec'],
    'Internal Parts' => ['Internal Parts', 'Internal Parts Last Inspection', 'Internal Parts Next Inspection'],
    'Pressure Vessels' => ['Pressue Vessels', 'Pressure Vessel Last Inspec', 'Pressure Vessel Next Inspec'],
    'Safety Valves' => ['Safety Valves', 'Safety Valves Last Inspection', 'Safety Valves Next Inspection'],
    'Power Press' => ['Power Press', 'Power press Last Inspec', 'Power Press Next Inspec'],
    'LEV' => ["LEV's", 'LEV Last Inspec', 'LEV Next Inspec'],
    'Electrical Inspection' => ['Electrical inspection', 'Last electrical Insppection', 'Electrical Inspection Due'],
    'Insurance PUWER' => ['Insurance PUWER', 'Insurance PUWER Last Inspection', 'Insurance PUWER Next Inspection'],
    'F-Gas' => ['F-Gas', 'F-Gas Last Inspection', 'F-Gas Next Inspection'],
    'Thorough Inspection' => ['Thorough Inspection Report', 'Last Thorough inspection', 'Next Thorough Inspection'],
    'Running Inspection' => [null, 'last running Inspection', 'Next Running Inspection'],
    'Statutory Inspection' => ['Statutory Inspection', 'Last Statutory Inspection', 'Next Statutory Inspection'],
    'LOLER' => ['LOLER', 'Last LOLER Inspection', 'Next LOLER Inspection'],
];

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }
$options = getopt('', ['source:', 'apply', 'archive-dir::']);
$source = (string) ($options['source'] ?? '');
$apply = array_key_exists('apply', $options);
if ($source === '' || !is_file($source) || strtolower(pathinfo($source, PATHINFO_EXTENSION)) !== 'xlsx') {
    fwrite(STDERR, "Usage: php scripts/import-workbook.php --source=/secure/path/GC_UK_Assets_List.xlsx [--apply] [--archive-dir=/secure/archive]\n");
    exit(2);
}
if (!class_exists(ZipArchive::class)) throw new RuntimeException('PHP ZipArchive is required.');

final class WorkbookReader
{
    private ZipArchive $zip;
    private array $strings = [];
    private array $sheets = [];

    public function __construct(string $file)
    {
        $this->zip = new ZipArchive();
        if ($this->zip->open($file) !== true) throw new RuntimeException('Cannot open workbook.');
        $this->load();
    }
    private function load(): void
    {
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $rels = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $shared = simplexml_load_string((string) $this->zip->getFromName('xl/sharedStrings.xml'));
        if ($shared) foreach ($shared->children($main) as $item) {
            $children = $item->children($main); $text = (string) $children->t;
            if ($text === '') foreach ($children->r as $run) $text .= (string) $run->children($main)->t;
            $this->strings[] = $text;
        }
        $book = simplexml_load_string((string) $this->zip->getFromName('xl/workbook.xml'));
        $relations = simplexml_load_string((string) $this->zip->getFromName('xl/_rels/workbook.xml.rels'));
        $targets = []; foreach ($relations->children('http://schemas.openxmlformats.org/package/2006/relationships')->Relationship as $relation) { $attributes = $relation->attributes(); $targets[(string) $attributes['Id']] = (string) $attributes['Target']; }
        foreach ($book->children($main)->sheets->sheet as $sheet) { $id = (string) $sheet->attributes($rels)['id']; $attributes = $sheet->attributes(); $this->sheets[(string) $attributes['name']] = 'xl/' . $targets[$id]; }
    }
    public function rows(string $sheet): iterable
    {
        if (!isset($this->sheets[$sheet])) throw new RuntimeException("Workbook sheet is missing: $sheet.");
        $main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
        $xml = simplexml_load_string((string) $this->zip->getFromName($this->sheets[$sheet]));
        $sheetData = $xml->children($main)->sheetData;
        foreach ($sheetData->children($main)->row as $row) {
            $cells = [];
            foreach ($row->children($main)->c as $cell) {
                $attributes = $cell->attributes(); $reference = (string) $attributes['r']; preg_match('/([A-Z]+)/', $reference, $match); $column = $match[1] ?? '';
                $children = $cell->children($main); $value = (string) $children->v;
                if ((string) $attributes['t'] === 's') $value = $this->strings[(int) $value] ?? '';
                elseif ((string) $attributes['t'] === 'inlineStr') $value = (string) $children->is->children($main)->t;
                $cells[$column] = $value;
            }
            $rowAttributes = $row->attributes(); yield [(int) $rowAttributes['r'], $cells];
        }
    }
}

function clean_header(string $value): string { return strtolower(trim(preg_replace('/\s+/', ' ', $value))); }
function cell_value(array $row, string ...$keys): ?string { foreach ($keys as $key) { $value = trim((string) ($row[clean_header($key)] ?? '')); if ($value !== '') return $value; } return null; }
function excel_date(?string $value): ?string { return $value === null || $value === '' || !is_numeric($value) ? null : gmdate('Y-m-d', (int) (((float) $value - 25569) * 86400)); }
function identity(?string $value): string { return preg_replace('/\s+/', '', mb_strtolower(trim((string) $value))); }
function property_key(string $sheet, string $column): string { return substr(preg_replace('/[^a-z0-9]+/', '_', strtolower($sheet . '_' . $column)), 0, 96); }
function sheet_records(WorkbookReader $book, string $sheet, int $headerRow): array
{
    $headers = []; $headerColumns = []; $records = [];
    foreach ($book->rows($sheet) as [$row, $cells]) {
        if ($row === $headerRow) { foreach ($cells as $column => $header) { $headers[$column] = clean_header($header); $headerColumns[$column] = $header; } continue; }
        if ($row <= $headerRow) continue;
        $data = []; $raw = [];
        foreach ($headers as $column => $header) { $value = (string) ($cells[$column] ?? ''); $data[$header] = $value; $raw[$column] = $value; }
        if (array_filter($raw, static fn(string $value): bool => trim($value) !== '')) $records[] = ['row' => $row, 'data' => $data, 'headers' => $headerColumns, 'cells' => $raw];
    }
    return $records;
}

$book = new WorkbookReader($source); $sheets = [];
foreach (OPERATIONAL_SHEETS as $sheet => $headerRow) $sheets[$sheet] = sheet_records($book, $sheet, $headerRow);
$summary = ['importer_version'=>IMPORTER_VERSION, 'source_filename'=>basename($source), 'source_sha256'=>hash_file('sha256', $source), 'source_rows'=>array_map('count', $sheets), 'assets_created'=>0, 'requirements_created'=>0, 'bookings_created'=>0, 'findings_created'=>0, 'findings_exact_match'=>0, 'findings_unique_plant_match'=>0, 'finding_exceptions'=>0, 'f_gas_exact_match'=>0, 'f_gas_unique_plant_match'=>0, 'f_gas_exceptions'=>0];
$liveExact = []; $livePlant = [];
foreach ($sheets['Live Asset list'] as $record) {
    $plant = cell_value($record['data'], 'Plant Number'); $serial = cell_value($record['data'], 'Serial Number');
    $liveExact[identity($plant) . '|' . identity($serial)][] = true;
    if ($plant !== null && $plant !== '') $livePlant[identity($plant)][] = true;
}
$previewMatch = static function (?string $plant, ?string $serial) use ($liveExact, $livePlant): string {
    if (count($liveExact[identity($plant) . '|' . identity($serial)] ?? []) === 1) return 'exact';
    return count($livePlant[identity($plant)] ?? []) === 1 ? 'unique_plant' : (isset($livePlant[identity($plant)]) ? 'ambiguous_plant' : 'missing_asset');
};
$preview = ['assets'=>count($sheets['Live Asset list']) + count($sheets['Decommissioned']) + count($sheets['Hoses']), 'findings'=>count($sheets['Inspection Defects']), 'requirements'=>0, 'bookings'=>0, 'f_gas'=>['exact'=>0, 'unique_plant'=>0, 'exceptions'=>0], 'findings_by_match'=>['exact'=>0, 'unique_plant'=>0, 'exceptions'=>0]];
foreach ($sheets['Live Asset list'] as $record) {
    foreach (INSPECTIONS as [$enabled, $last, $next]) if (cell_value($record['data'], ...array_values(array_filter([$enabled, $last, $next]))) !== null) $preview['requirements']++;
    if (excel_date(cell_value($record['data'], 'Inspection/service date booked')) !== null) $preview['bookings']++;
}
foreach ($sheets['F Gas Register'] as $record) { $match = $previewMatch(cell_value($record['data'], 'Plant Number'), cell_value($record['data'], 'Serial Number')); $match === 'exact' ? $preview['f_gas']['exact']++ : ($match === 'unique_plant' ? $preview['f_gas']['unique_plant']++ : $preview['f_gas']['exceptions']++); }
foreach ($sheets['Inspection Defects'] as $record) { $match = $previewMatch(cell_value($record['data'], 'Machine No'), cell_value($record['data'], 'Serial number')); $match === 'exact' ? $preview['findings_by_match']['exact']++ : ($match === 'unique_plant' ? $preview['findings_by_match']['unique_plant']++ : $preview['findings_by_match']['exceptions']++); }
$summary['preflight'] = $preview;
if (!$apply) { echo json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\nDry run only; use --apply to write.\n"; exit(0); }

$pdo = assets_db();
$existing = (int) $pdo->query('SELECT (SELECT COUNT(*) FROM assets) + (SELECT COUNT(*) FROM findings) + (SELECT COUNT(*) FROM workbook_import_batches)')->fetchColumn();
if ($existing !== 0) throw new RuntimeException('Refusing import: the target is not empty.');
$batchId = assets_uuid(); $archiveDir = rtrim((string) ($options['archive-dir'] ?? assets_env('IMPORT_ARCHIVE_DIR', dirname(__DIR__) . '/storage/imports')), '/');
if (!is_dir($archiveDir) && !mkdir($archiveDir, 0750, true)) throw new RuntimeException('Import archive directory is unavailable.');
if (!is_writable($archiveDir)) throw new RuntimeException('Import archive directory is not writable.');
$archive = $archiveDir . '/' . $summary['source_sha256'] . '.xlsx';
if (!is_file($archive) && !copy($source, $archive)) throw new RuntimeException('Cannot archive source workbook.');
chmod($archive, 0640);

$pdo->beginTransaction();
try {
    $pdo->prepare('INSERT INTO workbook_import_batches(id,source_filename,source_sha256,importer_version,manifest,applied_at) VALUES(?,?,?,?,?,UTC_TIMESTAMP())')->execute([$batchId, $summary['source_filename'], $summary['source_sha256'], IMPORTER_VERSION, '{}']);
    $raw = $pdo->prepare('INSERT INTO workbook_import_source_rows(batch_id,source_sheet,source_row_number,headers,cells) VALUES(?,?,?,?,?)');
    foreach ($sheets as $sheet => $records) foreach ($records as $record) $raw->execute([$batchId, $sheet, $record['row'], json_encode($record['headers'], JSON_THROW_ON_ERROR), json_encode($record['cells'], JSON_THROW_ON_ERROR)]);
    $insert = $pdo->prepare('INSERT INTO assets(id,legacy_register_record_id,old_plant_number,plant_number,serial_number,asset_group,description,manufacturer,year_manufactured,in_service,lifecycle_status,location_name,sub_location,grid_position,owner_name,responsible_person_name,policy_number,notes,comments,source_sheet,source_row_number,created_by) VALUES(UUID_TO_BIN(:id),:legacy,:old,:plant,:serial,:group,:description,:manufacturer,:year,:service,:lifecycle,:location,:sub,:grid,:owner,:responsible,:policy,:notes,:comments,:sheet,:row,"workbook-import")');
    $property = $pdo->prepare('INSERT INTO asset_properties(asset_id,property_key,property_value) VALUES(UUID_TO_BIN(?),?,?) ON DUPLICATE KEY UPDATE property_value=VALUES(property_value)');
    $requirement = $pdo->prepare('INSERT INTO inspection_requirements(asset_id,inspection_type,provider_name,last_completed_on,next_due_on,source_sheet,source_row_number) VALUES(UUID_TO_BIN(?),?,?,?,?,?,?) ON DUPLICATE KEY UPDATE provider_name=VALUES(provider_name),last_completed_on=VALUES(last_completed_on),next_due_on=VALUES(next_due_on)');
    $requirementId = $pdo->prepare('SELECT id FROM inspection_requirements WHERE asset_id=UUID_TO_BIN(?) AND inspection_type=?');
    $booking = $pdo->prepare('INSERT INTO inspection_bookings(inspection_requirement_id,booked_for,service_type,booking_status) VALUES(?,?,?,?)');
    $byExact = []; $byPlant = [];
    $ensureRequirement = static function (string $id, string $type, ?string $provider, ?string $last, ?string $next, int $row) use ($requirement, $requirementId): int {
        $requirement->execute([$id, $type, $provider, $last, $next, 'Live Asset list', $row]);
        $requirementId->execute([$id, $type]); return (int) $requirementId->fetchColumn();
    };
    $addAsset = function (array $record, string $sheet, string $lifecycle = 'active') use (&$summary, &$byExact, &$byPlant, $insert, $property, $ensureRequirement, $booking): string {
        $row = $record['data']; $id = assets_uuid(); $plant = cell_value($row, 'Plant Number', 'Machine No'); $serial = cell_value($row, 'Serial Number'); $year = cell_value($row, 'Year'); $provider = cell_value($row, 'Service/Maintenance Provider');
        $insert->execute(['id'=>$id, 'legacy'=>cell_value($row, 'Register Record ID'), 'old'=>cell_value($row, 'Old Plant No.'), 'plant'=>$plant, 'serial'=>$serial, 'group'=>cell_value($row, 'Group') ?? ($sheet === 'Hoses' ? 'Hose' : null), 'description'=>cell_value($row, 'Plant Description', 'Machine/System') ?? 'Unspecified asset', 'manufacturer'=>cell_value($row, 'Manufacturer'), 'year'=>is_numeric($year) ? (int) $year : null, 'service'=>strtolower((string) cell_value($row, 'Machine in Service')) === 'no' ? 0 : 1, 'lifecycle'=>$lifecycle, 'location'=>cell_value($row, 'Location'), 'sub'=>cell_value($row, 'Sub Location'), 'grid'=>cell_value($row, 'Grid Position'), 'owner'=>cell_value($row, 'Owner'), 'responsible'=>cell_value($row, 'Responsible Person'), 'policy'=>cell_value($row, 'Policy Number'), 'notes'=>cell_value($row, 'Notes'), 'comments'=>cell_value($row, 'Comments'), 'sheet'=>$sheet, 'row'=>$record['row']]);
        $summary['assets_created']++;
        foreach ($row as $column => $value) if (trim((string) $value) !== '') $property->execute([$id, property_key($sheet, $column), trim((string) $value)]);
        if ($sheet === 'Live Asset list') {
            foreach (INSPECTIONS as $type => [$enabled, $last, $next]) {
                $keys = array_values(array_filter([$enabled, $last, $next])); if (cell_value($row, ...$keys) === null) continue;
                $ensureRequirement($id, $type, $provider, excel_date(cell_value($row, $last)), excel_date(cell_value($row, $next)), $record['row']); $summary['requirements_created']++;
            }
            $booked = excel_date(cell_value($row, 'Inspection/service date booked'));
            if ($booked !== null) { $type = cell_value($row, 'Inspection/Service Type Booked') ?? 'Booked service'; $requirementId = $ensureRequirement($id, $type, $provider, null, null, $record['row']); $booking->execute([$requirementId, $booked, $type, cell_value($row, 'Booking Status') ?? 'Booked']); $summary['bookings_created']++; }
            $exact = identity($plant) . '|' . identity($serial); $byExact[$exact][] = $id; if ($plant !== null && $plant !== '') $byPlant[identity($plant)][] = $id;
        }
        return $id;
    };
    foreach ($sheets['Live Asset list'] as $record) $addAsset($record, 'Live Asset list');
    foreach ($sheets['Decommissioned'] as $record) $addAsset($record, 'Decommissioned', 'decommissioned');
    foreach ($sheets['Hoses'] as $record) $addAsset($record, 'Hoses');
    $exception = $pdo->prepare('INSERT INTO workbook_import_exceptions(batch_id,exception_type,source_sheet,source_row_number,source_identifier,details) VALUES(?,?,?,?,?,?)');
    $findAsset = static function (?string $plant, ?string $serial) use (&$byExact, &$byPlant): array { $exact = $byExact[identity($plant) . '|' . identity($serial)] ?? []; if (count($exact) === 1) return [$exact[0], 'exact']; $plants = $byPlant[identity($plant)] ?? []; return count($plants) === 1 ? [$plants[0], 'unique_plant'] : [null, count($plants) > 1 ? 'ambiguous_plant' : 'missing_asset']; };
    foreach ($sheets['F Gas Register'] as $record) {
        $row = $record['data']; [$id, $method] = $findAsset(cell_value($row, 'Plant Number'), cell_value($row, 'Serial Number'));
        if ($id === null) { $summary['f_gas_exceptions']++; $exception->execute([$batchId, 'f_gas_asset_match', 'F Gas Register', $record['row'], cell_value($row, 'Plant Number'), json_encode(['match'=>$method], JSON_THROW_ON_ERROR)]); continue; }
        $summary['f_gas_' . $method . '_match']++; foreach ($row as $column => $value) if (trim((string) $value) !== '') $property->execute([$id, property_key('F Gas Register', $column), trim((string) $value)]);
    }
    $finding = $pdo->prepare('INSERT INTO findings(asset_id,legacy_defect_id,finding_type,hse_priority,finding_text,observation_text,recommendation_text,report_reference,status,action_owner_name,target_completion_on,actual_completion_on,action_progress,engineer_notes,she_notes,source_sheet,source_row_number) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($sheets['Inspection Defects'] as $record) {
        $row = $record['data']; [$id, $method] = $findAsset(cell_value($row, 'Machine No'), cell_value($row, 'Serial number'));
        if ($id === null) { $summary['finding_exceptions']++; $exception->execute([$batchId, 'finding_asset_match', 'Inspection Defects', $record['row'], cell_value($row, 'Defect ID'), json_encode(['match'=>$method, 'machine_no'=>cell_value($row, 'Machine No'), 'serial_number'=>cell_value($row, 'Serial number')], JSON_THROW_ON_ERROR)]); } else $summary['findings_' . $method . '_match']++;
        $finding->execute([$id === null ? null : assets_uuid_bin($id), cell_value($row, 'Defect ID'), cell_value($row, 'Finding Type') ?? 'Defect', cell_value($row, 'HSE Priority'), cell_value($row, 'Defect 1') ?? cell_value($row, 'Obsrvation') ?? 'Unspecified finding', cell_value($row, 'Obsrvation'), cell_value($row, 'Recommendations'), cell_value($row, 'Report No'), strtolower((string) cell_value($row, 'Status')) === 'closed' ? 'closed' : 'open', cell_value($row, 'Action Owner'), excel_date(cell_value($row, 'Target completion Date')), excel_date(cell_value($row, 'Actual Completion Date')), cell_value($row, 'Action Progress'), cell_value($row, 'Enginner notes'), cell_value($row, 'SHE Notes'), 'Inspection Defects', $record['row']]);
        $summary['findings_created']++;
    }
    $summary['raw_rows_preserved'] = array_sum($summary['source_rows']);
    $pdo->prepare('UPDATE workbook_import_batches SET manifest=? WHERE id=?')->execute([json_encode($summary, JSON_THROW_ON_ERROR), $batchId]);
    assets_audit($pdo, 'workbook-import', 'import', 'workbook', $batchId, $summary); $pdo->commit();
    echo json_encode($summary + ['batch_id'=>$batchId, 'archive'=>$archive], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
} catch (Throwable $error) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $error; }
