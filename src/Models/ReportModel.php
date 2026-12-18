<?php
// Query branch-scoped employee reports by demographic, employment and performance criteria. ReportController calls getReport and gender summaries.
namespace App\Models;

use PDO;

class ReportModel {

  private const EMPLOYEE_BREAKDOWN = "
      COUNT(CASE WHEN TRIM(LOWER(e.employment_situation)) IN ('permanent', 'ቋሚ') AND TRIM(LOWER(e.sex)) IN ('male', 'm', 'ወንድ') THEN 1 END) AS permanent_male,
      COUNT(CASE WHEN TRIM(LOWER(e.employment_situation)) IN ('permanent', 'ቋሚ') AND TRIM(LOWER(e.sex)) IN ('female', 'f', 'ሴት') THEN 1 END) AS permanent_female,
      COUNT(CASE WHEN TRIM(LOWER(e.employment_situation)) IN ('temporary', 'contract', 'ጊዜያዊ', 'ኮንትራት') AND TRIM(LOWER(e.sex)) IN ('male', 'm', 'ወንድ') THEN 1 END) AS temporary_male,
      COUNT(CASE WHEN TRIM(LOWER(e.employment_situation)) IN ('temporary', 'contract', 'ጊዜያዊ', 'ኮንትራት') AND TRIM(LOWER(e.sex)) IN ('female', 'f', 'ሴት') THEN 1 END) AS temporary_female,
      COUNT(CASE WHEN TRIM(LOWER(e.sex)) IN ('male', 'm', 'ወንድ') THEN 1 END) AS total_male,
      COUNT(CASE WHEN TRIM(LOWER(e.sex)) IN ('female', 'f', 'ሴት') THEN 1 END) AS total_female,
      COUNT(*) AS total_count";
  private const EMPTY_COUNTS = [
      'permanent_male' => 0, 'permanent_female' => 0, 'temporary_male' => 0, 'temporary_female' => 0,
      'total_male' => 0, 'total_female' => 0, 'total_count' => 0,
  ];

  public function __construct(private PDO $db, private string $organization, private string $branch) {
  }

  // ─── 🔄 የሪፖርት አይነቶችን ወደየፈንክሽናቸው መምሪያ ───────────────────
  // Select the appropriate staff report query based on the requested report type.
  public function getReport(string $type, array $filters = []): array {
    return match($type) {
      'employees'   => $this->getEmployees($filters),
      'education'   => $this->getEducationSummary($filters),
      'age'         => $this->getAgeSummary($filters),
      'level'       => $this->getLevelSummary($filters),
      'payroll'     => $this->getPayroll($filters),
      'discipline'  => $this->getDisciplineSummary($filters),
      'performance' => $this->getPerformanceSummary($filters),
      default       => [],
    };
  }

  // ─── Employees Query ─────────────────────────────────────────
  private function getEmployees(array $filters): array {
    $hireDate = EmployeeSeparation::originalHireDateSql();
    $sql = "SELECT e.employee_id AS id, CONCAT(e.first_name, ' ', e.father_name) AS full_name, e.sex, e.level_of_education, e.employment_situation, {$hireDate} AS date_of_employed
            FROM employees_table e WHERE " . DashboardOverview::STAFF_SCOPE;
    $params = [];
    $sql .= $this->hireDateFilter($filters, $params);
    $sql .= " ORDER BY e.first_name ASC";
    return $this->query($sql, $params); 
  }

  // ─── 📊 የትምህርት ደረጃ ማጠቃለያ ኩዌሪ ───────────────────
  private function getEducationSummary(array $filters): array {
    $sql = "SELECT COALESCE(TRIM(e.level_of_education), '') AS education_level, " . self::EMPLOYEE_BREAKDOWN
          . ' FROM employees_table e WHERE ' . DashboardOverview::STAFF_SCOPE;

    $params = [];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->groupCounts($sql . ' GROUP BY education_level', $params, 'education_level');
  }

  // ─── 📊 የእድሜ ክልል ማጠቃለያ ኩዌሪ ───────────────────
  private function getAgeSummary(array $filters): array {
    $sql = "SELECT 
                CASE 
                    WHEN TIMESTAMPDIFF(YEAR, e.birth_date, CURDATE()) BETWEEN 18 AND 22 THEN '18_22'
                    WHEN TIMESTAMPDIFF(YEAR, e.birth_date, CURDATE()) BETWEEN 23 AND 27 THEN '23_27'
                    WHEN TIMESTAMPDIFF(YEAR, e.birth_date, CURDATE()) BETWEEN 28 AND 29 THEN '28_29'
                    WHEN TIMESTAMPDIFF(YEAR, e.birth_date, CURDATE()) BETWEEN 30 AND 32 THEN '30_32'
                    WHEN TIMESTAMPDIFF(YEAR, e.birth_date, CURDATE()) BETWEEN 33 AND 37 THEN '33_37'
                    WHEN TIMESTAMPDIFF(YEAR, e.birth_date, CURDATE()) BETWEEN 38 AND 42 THEN '38_42'
                    WHEN TIMESTAMPDIFF(YEAR, e.birth_date, CURDATE()) BETWEEN 43 AND 47 THEN '43_47'
                    WHEN TIMESTAMPDIFF(YEAR, e.birth_date, CURDATE()) >= 48 THEN '48_above'
                    ELSE 'other'
                END AS age_range, " . self::EMPLOYEE_BREAKDOWN
          . ' FROM employees_table e WHERE ' . DashboardOverview::STAFF_SCOPE;

    $params = [];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->groupCounts($sql . ' GROUP BY age_range', $params, 'age_range');
  }

  // ─── 📊 የስራ ደረጃ ማጠቃለያ ኩዌሪ ───────────────────
  private function getLevelSummary(array $filters): array {
    $sql = "SELECT COALESCE(TRIM(j.dereja), '') AS job_level, " . self::EMPLOYEE_BREAKDOWN
          . ' FROM employees_table e LEFT JOIN job_property j ON e.job_property_id = j.id
              AND e.branch_id = j.branch_id AND e.organization_id = j.organization_id
              WHERE ' . DashboardOverview::STAFF_SCOPE;

    $params = [];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->groupCounts($sql . ' GROUP BY job_level', $params, 'job_level');
  }

  // ─── 📊 የዲሲፕሊን ሁኔታ ማጠቃለያ ኩዌሪ ───────────────────
  private function getDisciplineSummary(array $filters): array {
    // 🛠️ የተስተካከለ፦ የ CASE ቁልፎች ከቪው ማፒንግ ቁልፎች ጋር 100% እንዲገጣጠሙ ተደርገዋል
    $sql = "SELECT 
                CASE 
                    WHEN TRIM(LOWER(e.displin_situation)) IN ('ንፁህ', 'የለም', 'ምንም', 'no punishment', 'clean', '') OR e.displin_situation IS NULL THEN 'no_discipline'
                    WHEN TRIM(LOWER(e.displin_situation)) LIKE '%15%' OR TRIM(LOWER(e.displin_situation)) LIKE '%ደመወዝ%' THEN 'salary_cut_15'
                    WHEN TRIM(LOWER(e.displin_situation)) LIKE '%ማስጠንቀቂያ%' OR TRIM(LOWER(e.displin_situation)) LIKE '%warning%' THEN 'warning'
                    WHEN TRIM(LOWER(e.displin_situation)) LIKE '%ዕገዳ%' OR TRIM(LOWER(e.displin_situation)) LIKE '%suspension%' THEN 'suspension'
                    WHEN TRIM(LOWER(e.displin_situation)) LIKE '%ስንብት%' OR TRIM(LOWER(e.displin_situation)) LIKE '%dismiss%' THEN 'dismissal'
                    ELSE 'no_discipline'
                END AS discipline_status, " . self::EMPLOYEE_BREAKDOWN
          . ' FROM employees_table e WHERE ' . DashboardOverview::STAFF_SCOPE;

    $params = [];
    $sql .= $this->hireDateFilter($filters, $params);
    
    $defaults = array_fill_keys(['no_discipline', 'salary_cut_15', 'warning', 'suspension', 'dismissal'], self::EMPTY_COUNTS);
    return array_replace($defaults, $this->groupCounts($sql . ' GROUP BY discipline_status', $params, 'discipline_status'));
  }

// ─── 📊 የBSC የአፈጻጸም ማጠቃለያ ኩዌሪ (ሙሉ በሙሉ የተስተካከለ) ───────────────────
private function getPerformanceSummary(array $filters): array {
    $sql = "SELECT 
                CASE 
                    -- 1. በጣም ከፍተኛ (Very High)
                    WHEN TRIM(LOWER(e.level_of_effeciency)) LIKE '%በጣም ከፍተኛ%' 
                         OR TRIM(LOWER(e.level_of_effeciency)) LIKE '%outstanding%' 
                         OR TRIM(LOWER(e.level_of_effeciency)) LIKE '%እጅግ ከፍተኛ%' THEN 'very_high'
                    
                    -- 2. ከፍተኛ (High)
                    WHEN TRIM(LOWER(e.level_of_effeciency)) LIKE '%ከፍተኛ%' 
                         OR TRIM(LOWER(e.level_of_effeciency)) LIKE '%very good%' THEN 'high'
                    
                    -- 3. መካከለኛ (Medium)
                    WHEN TRIM(LOWER(e.level_of_effeciency)) LIKE '%መካከለኛ%' 
                         OR TRIM(LOWER(e.level_of_effeciency)) LIKE '%good%' THEN 'medium'
                    
                    -- 4. አጥጋቢ (Safe)
                    WHEN TRIM(LOWER(e.level_of_effeciency)) LIKE '%አጥጋቢ%' 
                         OR TRIM(LOWER(e.level_of_effeciency)) LIKE '%satisfactory%' THEN 'safe'
                    
                    -- 5. ዝቅተኛ (Low)
                    WHEN TRIM(LOWER(e.level_of_effeciency)) LIKE '%ዝቅተኛ%' 
                         OR TRIM(LOWER(e.level_of_effeciency)) LIKE '%poor%' 
                         OR TRIM(LOWER(e.level_of_effeciency)) LIKE '%እጅግ ዝቅተኛ%' THEN 'low'
                    
                    ELSE 'low'
                END AS perf_status, " . self::EMPLOYEE_BREAKDOWN
          . ' FROM employees_table e WHERE ' . DashboardOverview::STAFF_SCOPE;

    $params = [];
    $sql .= $this->hireDateFilter($filters, $params);
    
    $defaults = array_fill_keys(['very_high', 'high', 'medium', 'safe', 'low'], self::EMPTY_COUNTS);
    return array_replace($defaults, $this->groupCounts($sql . ' GROUP BY perf_status', $params, 'perf_status'));
}

  // ─── Payroll Query ───────────────────────────────────────────
  private function getPayroll(array $filters): array {
    $hireDate = EmployeeSeparation::originalHireDateSql();
    $sql = "SELECT e.employee_id AS id, CONCAT(e.first_name, ' ', e.father_name) AS full_name, e.sex, {$hireDate} AS date_of_employed
            FROM employees_table e WHERE " . DashboardOverview::STAFF_SCOPE;
    $params = [];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->query($sql . ' ORDER BY e.first_name ASC', $params);
  }

  // ─── 🔄 የፆታ፣ ቅጥር ሁኔታ እና የብራንች ስም መፈለጊያ ───────────────────
  // Count employee groups by gender and employment type within the report scope.
  public function getGenderCounts(array $filters = []): array {
    $sql = 'SELECT (SELECT b.name FROM branches b WHERE b.id = :report_branch AND b.organization_id = :report_organization) AS branch_name, '
          . self::EMPLOYEE_BREAKDOWN . ' FROM employees_table e WHERE ' . DashboardOverview::STAFF_SCOPE;
    $params = ['report_branch' => $this->branch, 'report_organization' => $this->organization];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->query($sql, $params)[0];
  }

  // Execute a grouping query and prepare its count data for the report table.
  private function groupCounts(string $sql, array $params, string $groupColumn): array {
    $groups = [];
    foreach ($this->query($sql, $params) as $row) {
      $key = $row[$groupColumn];
      unset($row[$groupColumn]);
      $groups[$key] = array_map('intval', $row);
    }
    return $groups;
  }

  // Append the optional employment-date range conditions and parameters.
  private function hireDateFilter(array $filters, array &$params): string {
    $hireDate = EmployeeSeparation::originalHireDateSql();
    $condition = '';
    if (!empty($filters['from'])) {
      $condition .= " AND {$hireDate} >= :hire_from";
      $params['hire_from'] = $filters['from'];
    }
    if (!empty($filters['to'])) {
      $condition .= " AND {$hireDate} <= :hire_to";
      $params['hire_to'] = $filters['to'];
    }
    return $condition;
  }

  private function query(string $sql, array $params = []): array {
    $stmt = $this->db->prepare($sql);
    $stmt->execute(['organization' => $this->organization, 'branch' => $this->branch] + $params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
  }
}
