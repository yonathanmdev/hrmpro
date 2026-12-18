<?php
// Dashboard totals and clickable detail pages. DashboardOverview supplies the scoped records; dashboard.php and dashboard-details.php render them.

namespace App\Controllers;

use App\Helpers\AuthHelper;
use App\Models\DashboardOverview;
use App\Models\EmployeeGuarantor;
use App\Models\EmployeeRegistration;
use App\Models\EmployeeSeparationReport;
use PDOException;
use Ramsey\Uuid\Uuid;

class DashboardController extends BaseController
{
    private const ADMIN_ROLES = ['system_admin', 'org_admin'];
    private const HR_ROLES = ['hr_director', 'hr_officer'];

    // HTTP route /dashboard (registered in the router).
    public function index(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        AuthHelper::checkRole([...self::ADMIN_ROLES, ...self::HR_ROLES]);
        $user = $_SESSION['user'];
        $role = $user['role'];
        $organization = (string) ($user['organization_id'] ?? '');
        $branch = (string) ($user['branch_id'] ?? '');
        $employeeCounts = [];
        $adminCounts = [];
        $separationPeople = null;
        $overview = new DashboardOverview($this->db);

        try {
            if (in_array($role, self::ADMIN_ROLES, true)) {
                $adminCounts = $overview->adminCounts($role, $organization, $branch);
            } elseif ($organization !== '' && $branch !== '') {
                $employeeCounts = $overview->employeeCounts($organization, $branch);
                $separationPeople = (new EmployeeSeparationReport($this->db))->countFinalizedPeople($organization, $branch);
            }
        } catch (PDOException $error) {
            error_log('Could not load dashboard counts: ' . $error->getMessage());
        }

        $this->render('dashboard', [
            'title' => 'HRM - ዳሽቦርድ',
            'role' => $role,
            'user' => $user,
            'total_employees' => $employeeCounts['employees'] ?? null,
            'onleave_employees' => $employeeCounts['annual'] ?? null,
            'studyleave_employees' => $employeeCounts['study'] ?? null,
            'total_branches' => $adminCounts['branches'] ?? null,
            'total_users' => $adminCounts['users'] ?? null,
            'active_users' => $adminCounts['active-users'] ?? null,
            'separationPeople' => $separationPeople,
        ]);
    }

    // HTTP route /dashboard-details (registered in the router).
    public function details(array $route): void
    {
        $category = $route['uuid'] ?? '';
        $employeeList = in_array($category, DashboardOverview::EMPLOYEE_CATEGORIES, true);
        if (!$employeeList && !in_array($category, DashboardOverview::ADMIN_CATEGORIES, true)) {
            http_response_code(404);
            return;
        }

        AuthHelper::checkRole($employeeList ? self::HR_ROLES : self::ADMIN_ROLES);
        $user = $_SESSION['user'];
        $role = $user['role'];
        $organization = (string) ($user['organization_id'] ?? '');
        $branch = (string) ($user['branch_id'] ?? '');
        if (($employeeList && ($organization === '' || $branch === '')) || ($role === 'org_admin' && $organization === '')) {
            $_SESSION['error'] = 'ዝርዝሩን ለማየት የቅርንጫፍ ምደባ ያስፈልጋል።';
            header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . '/dashboard', true, 303);
            return;
        }
        header('Cache-Control: private, no-store');

        $overview = new DashboardOverview($this->db);
        $query = $_GET['q'] ?? '';
        $search = is_string($query) && mb_check_encoding($query, 'UTF-8') ? mb_substr(trim($query), 0, 100, 'UTF-8') : '';
        $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        if (!empty($route['record_id'])) {
            if (!$employeeList) {
                http_response_code(404);
                return;
            }
            $this->employeeProfile($overview, $category, $organization, $branch, $route['record_id'], $search, $page);
            return;
        }

        $loadError = false;
        try {
            $details = $overview->details($category, $role, $organization, $branch, $search, $page);
        } catch (PDOException $error) {
            error_log('Could not load dashboard details: ' . $error->getMessage());
            $loadError = true;
            http_response_code(500);
            $details = ['rows' => [], 'total' => 0, 'page' => 1, 'perPage' => 20, 'lastPage' => 1];
        }
        $this->render('dashboard-details', $details + compact('category', 'employeeList', 'search', 'loadError'));
    }

    private function employeeProfile(
        DashboardOverview $overview, string $category, string $organization, string $branch, string $uuid, string $search, int $page
    ): void {
        if (!Uuid::isValid($uuid) || !$overview->includesEmployee($category, $organization, $branch, $uuid)) {
            http_response_code(404);
            return;
        }
        $employee = (new EmployeeRegistration($this->db))->getEmployeeByUuid($uuid);
        if (!$employee || $employee['organization_id'] !== $organization || $employee['branch_id'] !== $branch
            || (int) $employee['is_deleted'] === 2) {
            http_response_code(404);
            return;
        }
        $guarantor = (new EmployeeGuarantor($this->db))->getByEmployeeId($uuid);
        $filters = array_filter(['q' => $search, 'page' => $page], static fn ($value): bool => $value !== '' && $value !== 1);
        $profileBackUrl = rtrim($_ENV['BASE_URL'], '/') . '/dashboard-details/' . $category
            . ($filters ? '?' . http_build_query($filters) : '');
        $this->render('employee-views', compact('employee', 'guarantor', 'profileBackUrl'));
    }
}
