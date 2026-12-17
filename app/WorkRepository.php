<?php
declare(strict_types=1);
require_once __DIR__.'/AssetsRepository.php';

final class WorkRepository
{
    public function __construct(private PDO $pdo) {}

    public static function today(): DateTimeImmutable
    {
        return new DateTimeImmutable('today', new DateTimeZone('Europe/London'));
    }

    public function list(array $filters, string $actor): array
    {
        $groupParams = [];
        $groupCondition = AssetsRepository::groupCondition($filters, $groupParams);
        $common = 'BIN_TO_UUID(a.id) asset_id, COALESCE(a.plant_number,a.old_plant_number) plant_number,
            a.description asset, a.location_name area, a.sub_location';
        $work = $this->pdo->prepare("WITH matching_assets AS (
            SELECT id,plant_number,old_plant_number,description,location_name,sub_location,responsible_employee_id,responsible_person_name
            FROM assets a WHERE a.lifecycle_status='active' AND $groupCondition
            ) SELECT * FROM (
            SELECT 'inspection' kind, r.id, $common, r.source_sheet, r.source_row_number, r.inspection_type title,
                r.next_due_on due, a.responsible_employee_id owner_id, a.responsible_person_name owner,
                NULL priority, NULL review_requested_at, r.interval_months, r.provider_name,
                r.last_completed_on, r.status_override,
                (SELECT e.outcome FROM inspection_events e WHERE e.inspection_requirement_id=r.id ORDER BY e.completed_on DESC,e.id DESC LIMIT 1) latest_outcome
            FROM inspection_requirements r JOIN matching_assets a ON a.id=r.asset_id
            WHERE r.status_override='normal'
            UNION ALL
            SELECT 'action', f.id, $common, f.source_sheet, f.source_row_number, f.finding_text,
                f.target_completion_on, f.action_owner_employee_id, f.action_owner_name,
                f.hse_priority, f.review_requested_at, NULL, NULL, NULL, NULL, NULL
            FROM findings f JOIN matching_assets a ON a.id=f.asset_id
            WHERE f.status='open'
            ) work_items ORDER BY due IS NULL, due, kind, id
        ");
        $work->execute($groupParams);
        $items = $work->fetchAll();
        $bookings = $this->pdo->prepare("
            SELECT b.id,b.inspection_requirement_id,b.booked_for,b.service_type,b.booking_status,b.notes
            FROM inspection_bookings b JOIN inspection_requirements r ON r.id=b.inspection_requirement_id
            JOIN assets a ON a.id=r.asset_id WHERE a.lifecycle_status='active' AND $groupCondition
              AND r.status_override='normal' AND LOWER(b.booking_status) NOT IN ('cancelled','canceled','completed')
            ORDER BY b.booked_for,b.id
        ");
        $bookings->execute($groupParams);
        $byRequirement = [];
        foreach ($bookings->fetchAll() as $booking) $byRequirement[$booking['inspection_requirement_id']][] = $booking;
        $today = self::today()->format('Y-m-d');
        $cutoff = self::today()->modify('+30 days')->format('Y-m-d');
        foreach ($items as &$item) {
            $item['bookings'] = $item['kind'] === 'inspection' ? ($byRequirement[$item['id']] ?? []) : [];
            $item['needs_review'] = $item['kind'] === 'inspection'
                ? (!$item['interval_months'] || $item['latest_outcome'] === 'Fail') : $item['review_requested_at'] !== null;
        }
        unset($item);
        $areas = array_values(array_unique(array_filter(array_column($items, 'area'))));
        natcasesort($areas);
        $owners = [];
        foreach ($items as $item) if ($item['owner_id'] !== null) {
            $owners[$item['owner_id']] = $item['owner'] ?: 'Employee '.$item['owner_id'];
        }
        natcasesort($owners);
        $month = assets_string($filters, 'calendar_month', 7);
        if ($month !== null && !preg_match('/^[0-9]{4}-(0[1-9]|1[0-2])$/D',$month)) throw new InvalidArgumentException('Invalid calendar month.');
        $from = assets_date($filters, 'from');
        $to = assets_date($filters, 'to');
        $dateBy = $filters['date_by'] ?? 'due';
        if (!in_array($dateBy, ['due','booking'], true) || ($from !== null && $to !== null && $from > $to)) {
            throw new InvalidArgumentException('Invalid work date filter.');
        }
        $inRange = static fn(string $date): bool => ($from === null || $date >= $from) && ($to === null || $date <= $to);
        $items = array_values(array_filter($items, static function (array $item) use ($filters, $actor, $today, $cutoff, $month, $from, $to, $dateBy, $inRange): bool {
            $kind = $filters['kind'] ?? '';
            $area = $filters['area'] ?? '';
            $owner = $filters['owner'] ?? '';
            if ($kind !== '' && $item['kind'] !== $kind) return false;
            if ($area !== '' && $item['area'] !== $area) return false;
            if ($owner !== '' && (string)$item['owner_id'] !== ($owner === 'mine' ? $actor : $owner)) return false;
            $due = $item['due'];
            $bookingDates = array_column($item['bookings'],'booked_for');
            $dates = $dateBy === 'booking' ? $bookingDates
                : (($from !== null || $to !== null) ? array_filter([$due]) : array_filter([$due,...$bookingDates]));
            if ($month !== null && !array_filter($dates, static fn(string $date) => str_starts_with($date,$month.'-'))) return false;
            if ($dateBy === 'booking' && !array_filter($bookingDates,$inRange)) return false;
            if ($dateBy === 'due' && ($from !== null || $to !== null) && ($due === null || !$inRange($due))) return false;
            return match ($filters['scope'] ?? '') {
                'agenda' => ($due !== null && $due <= $cutoff) || (bool)array_filter($bookingDates, static fn(string $date) => $date >= $today && $date <= $cutoff),
                'overdue' => $due !== null && $due < $today,
                'due_30' => $due !== null && $due >= $today && $due <= $cutoff,
                'no_date' => $due === null,
                'unassigned' => $item['owner_id'] === null,
                'unbooked' => $item['kind'] === 'inspection' && !array_filter($item['bookings'], static fn(array $b) => $b['booked_for'] >= $today),
                'due_unbooked' => $item['kind'] === 'inspection' && $due !== null && $due >= $today && $due <= $cutoff
                    && !array_filter($bookingDates, static fn(string $date) => $date >= $today),
                'review' => $item['needs_review'],
                'awaiting_review' => $item['review_requested_at'] !== null,
                default => true,
            };
        }));
        if ($dateBy === 'booking') {
            foreach ($items as &$item) {
                $item['bookings'] = array_values(array_filter($item['bookings'], static fn(array $booking): bool =>
                    $inRange($booking['booked_for']) && ($month === null || str_starts_with($booking['booked_for'],$month.'-'))));
            }
            unset($item);
        }
        return ['items'=>$items,'areas'=>array_values($areas),'owners'=>$owners,'today'=>$today,'cutoff'=>$cutoff];
    }

    public function overview(string $actor, bool $canReviewImports, array $filters = []): array
    {
        $groupFilters = array_intersect_key($filters, ['group'=>true,'group_missing'=>true]);
        $work = $this->list($groupFilters, $actor);
        $today = $work['today'];
        $cutoff = $work['cutoff'];
        $start = new DateTimeImmutable($today);
        $weeks = [];
        while ($start->format('Y-m-d') <= $cutoff) {
            $end = min($start->modify('sunday this week')->format('Y-m-d'),$cutoff);
            $weeks[] = ['from'=>$start->format('Y-m-d'),'to'=>$end,'inspection'=>0,'action'=>0,'booking'=>0];
            $start = (new DateTimeImmutable($end))->modify('+1 day');
        }
        $count = static function (string $date, string $series) use (&$weeks): void {
            foreach ($weeks as &$week) {
                if ($date >= $week['from'] && $date <= $week['to']) {
                    $week[$series]++;
                    break;
                }
            }
        };
        $overdue = $visits = [];
        $attention = ['due_unbooked'=>0,'unassigned'=>0,'awaiting_review'=>0];
        foreach ($work['items'] as $item) {
            $summary = array_intersect_key($item,array_flip(['id','asset_id','kind','title','asset','plant_number','due','owner','owner_id','provider_name']));
            $due = $item['due'];
            if ($due !== null) {
                $count($due,$item['kind']);
                if ($due < $today && count($overdue) < 5) $overdue[] = $summary;
            }
            $booked = false;
            foreach ($item['bookings'] as $booking) {
                if ($booking['booked_for'] < $today) continue;
                $booked = true;
                $count($booking['booked_for'],'booking');
                $visits[] = $summary+['booking_id'=>$booking['id'],'booked_for'=>$booking['booked_for']];
            }
            if ($item['kind'] === 'inspection' && !$booked && $due !== null && $due >= $today && $due <= $cutoff) $attention['due_unbooked']++;
            if ($item['owner_id'] === null) $attention['unassigned']++;
            if ($item['review_requested_at'] !== null) $attention['awaiting_review']++;
        }
        usort($visits, static fn(array $a,array $b): int => [$a['booked_for'],$a['booking_id']] <=> [$b['booked_for'],$b['booking_id']]);
        $imports = $canReviewImports ? (int)$this->pdo->query("SELECT COUNT(*) FROM workbook_import_exceptions WHERE exception_type='finding_asset_match' AND resolved_at IS NULL")->fetchColumn() : null;
        return ['counts'=>$this->counts($groupFilters),'today'=>$today,'weeks'=>$weeks,'overdue'=>$overdue,
            'visits'=>array_slice($visits,0,5),'attention'=>$attention,'imports'=>$imports];
    }

    public function counts(array $filters = []): array
    {
        $today = self::today();
        $groupParams = [];
        $groupCondition = AssetsRepository::groupCondition($filters, $groupParams);
        $counts = $this->pdo->prepare("SELECT COUNT(*) total_assets,COALESCE(SUM(a.lifecycle_status='active'),0) active_assets
            FROM assets a WHERE $groupCondition");
        $counts->execute($groupParams);
        $inspections = $this->pdo->prepare("SELECT COALESCE(SUM(r.next_due_on<:today),0) overdue,
            COALESCE(SUM(r.next_due_on BETWEEN :start AND :cutoff),0) due_30,COALESCE(SUM(r.next_due_on IS NULL),0) no_date
            FROM inspection_requirements r JOIN assets a ON a.id=r.asset_id
            WHERE a.lifecycle_status='active' AND r.status_override='normal' AND $groupCondition");
        $inspections->execute($groupParams + ['today'=>$today->format('Y-m-d'),'start'=>$today->format('Y-m-d'),
            'cutoff'=>$today->modify('+30 days')->format('Y-m-d')]);
        $actions = $this->pdo->prepare("SELECT COUNT(*) open_findings,COALESCE(SUM(f.target_completion_on<:today),0) overdue_actions
            FROM findings f JOIN assets a ON a.id=f.asset_id
            WHERE a.lifecycle_status='active' AND f.status='open' AND $groupCondition");
        $actions->execute($groupParams + ['today'=>$today->format('Y-m-d')]);
        return $counts->fetch() + $inspections->fetch() + $actions->fetch();
    }

    public static function nextDue(string $completed, int $months): string
    {
        $date = new DateTimeImmutable($completed);
        $month = $date->modify('first day of this month')->modify("+$months months");
        return $month->format('Y-m-').sprintf('%02d', min((int)$date->format('j'), (int)$month->format('t')));
    }

    public function assignAsset(string $asset, ?int $employeeId, ?string $personName, string $actor): void
    {
        assets_uuid_bin($asset);
        assets_transaction($this->pdo, function () use ($asset,$employeeId,$personName,$actor): void {
            $get = $this->pdo->prepare('SELECT description,responsible_employee_id,responsible_person_name FROM assets WHERE id=UUID_TO_BIN(?) FOR UPDATE');
            $get->execute([$asset]);
            $before = $get->fetch();
            if (!$before) throw new RuntimeException('Asset not found.');
            if ((string)$before['responsible_employee_id'] === (string)$employeeId && $before['responsible_person_name'] === $personName) return;
            $this->pdo->prepare('UPDATE assets SET responsible_employee_id=?,responsible_person_name=? WHERE id=UUID_TO_BIN(?)')->execute([$employeeId,$personName,$asset]);
            assets_audit_change($this->pdo,$actor,'assign','asset',$asset,$before,['responsible_employee_id'=>$employeeId,'responsible_person_name'=>$personName]);
            if ($employeeId !== null && (int)$before['responsible_employee_id'] !== $employeeId) {
                assets_enqueue_notification($this->pdo,'asset_assigned',$employeeId,['asset_id'=>$asset,'asset_description'=>$before['description'],'item_id'=>$asset]);
            }
        });
    }

    public function setInService(string $asset, bool $inService, string $reason, string $actor): void
    {
        assets_uuid_bin($asset);
        assets_transaction($this->pdo, function () use ($asset,$inService,$reason,$actor): void {
            $get = $this->pdo->prepare('SELECT in_service,lifecycle_status FROM assets WHERE id=UUID_TO_BIN(?) FOR UPDATE');
            $get->execute([$asset]);
            $before = $get->fetch();
            if (!$before) throw new RuntimeException('Asset not found.');
            if ($before['lifecycle_status'] !== 'active') throw new InvalidArgumentException('Service status can only be set for assets in the live register.');
            if ((bool)$before['in_service'] === $inService) return;
            $this->pdo->prepare('UPDATE assets SET in_service=? WHERE id=UUID_TO_BIN(?)')->execute([(int)$inService,$asset]);
            assets_audit_change($this->pdo,$actor,'change_service_status','asset',$asset,
                ['in_service'=>(bool)$before['in_service']],['in_service'=>$inService,'reason'=>$reason]);
        });
    }

    public function saveBooking(?int $requirement, ?int $id, array $input, string $actor): int
    {
        $after = ['booked_for'=>assets_date($input,'booked_for',true),
            'service_type'=>assets_string($input,'service_type',128,true),
            'booking_status'=>assets_string($input,'booking_status',64,true),'notes'=>assets_string($input,'notes',10000)];
        return assets_transaction($this->pdo, function () use ($requirement,$id,$after,$actor): int {
            $before = null;
            if ($id === null) {
                $get = $this->pdo->prepare('SELECT BIN_TO_UUID(asset_id) FROM inspection_requirements WHERE id=?');
                $get->execute([$requirement]);
                $asset = $get->fetchColumn();
                if (!$asset) throw new RuntimeException('Inspection requirement not found.');
                $this->pdo->prepare('INSERT INTO inspection_bookings(inspection_requirement_id,booked_for,service_type,booking_status,notes) VALUES(?,?,?,?,?)')
                    ->execute([$requirement,...array_values($after)]);
                $id = (int)$this->pdo->lastInsertId();
            } else {
                $get = $this->pdo->prepare('SELECT b.booked_for,b.service_type,b.booking_status,b.notes,b.inspection_requirement_id,BIN_TO_UUID(r.asset_id) asset_id
                    FROM inspection_bookings b JOIN inspection_requirements r ON r.id=b.inspection_requirement_id WHERE b.id=? FOR UPDATE');
                $get->execute([$id]);
                $before = $get->fetch();
                if (!$before) throw new RuntimeException('Inspection booking not found.');
                $asset = $before['asset_id'];
                $requirement = $before['inspection_requirement_id'];
                $this->pdo->prepare('UPDATE inspection_bookings SET booked_for=?,service_type=?,booking_status=?,notes=? WHERE id=?')
                    ->execute([...array_values($after),$id]);
            }
            assets_audit_change($this->pdo,$actor,$before === null?'create':'update','inspection_booking',(string)$id,
                $before,$after+['asset_id'=>$asset,'inspection_requirement_id'=>$requirement]);
            return $id;
        });
    }

    public function updateFinding(int $id, array $input, string $actor, bool $planning, ?array $owner): void
    {
        assets_transaction($this->pdo, function () use ($id,$input,$actor,$planning,$owner): void {
            $get = $this->pdo->prepare('SELECT BIN_TO_UUID(asset_id) asset_id, status, finding_text, action_owner_employee_id,
                action_owner_name,target_completion_on,hse_priority,action_progress,engineer_notes FROM findings WHERE id=? FOR UPDATE');
            $get->execute([$id]);
            $before = $get->fetch();
            if (!$before || !$before['asset_id']) throw new RuntimeException('Linked action not found.');
            if ($before['status'] !== 'open') throw new InvalidArgumentException('This action is closed.');
            if ($planning) {
                [$ownerId,$ownerName] = $owner ?? [$before['action_owner_employee_id'],$before['action_owner_name']];
                $after = ['action_owner_employee_id'=>$ownerId,'action_owner_name'=>$ownerName,
                    'target_completion_on'=>assets_date($input,'target_completion_on'),'hse_priority'=>assets_string($input,'hse_priority',64)];
                $this->pdo->prepare('UPDATE findings SET action_owner_employee_id=?,action_owner_name=?,target_completion_on=?,hse_priority=? WHERE id=?')
                    ->execute([...array_values($after),$id]);
                if ($ownerId !== null && (int)$before['action_owner_employee_id'] !== (int)$ownerId) {
                    $asset = $this->pdo->prepare('SELECT description FROM assets WHERE id=UUID_TO_BIN(?)');
                    $asset->execute([$before['asset_id']]);
                    assets_enqueue_notification($this->pdo,'action_assigned',(int)$ownerId,[
                        'asset_id'=>$before['asset_id'],'asset_description'=>$asset->fetchColumn(),'item_id'=>$id,
                        'action_text'=>$before['finding_text'],'due_date'=>$after['target_completion_on'],
                    ]);
                }
            } else {
                $after = ['action_progress'=>assets_string($input,'action_progress',64),'engineer_notes'=>assets_string($input,'engineer_notes',10000)];
                $this->pdo->prepare('UPDATE findings SET action_progress=?,engineer_notes=? WHERE id=?')->execute([...array_values($after),$id]);
            }
            assets_audit_change($this->pdo,$actor,$planning?'update_plan':'update_progress','finding',(string)$id,
                array_intersect_key($before,$after),$after+['asset_id'=>$before['asset_id']]);
        });
    }

    public function complete(int $id, array $input, array $actor, ?DocumentUpload $upload = null): array
    {
        $date = assets_date($input, 'completed_on', true);
        $outcome = assets_string($input, 'outcome', 64, true);
        $report = assets_string($input, 'report_reference', 255);
        $notes = assets_string($input, 'notes', 10000);
        $override = assets_date($input, 'next_due_on');
        $reason = assets_string($input, 'override_reason', 1000);
        if ($date > self::today()->format('Y-m-d')) throw new InvalidArgumentException('Completion cannot be in the future.');
        if (!in_array($outcome, ['Pass','Fail','Completed'], true)) throw new InvalidArgumentException('Select an inspection outcome.');
        if ($override !== null && ($actor['role'] !== 'compliance_manager' || !$reason || $override <= $date || $outcome === 'Fail')) {
            throw new InvalidArgumentException('A manager must provide a reason and a valid next due date for a successful inspection.');
        }
        return assets_transaction($this->pdo, function () use ($id,$actor,$date,$outcome,$report,$notes,$override,$reason,$upload): array {
            $get = $this->pdo->prepare('SELECT BIN_TO_UUID(asset_id) asset_id,interval_months,last_completed_on,next_due_on FROM inspection_requirements WHERE id=? FOR UPDATE');
            $get->execute([$id]);
            $before = $get->fetch();
            if (!$before) throw new RuntimeException('Inspection requirement not found.');
            $repeat = $this->pdo->prepare('SELECT id FROM inspection_events WHERE inspection_requirement_id=? AND completed_on=?
                AND outcome=? AND report_reference <=> ? AND notes <=> ? AND completed_by=? ORDER BY id DESC LIMIT 1');
            $repeat->execute([$id,$date,$outcome,$report,$notes,$actor['id']]);
            $event = $repeat->fetchColumn();
            if ($event && ($override === null || $override === $before['next_due_on'])) {
                $upload?->save($this->pdo,$before['asset_id'],$actor['id'],(int)$event,deduplicate:true);
                return ['id'=>(int)$event,'next_due_on'=>$before['next_due_on'],'needs_review'=>$outcome === 'Fail' || !$before['interval_months']];
            }
            $historical = $before['last_completed_on'] !== null && $date < $before['last_completed_on'];
            $next = $before['next_due_on'];
            if ($historical && $override !== null) throw new InvalidArgumentException('A historical inspection cannot change the current schedule.');
            if (!$before['interval_months'] && $override !== null) throw new InvalidArgumentException('Set the interval on the requirement before overriding a current inspection date.');
            if (!$historical && $outcome !== 'Fail') {
                $next = $override ?? ($before['interval_months'] ? self::nextDue($date, (int)$before['interval_months']) : $next);
                $this->pdo->prepare('UPDATE inspection_requirements SET last_completed_on=?,next_due_on=? WHERE id=?')->execute([$date,$next,$id]);
            }
            $this->pdo->prepare('INSERT INTO inspection_events(inspection_requirement_id,completed_on,outcome,report_reference,notes,completed_by) VALUES(?,?,?,?,?,?)')
                ->execute([$id,$date,$outcome,$report,$notes,$actor['id']]);
            $event = (int)$this->pdo->lastInsertId();
            assets_audit_change($this->pdo,$actor['id'],'complete','inspection_event',(string)$event,$before,[
                'asset_id'=>$before['asset_id'],'requirement_id'=>$id,'completed_on'=>$date,'next_due_on'=>$next,
                'outcome'=>$outcome,'report_reference'=>$report,'override_reason'=>$reason,
            ]);
            $upload?->save($this->pdo,$before['asset_id'],$actor['id'],$event);
            return ['id'=>$event,'next_due_on'=>$next,'needs_review'=>$outcome === 'Fail' || !$before['interval_months']];
        });
    }
}
