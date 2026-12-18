<?php
// Transactional separation, promotion and transfer records, director decisions, employee archive, position occupancy and automatic experience dates.

namespace App\Models;

use App\Helpers\EthiopianDateHelper;
use DateTimeImmutable;
use DomainException;
use PDO;
use PDOException;
use Ramsey\Uuid\Uuid;
use Throwable;

class EmployeeSeparation
{
    public const REASONS = [
        'retirement' => 'በጡረታ',
        'promotion' => 'በደረጃ ዕድገት',
        'transfer' => 'በዝውውር',
        'appointment' => 'በሹመት',
        'placement' => 'በምደባ',
        'other' => 'በሌላ ምክንያት',
    ];
    public const STATUSES = [
        'pending' => 'ማጽደቅ የሚጠብቁ',
        'completed' => 'መደብ የተቀየረላቸው',
        'approved' => 'የጸደቁ',
        'rejected' => 'ውድቅ የተደረጉ',
        'cancelled' => 'የተሰረዙ',
        'reopened' => 'ለማስተካከያ የተመለሱ',
    ];
    public const INTERNAL_REASONS = ['promotion', 'transfer'];
    public const EDITABLE_STATUSES = ['pending', 'reopened', 'cancelled', 'rejected'];
    public const CANCELLABLE_STATUSES = ['pending', 'reopened'];
    public const IN_SERVICE_EMPLOYEE = "e.status IN ('Active', 'On Leave') AND e.is_deleted IN (0, 3)";

    public function __construct(private PDO $db)
    {
    }

    // Recover original hire date from assignment history for service-length calculations.
    public static function originalHireDateSql(): string
    {
        return "COALESCE((SELECT s.hire_date FROM employee_separations s
            WHERE s.employee_uuid = e.uuid AND s.organization_id = e.organization_id
              AND s.status = 'completed' AND s.movement = 'internal'
            ORDER BY s.effective_date, s.registered_date, s.id LIMIT 1), e.date_of_employed)";
    }

    public function findEmployee(string $organization, string $branch, string $uuid): array|false
    {
        $originalHireDate = self::originalHireDateSql();
        $stmt = $this->db->prepare("SELECT e.uuid, e.employee_id, e.first_name, e.father_name, e.g_father_name,
                   CONCAT_WS(' ', e.first_name, e.father_name, e.g_father_name) AS employee_name,
                   e.organization_id, e.branch_id, e.job_property_id, e.employment_situation, e.status, e.is_deleted,
                   e.date_of_employed, e.rdate, e.birth_date, e.sex, e.level_of_education, e.department,
                   e.pension_number, e.displin_situation, o.name AS organization_name, b.name AS branch_name,
                   j.job_name, j.job_identifier_no, j.dereja, j.salary,
                   e.date_of_employed AS assignment_start_date, {$originalHireDate} AS original_hire_date
            FROM employees_table e
            INNER JOIN organizations o ON o.id = e.organization_id
            INNER JOIN branches b ON b.id = e.branch_id AND b.organization_id = e.organization_id
            INNER JOIN job_property j ON j.id = e.job_property_id
                AND j.organization_id = e.organization_id AND j.branch_id = e.branch_id
            WHERE e.uuid = :uuid AND e.organization_id = :organization AND e.branch_id = :branch
              AND " . self::IN_SERVICE_EMPLOYEE);
        $stmt->execute(compact('organization', 'branch', 'uuid'));
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function createRequest(
        string $organization, string $branch, string $employee, string $id,
        array $data, string $actor, string $today
    ): array {
        return $this->saveRequest($organization, $branch, $employee, $id, $data, $actor, $today, null);
    }

    public function updateRequest(
        string $organization, string $branch, string $employee, string $id,
        array $data, string $actor, string $today, int $revision
    ): array {
        return $this->saveRequest($organization, $branch, $employee, $id, $data, $actor, $today, $revision);
    }

    // Validate the employee, proposed destination and request details; insert/update the pending request without applying the final move.
    private function saveRequest(
        string $organization, string $branch, string $employee, string $id,
        array $data, string $actor, string $today, ?int $revision
    ): array {
        $effective = EthiopianDateHelper::parseGregorianDate($data['effective_date'] ?? null);
        if (!$effective) {
            throw new DomainException('invalid_effective_date');
        }
        $reason = $data['reason'] ?? null;
        $movement = $data['movement'] ?? null;
        $internal = $movement === 'internal';
        if (!is_string($reason) || !isset(self::REASONS[$reason]) || !in_array($movement, ['internal', 'external'], true)
            || ($internal && !in_array($reason, self::INTERNAL_REASONS, true))
            || ($reason === 'other' && trim((string) ($data['reason_detail'] ?? '')) === '')) {
            throw new DomainException('invalid_request');
        }
        $educationEvidence = $data['education_evidence'] ?? 'same';
        if (!in_array($educationEvidence, ['same', 'different'], true)) {
            throw new DomainException('invalid_education_evidence');
        }
        $newProfession = $educationEvidence === 'different' ? trim((string) ($data['training_profession'] ?? '')) : '';
        if ($educationEvidence === 'different' && ($newProfession === '' || !mb_check_encoding($newProfession, 'UTF-8')
            || mb_strlen($newProfession, 'UTF-8') > 255)) {
            throw new DomainException('invalid_training_profession');
        }

        $this->db->beginTransaction();
        try {
            $this->lockEmployee($employee);
            $previous = null;
            if ($revision !== null) {
                $previous = $this->lockRequest($organization, $branch, $id);
                if (!$previous || $previous['employee_uuid'] !== $employee || !in_array($previous['status'], self::EDITABLE_STATUSES, true)) {
                    throw new DomainException('request_unavailable');
                }
                $this->checkRevision($previous, $revision);
            }
            $current = $this->findEmployee($organization, $branch, $employee);
            if (!$current) {
                throw new DomainException('employee_unavailable');
            }
            if (!$internal) {
                $this->assertExternalArchiveEligibility($current);
            }
            $expectedPosition = $data['expected_position_id'] ?? '';
            if ($expectedPosition !== '' && $current['job_property_id'] !== $expectedPosition) {
                throw new DomainException('position_changed');
            }
            $expectedStart = $data['expected_assignment_start_date'] ?? '';
            if ($expectedStart !== '' && $current['assignment_start_date'] !== $expectedStart) {
                throw new DomainException('assignment_date_changed');
            }
            $pending = $this->db->prepare("SELECT 1 FROM employee_separations
                WHERE employee_uuid = ? AND id <> ? AND status IN ('pending', 'reopened') LIMIT 1");
            $pending->execute([$employee, $id]);
            if ($pending->fetchColumn()) {
                throw new DomainException('pending_request');
            }

            $start = EthiopianDateHelper::parseGregorianDate($current['assignment_start_date']);
            if (!$start || $effective < $start || ($internal && $effective == $start)) {
                throw new DomainException('invalid_effective_date');
            }

            $oldId = $current['job_property_id'];
            $targetId = $internal ? ($data['target_position_id'] ?? null) : null;
            if ($internal && (!is_string($targetId) || $targetId === '' || $targetId === $oldId)) {
                throw new DomainException('position_unavailable');
            }
            $positions = $this->lockPositions($organization, $branch, $oldId, $targetId);
            $old = $positions[$oldId] ?? null;
            $target = $targetId !== null ? ($positions[$targetId] ?? null) : null;
            if (!$old || ($internal && !$this->positionAvailable($target))) {
                throw new DomainException('position_unavailable');
            }
            if ($internal) {
                $this->positionEmployeeCode($target, $employee);
            }

            $destination = $internal ? $current['organization_name'] : ($data['destination_organization'] ?? null);
            $current['salary'] = $old['salary'];
            $formDetails = [
                'assignment_start_source' => 'employment_date',
                'birth_date' => $current['birth_date'],
                'level_of_education' => $current['level_of_education'],
                'education_evidence' => $educationEvidence,
                'training_profession' => $educationEvidence === 'different' ? $newProfession : $this->department($current),
                'pension_number' => $current['pension_number'],
                'employment_situation' => $current['employment_situation'],
                'displin_situation' => $current['displin_situation'],
                'property_clearance' => $data['property_clearance'] ?? null,
                'last_salary_paid_through' => $data['last_salary_paid_through'] ?? null,
            ];
            $formDetails = $this->refreshPendingDetails($formDetails, $current, EthiopianDateHelper::parseGregorianDate($today));
            $request = [
                'id' => $id,
                'employee_uuid' => $employee,
                'organization_id' => $organization,
                'branch_id' => $branch,
                'employee_name' => $current['employee_name'],
                'employee_code' => $current['employee_id'],
                'organization_name' => $current['organization_name'],
                'branch_name' => $current['branch_name'],
                'hire_date' => $current['original_hire_date'],
                'employee_registered_date' => $current['rdate'] === null ? null : substr($current['rdate'], 0, 10),
                'old_position_id' => $oldId,
                'old_position_name' => $old['job_name'],
                'old_position_code' => $old['job_identifier_no'],
                'old_position_grade' => $old['dereja'],
                'target_position_id' => $targetId,
                'target_position_name' => $target['job_name'] ?? null,
                'target_position_code' => $target['job_identifier_no'] ?? null,
                'reason' => $reason,
                'reason_detail' => $data['reason_detail'] ?? null,
                'form_details' => json_encode($formDetails, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'movement' => $movement,
                'destination_organization' => $destination,
                'assignment_start_date' => $start->format('Y-m-d'),
                'effective_date' => $effective->format('Y-m-d'),
                'status' => 'pending',
                'experience_id' => null,
                'registered_by' => $previous['registered_by'] ?? $actor,
            ];
            if ($internal) {
                $this->findCompatibleExperience($request, $current['employment_situation'], $effective);
            }

            if ($previous) {
                $fields = array_diff(array_keys($request), ['id', 'organization_id', 'branch_id', 'employee_uuid', 'registered_by']);
                $assignments = array_map(static fn (string $field): string => $field . ' = :' . $field, $fields);
                $sql = 'UPDATE employee_separations SET ' . implode(', ', $assignments) . ', revision = revision + 1,
                    decided_by = NULL, decision_date = NULL, decision_note = NULL, applied_employee_code = NULL,
                    experience_created = NULL WHERE id = :id';
                $this->db->prepare($sql)->execute(array_intersect_key($request, array_flip([...$fields, 'id'])));
            } else {
                $columns = array_keys($request);
                $sql = 'INSERT INTO employee_separations (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')';
                $this->db->prepare($sql)->execute($request);
            }
            $this->db->commit();
            $request['form_details'] = $formDetails;
            return $request;
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    public function findRequest(string $organization, string $branch, string $id): array|false
    {
        $query = $this->requestsQuery() . ' AND s.id = :id';
        $stmt = $this->db->prepare($query);
        $stmt->execute(compact('organization', 'branch', 'id'));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!$row) {
            return false;
        }
        $row = $this->withFormDetails($row);
        if (in_array($row['status'], self::EDITABLE_STATUSES, true)) {
            $employee = $this->findEmployee($organization, $branch, $row['employee_uuid']);
            if ($employee) {
                $row['form_details'] = $this->refreshPendingDetails($row['form_details'], $employee);
            }
        }
        return $row;
    }

    public function listRequests(string $organization, string $branch, ?string $status = null): array
    {
        $params = compact('organization', 'branch');
        $query = $this->requestsQuery() . $this->requestListStatus($status, $params);
        $stmt = $this->db->prepare($query . ' ORDER BY s.registered_date DESC, s.id DESC');
        $stmt->execute($params);
        return array_map($this->withFormDetails(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // Apply branch/status/search filters, count matching requests and return the selected page.
    public function paginateRequests(
        string $organization,
        string $branch,
        ?string $status,
        string $search,
        int $page,
        int $perPage,
        array $labels = [],
        ?string $reason = null
    ): array {
        $params = compact('organization', 'branch');
        $conditions = $this->requestListStatus($status, $params);
        if ($reason !== null) {
            $conditions .= ' AND s.reason = :reason';
            $params['reason'] = $reason;
        }
        $terms = preg_split('/[\s፡]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($terms as $index => $term) {
            $parameter = 'term' . $index;
            $matches = ["CONCAT_WS(' ', s.employee_name, s.employee_code, s.applied_employee_code,
                s.old_position_name, s.old_position_code, s.target_position_name, s.target_position_code,
                s.destination_organization, s.organization_name, s.branch_name, s.reason, s.reason_detail,
                s.movement, s.status) LIKE :{$parameter} ESCAPE '='"];
            $params[$parameter] = '%' . strtr($term, ['=' => '==', '%' => '=%', '_' => '=_']) . '%';
            foreach (['reason', 'status'] as $field) {
                foreach ($labels[$field] ?? [] as $value => $label) {
                    if (mb_stripos($label, $term, 0, 'UTF-8') !== false) {
                        $labelParameter = $parameter . 'label' . count($matches);
                        $matches[] = "s.{$field} = :{$labelParameter}";
                        $params[$labelParameter] = $value;
                    }
                }
            }
            $conditions .= ' AND (' . implode(' OR ', $matches) . ')';
        }

        $count = $this->db->prepare('SELECT COUNT(*) FROM employee_separations s
            WHERE s.organization_id = :organization AND s.branch_id = :branch' . $conditions);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $count->closeCursor();
        $perPage = max(1, min($perPage, 50));
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $lastPage));
        $offset = ($page - 1) * $perPage;

        $stmt = $this->db->prepare($this->requestsQuery() . $conditions
            . " ORDER BY s.registered_date DESC, s.id DESC LIMIT {$perPage} OFFSET {$offset}");
        $stmt->execute($params);
        $records = array_map($this->withFormDetails(...), $stmt->fetchAll(PDO::FETCH_ASSOC));
        return compact('records', 'total', 'page', 'perPage', 'lastPage');
    }

    private function requestListStatus(?string $status, array &$params): string
    {
        if ($status === null) {
            return '';
        }
        $params['status'] = $status;
        return $status === 'approved'
            ? " AND (s.status = :status OR (s.status = 'completed' AND s.decided_by IS NOT NULL))"
            : ' AND s.status = :status';
    }

    public function countPending(string $organization, string $branch): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM employee_separations
            WHERE organization_id = :organization AND branch_id = :branch AND status = 'pending'");
        $stmt->execute(compact('organization', 'branch'));
        return (int) $stmt->fetchColumn();
    }

    // Find the start of the current job assignment for overlap and service-date validation.
    public function findCurrentPositionPeriod(string $organization, string $branch, string $employee, string $currentJobId): ?array
    {
        $scope = 's.organization_id = :organization AND s.branch_id = :branch AND s.employee_uuid = :employee';
        $params = compact('organization', 'branch', 'employee');
        $stmt = $this->db->prepare("SELECT s.id, s.movement, s.status, s.assignment_start_date, s.effective_date,
            s.decision_date, s.registered_date, s.old_position_id, s.target_position_id, s.experience_id
            FROM employee_separations s WHERE {$scope}
            AND ((s.movement = 'internal' AND s.status = 'completed') OR (s.movement = 'external' AND s.status = 'approved'))");
        $stmt->execute($params);
        return self::positionPeriodFromHistory($stmt->fetchAll(PDO::FETCH_ASSOC), $currentJobId);
    }

    // Reuse the recorded assignment-period rule when printing a captured dossier.
    public static function positionPeriodFromHistory(array $rows, string $currentJobId): ?array
    {
        $periods = [];
        $experienceIds = [];
        foreach ($rows as $row) {
            $internal = $row['movement'] === 'internal' && $row['status'] === 'completed';
            $external = $row['movement'] === 'external' && $row['status'] === 'approved';
            if ($internal && $row['experience_id'] !== null) {
                $experienceIds[] = $row['experience_id'];
            }
            if (($internal && $row['target_position_id'] !== null && strcasecmp((string) $row['target_position_id'], $currentJobId) === 0)
                || ($external && $row['old_position_id'] !== null && strcasecmp((string) $row['old_position_id'], $currentJobId) === 0)) {
                $periods[] = $row;
            }
        }
        usort($periods, static fn (array $a, array $b): int =>
            [$b['effective_date'], $b['decision_date'], $b['registered_date'], $b['id']]
            <=> [$a['effective_date'], $a['decision_date'], $a['registered_date'], $a['id']]);
        $period = $periods[0] ?? false;
        if (!$period && !$experienceIds) {
            return null;
        }
        $external = $period && $period['movement'] === 'external';
        return [
            'start_date' => !$period ? null : ($external ? $period['assignment_start_date'] : $period['effective_date']),
            'end_date' => $external
                ? EthiopianDateHelper::parseGregorianDate($period['effective_date'])?->modify('-1 day')->format('Y-m-d') : null,
            'experience_ids' => $experienceIds,
        ];
    }

    // Lock the request and employee/positions, apply the director decision, archive or transfer the employee and store prior assignment experience.
    public function decideRequest(
        string $organization, string $branch, string $id, string $decision,
        string $actor, ?string $note, string $today, ?int $revision = null
    ): array|false {
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw new DomainException('invalid_request');
        }
        $lookup = $this->requestLocation($organization, $branch, $id);
        if (!$lookup) {
            return false;
        }
        $employee = $lookup['employee_uuid'];

        $this->db->beginTransaction();
        try {
            $this->lockEmployee($employee);
            $request = $this->lockRequest($organization, $branch, $id);
            if (!$request || $request['status'] !== 'pending') {
                throw new DomainException('request_unavailable');
            }
            $this->checkRevision($request, $revision);

            $internal = $request['movement'] === 'internal';
            $status = 'rejected';
            $experienceId = null;
            $experienceCreated = null;
            $appliedCode = null;
            $targetCode = $request['target_position_code'];
            $targetName = $request['target_position_name'];
            $formDetails = $request['form_details'];
            if ($decision === 'approve') {
                $effective = EthiopianDateHelper::parseGregorianDate($request['effective_date']);
                if (!$effective) {
                    throw new DomainException('invalid_effective_date');
                }
                if ($effective->format('Y-m-d') > $today) {
                    throw new DomainException('future_effective_date');
                }
                $current = $this->findEmployee($organization, $branch, $employee);
                if (!$current || $current['job_property_id'] !== $request['old_position_id']
                    || $current['original_hire_date'] !== $request['hire_date']
                    || $current['employee_id'] !== $request['employee_code']) {
                    throw new DomainException('employee_changed');
                }
                if (!$internal) {
                    $this->assertExternalArchiveEligibility($current);
                }
                $details = $this->withFormDetails($request)['form_details'];
                if ($current['assignment_start_date'] !== $request['assignment_start_date']) {
                    $previousStart = $current['rdate'] ? substr($current['rdate'], 0, 10) : $current['original_hire_date'];
                    if (isset($details['assignment_start_source']) || $request['assignment_start_date'] !== $previousStart) {
                        throw new DomainException('employee_changed');
                    }
                    $request['assignment_start_date'] = $current['assignment_start_date'];
                }
                $start = EthiopianDateHelper::parseGregorianDate($request['assignment_start_date']);
                if (!$start || $effective < $start || ($internal && $effective == $start)) {
                    throw new DomainException('invalid_effective_date');
                }
                $oldId = $request['old_position_id'];
                $targetId = $request['target_position_id'];
                $positions = $this->lockPositions($organization, $branch, $oldId, $targetId);
                if (!isset($positions[$oldId]) || ($internal && ($targetId === $oldId
                    || !$this->positionAvailable($positions[$targetId] ?? null)))) {
                    throw new DomainException('position_unavailable');
                }
                $details['assignment_start_source'] = 'employment_date';
                $current['salary'] = $positions[$oldId]['salary'];
                $details = $this->refreshPendingDetails($details, $current, EthiopianDateHelper::parseGregorianDate($today),
                    $effective->format('Y-m-d'));
                $formDetails = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $this->releasePosition($oldId);

                if ($internal) {
                    $appliedCode = $this->positionEmployeeCode($positions[$targetId], $employee);
                    $targetCode = $positions[$targetId]['job_identifier_no'];
                    $targetName = $positions[$targetId]['job_name'];
                    [$experienceId, $experienceCreated] = $this->archiveExperience($request, $current['employment_situation'], $effective);
                    $this->occupyPosition($targetId);
                    $this->updateAssignment($employee, $targetId, $appliedCode, $request['effective_date'], $actor);
                    $status = 'completed';
                } else {
                    (new EmployeeArchive($this->db))->moveEmployee($employee, $id);
                    $status = 'approved';
                }
            }

            $assignmentStart = $request['assignment_start_date'];
            $stmt = $this->db->prepare('UPDATE employee_separations SET status = :status, decided_by = :actor, form_details = :formDetails,
                assignment_start_date = :assignmentStart, decision_date = CURRENT_TIMESTAMP, decision_note = :note,
                experience_id = :experienceId, experience_created = :experienceCreated, applied_employee_code = :appliedCode,
                target_position_code = :targetCode, target_position_name = :targetName, revision = revision + 1 WHERE id = :id');
            $stmt->execute(compact('id', 'status', 'actor', 'note', 'formDetails', 'experienceId', 'assignmentStart',
                'experienceCreated', 'appliedCode', 'targetCode', 'targetName'));
            $this->db->commit();
            return ['status' => $status, 'movement' => $request['movement'], 'experience_id' => $experienceId, 'employee_code' => $appliedCode];
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    // Route a requested cancellation, deletion or director revocation according to current request state.
    public function manageRequest(
        string $organization, string $branch, string $id, string $action, string $actor, int $revision, string $reason = ''
    ): array {
        if (!in_array($action, ['cancel', 'delete', 'revoke'], true)) {
            throw new DomainException('invalid_request');
        }
        $reason = trim($reason);
        if ($action === 'revoke' && ($reason === '' || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason, 'UTF-8') > 500)) {
            throw new DomainException('revocation_reason_required');
        }
        $lookup = $this->requestLocation($organization, $branch, $id);
        if (!$lookup) {
            throw new DomainException('request_unavailable');
        }

        $this->db->beginTransaction();
        try {
            // An approved external separation no longer has an employee row to lock.
            if ($lookup['movement'] !== 'external' || $lookup['status'] !== 'approved') {
                $this->lockEmployee($lookup['employee_uuid']);
            }
            $request = $this->lockRequest($organization, $branch, $id);
            if (!$request) {
                throw new DomainException('request_unavailable');
            }
            $this->checkRevision($request, $revision);

            $status = match ($action) {
                'cancel' => $this->cancelRequest($request),
                'delete' => $this->deleteRequest($request),
                'revoke' => $this->revokeRequest($request, $actor, $reason),
            };
            $this->db->commit();
            return [
                'status' => $status,
                'previous_status' => $request['status'],
                'previous_decided_by' => $request['decided_by'],
                'previous_decision_date' => $request['decision_date'],
                'previous_decision_note' => $request['decision_note'],
                'employee_uuid' => $request['employee_uuid'],
                'experience_id' => $request['experience_id'],
                'revocation_reason' => $action === 'revoke' ? $reason : null,
            ];
        } catch (Throwable $e) {
            $this->rollback();
            throw $e;
        }
    }

    // Cancel a pending request and retain its record and reason.
    private function cancelRequest(array $request): string
    {
        if (!in_array($request['status'], self::CANCELLABLE_STATUSES, true)) {
            throw new DomainException('request_unavailable');
        }
        $this->db->prepare("UPDATE employee_separations SET status = 'cancelled', revision = revision + 1 WHERE id = ?")
            ->execute([$request['id']]);
        return 'cancelled';
    }

    // Remove a permitted request under the existing lifecycle rules.
    private function deleteRequest(array $request): string
    {
        if (!in_array($request['status'], self::EDITABLE_STATUSES, true)) {
            throw new DomainException('request_unavailable');
        }
        $this->db->prepare('DELETE FROM employee_separations WHERE id = ?')->execute([$request['id']]);
        return 'deleted';
    }

    // Reverse an approved decision, restore the previous employee/position state and remove the generated experience when applicable.
    private function revokeRequest(array $request, string $actor, string $reason): string
    {
        $internal = $request['movement'] === 'internal';
        if ($request['status'] !== ($internal ? 'completed' : 'approved')) {
            throw new DomainException('request_unavailable');
        }
        $employee = $request['employee_uuid'];
        $later = $this->db->prepare("SELECT 1 FROM employee_separations WHERE employee_uuid = ? AND id <> ?
            AND (status IN ('pending', 'reopened') OR (status IN ('completed', 'approved')
                AND (effective_date > ? OR (effective_date = ? AND COALESCE(decision_date, registered_date) > ?))))
            LIMIT 1 FOR UPDATE");
        $later->execute([$employee, $request['id'], $request['effective_date'], $request['effective_date'],
            $request['decision_date'] ?? $request['registered_date']]);
        $hasLaterRequest = $later->fetchColumn();
        $later->closeCursor();
        if ($hasLaterRequest) {
            throw new DomainException('later_separation_exists');
        }

        $old = $request['old_position_id'];
        $target = $internal ? $request['target_position_id'] : null;
        $positions = $this->lockPositions($request['organization_id'], $request['branch_id'], $old, $target);
        if (!$this->positionAvailable($positions[$old] ?? null)) {
            throw new DomainException('previous_position_unavailable');
        }
        if ($internal) {
            $live = $this->findEmployee($request['organization_id'], $request['branch_id'], $employee);
            $approvedCode = $request['applied_employee_code'] ?? $request['employee_code'];
            if (!$live || !isset($positions[$target]) || $target === $old || $live['job_property_id'] !== $target
                || $live['assignment_start_date'] !== $request['effective_date'] || $live['employee_id'] !== $approvedCode) {
                throw new DomainException('employee_changed');
            }
            $this->assertEmployeeCodeAvailable($request['employee_code'], $employee);
            $this->removeAutomaticExperience($request);
            $this->releasePosition($target);
            $details = $this->withFormDetails($request)['form_details'];
            $this->updateAssignment($employee, $old, $request['employee_code'], $request['assignment_start_date'], $actor,
                $details['salary_assignment_id'] ?? $employee);
        } else {
            (new EmployeeArchive($this->db))->restoreEmployee($employee, $request['id']);
        }
        $this->occupyPosition($old);
        $this->db->prepare("UPDATE employee_separations SET status = 'reopened', revision = revision + 1,
            revoked_by = ?, revoked_at = CURRENT_TIMESTAMP, revocation_reason = ?,
            experience_id = NULL, experience_created = NULL, applied_employee_code = NULL WHERE id = ?")
            ->execute([$actor, $reason, $request['id']]);
        return 'reopened';
    }

    private function requestLocation(string $organization, string $branch, string $id): array|false
    {
        $stmt = $this->db->prepare('SELECT employee_uuid, movement, status FROM employee_separations
            WHERE id = ? AND organization_id = ? AND branch_id = ?');
        $stmt->execute([$id, $organization, $branch]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $record;
    }

    private function lockRequest(string $organization, string $branch, string $id): array|false
    {
        $stmt = $this->db->prepare('SELECT * FROM employee_separations
            WHERE id = ? AND organization_id = ? AND branch_id = ? FOR UPDATE');
        $stmt->execute([$id, $organization, $branch]);
        $record = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        return $record;
    }

    // Reject decisions based on stale request data.
    private function checkRevision(array $request, ?int $revision): void
    {
        if ($revision !== null && (int) $request['revision'] !== $revision) {
            throw new DomainException('request_changed');
        }
    }

    private function requestsQuery(): string
    {
        return "SELECT s.*, TRIM(CONCAT_WS(' ', author.first_name, author.father_name, author.grand_father_name)) AS registered_by_name,
                TRIM(CONCAT_WS(' ', reviewer.first_name, reviewer.father_name, reviewer.grand_father_name)) AS decided_by_name,
                TRIM(CONCAT_WS(' ', revoker.first_name, revoker.father_name, revoker.grand_father_name)) AS revoked_by_name
            FROM employee_separations s
            LEFT JOIN users author ON author.id = s.registered_by
            LEFT JOIN users reviewer ON reviewer.id = s.decided_by
            LEFT JOIN users revoker ON revoker.id = s.revoked_by
            WHERE s.organization_id = :organization AND s.branch_id = :branch";
    }

    private function withFormDetails(array $row): array
    {
        $details = json_decode($row['form_details'], true);
        $row['form_details'] = is_array($details) ? $details : [];
        return $row;
    }

    // Refresh the employee's leave balance and salary snapshot before a decision.
    private function refreshPendingDetails(
        array $details, array $employee, ?DateTimeImmutable $date = null, ?string $salaryAsOf = null
    ): array
    {
        if (!isset($details['education_evidence'])) {
            $details['education_evidence'] = 'same';
            $details['training_profession'] = $this->department($employee);
        }
        $details['sex'] ??= $employee['sex'];
        $details['unused_leave_days'] = (new Anual_rest_Model($this->db))->availableDaysForEmployee(
            $employee['organization_id'], $employee['branch_id'], $employee['uuid'], $date
        );
        // Preserve the salary and step applicable on the separation date for the archive and letters.
        return array_replace($details, (new EmployeeSalary($this->db))->breakdown($employee, $salaryAsOf));
    }

    private function assertExternalArchiveEligibility(array $employee): void
    {
        if ($employee['status'] !== 'Active') {
            throw new DomainException('external_employee_on_leave');
        }
    }

    private function department(array $employee): ?string
    {
        $department = trim($employee['department'] ?? '');
        return $department === '' ? null : $department;
    }

    private function lockEmployee(string $employee): void
    {
        $stmt = $this->db->prepare('SELECT uuid FROM employees_table WHERE uuid = ? FOR UPDATE');
        $stmt->execute([$employee]);
        $stmt->closeCursor();
    }

    // Lock the old and proposed job properties in a consistent order before changing occupancy.
    private function lockPositions(string $organization, string $branch, string $oldPosition, ?string $targetPosition): array
    {
        $ids = $targetPosition === null ? [$oldPosition] : [$oldPosition, $targetPosition];
        sort($ids, SORT_STRING);
        $stmt = $this->db->prepare('SELECT id, job_name, job_identifier_no, dereja, salary, status, is_deleted,
            current_filled, allow_multiple, vacancy_count FROM job_property
            WHERE id = :id AND organization_id = :organization AND branch_id = :branch FOR UPDATE');
        $positions = [];
        foreach ($ids as $id) {
            $stmt->execute(compact('id', 'organization', 'branch'));
            if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $positions[$id] = $row;
            }
            $stmt->closeCursor();
        }
        return $positions;
    }

    private function positionAvailable(?array $position): bool
    {
        if (!$position || $position['status'] !== 'active' || (int) $position['is_deleted'] !== 0) {
            return false;
        }
        $filled = (int) $position['current_filled'];
        if (!(int) $position['allow_multiple']) {
            return $filled <= 0;
        }
        return $position['vacancy_count'] === null || $filled < (int) $position['vacancy_count'];
    }

    private function releasePosition(string $id): void
    {
        $stmt = $this->db->prepare('UPDATE job_property SET current_filled = GREATEST(COALESCE(current_filled, 0) - 1, 0) WHERE id = ?');
        $stmt->execute([$id]);
    }

    private function occupyPosition(string $id): void
    {
        $this->db->prepare('UPDATE job_property SET current_filled = GREATEST(COALESCE(current_filled, 0), 0) + 1 WHERE id = ?')
            ->execute([$id]);
    }

    // Read the new job property's identifier for the employee's updated code.
    private function positionEmployeeCode(array $position, string $employee): string
    {
        $code = trim($position['job_identifier_no']);
        if ($code === '' || mb_strlen($code, 'UTF-8') > 50) {
            throw new DomainException('invalid_position_employee_code');
        }
        $this->assertEmployeeCodeAvailable($code, $employee);
        return $code;
    }

    private function assertEmployeeCodeAvailable(string $code, string $employee): void
    {
        $statement = $this->db->prepare('SELECT 1 FROM employee_identities WHERE employee_id = ? AND uuid <> ?');
        $statement->execute([$code, $employee]);
        if ($statement->fetchColumn()) {
            throw new DomainException('employee_code_unavailable');
        }
    }

    // Apply employee position/code/date changes and coordinate the salary assignment ID.
    private function updateAssignment(
        string $employee, string $position, string $code, string $start, string $actor, ?string $restoreSalaryAssignment = null
    ): void
    {
        try {
            $this->db->prepare('UPDATE employees_table SET job_property_id = ?, employee_id = ?, date_of_employed = ?,
                updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE uuid = ?')->execute([$position, $code, $start, $actor, $employee]);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException('employee_code_unavailable', 0, $error);
            }
            throw $error;
        }
        // Moving positions starts a fresh benefits assignment; reversing the move restores the original ID.
        (new EmployeeSalary($this->db))->changeAssignment($employee, $restoreSalaryAssignment);
    }

    // Undo only the experience record created by the reversed position change.
    private function removeAutomaticExperience(array $request): void
    {
        if (!$request['experience_id'] || (isset($request['experience_created']) && !(int) $request['experience_created'])) {
            return;
        }
        $lookup = $this->db->prepare('SELECT employee_uuid, assignment_experience, company_name, job_title, start_date, end_date
            FROM employee_experiences WHERE id = ? FOR UPDATE');
        $lookup->execute([$request['experience_id']]);
        $experience = $lookup->fetch(PDO::FETCH_ASSOC);
        $lookup->closeCursor();
        if (!$experience || ($request['experience_created'] === null && !(int) $experience['assignment_experience'])) {
            return;
        }
        $end = EthiopianDateHelper::parseGregorianDate($request['effective_date'])?->modify('-1 day')->format('Y-m-d');
        if (!(int) $experience['assignment_experience'] || $experience['employee_uuid'] !== $request['employee_uuid']
            || $experience['company_name'] !== $request['organization_name'] || $experience['job_title'] !== $request['old_position_name']
            || $experience['start_date'] !== $request['assignment_start_date'] || $experience['end_date'] !== $end) {
            throw new DomainException('experience_period_conflict');
        }
        $related = $this->db->prepare("SELECT 1 FROM employee_separations WHERE experience_id = ? AND id <> ?
            AND status = 'completed' AND movement = 'internal' LIMIT 1");
        $related->execute([$request['experience_id'], $request['id']]);
        if ($related->fetchColumn()) {
            throw new DomainException('experience_period_conflict');
        }
        $this->db->prepare('DELETE FROM employee_experiences WHERE id = ?')->execute([$request['experience_id']]);
    }

    // Locate an existing experience that can be linked safely to the assignment.
    private function findCompatibleExperience(array $request, string $employmentSituation, DateTimeImmutable $effective): ?string
    {
        $employmentType = $employmentSituation === 'ጊዜያዊ' ? 'Contract' : 'Full-time';
        $start = $request['assignment_start_date'];
        $end = $effective->modify('-1 day')->format('Y-m-d');
        $existing = $this->db->prepare("SELECT x.id, x.job_title, x.employment_type, x.start_date, x.end_date, x.is_deleted,
                EXISTS (SELECT 1 FROM employee_separations s WHERE s.employee_uuid = x.employee_uuid
                    AND s.experience_id = x.id AND s.movement = 'internal' AND s.status = 'completed') AS linked
            FROM employee_experiences x WHERE x.employee_uuid = :employee AND (
                (x.is_deleted = 0 AND x.end_date >= :start AND (x.company_name IN (:office, :branchName)
                    OR EXISTS (SELECT 1 FROM employee_separations s WHERE s.employee_uuid = x.employee_uuid
                        AND s.organization_id = :organization AND s.movement = 'internal' AND s.status = 'completed'
                        AND (s.experience_id = x.id OR x.company_name IN (s.organization_name, s.branch_name)))))
                OR (x.is_deleted <> 0 AND x.assignment_experience = 1
                    AND x.start_date = :archivedStart AND x.company_name = :archivedOffice)) FOR UPDATE");
        $existing->execute([
            'employee' => $request['employee_uuid'],
            'start' => $start,
            'office' => $request['organization_name'],
            'branchName' => $request['branch_name'],
            'organization' => $request['organization_id'],
            'archivedStart' => $start,
            'archivedOffice' => $request['organization_name'],
        ]);
        $records = $existing->fetchAll(PDO::FETCH_ASSOC);
        if (!$records) {
            return null;
        }
        $record = $records[0];
        if (count($records) !== 1 || (int) $record['is_deleted'] !== 0 || (int) $record['linked'] !== 0
            || $record['start_date'] !== $start || $record['end_date'] !== $end
            || $record['job_title'] !== $request['old_position_name'] || $record['employment_type'] !== $employmentType) {
            throw new DomainException('experience_period_conflict');
        }
        return $record['id'];
    }

    // Record the previous assignment as work experience when a position changes.
    private function archiveExperience(array $request, string $employmentSituation, DateTimeImmutable $effective): array
    {
        $existing = $this->findCompatibleExperience($request, $employmentSituation, $effective);
        if ($existing !== null) {
            return [$existing, 0];
        }
        $id = Uuid::uuid4()->toString();
        $stmt = $this->db->prepare('INSERT INTO employee_experiences
            (id, employee_uuid, company_name, start_date, job_title, employment_type, end_date, registered_by, assignment_experience)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)');
        $stmt->execute([
            $id, $request['employee_uuid'], $request['organization_name'], $request['assignment_start_date'],
            $request['old_position_name'], $employmentSituation === 'ጊዜያዊ' ? 'Contract' : 'Full-time',
            $effective->modify('-1 day')->format('Y-m-d'), $request['registered_by'],
        ]);
        return [$id, 1];
    }

    private function rollback(): void
    {
        if ($this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }
}
