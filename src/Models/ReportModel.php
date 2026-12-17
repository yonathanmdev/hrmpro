<?php
namespace App\Models;

use PDO;

class ReportModel {

  private const BRANCH_EMPLOYEES = "e.branch_id = ? AND (e.status <> 'Onboarding' OR e.status IS NULL)";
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

  private $db;

  public function __construct($db) {
    $this->db = $db;
  }

  // ─── 🔄 የሪፖርት አይነቶችን ወደየፈንክሽናቸው መምሪያ ───────────────────
  public function getReport(string $type, string $branchId, array $filters = []): array {
    return match($type) {
      'employees'   => $this->getEmployees($branchId, $filters),
      'education'   => $this->getEducationSummary($branchId, $filters),
      'age'         => $this->getAgeSummary($branchId, $filters),
      'level'       => $this->getLevelSummary($branchId, $filters),
      'payroll'     => $this->getPayroll($branchId, $filters),
      'discipline'  => $this->getDisciplineSummary($branchId, $filters),
      'performance' => $this->getPerformanceSummary($branchId, $filters), 
      default       => [],
    };
  }

  // ─── Employees Query ─────────────────────────────────────────
  private function getEmployees(string $branchId, array $filters): array {
    $hireDate = EmployeeSeparation::originalHireDateSql();
    $sql = "SELECT e.employee_id AS id, CONCAT(e.first_name, ' ', e.father_name) AS full_name, e.sex, e.level_of_education, e.employment_situation, {$hireDate} AS date_of_employed
            FROM employees_table e WHERE " . self::BRANCH_EMPLOYEES;
    $params = [$branchId];
    $sql .= $this->hireDateFilter($filters, $params);
    $sql .= " ORDER BY e.first_name ASC";
    return $this->query($sql, $params); 
  }

  // ─── 📊 የትምህርት ደረጃ ማጠቃለያ ኩዌሪ ───────────────────
  private function getEducationSummary(string $branchId, array $filters): array {
    $sql = "SELECT COALESCE(TRIM(e.level_of_education), '') AS education_level, " . self::EMPLOYEE_BREAKDOWN
          . ' FROM employees_table e WHERE ' . self::BRANCH_EMPLOYEES;

    $params = [$branchId];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->groupCounts($sql . ' GROUP BY education_level', $params, 'education_level');
  }

  // ─── 📊 የእድሜ ክልል ማጠቃለያ ኩዌሪ ───────────────────
  private function getAgeSummary(string $branchId, array $filters): array {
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
          . ' FROM employees_table e WHERE ' . self::BRANCH_EMPLOYEES;

    $params = [$branchId];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->groupCounts($sql . ' GROUP BY age_range', $params, 'age_range');
  }

  // ─── 📊 የስራ ደረጃ ማጠቃለያ ኩዌሪ ───────────────────
  private function getLevelSummary(string $branchId, array $filters): array {
    $sql = "SELECT COALESCE(TRIM(j.dereja), '') AS job_level, " . self::EMPLOYEE_BREAKDOWN
          . ' FROM employees_table e LEFT JOIN job_property j ON e.job_property_id = j.id
              AND e.branch_id = j.branch_id AND e.organization_id = j.organization_id
              WHERE ' . self::BRANCH_EMPLOYEES;

    $params = [$branchId];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->groupCounts($sql . ' GROUP BY job_level', $params, 'job_level');
  }

  // ─── 📊 የዲሲፕሊን ሁኔታ ማጠቃለያ ኩዌሪ ───────────────────
  private function getDisciplineSummary(string $branchId, array $filters): array {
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
          . ' FROM employees_table e WHERE ' . self::BRANCH_EMPLOYEES;

    $params = [$branchId];
    $sql .= $this->hireDateFilter($filters, $params);
    
    $defaults = array_fill_keys(['no_discipline', 'salary_cut_15', 'warning', 'suspension', 'dismissal'], self::EMPTY_COUNTS);
    return array_replace($defaults, $this->groupCounts($sql . ' GROUP BY discipline_status', $params, 'discipline_status'));
  }

// ─── 📊 የBSC የአፈጻጸም ማጠቃለያ ኩዌሪ (ሙሉ በሙሉ የተስተካከለ) ───────────────────
public function getPerformanceSummary(string $branchId, array $filters): array {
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
          . ' FROM employees_table e WHERE ' . self::BRANCH_EMPLOYEES;

    $params = [$branchId];
    $sql .= $this->hireDateFilter($filters, $params);
    
    $defaults = array_fill_keys(['very_high', 'high', 'medium', 'safe', 'low'], self::EMPTY_COUNTS);
    return array_replace($defaults, $this->groupCounts($sql . ' GROUP BY perf_status', $params, 'perf_status'));
}

  // ─── Payroll Query ───────────────────────────────────────────
  private function getPayroll(string $branchId, array $filters): array {
    $hireDate = EmployeeSeparation::originalHireDateSql();
    $sql = "SELECT e.employee_id AS id, CONCAT(e.first_name, ' ', e.father_name) AS full_name, e.sex, {$hireDate} AS date_of_employed
            FROM employees_table e WHERE " . self::BRANCH_EMPLOYEES;
    $params = [$branchId];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->query($sql . ' ORDER BY e.first_name ASC', $params);
  }

  // ─── 🔄 የፆታ፣ ቅጥር ሁኔታ እና የብራንች ስም መፈለጊያ ───────────────────
  public function getGenderCounts(string $branchId, array $filters = []): array {
    $sql = 'SELECT (SELECT b.name FROM branches b WHERE b.id = ?) AS branch_name, ' . self::EMPLOYEE_BREAKDOWN
          . ' FROM employees_table e WHERE ' . self::BRANCH_EMPLOYEES;
    $params = [$branchId, $branchId];
    $sql .= $this->hireDateFilter($filters, $params);
    return $this->query($sql, $params)[0];
  }

  public function countBranchEmployees(string $branchId): int {
    $stmt = $this->db->prepare('SELECT COUNT(*) FROM employees_table e WHERE ' . self::BRANCH_EMPLOYEES);
    $stmt->execute([$branchId]);
    return (int) $stmt->fetchColumn();
  }

  private function groupCounts(string $sql, array $params, string $groupColumn): array {
    $groups = [];
    foreach ($this->query($sql, $params) as $row) {
      $key = $row[$groupColumn];
      unset($row[$groupColumn]);
      $groups[$key] = array_map('intval', $row);
    }
    return $groups;
  }

  private function hireDateFilter(array $filters, array &$params): string {
    $hireDate = EmployeeSeparation::originalHireDateSql();
    $condition = '';
    if (!empty($filters['from'])) {
      $condition .= " AND {$hireDate} >= ?";
      $params[] = $filters['from'];
    }
    if (!empty($filters['to'])) {
      $condition .= " AND {$hireDate} <= ?";
      $params[] = $filters['to'];
    }
    return $condition;
  }

  private function query(string $sql, array $params = []): array {
    $stmt = $this->db->prepare($sql); $stmt->execute($params); return $stmt->fetchAll(PDO::FETCH_ASSOC);
  }
}
