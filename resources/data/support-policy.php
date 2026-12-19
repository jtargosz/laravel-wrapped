<?php

/*
 * When Laravel and PHP versions stop getting security fixes.
 *
 * Laravel: the "Support Policy" tables of the release notes,
 * https://laravel.com/docs/13.x/releases (10 to 13),
 * https://laravel.com/docs/10.x/releases (8 and 9) and
 * https://laravel.com/docs/8.x/releases (6 and 7). Bug fixes for 13 end
 * in "Q3 2027", without a day.
 *
 * PHP: https://www.php.net/supported-versions.php and
 * https://www.php.net/eol.php.
 *
 * Versions older than the oldest listed one count as unsupported; newer
 * ones are unknown until this file lists them.
 */
return [
    'verified_at' => '2026-12-15',

    'laravel' => [
        6 => ['released' => '2019-09-03', 'bug_fixes' => '2022-01-25', 'security' => '2022-09-06'],
        7 => ['released' => '2020-03-03', 'bug_fixes' => '2020-10-06', 'security' => '2021-03-03'],
        8 => ['released' => '2020-09-08', 'bug_fixes' => '2022-07-26', 'security' => '2023-01-24'],
        9 => ['released' => '2022-02-08', 'bug_fixes' => '2023-08-08', 'security' => '2024-02-06'],
        10 => ['released' => '2023-02-14', 'bug_fixes' => '2024-08-06', 'security' => '2025-02-04'],
        11 => ['released' => '2024-03-12', 'bug_fixes' => '2025-09-03', 'security' => '2026-03-12'],
        12 => ['released' => '2025-02-24', 'bug_fixes' => '2026-08-13', 'security' => '2027-02-24'],
        13 => ['released' => '2026-03-17', 'bug_fixes' => null, 'security' => '2028-03-17'],
    ],

    'php' => [
        '7.2' => ['released' => '2017-11-30', 'active' => '2019-11-30', 'security' => '2020-11-30'],
        '7.3' => ['released' => '2018-12-06', 'active' => '2020-12-06', 'security' => '2021-12-06'],
        '7.4' => ['released' => '2019-11-28', 'active' => '2021-11-28', 'security' => '2022-11-28'],
        '8.0' => ['released' => '2020-11-26', 'active' => '2022-11-26', 'security' => '2023-11-26'],
        '8.1' => ['released' => '2021-11-25', 'active' => '2023-11-25', 'security' => '2025-12-31'],
        '8.2' => ['released' => '2022-12-08', 'active' => '2024-12-31', 'security' => '2026-12-31'],
        '8.3' => ['released' => '2023-11-23', 'active' => '2025-12-31', 'security' => '2027-12-31'],
        '8.4' => ['released' => '2024-11-21', 'active' => '2026-12-31', 'security' => '2028-12-31'],
        '8.5' => ['released' => '2025-11-20', 'active' => '2027-12-31', 'security' => '2029-12-31'],
        '8.6' => ['released' => '2026-11-19', 'active' => '2028-12-31', 'security' => '2030-12-31'],
    ],
];
