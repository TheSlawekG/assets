<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/AssetsRepository.php';

if (PHP_SAPI !== 'cli') exit(1);
$options = getopt('', ['source-sha256:', 'apply:']);
$sha = $options['source-sha256'] ?? '';
if (!is_string($sha) || !preg_match('/^[0-9a-f]{64}$/D',$sha)) {
    fwrite(STDERR,"Usage: php scripts/reconcile-asset-ownership.php --source-sha256=HASH [--apply=PREVIEW_HASH]\n");
    exit(2);
}

function normaliseName(string $name): string
{
    $name = trim(preg_replace('/\s+/u',' ',$name) ?? $name);
    return function_exists('mb_strtolower') ? mb_strtolower($name,'UTF-8') : strtolower($name);
}

$pdo = assets_db();
$batches = $pdo->query('SELECT id,source_sha256 FROM workbook_import_batches WHERE applied_at IS NOT NULL')->fetchAll();
if (count($batches) !== 1 || $batches[0]['source_sha256'] !== $sha) {
    throw new RuntimeException('Expected one applied workbook batch matching the supplied checksum.');
}
$employees = (new AssetsRepository($pdo))->employees();
if (!$employees) throw new RuntimeException('MasterData employee directory is empty. No changes were applied.');
$names = $byId = [];
foreach ($employees as $employee) {
    $names[normaliseName($employee['display_name'])][] = $employee;
    $byId[$employee['employee_id']] = $employee['display_name'];
}

$summarise = function () use ($pdo,$batches,$names,$byId): array {
    $history = [];
    $audit = $pdo->query("SELECT entity_id,action,details FROM audit_log
        WHERE entity_type='asset' AND action IN ('assign','update') ORDER BY id");
    foreach ($audit as $entry) {
        $details = json_decode($entry['details'] ?? '{}',true,512,JSON_THROW_ON_ERROR);
        $before = $details['before'] ?? [];
        $after = $details['after'] ?? [];
        $id = strtolower($entry['entity_id']);
        if ($entry['action'] === 'assign' || (string)($before['responsible_employee_id'] ?? '') !== (string)($after['responsible_employee_id'] ?? '')) {
            $history[$id]['assigned'] = true;
        }
        if (array_key_exists('owner_name',$after) && ($before['owner_name'] ?? null) !== $after['owner_name']) {
            $legacyAssignment = $entry['action'] === 'assign' || (
                !array_key_exists('responsible_person_name',$after) && !empty($after['responsible_employee_id'])
            );
            $history[$id]['owner_action'] = $legacyAssignment ? 'legacy_assignment' : 'manual_edit';
            $history[$id]['owner_after'] = $after['owner_name'];
        }
    }

    $stmt = $pdo->prepare("SELECT BIN_TO_UUID(a.id) id,a.plant_number,a.source_sheet,a.source_row_number,a.owner_name,
        a.responsible_employee_id,a.responsible_person_name,s.headers,s.cells FROM assets a
        JOIN workbook_import_source_rows s ON s.batch_id=? AND s.source_sheet=a.source_sheet AND s.source_row_number=a.source_row_number
        WHERE a.created_by='workbook-import' ORDER BY a.id");
    $stmt->execute([$batches[0]['id']]);
    $stats = ['assets_checked'=>0,'owners_corrected'=>0,'employee_links_added'=>0,'existing_assignments_preserved'=>0,
        'unmatched_names'=>0,'ambiguous_names'=>0,'assets_to_update'=>0];
    $changes = $examples = $review = [];
    foreach ($stmt as $asset) {
        $stats['assets_checked']++;
        $headers = json_decode($asset['headers'],true,512,JSON_THROW_ON_ERROR);
        $cells = json_decode($asset['cells'],true,512,JSON_THROW_ON_ERROR);
        $source = [];
        foreach ($headers as $column=>$header) $source[normaliseName($header)] = trim((string)($cells[$column] ?? ''));
        $sourceOwner = ($source['owner'] ?? '') !== '' ? $source['owner'] : null;
        $sourcePerson = ($source['responsible person'] ?? '') !== '' ? $source['responsible person'] : null;
        $before = [
            'owner_name'=>$asset['owner_name'],
            'responsible_employee_id'=>$asset['responsible_employee_id'] === null ? null : (int)$asset['responsible_employee_id'],
            'responsible_person_name'=>$asset['responsible_person_name'],
        ];
        $after = $before;
        $prior = $history[$asset['id']] ?? [];
        $ownerAction = $prior['owner_action'] ?? null;
        if (($ownerAction === null && $before['owner_name'] === ($sourceOwner ?? $sourcePerson))
            || ($ownerAction === 'legacy_assignment' && $before['owner_name'] === $prior['owner_after'])) {
            $after['owner_name'] = $sourceOwner;
        }
        if ($before['responsible_employee_id'] !== null || ($prior['assigned'] ?? false)) {
            $stats['existing_assignments_preserved']++;
            $employee = $before['responsible_employee_id'];
            if ($employee !== null) {
                $legacyName = $ownerAction === 'legacy_assignment' ? $prior['owner_after'] : null;
                $after['responsible_person_name'] ??= $byId[$employee] ?? $legacyName;
            }
        } elseif ($sourcePerson !== null) {
            $matches = $names[normaliseName($sourcePerson)] ?? [];
            $after['responsible_person_name'] = $sourcePerson;
            if (count($matches) === 1) {
                $after['responsible_employee_id'] = $matches[0]['employee_id'];
                $after['responsible_person_name'] = $matches[0]['display_name'];
                $stats['employee_links_added']++;
            } else {
                $reason = !$matches ? 'unmatched_names' : 'ambiguous_names';
                $stats[$reason]++;
                $review[$sourcePerson] = $reason;
            }
        }
        if ($after['owner_name'] !== $before['owner_name']) $stats['owners_corrected']++;
        if ($asset['plant_number'] === 'D02' && $asset['source_sheet'] === 'Live Asset list') {
            $examples[] = ['plant_number'=>'D02','source_row_number'=>$asset['source_row_number'],'result'=>$after];
        }
        if ($after !== $before) {
            $changes[] = ['id'=>$asset['id'],'before'=>$before,'after'=>$after,
                'source_sheet'=>$asset['source_sheet'],'source_row_number'=>$asset['source_row_number']];
        }
    }
    if ($stats['assets_checked'] === 0) throw new RuntimeException('No imported assets join to the preserved source rows.');
    $stats['assets_to_update'] = count($changes);
    return [$changes,$stats,$examples,$review];
};

[$changes,$stats,$examples,$review] = $summarise();
$preview = hash('sha256',json_encode([$sha,$changes],JSON_THROW_ON_ERROR));
if (isset($options['apply'])) {
    if (!is_string($options['apply']) || !hash_equals($preview,$options['apply'])) {
        throw new RuntimeException('The ownership preview has changed. Review a fresh preview before applying.');
    }
    assets_transaction($pdo, static function () use ($pdo,$changes,$sha,$summarise,$preview): void {
        $pdo->query("SELECT id FROM assets WHERE created_by='workbook-import' FOR UPDATE")->fetchAll();
        if (hash('sha256',json_encode([$sha,$summarise()[0]],JSON_THROW_ON_ERROR)) !== $preview) {
            throw new RuntimeException('Asset ownership changed during the correction. Review a fresh preview.');
        }
        $update = $pdo->prepare('UPDATE assets SET owner_name=?,responsible_employee_id=?,responsible_person_name=? WHERE id=UUID_TO_BIN(?)');
        foreach ($changes as $change) {
            $update->execute([...array_values($change['after']),$change['id']]);
            assets_audit_change($pdo,'workbook-ownership-correction','reconcile_workbook_ownership','asset',$change['id'],$change['before'],
                $change['after']+['source_sha256'=>$sha,'source_sheet'=>$change['source_sheet'],'source_row_number'=>$change['source_row_number']]);
        }
    });
}
echo json_encode(['mode'=>isset($options['apply'])?'applied':'preview','preview_hash'=>$preview,'counts'=>$stats,
    'D02'=>$examples,'names_to_review'=>$review],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";
