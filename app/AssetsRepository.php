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
