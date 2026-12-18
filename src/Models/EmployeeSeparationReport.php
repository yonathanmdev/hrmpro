<?php
// Branch-scoped separation/transfer filters, distinct employee counts, breakdowns, chronological charts and paginated rows. EmployeeSeparationReportController prepares the view.

namespace App\Models;

use App\Helpers\AmharicNormalizer;
use App\Helpers\EmployeeSeparationPeriods;
use App\Helpers\EthiopianDateHelper;
use PDO;
use Throwable;

class EmployeeSeparationReport
{
    private const FINALIZED = "((s.status = 'approved' AND s.movement = 'external')
        OR (s.status = 'completed' AND s.movement = 'internal'))";
    public function __construct(private PDO $db)
    {
    }

    public function countFinalizedPeople(
        string $organization, string $branch, ?string $from = null, ?string $to = null
    ): int {
        [$where, $params] = $this->separationScope($organization, $branch, compact('from', 'to'));
        $stmt = $this->db->prepare('SELECT COUNT(DISTINCT s.employee_uuid) FROM employee_separations s WHERE ' . $where);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function recordedDateRange(string $organization, string $branch): array
    {
        [$where, $params] = $this->separationScope($organization, $branch, ['status' => 'all']);
        $stmt = $this->db->prepare('SELECT MIN(s.effective_date), MAX(s.effective_date)
            FROM employee_separations s WHERE ' . $where . " AND s.effective_date >= '1000-01-01'");
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_NUM);
    }

    // Build summary totals, time series, dimension breakdowns and the paginated name list from one filtered dataset.
    public function report(
        string $organization, string $branch, array $filters, ?array $buckets = [], int $page = 1, int $pageSize = 20
    ): array {
        [$records, $params] = $this->filteredRecords($organization, $branch, $filters);
        $pageSize = max(1, min(100, $pageSize));
        $ownsTransaction = !$this->db->inTransaction();
        if ($ownsTransaction) {
            $this->db->beginTransaction();
        }

        try {
            $summary = $this->summary($records, $params);
            if ($buckets === null) {
                $firstDate = EthiopianDateHelper::parseGregorianDate($summary['first_date']);
                $lastDate = EthiopianDateHelper::parseGregorianDate($summary['last_date']);
                $buckets = $firstDate && $lastDate ? EmployeeSeparationPeriods::buckets($firstDate, $lastDate) : [];
            }
            unset($summary['first_date'], $summary['last_date']);
            $summary = array_map('intval', $summary);
            $pages = max(1, (int) ceil($summary['records'] / $pageSize));
            $page = min($pages, max(1, $page));
            $result = [
                'summary' => $summary,
                'breakdowns' => $this->breakdowns($records, $params),
                'timeline' => $this->timeline($records, $params, $buckets),
                'rows' => $this->namedRows($records, $params, $page, $pageSize),
                'pagination' => ['page' => $page, 'page_size' => $pageSize, 'total' => $summary['records'], 'pages' => $pages],
                'education_options' => $this->educationOptions($organization, $branch),
            ];
            if ($ownsTransaction) {
                $this->db->commit();
            }
            return $result;
        } catch (Throwable $error) {
            if ($ownsTransaction && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    // Build organization/branch and lifecycle status conditions.
    private function separationScope(string $organization, string $branch, array $filters): array
    {
        $where = ['s.organization_id = :organization', 's.branch_id = :branch'];
        $params = compact('organization', 'branch');
        $status = $filters['status'] ?? 'finalized';
        if (is_string($status) && isset(EmployeeSeparation::STATUSES[$status])) {
            $where[] = 's.status = :status';
            $params['status'] = $status;
        } elseif ($status !== 'all') {
            $where[] = self::FINALIZED;
        }

        foreach (['from' => 'effective_date >=', 'to' => 'effective_date <=', 'reason' => 'reason =', 'movement' => 'movement ='] as $key => $condition) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $where[] = "s.{$condition} :{$key}";
                $params[$key] = $filters[$key];
            }
        }
        return [implode(' AND ', $where), $params];
    }

    // Apply period, reason, demographic and search filters to the separation records.
    private function filteredRecords(string $organization, string $branch, array $filters): array
    {
        [$scope, $params] = $this->separationScope($organization, $branch, $filters);
        $where = [];
        foreach (['sex', 'education', 'tenure'] as $attribute) {
            if (isset($filters[$attribute]) && $filters[$attribute] !== '') {
                $where[] = "r.{$attribute} = :{$attribute}";
                $params[$attribute] = $filters[$attribute];
            }
        }

        $terms = preg_split('/[\s፡]+/u', trim($filters['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($terms as $index => $term) {
            $matches = ["CONCAT_WS(' ', r.employee_name, r.employee_code, r.applied_employee_code, r.old_position_name,
                r.old_position_code, r.target_position_name, r.target_position_code, r.destination_organization,
                r.reason_detail, r.reason, r.status, r.movement, r.sex, r.education) LIKE :search_{$index} ESCAPE '!'"];
            $params['search_' . $index] = $this->literalSearch($term);
            $normalized = AmharicNormalizer::normalize($term);
            if ($normalized !== '') {
                $matches[] = "r.normalized_name LIKE :normalized_{$index} ESCAPE '!'";
                $params['normalized_' . $index] = $this->literalSearch($normalized);
            }
            foreach (['reason' => EmployeeSeparation::REASONS, 'status' => EmployeeSeparation::STATUSES] as $field => $labels) {
                foreach ($labels as $key => $label) {
                    if (mb_stripos($label, $term, 0, 'UTF-8') !== false) {
                        $parameter = "search_{$index}_{$field}_{$key}";
                        $matches[] = "r.{$field} = :{$parameter}";
                        $params[$parameter] = $key;
                    }
                }
            }
            $where[] = '(' . implode(' OR ', $matches) . ')';
        }

        $facts = $this->facts($scope);
        $sql = "SELECT r.* FROM ({$facts}) r" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
        return [$sql, $params];
    }

    // Extract comparable employee and separation information from recorded request details.
    private function facts(string $scope): string
    {
        $validSnapshot = "CASE WHEN JSON_VALID(s.form_details) THEN s.form_details ELSE '{}' END";
        $sex = "NULLIF(NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT({$validSnapshot}, '$.sex'))), ''), 'null')";
        $education = "NULLIF(NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT({$validSnapshot}, '$.level_of_education'))), ''), 'null')";
        $years = 'CASE WHEN s.hire_date > s.effective_date THEN NULL ELSE TIMESTAMPDIFF(YEAR, s.hire_date, s.effective_date) END';

        return "SELECT f.*,
                CASE WHEN f.service_years IS NULL THEN 'unknown' WHEN f.service_years < 5 THEN 'under5'
                    WHEN f.service_years < 10 THEN '5to9' WHEN f.service_years < 20 THEN '10to19' ELSE '20plus' END AS tenure
            FROM (
                SELECT s.id, s.employee_uuid, s.employee_name, s.employee_code, s.applied_employee_code,
                    s.old_position_name, s.old_position_code, s.target_position_name, s.target_position_code,
                    s.destination_organization, s.reason, s.reason_detail, s.status, s.movement, s.effective_date,
                    s.hire_date, s.registered_date, COALESCE(e.full_name_normalized, a.full_name_normalized) AS normalized_name,
                    CASE LOWER(COALESCE({$sex}, e.sex, a.sex)) WHEN 'male' THEN 'male' WHEN 'female' THEN 'female'
                        ELSE 'unknown' END AS sex,
                    COALESCE({$education}, NULLIF(e.level_of_education, ''), NULLIF(a.level_of_education, ''), 'unknown') AS education,
                    {$years} AS service_years
                FROM employee_separations s
                LEFT JOIN employees_table e ON e.uuid = s.employee_uuid AND e.organization_id = s.organization_id
                    AND e.branch_id = s.branch_id
                LEFT JOIN employee_separation_archive a ON a.uuid = s.employee_uuid AND a.organization_id = s.organization_id
                    AND a.branch_id = s.branch_id
                WHERE {$scope}
            ) f";
    }

    // Calculate distinct employees and totals by movement/separation reason.
    private function summary(string $records, array $params): array
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) AS records, COUNT(DISTINCT r.employee_uuid) AS people,
                MIN(CASE WHEN r.effective_date >= '1000-01-01' THEN r.effective_date END) AS first_date,
                MAX(CASE WHEN r.effective_date >= '1000-01-01' THEN r.effective_date END) AS last_date,
                COUNT(DISTINCT CASE WHEN r.movement = 'internal' THEN r.employee_uuid END) AS internal,
                COUNT(DISTINCT CASE WHEN r.movement = 'external' THEN r.employee_uuid END) AS external,
                COUNT(DISTINCT CASE WHEN r.reason = 'promotion' THEN r.employee_uuid END) AS promotion,
                COUNT(DISTINCT CASE WHEN r.reason = 'retirement' THEN r.employee_uuid END) AS retirement
            FROM ({$records}) r");
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    // Group records into report dimensions such as sex, education and service.
    private function breakdowns(string $records, array $params): array
    {
        $groups = array_fill_keys(['reason', 'sex', 'tenure', 'education', 'status', 'movement'], []);
        $stmt = $this->db->prepare("SELECT d.dimension,
                CASE d.dimension WHEN 'reason' THEN r.reason WHEN 'sex' THEN r.sex WHEN 'tenure' THEN r.tenure
                    WHEN 'education' THEN r.education WHEN 'status' THEN r.status ELSE r.movement END AS group_key,
                COUNT(DISTINCT r.employee_uuid) AS people, COUNT(*) AS records
            FROM ({$records}) r CROSS JOIN (
                SELECT 'reason' AS dimension UNION ALL SELECT 'sex' UNION ALL SELECT 'tenure' UNION ALL SELECT 'education'
                UNION ALL SELECT 'status' UNION ALL SELECT 'movement'
            ) d GROUP BY d.dimension, group_key ORDER BY d.dimension, records DESC, group_key");
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $groups[$row['dimension']][] = [
                'key' => $row['group_key'],
                'people' => (int) $row['people'],
                'records' => (int) $row['records'],
            ];
        }
        return $groups;
    }

    // Aggregate records into Ethiopian reporting-period buckets.
    private function timeline(string $records, array $params, array $buckets): array
    {
        if (!$buckets) {
            return [];
        }

        $periods = [];
        $buckets = array_values($buckets);
        foreach ($buckets as $index => $bucket) {
            $periods[] = "SELECT {$index} AS period_id, CAST(:period_from_{$index} AS DATE) AS date_from,
                CAST(:period_to_{$index} AS DATE) AS date_to";
            $params["period_from_{$index}"] = $bucket['from'];
            $params["period_to_{$index}"] = $bucket['to'];
        }
        $calendar = implode(' UNION ALL ', $periods);
        $stmt = $this->db->prepare("SELECT p.period_id, COUNT(DISTINCT r.employee_uuid) AS people, COUNT(r.id) AS records,
                COUNT(DISTINCT CASE WHEN r.reason = 'promotion' THEN r.employee_uuid END) AS promotion,
                COUNT(DISTINCT CASE WHEN r.reason = 'retirement' THEN r.employee_uuid END) AS retirement
            FROM ({$calendar}) p LEFT JOIN ({$records}) r ON r.effective_date BETWEEN p.date_from AND p.date_to
            GROUP BY p.period_id ORDER BY p.period_id");
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $buckets[(int) $row['period_id']]['people'] = (int) $row['people'];
            $buckets[(int) $row['period_id']]['records'] = (int) $row['records'];
            $buckets[(int) $row['period_id']]['promotion'] = (int) $row['promotion'];
            $buckets[(int) $row['period_id']]['retirement'] = (int) $row['retirement'];
        }
        return $buckets;
    }

    // Return the matching employee-level detail page.
    private function namedRows(string $records, array $params, int $page, int $pageSize): array
    {
        $offset = ($page - 1) * $pageSize;
        $stmt = $this->db->prepare("SELECT r.id, r.employee_name, r.employee_code, r.applied_employee_code,
                r.old_position_name, r.target_position_name, r.destination_organization, r.reason, r.reason_detail,
                r.status, r.movement, r.effective_date, r.hire_date, r.sex, r.education, r.service_years, r.tenure
            FROM ({$records}) r ORDER BY r.effective_date DESC, r.registered_date DESC, r.id DESC
            LIMIT {$pageSize} OFFSET {$offset}");
        $stmt->execute($params);
        return array_map(static function (array $row): array {
            $row['service_years'] = $row['service_years'] === null ? null : (int) $row['service_years'];
            return $row;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    private function educationOptions(string $organization, string $branch): array
    {
        [$scope, $params] = $this->separationScope($organization, $branch, ['status' => 'all']);
        $facts = $this->facts($scope);
        $stmt = $this->db->prepare("SELECT DISTINCT r.education FROM ({$facts}) r ORDER BY r.education");
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function literalSearch(string $search): string
    {
        return '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }
}
