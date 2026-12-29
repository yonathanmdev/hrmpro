<?php
// Salary benefit registration, correction, deletion, history and editable letter routes. EmployeeSalary performs transactions; EmployeeBenefitsLetter formats text and amounts.

namespace App\Controllers;

use App\Helpers\AuditHelper;
use App\Helpers\AuthHelper;
use App\Models\Branch;
use App\Models\EmployeeSalary;
use DomainException;
use PDOException;
use Ramsey\Uuid\Uuid;

// Teddyroutes.php maps /employee-benefits URLs here. EmployeeSalary handles database operations;
// the employee-benefits views render the form, history and printable letter.
final class EmployeeBenefitsController extends BaseController
{
    // Load the selected employee in this branch and build the salary preview data.
    public function form(array $params = []): void
    {
        [$organization, $branch] = $this->scope();
        $id = $params['uuid'] ?? '';
        $model = new EmployeeSalary($this->db);
        $ready = $model->isReady();
        $employee = $id !== '' && Uuid::isValid($id) ? $model->findEmployee($organization, $branch, $id) : false;
        if ($id !== '' && !$employee) {
            http_response_code(404);
        }
        if ($employee) {
            $employee = array_replace($employee, $model->breakdown($employee));
        }
        $timeline = $employee ? $model->previewTimeline($model->assignmentRows(
            $organization, $branch, $employee['uuid'], $employee['job_property_id'], $employee['salary_assignment_id']
        )) : [];
        $draft = $_SESSION['employee_benefit_draft'][$id] ?? [];
        unset($_SESSION['employee_benefit_draft']);
        $csrfToken = $this->csrfToken();
        $requestId = Uuid::uuid4()->toString();
        $this->render('employee-benefits', compact('employee', 'ready', 'csrfToken', 'requestId', 'draft', 'timeline') + [
            'reasons' => EmployeeSalary::REASONS,
        ]);
    }

    // Reopen an existing adjustment, including historical assignments, using its recorded details.
    public function edit(array $params = []): void
    {
        [$organization, $branch] = $this->scope();
        $id = $params['uuid'] ?? '';
        $model = new EmployeeSalary($this->db);
        $editing = Uuid::isValid($id) && $model->supportsCorrections() ? $model->findAdjustment($organization, $branch, $id) : false;
        if (!$editing || $editing['voided_at'] !== null) {
            http_response_code(404);
            return;
        }
        $employee = [
            'uuid' => $editing['employee_uuid'], 'employee_name' => $editing['employee_name'], 'employee_id' => $editing['employee_code'],
            'job_name' => $editing['position_name'], 'dereja' => $editing['position_grade'], 'salary_base' => $editing['base_salary'],
            'salary' => $editing['total_salary'], 'salary_step' => $editing['step_after'],
            'salary_adjustment' => (float) $editing['total_salary'] - (float) $editing['base_salary'],
        ];
        $draft = $_SESSION['employee_benefit_draft'][$id] ?? [
            'type' => $editing['reason_type'], 'reason' => $editing['reason'],
            'amount' => number_format(abs((float) $editing['amount_change']), 2, '.', ''),
            'steps' => abs((int) $editing['step_change']),
            'direction' => $editing['amount_change'] < 0 || $editing['step_change'] < 0 ? 'decrease' : 'increase',
            'effective_date' => $editing['effective_date'],
        ];
        unset($_SESSION['employee_benefit_draft']);
        $ready = true;
        $csrfToken = $this->csrfToken();
        $timeline = $model->previewTimeline($model->assignmentRows(
            $organization, $branch, $editing['employee_uuid'], $editing['position_id'], $editing['assignment_id']
        ));
        $this->render('employee-benefits', compact('employee', 'ready', 'csrfToken', 'editing', 'draft', 'timeline') + [
            'reasons' => EmployeeSalary::REASONS,
        ]);
    }

    // Receive the registration form, delegate validation and insertion, then redirect to history.
    public function save(): void
    {
        $scope = $this->postScope();
        if ($scope === null) {
            return;
        }
        [$organization, $branch] = $scope;
        $employee = $this->posted('employee_uuid');
        $actor = $_SESSION['user']['id'] ?? '';
        if (!Uuid::isValid($employee) || !Uuid::isValid($actor)) {
            http_response_code(400);
            return;
        }

        $data = $this->adjustmentInput() + [
            'id' => $this->posted('request_id'),
            'assignment' => $this->posted('assignment_id'),
            'position' => $this->posted('position_id'),
        ];
        try {
            if ((new EmployeeSalary($this->db))->record($organization, $branch, $employee, $actor, $data)) {
                AuditHelper::log('employee_salary_adjusted', 'employee', $employee, null, $data);
            }
        } catch (DomainException | PDOException $error) {
            $this->saveError($error);
            $_SESSION['employee_benefit_draft'] = [$employee => $data];
            $this->redirect('/employee-benefits/' . $employee);
            return;
        }

        $_SESSION['success'] = 'የደመወዝ ማስተካከያው ተመዝግቧል።';
        $this->redirect('/employee-benefits-history/' . $employee);
    }

    public function update(): void
    {
        $this->saveCorrection(false);
    }

    public function remove(): void
    {
        $this->saveCorrection(true);
    }

    // Update and remove share the same validation, audit trail and transactional model method.
    private function saveCorrection(bool $void): void
    {
        $scope = $this->postScope();
        if ($scope === null) {
            return;
        }
        [$organization, $branch] = $scope;
        $id = $this->posted('id');
        $revision = filter_var($this->posted('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $actor = $_SESSION['user']['id'] ?? '';
        if (!Uuid::isValid($id) || !Uuid::isValid($actor) || $revision === false) {
            http_response_code(400);
            return;
        }
        $model = new EmployeeSalary($this->db);
        $record = $model->isReady() ? $model->findAdjustment($organization, $branch, $id) : false;
        if (!$record) {
            http_response_code(404);
            return;
        }
        $data = $void ? null : $this->adjustmentInput();
        $note = $this->posted('correction_reason');
        $history = '/employee-benefits-history/' . $record['employee_uuid'];
        try {
            [$old, $current] = $model->correct($organization, $branch, $id, $actor, $revision, $note, $data);
            AuditHelper::log($void ? 'employee_salary_adjustment_voided' : 'employee_salary_adjustment_corrected',
                'employee', $record['employee_uuid'], $old, $current);
        } catch (DomainException | PDOException $error) {
            $this->saveError($error);
            if (!$void && $error->getMessage() !== 'request_changed') {
                $_SESSION['employee_benefit_draft'] = [$id => $data + ['correction_reason' => $note]];
                $this->redirect('/employee-benefits-edit/' . $id);
            } else {
                $this->redirect($history);
            }
            return;
        }
        $_SESSION['success'] = $void ? 'የደመወዝ ማስተካከያው ተሰርዟል።' : 'የደመወዝ ማስተካከያው ታርሟል።';
        $this->redirect($history);
    }

    // Fetch a salary adjustment by ID for views/employee-benefits-letter.php.
    public function letter(array $params = []): void
    {
        [$organization, $branch] = $this->scope();
        $id = $params['uuid'] ?? '';
        $model = new EmployeeSalary($this->db);
        $record = Uuid::isValid($id) && $model->isReady() ? $model->findAdjustment($organization, $branch, $id) : false;
        if (!$record) {
            http_response_code(404);
            return;
        }
        $this->renderPrintable('employee-benefits-letter', [
            'letterhead' => (new Branch($this->db))->letterhead($organization, $branch),
            'record' => $record, 'csrfToken' => $this->csrfToken(),
        ]);
    }

    // Save edited paragraph text; revision and letter_version protect concurrent edits.
    public function saveLetter(): void
    {
        $scope = $this->postScope();
        if ($scope === null) {
            return;
        }
        [$organization, $branch] = $scope;
        $id = $this->posted('id');
        $actor = $_SESSION['user']['id'] ?? '';
        $revision = filter_var($this->posted('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $version = filter_var($this->posted('letter_version'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $content = $_POST['letter'] ?? null;
        if (!Uuid::isValid($id) || !Uuid::isValid($actor) || $revision === false || $version === false || !is_array($content)) {
            http_response_code(400);
            return;
        }
        $model = new EmployeeSalary($this->db);
        $record = $model->isReady() ? $model->findAdjustment($organization, $branch, $id) : false;
        if (!$record) {
            http_response_code(404);
            return;
        }
        try {
            $model->saveLetter($organization, $branch, $id, $actor, $revision, $version, $content);
            AuditHelper::log('employee_benefit_letter_saved', 'employee', $record['employee_uuid'], null, [
                'adjustment_id' => $id, 'letter_version' => $version + 1,
            ]);
            $_SESSION['success'] = 'የተስተካከለው የደብዳቤ ጽሑፍ ተቀምጧል።';
        } catch (DomainException | PDOException $error) {
            $this->saveError($error);
        }
        $this->redirect('/employee-benefits-letter/' . $id);
    }

    public function list(): void
    {
        $this->showHistory(null);
    }

    public function employeeHistory(array $params = []): void
    {
        $id = $params['uuid'] ?? '';
        if (!Uuid::isValid($id)) {
            http_response_code(404);
            return;
        }
        $this->showHistory($id);
    }

    // Assemble a searchable, paginated list for the whole branch or one employee.
    private function showHistory(?string $id): void
    {
        [$organization, $branch] = $this->scope();
        $model = new EmployeeSalary($this->db);
        $ready = $model->isReady();
        $query = $_GET['q'] ?? '';
        $search = is_string($query) && mb_check_encoding($query, 'UTF-8') ? mb_substr(trim($query), 0, 120, 'UTF-8') : '';
        $requestedPage = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1;
        $result = $ready ? $model->history($organization, $branch, $id, $search, $requestedPage) : [
            'rows' => [], 'total' => 0, 'page' => 1, 'lastPage' => 1,
        ];
        $employee = $id === null ? false : $model->findEmployee($organization, $branch, $id);
        if ($employee) {
            $employee = array_replace($employee, $model->breakdown($employee));
        }
        if ($id !== null && !$employee && $result['total'] === 0 && $search === '') {
            http_response_code(404);
        }
        $canCorrect = $ready && $model->supportsCorrections();
        $csrfToken = $this->csrfToken();
        $this->render('employee-benefits-history', compact('id', 'employee', 'ready', 'search', 'result', 'canCorrect', 'csrfToken') + [
            'reasons' => EmployeeSalary::REASONS,
        ]);
    }

    // Protect every write with role, organization/branch, HTTP method and CSRF checks.
    private function postScope(): ?array
    {
        $scope = $this->scope();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            http_response_code(405);
            header('Allow: POST');
            return null;
        }
        if (!isset($_SESSION['employee_benefit_csrf']) || !hash_equals($_SESSION['employee_benefit_csrf'], $this->posted('csrf_token'))) {
            http_response_code(403);
            return null;
        }
        return $scope;
    }

    private function csrfToken(): string
    {
        return $_SESSION['employee_benefit_csrf'] ??= bin2hex(random_bytes(32));
    }

    // Keep submitted adjustment fields consistent between new records and corrections.
    private function adjustmentInput(): array
    {
        return [
            'type' => $this->posted('reason_type'), 'direction' => $this->posted('direction'),
            'amount' => $this->posted('amount'), 'steps' => $this->posted('steps'), 'reason' => $this->posted('reason'),
            'effective_date' => $this->posted('effective_date'),
        ];
    }

    // Translate model validation errors to user-facing messages and log database failures.
    private function saveError(DomainException | PDOException $error): void
    {
        if ($error instanceof PDOException) {
            error_log('Could not save employee benefit: ' . $error->getMessage());
        }
        $_SESSION['error'] = match ($error->getMessage()) {
            'schema_unavailable' => 'የጥቅማ ጥቅም ማስቀመጫው ገና አልተዘጋጀም።',
            'employee_unavailable' => 'ሠራተኛውንና የመደቡን ደመወዝ ያረጋግጡ።',
            'assignment_changed' => 'የሠራተኛው መደብ ተቀይሯል። አዲሱን መደብና ደመወዝ ያረጋግጡ።',
            'request_changed' => 'መዝገቡ ተለውጧል። ገጹን አድሰው ይሞክሩ።',
            'invalid_fields' => 'የጭማሪ ወይም ቅናሽ ምርጫውን፣ መጠኑንና ምክንያቱን ያረጋግጡ።',
            'invalid_effective_date' => 'የጥቅማ ጥቅሙ ተፈጻሚ የሚሆንበትን ቀን ይምረጡ።',
            'effective_date_outside_assignment' => 'ተፈጻሚ የሚሆንበት ቀን የሠራተኛው የመደብ ምደባ ዘመን ውስጥ መሆን አለበት።',
            'invalid_letter' => 'ጉዳዩንና የደብዳቤውን ጽሑፍ ያረጋግጡ።',
            'invalid_result' => 'ከማስተካከያው በኋላ የሚቀረው ደመወዝና እርከን ከሚፈቀደው ገደብ ውጭ ነው።',
            'correction_note_required' => 'የማስተካከያውን ወይም የስረዛውን ምክንያት ያስገቡ።',
            default => 'መዝገቡን ማስቀመጥ አልተቻለም። እንደገና ይሞክሩ።',
        };
    }

    private function scope(): array
    {
        AuthHelper::checkRole(['hr_director', 'hr_officer']);
        $organization = $_SESSION['user']['organization_id'] ?? '';
        $branch = $_SESSION['user']['branch_id'] ?? '';
        if ($organization === '' || $branch === '') {
            http_response_code(403);
            exit();
        }
        header('Cache-Control: private, no-store');
        return [$organization, $branch];
    }

    private function posted(string $key): string
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) && mb_check_encoding($value, 'UTF-8') ? trim($value) : '';
    }

    private function redirect(string $path): void
    {
        header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . $path, true, 303);
    }
}
