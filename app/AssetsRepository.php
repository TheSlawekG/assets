<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';

final class AssetsRepository
{
    public function __construct(private PDO $pdo) {}

    public function list(array $filters): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1)); $perPage = min(100, max(10, (int) ($filters['per_page'] ?? 25)));
        $where = ['1=1']; $params = [];
        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') { $where[] = '(a.plant_number LIKE :q OR a.old_plant_number LIKE :q OR a.serial_number LIKE :q OR a.description LIKE :q OR a.manufacturer LIKE :q)'; $params['q'] = '%' . $q . '%'; }
        if (($group = trim((string) ($filters['group'] ?? ''))) !== '') { $where[] = 'a.asset_group=:group'; $params['group'] = $group; }
        $lifecycle = $filters['lifecycle'] ?? 'active';
        if (in_array($lifecycle, ['active', 'decommissioned'], true)) { $where[] = 'a.lifecycle_status=:lifecycle'; $params['lifecycle'] = $lifecycle; }
        $status = trim((string) ($filters['compliance'] ?? ''));
        if ($status !== '') {
            $where[] = match ($status) {
                'overdue' => 'EXISTS (SELECT 1 FROM inspection_requirements ir WHERE ir.asset_id=a.id AND ir.status_override="normal" AND ir.next_due_on < CURDATE())',
                'due_30' => 'EXISTS (SELECT 1 FROM inspection_requirements ir WHERE ir.asset_id=a.id AND ir.status_override="normal" AND ir.next_due_on BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY))',
                'no_date' => 'EXISTS (SELECT 1 FROM inspection_requirements ir WHERE ir.asset_id=a.id AND ir.next_due_on IS NULL)',
                'open_actions' => "EXISTS (SELECT 1 FROM findings f WHERE f.asset_id=a.id AND f.status='open')",
                'overdue_actions' => "EXISTS (SELECT 1 FROM findings f WHERE f.asset_id=a.id AND f.status='open' AND f.target_completion_on<CURDATE())",
                default => '1=1'
            };
        }
        $sqlWhere = implode(' AND ', $where);
        $count = $this->pdo->prepare("SELECT COUNT(*) FROM assets a WHERE $sqlWhere"); $count->execute($params);
        $sort = (string) ($filters['sort'] ?? 'description');
        $sortColumns = ['plant_number' => 'COALESCE(a.plant_number,a.old_plant_number)', 'description' => 'a.description', 'asset_group' => 'a.asset_group', 'location' => 'a.location_name', 'next_due_on' => 'next_due_on', 'compliance' => 'overdue_count'];
        $sortColumn = $sortColumns[$sort] ?? $sortColumns['description'];
        $direction = strtolower((string) ($filters['direction'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
        $sql = "SELECT BIN_TO_UUID(a.id) id,a.plant_number,a.old_plant_number,a.serial_number,a.asset_group,a.description,a.manufacturer,a.lifecycle_status,a.in_service,a.location_name,a.sub_location,a.grid_position, MIN(ir.next_due_on) AS next_due_on, SUM(ir.next_due_on < CURDATE() AND ir.status_override='normal') AS overdue_count FROM assets a LEFT JOIN inspection_requirements ir ON ir.asset_id=a.id WHERE $sqlWhere GROUP BY a.id ORDER BY $sortColumn $direction,a.id LIMIT :limit OFFSET :offset";
        $stmt = $this->pdo->prepare($sql); foreach ($params as $key => $value) $stmt->bindValue(':'.$key, $value); $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT); $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT); $stmt->execute();
        return ['items' => $stmt->fetchAll(), 'page' => $page, 'per_page' => $perPage, 'total' => (int) $count->fetchColumn()];
    }

    public function get(string $id): array
    {
        $asset = $this->pdo->prepare('SELECT BIN_TO_UUID(id) id,legacy_register_record_id,old_plant_number,plant_number,serial_number,asset_group,description,manufacturer,year_manufactured,in_service,lifecycle_status,BIN_TO_UUID(parent_asset_id) parent_asset_id,masterdata_machine_id,location_name,sub_location,grid_position,owner_name,responsible_employee_id,policy_number,notes,comments,source_sheet,source_row_number,created_at,updated_at FROM assets WHERE id=UUID_TO_BIN(?)');
        $asset->execute([$id]); $result = $asset->fetch(); if (!$result) throw new RuntimeException('Asset not found.');
        foreach ([
            'properties' => 'SELECT property_key,property_value FROM asset_properties WHERE asset_id=UUID_TO_BIN(?) ORDER BY property_key',
            'requirements' => 'SELECT id,inspection_type,interval_months,provider_name,last_completed_on,next_due_on,status_override FROM inspection_requirements WHERE asset_id=UUID_TO_BIN(?) ORDER BY next_due_on IS NULL,next_due_on',
            'findings' => 'SELECT id,legacy_defect_id,finding_type,hse_priority,finding_text,status,action_owner_name,target_completion_on,actual_completion_on,action_progress FROM findings WHERE asset_id=UUID_TO_BIN(?) ORDER BY status,target_completion_on',
            'documents' => 'SELECT BIN_TO_UUID(id) id,original_filename,content_type,byte_size,created_at FROM documents WHERE asset_id=UUID_TO_BIN(?) ORDER BY created_at DESC'
        ] as $key => $sql) { $stmt = $this->pdo->prepare($sql); $stmt->execute([$id]); $result[$key] = $stmt->fetchAll(); }
        return $result;
    }

    public function shopfloorAssets(string $query, string $mapStatus = 'all'): array
    {
        $where = ["a.lifecycle_status='active'"]; $params = [];
        if (!in_array($mapStatus, ['all', 'mapped', 'unmapped'], true)) throw new InvalidArgumentException('Invalid map status filter.');
        if ($mapStatus === 'mapped') $where[] = 'amp.asset_id IS NOT NULL';
        if ($mapStatus === 'unmapped') $where[] = 'amp.asset_id IS NULL';
        if ($query !== '') {
            $where[] = '(a.plant_number LIKE :plant_number_query OR a.old_plant_number LIKE :old_plant_number_query OR a.serial_number LIKE :serial_number_query OR a.description LIKE :description_query OR a.manufacturer LIKE :manufacturer_query OR a.asset_group LIKE :asset_group_query OR a.location_name LIKE :location_name_query OR a.sub_location LIKE :sub_location_query OR EXISTS (SELECT 1 FROM asset_properties ap WHERE ap.asset_id=a.id AND ap.property_value LIKE :property_query))';
            $like = '%' . $query . '%';
            $params = [
                'plant_number_query' => $like,
                'old_plant_number_query' => $like,
                'serial_number_query' => $like,
                'description_query' => $like,
                'manufacturer_query' => $like,
                'asset_group_query' => $like,
                'location_name_query' => $like,
                'sub_location_query' => $like,
                'property_query' => $like,
            ];
        }
        $status = "CASE WHEN EXISTS (SELECT 1 FROM inspection_requirements status_ir WHERE status_ir.asset_id=a.id AND status_ir.status_override='normal' AND status_ir.next_due_on<CURDATE()) OR EXISTS (SELECT 1 FROM findings status_f WHERE status_f.asset_id=a.id AND status_f.status='open' AND status_f.target_completion_on<CURDATE()) THEN 'critical' WHEN EXISTS (SELECT 1 FROM inspection_requirements status_ir WHERE status_ir.asset_id=a.id AND status_ir.status_override='normal' AND status_ir.next_due_on BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY)) OR EXISTS (SELECT 1 FROM findings status_f WHERE status_f.asset_id=a.id AND status_f.status='open') THEN 'warning' WHEN NOT EXISTS (SELECT 1 FROM inspection_requirements status_ir WHERE status_ir.asset_id=a.id AND status_ir.status_override='normal' AND status_ir.next_due_on IS NOT NULL) THEN 'unknown' ELSE 'ok' END map_compliance_status";
        $sql = 'SELECT BIN_TO_UUID(a.id) id,a.plant_number,a.old_plant_number,a.serial_number,a.description,a.asset_group,a.location_name,a.sub_location,a.grid_position,MIN(ir.next_due_on) next_due_on,amp.x_percent,amp.y_percent,'.$status.' FROM assets a LEFT JOIN inspection_requirements ir ON ir.asset_id=a.id LEFT JOIN asset_map_positions amp ON amp.asset_id=a.id WHERE '.implode(' AND ', $where).' GROUP BY a.id ORDER BY a.description,a.plant_number LIMIT 1500';
        $statement = $this->pdo->prepare($sql); $statement->execute($params); return $statement->fetchAll();
    }

    public function saveShopfloorPosition(array $input, string $actor): array
    {
        $assetId = (string) ($input['asset_id'] ?? ''); assets_uuid_bin($assetId);
        $x = filter_var($input['x_percent'] ?? null, FILTER_VALIDATE_FLOAT); $y = filter_var($input['y_percent'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($x === false || $y === false || $x < 0 || $x > 100 || $y < 0 || $y > 100) throw new InvalidArgumentException('Map coordinates must be between 0 and 100.');
        $asset = $this->pdo->prepare("SELECT 1 FROM assets WHERE id=UUID_TO_BIN(?) AND lifecycle_status='active'"); $asset->execute([$assetId]); if (!$asset->fetchColumn()) throw new InvalidArgumentException('Only active assets can be placed on the shopfloor map.');
        $existing = $this->pdo->prepare('SELECT 1 FROM asset_map_positions WHERE asset_id=UUID_TO_BIN(?)'); $existing->execute([$assetId]); $action = $existing->fetchColumn() ? 'move' : 'place';
        $statement = $this->pdo->prepare('INSERT INTO asset_map_positions(asset_id,x_percent,y_percent,created_by,updated_by) VALUES(UUID_TO_BIN(?),?,?,?,?) ON DUPLICATE KEY UPDATE x_percent=VALUES(x_percent),y_percent=VALUES(y_percent),updated_by=VALUES(updated_by)');
        $statement->execute([$assetId, $x, $y, $actor, $actor]); assets_audit($this->pdo, $actor, $action, 'shopfloor_position', $assetId, ['x_percent' => $x, 'y_percent' => $y]);
        return ['asset_id' => $assetId, 'x_percent' => $x, 'y_percent' => $y, 'action' => $action];
    }

    public function removeShopfloorPosition(string $assetId, string $actor): void
    {
        assets_uuid_bin($assetId); $statement = $this->pdo->prepare('DELETE FROM asset_map_positions WHERE asset_id=UUID_TO_BIN(?)'); $statement->execute([$assetId]);
        if ($statement->rowCount() !== 1) throw new InvalidArgumentException('The asset has no saved shopfloor position.');
        assets_audit($this->pdo, $actor, 'remove', 'shopfloor_position', $assetId);
    }

    public function save(array $input, string $actor, ?string $id = null): string
    {
        $description = assets_string($input, 'description', 500, true);
        $fields = ['legacy_register_record_id'=>128,'old_plant_number'=>128,'plant_number'=>128,'serial_number'=>255,'asset_group'=>128,'manufacturer'=>255,'location_name'=>255,'sub_location'=>255,'grid_position'=>128,'owner_name'=>255,'policy_number'=>128,'notes'=>10000,'comments'=>10000];
        $values = ['description' => $description]; foreach ($fields as $field => $max) $values[$field] = assets_string($input, $field, $max);
        $values['year_manufactured'] = isset($input['year_manufactured']) && $input['year_manufactured'] !== '' ? filter_var($input['year_manufactured'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1800,'max_range'=>2200]]) : null;
        if ($values['year_manufactured'] === false) throw new InvalidArgumentException('year_manufactured is invalid.');
        $values['in_service'] = !empty($input['in_service']) ? 1 : 0;
        $values['lifecycle_status'] = in_array($input['lifecycle_status'] ?? 'active', ['active','decommissioned'], true) ? $input['lifecycle_status'] : throw new InvalidArgumentException('Invalid lifecycle status.');
        $values['masterdata_machine_id'] = isset($input['masterdata_machine_id']) && $input['masterdata_machine_id'] !== '' ? filter_var($input['masterdata_machine_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : null;
        if ($values['masterdata_machine_id'] === false) throw new InvalidArgumentException('masterdata_machine_id is invalid.');
        if ($id === null) { $id = assets_uuid(); $columns = array_keys($values); $stmt = $this->pdo->prepare('INSERT INTO assets (id,'.implode(',',$columns).',created_by) VALUES (UUID_TO_BIN(:id),'.implode(',',array_map(fn($x)=>':'.$x,$columns)).',:actor)'); $stmt->execute(['id'=>$id,'actor'=>$actor] + $values); assets_audit($this->pdo,$actor,'create','asset',$id); }
        else { $set = implode(',',array_map(fn($x)=>"$x=:$x", array_keys($values))); $stmt=$this->pdo->prepare("UPDATE assets SET $set WHERE id=UUID_TO_BIN(:id)"); $stmt->execute(['id'=>$id]+$values); if (!$stmt->rowCount()) $this->get($id); assets_audit($this->pdo,$actor,'update','asset',$id,array_keys($values)); }
        return $id;
    }
}
