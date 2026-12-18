<?php
// Shared calculation functions for experience-letter rendering, including bulk dossier export.
function calcDuration(string $start, ?string $end): array {
    $s    = new DateTime($start);
    $e    = $end ? new DateTime($end) : new DateTime();
    $diff = $s->diff($e);
    return [
        'years'      => $diff->y,
        'months'     => $diff->m,
        'days'       => $diff->d,
        'total_days' => (int) $s->diff($e)->days,
    ];
}

function formatDurationBadges(array $d): string {
    $html = '';
    $seen = 0;
    if ($d['years']  > 0) { $html .= '<span class="dur-badge">' . $d['years']  . ' ዓመት</span>'; $seen++; }
    if ($d['months'] > 0) { $p = $seen > 0 ? ' ከ' : ''; $html .= '<span class="dur-badge">' . $p . $d['months'] . ' ወር</span>'; $seen++; }
    if ($d['days']   > 0) { $p = $seen > 0 ? ' ከ' : ''; $html .= '<span class="dur-badge">' . $p . $d['days']   . ' ቀን</span>'; }
    if (!$html) $html = '<span class="dur-badge muted">—</span>';
    return $html;
}

function calcLeaveOverlapDays(
    string $expStart,
    ?string $expEnd,
    string $leaveStart,
    string $leaveEnd
): int {
    $expEndDate     = $expEnd ? new DateTime($expEnd) : new DateTime();
    $expStartDate   = new DateTime($expStart);
    $leaveStartDate = new DateTime($leaveStart);
    $leaveEndDate   = new DateTime($leaveEnd);

    $overlapStart = $expStartDate > $leaveStartDate ? $expStartDate : $leaveStartDate;
    $overlapEnd   = $expEndDate   < $leaveEndDate   ? $expEndDate   : $leaveEndDate;

    if ($overlapStart >= $overlapEnd) return 0;
    return (int) $overlapStart->diff($overlapEnd)->days;
}

function calcNetExperience(int $totalDays, string $expStart, ?string $expEnd, array $studyLeaves): array {
    $deducted = 0;
    $matched  = [];
    foreach ($studyLeaves as $leave) {
        if (empty($leave['start_date']) || empty($leave['end_date'])) continue;
        $overlap = calcLeaveOverlapDays($expStart, $expEnd, $leave['start_date'], $leave['end_date']);
        if ($overlap > 0) {
            $deducted += $overlap;
            $matched[] = array_merge($leave, ['overlap_days' => $overlap]);
        }
    }
    return [
        'net_days'      => max(0, $totalDays - $deducted),
        'deducted_days' => $deducted,
        'leaves'        => $matched,
    ];
}

function calcNetExperienceOutsideAssignments(string $start, string $end, array $assignments, array $studyLeaves): int {
    $uncovered = [];
    foreach ($assignments as [$assignmentStart, $assignmentEnd]) {
        $uncoveredEnd = min($end, $assignmentStart);
        if ($start < $uncoveredEnd) {
            $uncovered[] = [$start, $uncoveredEnd];
        }
        $start = max($start, $assignmentEnd);
        if ($start >= $end) {
            break;
        }
    }
    if ($start < $end) {
        $uncovered[] = [$start, $end];
    }

    $netDays = 0;
    foreach ($uncovered as [$periodStart, $periodEnd]) {
        $duration = calcDuration($periodStart, $periodEnd);
        $netDays += calcNetExperience($duration['total_days'], $periodStart, $periodEnd, $studyLeaves)['net_days'];
    }
    return $netDays;
}

function daysToYMD(int $days): array {
    $start = new DateTime('@0');
    $end   = new DateTime('@' . ($days * 86400));
    $diff  = $start->diff($end);
    return [
        'years'      => $diff->y,
        'months'     => $diff->m,
        'days'       => $diff->d,
        'total_days' => $days,
    ];
}

