<?php
// Report menu and dashboard drill-down routes. public/index.php merges these with the other route files.
// src/Routes/Yoniroutes.php

return [
    // User Management
    // 🆕 ሁለቱንም የካርድ ማሳያ እና የሪፖርት ገጽ መክፈቻ ጥያቄዎችን የሚይዘው ዋና ቁልፍ
    'report' => ['ReportController', 'handleReport', true],
    'dashboard-details' => ['DashboardController', 'details', true],
];
