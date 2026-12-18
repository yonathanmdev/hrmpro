-- Annual leave usage, per-year allocations, excluded days and disposition schema used by Anual_rest_Model.
CREATE TABLE IF NOT EXISTS annual_leave_usages (
    id CHAR(36) NOT NULL,
    employee_id CHAR(36) NOT NULL,
    start_date DATE NOT NULL,
    return_date DATE NOT NULL,
    returned_date DATE NULL,
    registered_by CHAR(36) NOT NULL,
    registered_date TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    returned_by CHAR(36) NULL,
    PRIMARY KEY (id),
    KEY annual_leave_usages_employee_period (employee_id, start_date, return_date),
    CONSTRAINT annual_leave_usages_employee_fk FOREIGN KEY (employee_id) REFERENCES employees_table (uuid),
    CONSTRAINT annual_leave_usages_period_ck CHECK (start_date < return_date),
    CONSTRAINT annual_leave_usages_returned_ck CHECK (returned_date IS NULL OR returned_date >= start_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS annual_leave_allocations (
    usage_id CHAR(36) NOT NULL,
    balance_id CHAR(36) NOT NULL,
    days SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (usage_id, balance_id),
    KEY annual_leave_allocations_balance (balance_id),
    CONSTRAINT annual_leave_allocations_usage_fk FOREIGN KEY (usage_id) REFERENCES annual_leave_usages (id),
    CONSTRAINT annual_leave_allocations_balance_fk FOREIGN KEY (balance_id) REFERENCES anual_rest (rest_table_id),
    CONSTRAINT annual_leave_allocations_days_ck CHECK (days > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS annual_leave_excluded_dates (
    usage_id CHAR(36) NOT NULL,
    off_date DATE NOT NULL,
    PRIMARY KEY (usage_id, off_date),
    CONSTRAINT annual_leave_excluded_dates_usage_fk FOREIGN KEY (usage_id) REFERENCES annual_leave_usages (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS annual_leave_usage_dispositions (
    usage_id CHAR(36) NOT NULL,
    cancelled_at DATETIME NULL,
    cancelled_by CHAR(36) NULL,
    deleted_at DATETIME NULL,
    deleted_by CHAR(36) NULL,
    PRIMARY KEY (usage_id),
    CONSTRAINT annual_leave_usage_dispositions_usage_fk FOREIGN KEY (usage_id) REFERENCES annual_leave_usages (id),
    CONSTRAINT annual_leave_usage_dispositions_action_ck CHECK (cancelled_at IS NOT NULL OR deleted_at IS NOT NULL),
    CONSTRAINT annual_leave_usage_dispositions_cancel_ck CHECK ((cancelled_at IS NULL) = (cancelled_by IS NULL)),
    CONSTRAINT annual_leave_usage_dispositions_delete_ck CHECK ((deleted_at IS NULL) = (deleted_by IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
