<?php
// Shared separation, promotion and internal-transfer workflow. EmployeeSeparation validates status and applies position/experience changes; employee-separation views supply forms and decisions.

namespace App\Controllers;

use App\Helpers\AuditHelper;
use App\Helpers\AuthHelper;
use App\Helpers\EthiopianDateHelper;
use App\Models\Anual_rest_Model;
use App\Models\Branch;
use App\Models\EmployeeArchiveHistory;
use App\Models\EmployeeSeparation;
use App\Models\Position;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDOException;
use Ramsey\Uuid\Uuid;

class EmployeeSeparationController extends BaseController
{
    private const REASONS = EmployeeSeparation::REASONS;
    private const STATUSES = EmployeeSeparation::STATUSES;
    private const HR_ROLES = ['hr_officer', 'hr_director'];

    // HTTP route /employee-separation (registered in the router).
    public function showForm(array $params = []): void
    {
        [$organization, $branch] = $this->scope(['hr_officer']);
        $this->renderForm($organization, $branch, $params['uuid'] ?? '');
    }

    // HTTP route /employee-promotion (registered in the router).
    public function showPromotionForm(array $params = []): void
    {
        [$organization, $branch] = $this->scope(['hr_officer']);
        $this->renderForm($organization, $branch, $params['uuid'] ?? '', promotion: true);
    }

    // HTTP route /employee-separation-edit (registered in the router).
    public function showEdit(array $params = []): void
    {
        AuthHelper::checkRole(['hr_officer']);
        $record = $this->authorizedRequest($params);
        if (!in_array($record['status'], EmployeeSeparation::EDITABLE_STATUSES, true)) {
            $_SESSION['error'] = $this->domainMessage(new DomainException('request_unavailable'));
            $this->redirect('/employee-separation-request/' . $record['id']);
        }
        $this->renderForm($record['organization_id'], $record['branch_id'], $record['employee_uuid'], $record);
    }

    // Prepare a shared separation/promotion form with scoped employee details, available positions and saved draft.
    private function renderForm(
        string $organization, string $branch, string $uuid, ?array $editingRequest = null, bool $promotion = false
    ): void {
        $today = $this->today();
        $requestsPath = $promotion ? '/employee-promotion-requests' : '/employee-separation-requests';
        try {
            $model = new EmployeeSeparation($this->db);
            $employee = Uuid::isValid($uuid) ? $model->findEmployee($organization, $branch, $uuid) : false;
            if (!$employee) {
                $_SESSION['error'] = 'በሥራ ላይ ያለ ሠራተኛ ይምረጡ።';
                $this->redirect($requestsPath);
            }
            $positions = array_filter((new Position($this->db))->getActiveJobsByBranch($branch),
                static fn (array $job): bool => $job['id'] !== $employee['job_property_id']);
            $unusedLeaveDays = (new Anual_rest_Model($this->db))->availableDaysForEmployee(
                $organization, $branch, $uuid, EthiopianDateHelper::parseGregorianDate($today)
            );
            $trainingProfession = $employee['department'];
        } catch (PDOException $e) {
            error_log('Could not open separation form: ' . $e->getMessage());
            $_SESSION['error'] = 'የመልቀቂያ ቅጹን መክፈት አልተቻለም።';
            $this->redirect($requestsPath);
        }

        $draftKey = $editingRequest['id'] ?? ($promotion ? 'promotion/' . $uuid : $uuid);
        $draft = $_SESSION['separation_draft'][$draftKey] ?? [];
        unset($_SESSION['separation_draft'][$draftKey]);
        $csrfToken = $this->csrfToken();
        $this->render('employee-separation', compact('employee', 'positions', 'draft', 'today', 'csrfToken',
            'unusedLeaveDays', 'trainingProfession', 'editingRequest', 'promotion') + $this->viewLabels());
    }

    // HTTP route /employee-separation-submit (registered in the router).
    public function submit(): void
    {
        $this->saveForm(false);
    }

    // HTTP route /employee-promotion-submit (registered in the router).
    public function submitPromotion(): void
    {
        $this->saveForm(false, promotion: true);
    }

    // HTTP route /employee-separation-update (registered in the router).
    public function update(): void
    {
        $this->saveForm(true);
    }

    // Validate submitted reason, dates, promotion destination and supporting details, then create or update the request.
    private function saveForm(bool $editing, bool $promotion = false): void
    {
        [$organization, $branch] = $this->postScope(['hr_officer']);
        $employee = $this->postText('employee_uuid');
        $id = $editing ? $this->postText('request_id') : Uuid::uuid4()->toString();
        if (!Uuid::isValid($employee) || !Uuid::isValid($id)) {
            $_SESSION['error'] = 'ትክክለኛ ሠራተኛና ጥያቄ ይምረጡ።';
            $this->redirect($promotion ? '/employee-promotion-requests' : '/employee-separation-requests');
        }
        $draftKey = $editing ? $id : ($promotion ? 'promotion/' . $employee : $employee);
        $formPath = $editing ? '/employee-separation-edit/' . $id
            : ($promotion ? '/employee-promotion/' : '/employee-separation/') . $employee;
        $revision = $this->postRevision();
        if ($editing && $revision === null) {
            $_SESSION['error'] = $this->domainMessage(new DomainException('request_changed'));
            $this->redirect($formPath);
        }

        $reason = $promotion ? 'promotion' : $this->postText('reason');
        $movement = in_array($reason, EmployeeSeparation::INTERNAL_REASONS, true) ? $this->postText('movement') : 'external';
        $effectiveDate = $this->postText('effective_date');
        $paidThrough = $this->postText('last_salary_paid_through');
        $educationEvidence = $this->postText('education_evidence') ?: 'same';
        $data = [
            'reason' => $reason,
            'movement' => $movement,
            'effective_date' => $effectiveDate,
            'reason_detail' => $reason === 'other' ? $this->postText('reason_detail') : '',
            'expected_position_id' => $this->postText('expected_position_id'),
            'expected_assignment_start_date' => $this->postText('expected_assignment_start_date'),
            'target_position_id' => $movement === 'internal' ? $this->postText('target_position_id') : null,
            'destination_organization' => $movement === 'external' ? $this->postText('destination_organization') : null,
            'education_evidence' => $educationEvidence,
            'training_profession' => $educationEvidence === 'different' ? $this->postText('training_profession') : '',
            'property_clearance' => $this->postText('property_clearance'),
            'last_salary_paid_through' => $paidThrough === '' ? null : $paidThrough,
        ];
        if (!isset(self::REASONS[$reason]) || ($reason === 'other' && $data['reason_detail'] === '')) {
            $this->rejectForm($draftKey, $formPath, $data, 'የመልቀቂያ ምክንያቱን ይሙሉ።');
        }
        if (!in_array($movement, ['internal', 'external'], true)) {
            $this->rejectForm($draftKey, $formPath, $data, 'የመደብ ለውጡ በዚህ መሥሪያ ቤት ወይም በሌላ መሥሪያ ቤት መሆኑን ይምረጡ።');
        }
        if ($movement === 'internal' && !Uuid::isValid($data['target_position_id'])) {
            $this->rejectForm($draftKey, $formPath, $data, 'የሠራተኛውን አዲስ መደብ ይምረጡ።');
        }
        if (!EthiopianDateHelper::parseGregorianDate($effectiveDate)) {
            $this->rejectForm($draftKey, $formPath, $data, 'የመልቀቂያውን ወይም የመደብ ለውጡን ቀን ይምረጡ።');
        }
        if ($paidThrough !== '' && !EthiopianDateHelper::parseGregorianDate($paidThrough)) {
            $this->rejectForm($draftKey, $formPath, $data, 'ደመወዝ የተከፈለበትን የመጨረሻ ቀን በትክክል ይምረጡ።');
        }
        if (mb_strlen($data['reason_detail']) > 500 || mb_strlen($data['property_clearance']) > 500
            || mb_strlen($data['destination_organization'] ?? '') > 255) {
            $this->rejectForm($draftKey, $formPath, $data, 'የጽሑፍ መረጃው ከተፈቀደው ርዝመት በልጧል።');
        }

        try {
            $model = new EmployeeSeparation($this->db);
            $actor = $_SESSION['user']['id'];
            $today = $this->today();
            $record = $editing
                ? $model->updateRequest($organization, $branch, $employee, $id, $data, $actor, $today, $revision)
                : $model->createRequest($organization, $branch, $employee, $id, $data, $actor, $today);
        } catch (DomainException $e) {
            if ($editing && in_array($e->getMessage(), ['request_changed', 'request_unavailable'], true)) {
                $_SESSION['error'] = $this->domainMessage($e);
                $this->redirect('/employee-separation-request/' . $id);
            }
            $this->rejectForm($draftKey, $formPath, $data, $this->domainMessage($e));
        } catch (PDOException $e) {
            error_log('Could not save separation request: ' . $e->getMessage());
            $this->rejectForm($draftKey, $formPath, $data, 'የመልቀቂያ ጥያቄውን ማስቀመጥ አልተቻለም።');
        }

        AuditHelper::log($editing ? 'employee_separation_updated' : 'employee_separation_requested',
            'employee_separation', $id, null, [
                'employee_id' => $employee,
                'old_position_id' => $record['old_position_id'],
                'target_position_id' => $record['target_position_id'],
                'reason' => $reason,
                'movement' => $movement,
                'effective_date' => $effectiveDate,
            ]);
        $_SESSION['success'] = $editing ? 'ጥያቄው ተስተካክሎ ለማጽደቂያ ቀርቧል።' : 'ጥያቄው ለHR ዳይሬክተሩ ማጽደቂያ ቀርቧል።';
        $this->redirect('/employee-separation-request/' . $id);
    }

    // HTTP route /employee-separation-requests (registered in the router).
    public function showRequests(): void
    {
        $this->renderRequests();
    }

    // HTTP route /employee-promotion-requests (registered in the router).
    public function showPromotionRequests(): void
    {
        $this->renderRequests(promotion: true);
    }

    // Build the searchable, status-filtered and paginated request list for either separation or promotion.
    private function renderRequests(bool $promotion = false): void
    {
        [$organization, $branch] = $this->scope(self::HR_ROLES);
        $status = $_GET['status'] ?? '';
        $statusFilter = is_string($status) && isset(self::STATUSES[$status]) ? $status : 'all';
        $query = $_GET['q'] ?? '';
        $search = is_string($query) && mb_check_encoding($query, 'UTF-8') ? mb_substr(trim($query), 0, 120, 'UTF-8') : '';
        $page = filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
        $pageSizes = [10, 25, 50];
        $perPage = filter_var($_GET['per_page'] ?? $pageSizes[0], FILTER_VALIDATE_INT);
        $perPage = in_array($perPage, $pageSizes, true) ? $perPage : $pageSizes[0];
        $records = [];
        $pagination = ['total' => 0, 'page' => 1, 'perPage' => $perPage, 'lastPage' => 1];
        $loadError = false;
        try {
            $pagination = (new EmployeeSeparation($this->db))->paginateRequests(
                $organization, $branch, $statusFilter === 'all' ? null : $statusFilter, $search, $page, $perPage,
                ['reason' => self::REASONS, 'status' => self::STATUSES],
                $promotion ? 'promotion' : null
            );
            $records = $pagination['records'];
        } catch (PDOException $e) {
            error_log('Could not load separation requests: ' . $e->getMessage());
            $loadError = true;
            http_response_code(500);
        }
        $this->render('employee-separation-requests', compact('records', 'statusFilter', 'search', 'pageSizes', 'pagination', 'loadError', 'promotion')
            + $this->viewLabels());
    }

    // HTTP route /employee-separation-request (registered in the router).
    public function showRequest(array $params = []): void
    {
        $record = $this->authorizedRequest($params);
        $isDirector = $_SESSION['user']['role'] === 'hr_director';
        $isOfficer = $_SESSION['user']['role'] === 'hr_officer';
        $canDecide = $isDirector && $record['status'] === 'pending';
        $canApprove = $canDecide && $record['effective_date'] <= $this->today();
        $canManage = $isOfficer && in_array($record['status'], EmployeeSeparation::EDITABLE_STATUSES, true);
        $canDelete = $canManage;
        $canCancel = $isOfficer && in_array($record['status'], EmployeeSeparation::CANCELLABLE_STATUSES, true);
        $canRevoke = $isDirector && in_array($record['status'], ['completed', 'approved'], true);
        $hasArchive = $record['status'] === 'approved' && $record['movement'] === 'external'
            && (new EmployeeArchiveHistory($this->db))->hasArchive($record['organization_id'], $record['branch_id'], $record['id']);
        $csrfToken = $this->csrfToken();
        $this->render('employee-separation-request', compact('record', 'canDecide', 'canApprove', 'canManage', 'canDelete',
            'canCancel', 'canRevoke', 'hasArchive', 'csrfToken') + $this->viewLabels());
    }

    // HTTP route /employee-separation-decide (registered in the router).
    public function decide(): void
    {
        [$organization, $branch] = $this->postScope(['hr_director']);
        $id = $this->postText('request_id');
        $decision = $this->postText('decision');
        $note = $this->postText('decision_note');
        if (!Uuid::isValid($id)) {
            $_SESSION['error'] = 'የመልቀቂያ ጥያቄው አልተገኘም።';
            $this->redirect('/employee-separation-requests');
        }
        $detail = '/employee-separation-request/' . $id;
        $revision = $this->postRevision();
        if ($revision === null) {
            $_SESSION['error'] = $this->domainMessage(new DomainException('request_changed'));
            $this->redirect($detail);
        }
        if (!in_array($decision, ['approve', 'reject'], true) || mb_strlen($note) > 500) {
            $_SESSION['error'] = 'ውሳኔውን ይምረጡ፣ ማስታወሻውም ከ500 ፊደላት እንዳይበልጥ ያድርጉ።';
            $this->redirect($detail);
        }
        try {
            $model = new EmployeeSeparation($this->db);
            $result = $model->decideRequest($organization, $branch, $id, $decision, $_SESSION['user']['id'], $note ?: null, $this->today(), $revision);
            if (!$result) {
                $_SESSION['error'] = 'ለውሳኔ የሚጠብቅ የመልቀቂያ ጥያቄ አልተገኘም።';
                $this->redirect('/employee-separation-requests');
            }
        } catch (DomainException $e) {
            $_SESSION['error'] = $this->domainMessage($e);
            $this->redirect($detail);
        } catch (PDOException $e) {
            error_log('Could not decide separation request: ' . $e->getMessage());
            $_SESSION['error'] = 'ውሳኔውን ማስቀመጥ አልተቻለም።';
            $this->redirect($detail);
        }

        $approved = $decision === 'approve';
        AuditHelper::log($approved ? 'employee_separation_approved' : 'employee_separation_rejected',
            'employee_separation', $id, null, ['decision' => $decision, 'decision_note' => $note ?: null] + $result);
        $_SESSION['success'] = match ($result['status']) {
            'completed' => 'የመደብ ለውጡ ጸድቋል። የቀድሞው መደብ በሥራ ልምድ ተመዝግቧል።',
            'approved' => 'መልቀቂያው ጸድቋል። የሠራተኛው መዝገብ ወደ መልቀቂያ ማህደር ተዛውሯል።',
            default => 'ጥያቄው ውድቅ ተደርጓል።',
        };
        $this->redirect($detail);
    }

    // HTTP route /employee-separation-manage (registered in the router).
    public function manage(): void
    {
        $action = $this->postText('action');
        [$organization, $branch] = $this->postScope($action === 'revoke' ? ['hr_director'] : ['hr_officer']);
        $id = $this->postText('request_id');
        if (!Uuid::isValid($id)) {
            $_SESSION['error'] = 'የመልቀቂያ ጥያቄው አልተገኘም።';
            $this->redirect('/employee-separation-requests');
        }
        $detail = '/employee-separation-request/' . $id;
        $revision = $this->postRevision();
        if ($revision === null) {
            $_SESSION['error'] = $this->domainMessage(new DomainException('request_changed'));
            $this->redirect($detail);
        }

        try {
            $result = (new EmployeeSeparation($this->db))->manageRequest(
                $organization, $branch, $id, $action, $_SESSION['user']['id'], $revision, $this->postText('revoke_reason')
            );
        } catch (DomainException $e) {
            $_SESSION['error'] = $this->domainMessage($e);
            $this->redirect($detail);
        } catch (PDOException $e) {
            error_log('Could not change separation request status: ' . $e->getMessage());
            $_SESSION['error'] = 'የጥያቄውን ሁኔታ ማስቀመጥ አልተቻለም።';
            $this->redirect($detail);
        }

        AuditHelper::log('employee_separation_' . $result['status'], 'employee_separation', $id, null, $result);
        $_SESSION['success'] = match ($result['status']) {
            'cancelled' => 'የመልቀቂያ ጥያቄው ተሰርዟል።',
            'deleted' => 'ጥያቄው ከመዝገቡ ተወግዷል።',
            'reopened' => 'ማጽደቂያው ተሽሯል። የሠራተኛው መደብ ተመልሶ ጥያቄው ለኦፊሰሩ ማስተካከያ ተከፍቷል።',
        };
        $this->redirect($result['status'] === 'deleted' ? '/employee-separation-requests' : $detail);
    }

    // HTTP route /employee-separation-count (registered in the router).
    public function countPending(): void
    {
        AuthHelper::checkRole(['hr_director']);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store');
        $organization = $_SESSION['user']['organization_id'] ?? '';
        $branch = $_SESSION['user']['branch_id'] ?? '';
        if ($organization === '' || $branch === '') {
            http_response_code(403);
            echo json_encode(['count' => 0]);
            return;
        }
        try {
            $count = (new EmployeeSeparation($this->db))->countPending($organization, $branch);
            echo json_encode(['count' => $count]);
        } catch (PDOException $e) {
            error_log('Could not count pending separation requests: ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['count' => 0]);
        }
    }

    // HTTP route /employee-separation-print (registered in the router).
    public function printRequest(array $params = []): void
    {
        $record = $this->authorizedRequest($params);
        header('Cache-Control: private, no-store');
        $letterhead = (new Branch($this->db))->letterhead($record['organization_id'], $record['branch_id']);
        $this->renderPrintable('employee-separation-print', compact('record', 'letterhead') + $this->viewLabels());
    }

    // Check the current role and organization/branch before viewing a request.
    private function authorizedRequest(array $params): array
    {
        [$organization, $branch] = $this->scope(self::HR_ROLES);
        $id = $params['uuid'] ?? '';
        try {
            $record = Uuid::isValid($id) ? (new EmployeeSeparation($this->db))->findRequest($organization, $branch, $id) : false;
            if ($record) {
                return $record;
            }
            $_SESSION['error'] = 'የመልቀቂያ ጥያቄው አልተገኘም።';
        } catch (PDOException $e) {
            error_log('Could not read separation request: ' . $e->getMessage());
            $_SESSION['error'] = 'የመልቀቂያ ጥያቄውን መክፈት አልተቻለም።';
        }
        $this->redirect('/employee-separation-requests');
    }

    private function scope(array $roles): array
    {
        AuthHelper::checkRole($roles);
        $organization = $_SESSION['user']['organization_id'] ?? '';
        $branch = $_SESSION['user']['branch_id'] ?? '';
        if ($organization === '' || $branch === '') {
            $_SESSION['error'] = 'የመልቀቂያ ሞጁሉን ለመጠቀም የቅርንጫፍ ምደባ ያስፈልጋል።';
            $this->redirect('/dashboard');
        }
        return [$organization, $branch];
    }

    // Validate role, branch, HTTP method and CSRF for every separation write.
    private function postScope(array $roles): array
    {
        $scope = $this->scope($roles);
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            http_response_code(405);
            exit;
        }
        $token = $_POST['csrf_token'] ?? null;
        if (!is_string($token) || !isset($_SESSION['employee_separation_csrf'])
            || !hash_equals($_SESSION['employee_separation_csrf'], $token)) {
            http_response_code(403);
            exit('ገጹን አድሰው እንደገና ይሞክሩ።');
        }
        return $scope;
    }

    private function csrfToken(): string
    {
        return $_SESSION['employee_separation_csrf'] ??= bin2hex(random_bytes(32));
    }

    private function postText(string $key): string
    {
        $value = $_POST[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    private function postRevision(): ?int
    {
        $revision = filter_var($this->postText('revision'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $revision === false ? null : $revision;
    }

    private function today(): string
    {
        return (new DateTimeImmutable('today', new DateTimeZone(EthiopianDateHelper::TIME_ZONE)))->format('Y-m-d');
    }

    private function viewLabels(): array
    {
        return [
            'reasons' => self::REASONS,
            'statuses' => self::STATUSES,
            'formatDate' => static function (?string $value): string {
                $date = EthiopianDateHelper::parseGregorianDate(substr($value ?? '', 0, 10));
                if (!$date) {
                    return '—';
                }
                $ethiopian = EthiopianDateHelper::toEthCalendar($date->format('j'), $date->format('n'), $date->format('Y'));
                return sprintf('%02d/%02d/%04d ዓ.ም.', $ethiopian['day'], $ethiopian['month'], $ethiopian['year']);
            },
        ];
    }

    // Translate model errors into messages shown to the HR officer or director.
    private function domainMessage(DomainException $e): string
    {
        return match ($e->getMessage()) {
            'invalid_education_evidence' => 'የትምህርት ማስረጃው ከተመዘገበው ጋር ተመሳሳይ ወይም የተለየ መሆኑን ይምረጡ።',
            'invalid_training_profession' => 'በአዲሱ የትምህርት ማስረጃ ላይ ያለውን ሙያ እስከ 255 ፊደላት ድረስ ያስገቡ።',
            'employee_unavailable' => 'ሠራተኛው በዚህ ቅርንጫፍ በሥራ ላይ አልተገኘም።',
            'external_employee_on_leave' => 'ለውጭ መልቀቂያ፣ የሠራተኛው ወደ ሥራ መመለስ በቅድሚያ መመዝገብ አለበት።',
            'pending_request' => 'ለዚህ ሠራተኛ አስቀድሞ ውሳኔ የሚጠብቅ ጥያቄ አለ።',
            'position_unavailable' => 'የተመረጠው አዲስ መደብ አሁን ክፍት አይደለም። ሌላ መደብ ይምረጡ።',
            'previous_position_unavailable' => 'የቀድሞው መደብ አሁን መመለስ አይቻልም። መደቡ ክፍትና በሥራ ላይ መሆኑን ያረጋግጡ።',
            'invalid_position_employee_code' => 'የተመረጠው መደብ እስከ 50 ፊደላት የሆነ የመደብ መለያ ያስፈልገዋል።',
            'employee_code_unavailable' => 'የመደቡ መለያ ለሌላ ሠራተኛ ተመዝግቧል። የመለያውን መዝገብ ያረጋግጡ።',
            'employee_restore_conflict' => 'ሠራተኛውን ወደ መዝገብ ለመመለስ የመለያ ግጭት አለ። የሠራተኛውን መለያ ያረጋግጡ።',
            'later_separation_exists' => 'ለዚህ ሠራተኛ ሌላ ክፍት ጥያቄ ወይም ከዚህ በኋላ የጸደቀ ለውጥ አለ። በቅድሚያ ያንን ጥያቄ ይመልከቱ።',
            'revocation_reason_required' => 'ማጽደቂያው የሚሻርበትን ምክንያት እስከ 500 ፊደላት ያስገቡ።',
            'request_changed' => 'ጥያቄው ተቀይሯል። የዘመነውን መዝገብ ከከፈቱ በኋላ እንደገና ይሞክሩ።',
            'position_changed' => 'ቅጹ ከተከፈተ በኋላ የሠራተኛው መደብ ተቀይሯል። የታደሰውን መረጃ ያረጋግጡ።',
            'assignment_date_changed' => 'ቅጹ ከተከፈተ በኋላ የአሁኑ መደብ መጀመሪያ ቀን ተቀይሯል። አዲሱን ቀን ያረጋግጡ።',
            'experience_period_conflict' => 'በዚህ መሥሪያ ቤት ከመደቡ ጊዜ ጋር የሚደራረብ የሥራ ልምድ ተመዝግቧል። የሥራ ልምድ ቀናቱን ያረጋግጡ።',
            'invalid_effective_date' => 'የለውጡ ቀን ሠራተኛው የቀድሞውን መደብ ከጀመረበት ቀን በኋላ መሆን አለበት።',
            'future_effective_date' => 'የለውጡ ቀን ገና አልደረሰም። ለውጡ ከተወሰነው ቀን ጀምሮ ሊፈጸም ይችላል።',
            'request_unavailable' => 'የመልቀቂያ ጥያቄው አልተገኘም ወይም ውሳኔ ተሰጥቶበታል።',
            'employee_changed' => 'የሠራተኛው መደብ፣ መለያ ወይም ሁኔታ ተቀይሯል። የዘመነውን የሠራተኛ መዝገብ ያረጋግጡ።',
            'archive_schema_not_ready' => 'የመልቀቂያ ማህደሩ ገና አልተዘጋጀም። የሲስተም አስተዳዳሪውን ያነጋግሩ።',
            default => 'የመልቀቂያ ጥያቄውን መረጃ ያረጋግጡ።',
        };
    }

    private function rejectForm(string $draftKey, string $path, array $draft, string $message): never
    {
        $_SESSION['separation_draft'] = [$draftKey => $draft];
        $_SESSION['error'] = $message;
        $this->redirect($path);
    }

    private function redirect(string $path): never
    {
        header('Location: ' . rtrim($_ENV['BASE_URL'], '/') . $path, true, 303);
        exit;
    }
}
