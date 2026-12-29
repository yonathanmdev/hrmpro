<?php
// Shared dashboard and employee headcount filters. DashboardController uses counts and detail rows; keep employee eligibility consistent with ReportModel.

namespace App\Models;

use PDO;

class DashboardOverview
{
    public const EMPLOYEE_CATEGORIES = ['employees', 'study-leave', 'annual-leave'];
    public const ADMIN_CATEGORIES = ['users', 'active-users', 'branches'];

    public const STAFF_SCOPE = "e.organization_id = :organization AND e.branch_id = :branch
        AND e.is_deleted <> 2 AND e.status NOT IN ('inactive', 'Onboarding')";
    private const STUDY_LEAVE = "e.status = 'Study Leave'";
    private const ANNUAL_LEAVE = "e.status = 'On Leave'";

    public function __construct(private PDO $db)
    {
    }

    public function countEmployees(string $organization, string $branch): int
    {
        $statement = $this->db->prepare('SELECT COUNT(*) FROM employees_table e WHERE ' . self::STAFF_SCOPE);
        $statement->execute(compact('organization', 'branch'));
        return (int) $statement->fetchColumn();
    }

    // Calculate employee dashboard totals with the same scoped eligibility used for details.
    public function employeeCounts(string $organization, string $branch): array
    {
        $statement = $this->db->prepare('SELECT COUNT(*) AS employees,
            COUNT(CASE WHEN ' . self::STUDY_LEAVE . ' THEN 1 END) AS study,
            COUNT(CASE WHEN ' . self::ANNUAL_LEAVE . ' THEN 1 END) AS annual
            FROM employees_table e WHERE ' . self::STAFF_SCOPE);
        $statement->execute(compact('organization', 'branch'));
        return array_map('intval', $statement->fetch(PDO::FETCH_ASSOC));
    }

    public function adminCounts(string $role, string $organization, string $branch): array
    {
        $counts = [];
        foreach (self::ADMIN_CATEGORIES as $category) {
            [$from, $condition, $params] = $this->adminScope($category, $role, $organization, $branch);
            $statement = $this->db->prepare("SELECT COUNT(*) {$from} WHERE {$condition}");
            $statement->execute($params);
            $counts[$category] = (int) $statement->fetchColumn();
        }
        return $counts;
    }

    // Return category-specific employee/detail data for the dashboard card opened by the user.
    public function details(string $category, string $role, string $organization, string $branch, string $search, int $page): array
    {
        $employeeList = in_array($category, self::EMPLOYEE_CATEGORIES, true);
        if ($employeeList) {
            [$condition, $params] = $this->employeeScope($category, $organization, $branch);
            $from = 'FROM employees_table e
                LEFT JOIN job_property j ON j.id = e.job_property_id AND j.organization_id = e.organization_id
                    AND j.branch_id = e.branch_id';
            $id = 'e.uuid';
            $name = "CONCAT_WS(' ', e.first_name, e.father_name, e.g_father_name)";
            $columns = "{$id} AS id, {$name} AS name, e.employee_id AS code, e.status, e.is_deleted, j.job_name AS context";
            $searchFields = "{$name}, e.employee_id, j.job_name, e.status";
        } else {
            [$from, $condition, $params] = $this->adminScope($category, $role, $organization, $branch);
            if ($category === 'branches') {
                $id = 'b.id';
                $name = 'b.name';
                $columns = 'b.id, b.name, b.alt_name AS code, b.status, b.is_deleted, p.name AS context';
                $searchFields = 'b.name, b.alt_name, b.status, p.name';
            } else {
                $id = 'u.id';
                $name = "CONCAT_WS(' ', u.first_name, u.father_name, u.grand_father_name)";
                $columns = "u.id, {$name} AS name, u.role AS code, u.status, u.is_deleted, b.name AS context";
                $searchFields = "{$name}, u.role, u.status, b.name";
            }
        }
        if ($search !== '') {
            $condition .= " AND CONCAT_WS(' ', {$searchFields}) LIKE :search ESCAPE '!'";
            $params['search'] = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        }

        $records = $this->db->prepare("SELECT COUNT(*) {$from} WHERE {$condition}");
        $records->execute($params);
        $total = (int) $records->fetchColumn();
        $perPage = 20;
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $lastPage);
        $offset = ($page - 1) * $perPage;
        $statement = $this->db->prepare("SELECT {$columns} {$from} WHERE {$condition}
            ORDER BY {$name}, {$id} LIMIT {$perPage} OFFSET {$offset}");
        $statement->execute($params);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        return compact('rows', 'total', 'page', 'perPage', 'lastPage');
    }

    public function includesEmployee(string $category, string $organization, string $branch, string $uuid): bool
    {
        [$condition, $params] = $this->employeeScope($category, $organization, $branch);
        $statement = $this->db->prepare("SELECT 1 FROM employees_table e WHERE {$condition} AND e.uuid = :uuid");
        $statement->execute($params + compact('uuid'));
        return (bool) $statement->fetchColumn();
    }

    // Define the shared in-service employee condition for counts and detail lists.
    private function employeeScope(string $category, string $organization, string $branch): array
    {
        $condition = self::STAFF_SCOPE . match ($category) {
            'study-leave' => ' AND ' . self::STUDY_LEAVE,
            'annual-leave' => ' AND ' . self::ANNUAL_LEAVE,
            default => '',
        };
        return [$condition, compact('organization', 'branch')];
    }

    // Build the scope for administrative account and organization statistics.
    private function adminScope(string $category, string $role, string $organization, string $branch): array
    {
        if ($category === 'branches') {
            $alias = 'b';
            $branchColumn = 'b.parent_id';
            $from = 'FROM branches b LEFT JOIN branches p ON p.id = b.parent_id AND p.organization_id = b.organization_id';
            $conditions = ['b.is_deleted = 0'];
        } else {
            $alias = 'u';
            $branchColumn = 'u.branch_id';
            $from = 'FROM users u LEFT JOIN branches b ON b.id = u.branch_id AND b.organization_id = u.organization_id';
            $conditions = $category === 'active-users' ? ["u.status = 'active'", 'u.is_deleted = 0'] : ['1=1'];
        }
        $params = [];
        if ($role === 'org_admin') {
            if ($organization === '') {
                return [$from, '1=0', $params];
            }
            $conditions[] = "{$alias}.organization_id = :organization";
            $params['organization'] = $organization;
        }
        if ($branch !== '') {
            $conditions[] = "{$branchColumn} = :branch";
            $params['branch'] = $branch;
        }
        return [$from, implode(' AND ', $conditions), $params];
    }
}
