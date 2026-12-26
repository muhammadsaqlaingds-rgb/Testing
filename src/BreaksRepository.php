<?php
declare(strict_types=1);

use MongoDB\BSON\{ObjectId, UTCDateTime};

final class BreaksRepository
{
    private string $breaks;
    private string $breakTypes;
    private string $shiftsDef;
    private string $shiftAttendances;
    private string $employees;
    private string $shiftHistory;

    public function __construct()
    {
        $this->breaks = Database::cfg('user_breaks_coll');
        $this->breakTypes = Database::cfg('break_types_coll');
        $this->shiftsDef = Database::cfg('shifts_def_coll');
        $this->shiftAttendances = Database::cfg('shifts_coll');
        $this->employees = Database::cfg('employees_coll');
        $this->shiftHistory = Database::cfg('shift_history_coll');
    }

    /** Return all BreakType records as [['id' => ..., 'name' => ...], ...]. */
    public function breakTypes(): array
    {
        $rows = Database::find($this->breakTypes, [], ['sort' => ['Name' => 1]]);
        return array_map(fn($r) => [
            'id'   => (string)$r['_id'],
            'name' => (string)($r['Name'] ?? ''),
        ], $rows);
    }

    /** Load all shift definitions indexed by both string(_id) and code. */
    private function shiftsMap(): array
    {
        $rows = Database::find($this->shiftsDef, []);
        $byId = [];
        $byCode = [];
        foreach ($rows as $r) {
            $item = [
                'id'              => (string)$r['_id'],
                'name'            => (string)($r['name'] ?? ''),
                'code'            => (string)($r['code'] ?? ''),
                'startTime'       => (string)($r['startTime'] ?? '21:00'),
                'endTime'         => (string)($r['endTime'] ?? '06:00'),
                'crossesMidnight' => (bool)($r['crossesMidnight'] ?? false),
            ];
            $byId[$item['id']] = $item;
            if ($item['code'] !== '') {
                $byCode[$item['code']] = $item;
            }
        }
        return [$byId, $byCode];
    }

    /** Resolve the employee's shift dynamically from shiftattendances, employeeshifthistories, or employees. */
    private function resolveEmployeeShift(string $empCode, string $date, array $byId, array $byCode): ?array
    {
        // 1. Exact date in shiftattendances
        $att = Database::findOne($this->shiftAttendances, ['empCode' => $empCode, 'date' => $date]);
        if ($att && !empty($att['shift']) && isset($byCode[(string)$att['shift']])) {
            return $byCode[(string)$att['shift']];
        }

        // 2. Shift history effective on $date
        $hist = Database::find($this->shiftHistory, [
            'empCode'       => $empCode,
            'effectiveDate' => ['$lte' => $date],
        ], ['sort' => ['effectiveDate' => -1], 'limit' => 5]);
        foreach ($hist as $h) {
            $end = (string)($h['endDate'] ?? '');
            if ($end !== '' && $end < $date) continue;
            $sid = isset($h['shiftId']) ? (string)$h['shiftId'] : '';
            if ($sid !== '' && isset($byId[$sid])) return $byId[$sid];
            $scode = (string)($h['shiftCode'] ?? '');
            if ($scode !== '' && isset($byCode[$scode])) return $byCode[$scode];
        }

        // 3. Employee's current assigned shift in employees collection
        $emp = Database::findOne($this->employees, ['empCode' => $empCode]);
        if ($emp) {
            $sid = isset($emp['shiftId']) ? (string)$emp['shiftId'] : '';
            if ($sid !== '' && isset($byId[$sid])) return $byId[$sid];
            $scode = (string)($emp['shift'] ?? '');
            if ($scode !== '' && isset($byCode[$scode])) return $byCode[$scode];
        }

        // 4. Fallback: latest shiftattendances or latest break's ShiftId
        $latest = Database::find($this->shiftAttendances, ['empCode' => $empCode], ['sort' => ['_id' => -1], 'limit' => 1]);
        if (!empty($latest[0]['shift']) && isset($byCode[(string)$latest[0]['shift']])) {
            return $byCode[(string)$latest[0]['shift']];
        }
        $lastBreak = Database::find($this->breaks, ['EmpCode' => $empCode], ['sort' => ['BreakStartTime' => -1], 'limit' => 1]);
        if (!empty($lastBreak[0]['ShiftId']) && isset($byId[(string)$lastBreak[0]['ShiftId']])) {
            return $byId[(string)$lastBreak[0]['ShiftId']];
        }
        return null;
    }

    private function employeeName(string $empCode): string
    {
        $emp = Database::findOne($this->employees, ['empCode' => $empCode]);
        if ($emp && !empty($emp['name'])) {
            return (string)$emp['name'];
        }
        $att = Database::find($this->shiftAttendances, ['empCode' => $empCode], ['sort' => ['_id' => -1], 'limit' => 1]);
        return (string)($att[0]['employeeName'] ?? $att[0]['name'] ?? '');
    }

    /**
     * Get breaks for an employee (either for a shift date or all days),
     * along with break types, resolved shift info, and per-type / overall totals.
     */
    public function userBreaks(string $empCode, string $date, bool $allDays = false): array
    {
        $types = $this->breakTypes();
        $typeNames = [];
        foreach ($types as $t) {
            $typeNames[$t['id']] = $t['name'];
        }

        [$shiftsById, $shiftsByCode] = $this->shiftsMap();
        $empShift = $this->resolveEmployeeShift($empCode, $date, $shiftsById, $shiftsByCode);

        $filter = ['EmpCode' => $empCode];
        $windowLabel = 'All Days';
        if (!$allDays) {
            if ($empShift) {
                [$from, $to] = Time::shiftWindow($date, $empShift['startTime'], $empShift['endTime'], $empShift['crossesMidnight']);
                $nextTag = ($empShift['crossesMidnight'] || $empShift['endTime'] <= $empShift['startTime']) ? ' (+1)' : '';
                $windowLabel = "{$empShift['startTime']} → {$empShift['endTime']}{$nextTag}";
            } else {
                [$from, $to] = Time::window($date);
                $windowLabel = Database::cfg('day_start') . ' → ' . Database::cfg('day_end') . ' (+1)';
            }
            $filter['$or'] = [
                ['BreakStartTime' => ['$gte' => $from, '$lt' => $to]],
                [
                    'BreakStartTime' => ['$lt' => $from],
                    'BreakEndTime'   => ['$gte' => $from, '$lt' => $to],
                ],
            ];
        }

        $rows = Database::find($this->breaks, $filter, [
            'sort'  => ['BreakStartTime' => -1],
            'limit' => 500,
        ]);

        $totalMinutes = 0.0;
        $byType = [];
        foreach ($types as $t) {
            $byType[$t['name']] = ['id' => $t['id'], 'name' => $t['name'], 'minutes' => 0.0, 'count' => 0];
        }

        $items = [];
        foreach ($rows as $r) {
            $typeId = isset($r['BreakTypeId']) ? (string)$r['BreakTypeId'] : '';
            $typeName = $typeNames[$typeId] ?? 'Unknown';
            $shiftId = (string)($r['ShiftId'] ?? '');
            $rowShift = $shiftsById[$shiftId] ?? $empShift;

            $start = $r['BreakStartTime'] ?? null;
            $end = $r['BreakEndTime'] ?? null;
            $origStartLocal = Time::toLocal($start);
            $endLocal = Time::toLocal($end);

            $shiftDate = $rowShift
                ? Time::shiftDateForTime($end instanceof UTCDateTime ? $end : $start, $rowShift['startTime'], $rowShift['endTime'], $rowShift['crossesMidnight'])
                : ($origStartLocal ? substr($origStartLocal, 0, 10) : $date);

            $effectiveStartLocal = $origStartLocal;
            $isCrossShift = false;
            $mins = isset($r['TotalMinutes']) ? (float)$r['TotalMinutes'] : 0.0;

            if ($rowShift && $start instanceof UTCDateTime && $end instanceof UTCDateTime && $shiftDate !== '') {
                $shiftStartDt = new DateTimeImmutable($shiftDate . ' ' . $rowShift['startTime'], Time::tz());
                $shiftStartBuffer = $shiftStartDt->modify('-1 hour');
                $startDt = $start->toDateTime()->setTimezone(Time::tz());
                if ($startDt < $shiftStartBuffer) {
                    $isCrossShift = true;
                    $effectiveStartLocal = $shiftStartDt->format('Y-m-d\TH:i:s');
                    $endDt = $end->toDateTime()->setTimezone(Time::tz());
                    $mins = max(0.0, round(($endDt->getTimestamp() - $shiftStartDt->getTimestamp()) / 60, 2));
                }
            }

            if (!$isCrossShift && $mins <= 0 && $start instanceof UTCDateTime && $end instanceof UTCDateTime) {
                $mins = round(($end->toDateTime()->getTimestamp() - $start->toDateTime()->getTimestamp()) / 60, 2);
            }

            $totalMinutes += $mins;
            if (!isset($byType[$typeName])) {
                $byType[$typeName] = ['id' => $typeId, 'name' => $typeName, 'minutes' => 0.0, 'count' => 0];
            }
            $byType[$typeName]['minutes'] = round($byType[$typeName]['minutes'] + $mins, 2);
            $byType[$typeName]['count']++;

            $items[] = [
                'id'                => (string)$r['_id'],
                'empCode'           => (string)($r['EmpCode'] ?? $empCode),
                'shiftId'           => $shiftId,
                'shiftCode'         => $rowShift['code'] ?? '',
                'shiftName'         => $rowShift['name'] ?? '',
                'shiftDate'         => $shiftDate,
                'breakTypeId'       => $typeId,
                'breakType'         => $typeName,
                'startTime'         => $effectiveStartLocal,
                'originalStartTime' => $origStartLocal,
                'isCrossShift'      => $isCrossShift,
                'endTime'           => $endLocal,
                'totalMinutes'      => round($mins, 2),
                'comment'           => (string)($r['Comment'] ?? ''),
                'status'            => (string)($r['Status'] ?? 'Closed'),
            ];
        }

        return [
            'empCode'      => $empCode,
            'name'         => $this->employeeName($empCode),
            'date'         => $date,
            'allDays'      => $allDays,
            'shift'        => $empShift,
            'windowLabel'  => $windowLabel,
            'breakTypes'   => $types,
            'totalMinutes' => round($totalMinutes, 2),
            'byType'       => array_values($byType),
            'items'        => $items,
        ];
    }

    public function updateBreak(
        string $id,
        string $breakTypeId,
        ?string $startLocal,
        ?string $endLocal,
        string $comment,
        string $status
    ): void {
        $start = Time::parse($startLocal);
        if (!$start) {
            throw new InvalidArgumentException('Break start time is required.');
        }
        $end = Time::parse($endLocal);
        if ($end && $end->toDateTime() < $start->toDateTime()) {
            throw new InvalidArgumentException('Break end time cannot be earlier than start time.');
        }

        $totalMinutes = 0.0;
        if ($end) {
            $totalMinutes = round(($end->toDateTime()->getTimestamp() - $start->toDateTime()->getTimestamp()) / 60, 2);
        }

        Database::update($this->breaks, ['_id' => new ObjectId($id)], ['$set' => [
            'BreakTypeId'    => new ObjectId($breakTypeId),
            'BreakStartTime' => $start,
            'BreakEndTime'   => $end,
            'TotalMinutes'   => $totalMinutes,
            'Comment'        => $comment,
            'Status'         => $status !== '' ? $status : ($end ? 'Closed' : 'Open'),
        ]]);
    }

    public function deleteBreak(string $id): void
    {
        Database::delete($this->breaks, ['_id' => new ObjectId($id)]);
    }
}
