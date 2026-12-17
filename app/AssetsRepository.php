<?php
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/Auth.php';

final class AssetsRepository
{
    public function __construct(private PDO $pdo) {}

    public function groups(): array
    {
        return $this->pdo->query("SELECT CONVERT(MIN(CAST(TRIM(asset_group) AS BINARY)) USING utf8mb4) AS group_name
            FROM assets WHERE TRIM(asset_group) <> ''
            GROUP BY CAST(LOWER(TRIM(asset_group)) AS BINARY)
            ORDER BY group_name COLLATE utf8mb4_unicode_ci, CAST(group_name AS BINARY)")->fetchAll(PDO::FETCH_COLUMN);
    }

    public static function groupCondition(array $filters, array &$params): string
    {
        if (isset($filters['group']) && !is_string($filters['group'])) {
            throw new InvalidArgumentException('Invalid asset group filter.');
        }
        $group = assets_string($filters, 'group', 128);
        if (($filters['group_missing'] ?? '') === '1') {
            return "NULLIF(TRIM(a.asset_group), '') IS NULL";
        }
        if ($group === null) return '1=1';

        $params['group'] = $group;
        return 'CAST(LOWER(TRIM(a.asset_group)) AS BINARY) = CAST(LOWER(:group) AS BINARY)';
    }

    public function list(array $filters, bool $export = false): array
    {
        $page = max(1, (int) ($filters['page'] ?? 1)); $perPage = min(100, max(10, (int) ($filters['per_page'] ?? 25)));
        $where = ['1=1']; $params = [];
        if (($q = trim((string) ($filters['q'] ?? ''))) !== '') {
            $where[] = '(a.plant_number LIKE :plant_number_query OR a.old_plant_number LIKE :old_plant_number_query OR a.serial_number LIKE :serial_number_query OR a.description LIKE :description_query OR a.manufacturer LIKE :manufacturer_query)';
            $like = '%' . $q . '%';
            $params += [
                'plant_number_query' => $like,
                'old_plant_number_query' => $like,
                'serial_number_query' => $like,
                'description_query' => $like,
                'manufacturer_query' => $like,
            ];
        }
        $where[] = self::groupCondition($filters, $params);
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
        $extra = $export ? 'a.source_sheet,a.source_row_number,a.owner_name,a.responsible_employee_id,a.responsible_person_name,' : '';
        $paging = $export ? '' : ' LIMIT :limit OFFSET :offset';
        $sql = "SELECT BIN_TO_UUID(a.id) id,a.plant_number,a.old_plant_number,a.serial_number,a.asset_group,a.description,a.manufacturer,a.lifecycle_status,a.in_service,a.location_name,a.sub_location,a.grid_position,$extra MIN(ir.next_due_on) AS next_due_on, SUM(ir.next_due_on < CURDATE() AND ir.status_override='normal') AS overdue_count FROM assets a LEFT JOIN inspection_requirements ir ON ir.asset_id=a.id WHERE $sqlWhere GROUP BY a.id ORDER BY $sortColumn $direction,a.id$paging";
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) $stmt->bindValue(':'.$key, $value);
        if (!$export) {
            $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
            $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        }
        $stmt->execute();
        return ['items' => $stmt->fetchAll(), 'page' => $page, 'per_page' => $perPage, 'total' => (int) $count->fetchColumn()];
    }

    public function get(string $id): array
    {
        $asset = $this->pdo->prepare('SELECT BIN_TO_UUID(id) id,legacy_register_record_id,old_plant_number,plant_number,serial_number,asset_group,description,manufacturer,year_manufactured,in_service,lifecycle_status,BIN_TO_UUID(parent_asset_id) parent_asset_id,masterdata_machine_id,location_name,sub_location,grid_position,owner_name,responsible_employee_id,responsible_person_name,policy_number,notes,comments,source_sheet,source_row_number,created_at,updated_at FROM assets WHERE id=UUID_TO_BIN(?)');
        $asset->execute([$id]); $result = $asset->fetch(); if (!$result) throw new RuntimeException('Asset not found.');
        foreach ([
            'properties' => 'SELECT property_key,property_value FROM asset_properties WHERE asset_id=UUID_TO_BIN(?) ORDER BY property_key',
            'requirements' => 'SELECT id,inspection_type,interval_months,provider_name,last_completed_on,next_due_on,status_override FROM inspection_requirements WHERE asset_id=UUID_TO_BIN(?) ORDER BY next_due_on IS NULL,next_due_on',
            'events' => 'SELECT ie.id,ie.inspection_requirement_id,ir.inspection_type,ie.completed_on,ie.outcome,ie.report_reference,ie.notes,ie.completed_by,ie.created_at FROM inspection_events ie JOIN inspection_requirements ir ON ir.id=ie.inspection_requirement_id WHERE ir.asset_id=UUID_TO_BIN(?) ORDER BY ie.completed_on DESC,ie.id DESC',
            'bookings' => 'SELECT ib.id,ib.inspection_requirement_id,ir.inspection_type,ib.booked_for,ib.service_type,ib.booking_status,ib.notes FROM inspection_bookings ib JOIN inspection_requirements ir ON ir.id=ib.inspection_requirement_id WHERE ir.asset_id=UUID_TO_BIN(?) ORDER BY ib.booked_for DESC,ib.id DESC',
            'findings' => 'SELECT id,inspection_event_id,review_requested_at,legacy_defect_id,finding_type,hse_priority,finding_text,status,action_owner_name,action_owner_employee_id,target_completion_on,actual_completion_on,action_progress,engineer_notes,she_notes FROM findings WHERE asset_id=UUID_TO_BIN(?) ORDER BY status,target_completion_on',
            'documents' => 'SELECT BIN_TO_UUID(id) id,inspection_event_id,finding_id,original_filename,content_type,byte_size,created_at FROM documents WHERE asset_id=UUID_TO_BIN(?) ORDER BY created_at DESC'
        ] as $key => $sql) { $stmt = $this->pdo->prepare($sql); $stmt->execute([$id]); $result[$key] = $stmt->fetchAll(); }
        return $result;
    }

    public function audit(string $assetId, array $filters = []): array
    {
        assets_uuid_bin($assetId);
        $where = ["(entity_type IN ('asset','shopfloor_position') AND entity_id=:entity_asset)
            OR JSON_UNQUOTE(JSON_EXTRACT(details,'$.asset_id'))=:detail_asset
            OR JSON_UNQUOTE(JSON_EXTRACT(details,'$.before.asset_id'))=:before_asset
            OR JSON_UNQUOTE(JSON_EXTRACT(details,'$.after.asset_id'))=:after_asset"];
        $assetId = strtolower($assetId);
        $params = array_fill_keys(['entity_asset', 'detail_asset', 'before_asset', 'after_asset'], $assetId);
        if (($actor = trim((string)($filters['actor'] ?? ''))) !== '') { $where[] = 'actor_id=:actor'; $params['actor'] = $actor; }
        if (($action = trim((string)($filters['action'] ?? ''))) !== '') { $where[] = 'action=:action'; $params['action'] = $action; }
        if (($from = trim((string)($filters['from'] ?? ''))) !== '') { $where[] = 'created_at>=:from'; $params['from'] = $from.' 00:00:00'; }
        if (($to = trim((string)($filters['to'] ?? ''))) !== '') { $where[] = 'created_at<:to'; $params['to'] = (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00'); }
        $statement = $this->pdo->prepare('SELECT id,actor_id,action,entity_type,entity_id,details,created_at FROM audit_log WHERE '.implode(' AND ', array_map(static fn($part) => '('.$part.')', $where)).' ORDER BY id DESC LIMIT 200');
        $statement->execute($params); $items = $statement->fetchAll();
        foreach ($items as &$item) $item['details'] = $item['details'] ? json_decode((string)$item['details'], true, 512, JSON_THROW_ON_ERROR) : null;
        return $items;
    }

    public function employees(): array
    {
        $employees = assets_masterdata_employees();
        return array_values(array_filter(array_map(static function ($employee): ?array {
            if (!is_array($employee) || !isset($employee['employee_id'], $employee['display_name'])) return null;
            return ['employee_id' => (int)$employee['employee_id'], 'display_name' => (string)$employee['display_name']];
        }, $employees)));
    }

    public function shopfloorAssets(string $query, string $mapStatus = 'all', array $filters = []): array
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
        $where[] = self::groupCondition($filters, $params);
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
        $statement->execute([$assetId, $x, $y, $actor, $actor]); assets_audit($this->pdo, $actor, $action, 'shopfloor_position', $assetId, ['asset_id' => $assetId, 'x_percent' => $x, 'y_percent' => $y]);
        return ['asset_id' => $assetId, 'x_percent' => $x, 'y_percent' => $y, 'action' => $action];
    }

    public function removeShopfloorPosition(string $assetId, string $actor): void
    {
        assets_uuid_bin($assetId); $statement = $this->pdo->prepare('DELETE FROM asset_map_positions WHERE asset_id=UUID_TO_BIN(?)'); $statement->execute([$assetId]);
        if ($statement->rowCount() !== 1) throw new InvalidArgumentException('The asset has no saved shopfloor position.');
        assets_audit($this->pdo, $actor, 'remove', 'shopfloor_position', $assetId, ['asset_id' => $assetId]);
    }

    public function save(array $input, string $actor, ?string $id = null): string
    {
        $description = assets_string($input, 'description', 500, true);
        $fields = ['legacy_register_record_id'=>128,'old_plant_number'=>128,'plant_number'=>128,'serial_number'=>255,'asset_group'=>128,'manufacturer'=>255,'location_name'=>255,'sub_location'=>255,'grid_position'=>128,'owner_name'=>255,'policy_number'=>128,'notes'=>10000,'comments'=>10000];
        if ($id === null && isset($input['asset_group']) && !is_string($input['asset_group'])) {
            throw new InvalidArgumentException('Select an existing group or No group.');
        }
        $values = ['description' => $description]; foreach ($fields as $field => $max) $values[$field] = assets_string($input, $field, $max);
        if ($id === null && $values['asset_group'] !== null && !in_array($values['asset_group'], $this->groups(), true)) {
            throw new InvalidArgumentException('Select an existing group or No group.');
        }
        $values['year_manufactured'] = isset($input['year_manufactured']) && $input['year_manufactured'] !== '' ? filter_var($input['year_manufactured'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1800,'max_range'=>2200]]) : null;
        if ($values['year_manufactured'] === false) throw new InvalidArgumentException('year_manufactured is invalid.');
        $values['in_service'] = !empty($input['in_service']) ? 1 : 0;
        $values['lifecycle_status'] = in_array($input['lifecycle_status'] ?? 'active', ['active','decommissioned'], true) ? $input['lifecycle_status'] : throw new InvalidArgumentException('Invalid lifecycle status.');
        $values['masterdata_machine_id'] = isset($input['masterdata_machine_id']) && $input['masterdata_machine_id'] !== '' ? filter_var($input['masterdata_machine_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : null;
        if ($values['masterdata_machine_id'] === false) throw new InvalidArgumentException('masterdata_machine_id is invalid.');
        $values['responsible_employee_id'] = isset($input['responsible_employee_id']) && $input['responsible_employee_id'] !== '' ? filter_var($input['responsible_employee_id'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) : null;
        if ($values['responsible_employee_id'] === false) throw new InvalidArgumentException('responsible_employee_id is invalid.');
        if ($values['responsible_employee_id'] !== null) {
            $names = array_column($this->employees(),'display_name','employee_id');
            $values['responsible_person_name'] = $names[$values['responsible_employee_id']] ?? throw new InvalidArgumentException('Select an active MasterData employee.');
        } else {
            $values['responsible_person_name'] = null;
        }
        if ($id !== null) {
            foreach (['owner_name','lifecycle_status','in_service'] as $field) {
                if (!array_key_exists($field,$input)) unset($values[$field]);
            }
            if (!array_key_exists('responsible_employee_id',$input)) {
                unset($values['responsible_employee_id'],$values['responsible_person_name']);
            }
        }
        return assets_transaction($this->pdo, function () use ($id,$actor,$values,$description): string {
            $before = null;
            if ($id === null) {
                $id = assets_uuid();
                $columns = array_keys($values);
                $stmt = $this->pdo->prepare('INSERT INTO assets (id,'.implode(',',$columns).',created_by) VALUES (UUID_TO_BIN(:id),'.implode(',',array_map(fn($key)=>':'.$key,$columns)).',:actor)');
                $stmt->execute(['id'=>$id,'actor'=>$actor]+$values);
            } else {
                assets_uuid_bin($id);
                $get = $this->pdo->prepare('SELECT '.implode(',',array_keys($values)).' FROM assets WHERE id=UUID_TO_BIN(?) FOR UPDATE');
                $get->execute([$id]);
                $before = $get->fetch();
                if (!$before) throw new RuntimeException('Asset not found.');
                if (isset($values['in_service']) && $values['in_service'] !== (int)$before['in_service']) {
                    throw new InvalidArgumentException('Use the service status control to change whether an asset is in service.');
                }
                $set = implode(',',array_map(fn($key)=>"$key=:$key",array_keys($values)));
                $this->pdo->prepare("UPDATE assets SET $set WHERE id=UUID_TO_BIN(:id)")->execute(['id'=>$id]+$values);
            }
            assets_audit_change($this->pdo,$actor,$before === null?'create':'update','asset',$id,$before,$values);
            $owner = $values['responsible_employee_id'] ?? null;
            if ($owner !== null && $owner !== (int)($before['responsible_employee_id'] ?? 0)) {
                assets_enqueue_notification($this->pdo,'asset_assigned',$owner,['asset_id'=>$id,'asset_description'=>$description,'item_id'=>$id]);
            }
            return $id;
        });
    }
}
