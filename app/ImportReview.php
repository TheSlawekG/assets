<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';

final class ImportReview
{
    public function __construct(private PDO $pdo) {}

    public function pending(): array
    {
        return $this->pdo->query("SELECT e.id,e.source_sheet,e.source_row_number,e.source_identifier,e.details,
            b.source_filename, f.finding_text
            FROM workbook_import_exceptions e JOIN workbook_import_batches b ON b.id=e.batch_id
            LEFT JOIN findings f ON f.source_sheet=e.source_sheet AND f.source_row_number=e.source_row_number AND f.asset_id IS NULL
            WHERE e.exception_type='finding_asset_match' AND e.resolved_at IS NULL
            ORDER BY e.source_row_number")->fetchAll();
    }

    public function candidates(int $id, string $search): array
    {
        $entry = $this->entry($id);
        $source = json_decode($entry['details'], true, 512, JSON_THROW_ON_ERROR);
        $plant = trim((string)($source['machine_no'] ?? ''));
        $serial = trim((string)($source['serial_number'] ?? ''));
        $sql = 'SELECT BIN_TO_UUID(id) id,plant_number,old_plant_number,serial_number,description,location_name,lifecycle_status
            FROM assets';
        if ($search === '') {
            $query = $this->pdo->prepare($sql." WHERE plant_number=? OR old_plant_number=? OR (serial_number<>'' AND serial_number=?)
                ORDER BY (serial_number=? AND (plant_number=? OR old_plant_number=?)) DESC,
                (plant_number=? OR old_plant_number=?) DESC, description LIMIT 50");
            $query->execute([$plant,$plant,$serial,$serial,$plant,$plant,$plant,$plant]);
        } else {
            $query = $this->pdo->prepare($sql.' WHERE plant_number LIKE ? OR old_plant_number LIKE ? OR serial_number LIKE ? OR description LIKE ? ORDER BY description LIMIT 50');
            $query->execute(array_fill(0,4,'%'.$search.'%'));
        }
        return $query->fetchAll();
    }

    public function resolve(int $id, string $asset, string $reason, string $actor): void
    {
        assets_uuid_bin($asset);
        assets_transaction($this->pdo, function () use ($id,$asset,$reason,$actor): void {
            $entry = $this->entry($id, true);
            $check = $this->pdo->prepare('SELECT 1 FROM assets WHERE id=UUID_TO_BIN(?) FOR UPDATE');
            $check->execute([$asset]);
            if (!$check->fetchColumn()) throw new InvalidArgumentException('Select an existing asset.');
            $finding = $this->pdo->prepare('SELECT id FROM findings WHERE source_sheet=? AND source_row_number=? AND legacy_defect_id <=> ? AND asset_id IS NULL FOR UPDATE');
            $finding->execute([$entry['source_sheet'],$entry['source_row_number'],$entry['source_identifier']]);
            $ids = $finding->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) !== 1) throw new InvalidArgumentException('The source row does not identify one unlinked finding.');
            $this->pdo->prepare('UPDATE findings SET asset_id=UUID_TO_BIN(?) WHERE id=?')->execute([$asset,$ids[0]]);
            $this->pdo->prepare('UPDATE workbook_import_exceptions SET resolved_at=UTC_TIMESTAMP(),resolved_by=? WHERE id=?')->execute([$actor,$id]);
            assets_audit_change($this->pdo,$actor,'link_imported_finding','finding',(string)$ids[0],['asset_id'=>null],[
                'asset_id'=>$asset,'exception_id'=>$id,'reason'=>$reason,'source_sheet'=>$entry['source_sheet'],
                'source_row_number'=>$entry['source_row_number'],
            ]);
        });
    }

    private function entry(int $id, bool $lock = false): array
    {
        $stmt = $this->pdo->prepare("SELECT * FROM workbook_import_exceptions
            WHERE id=? AND exception_type='finding_asset_match' AND resolved_at IS NULL".($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$id]);
        return $stmt->fetch() ?: throw new RuntimeException('Pending import finding not found.');
    }
}
