<?php

declare(strict_types=1);

/**
 * Marks a month's payroll as already posted, WITHOUT recording any money. Use it when the month's
 * savings and loan deductions are already in the balances (for example they came in with the old
 * system import), but the "Switching over" checklist still shows the month as "payroll not posted
 * yet". It adds a payroll for that month with nothing in it, so the month reads as done. No
 * member's balance changes and nobody is messaged.
 *
 *   php backend/bin/mark-payroll.php --sacco=smacon --month=2026-10
 *
 * Safe to run again: if that month already has a posted payroll, it does nothing. To undo it,
 * open Payroll deductions and reverse the empty upload for that month.
 */

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}

require __DIR__ . '/../bootstrap.php';

use Sacco\Database;
use Sacco\Tenant;

$opt = getopt('', ['sacco:', 'month:']);
$code = $opt['sacco'] ?? null;
$month = $opt['month'] ?? null;
if (!$code || !$month) {
    exit("Usage: php backend/bin/mark-payroll.php --sacco=CODE --month=YYYY-MM\n");
}
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    exit("The month must look like 2026-10.\n");
}

$stmt = Database::platform()->prepare('SELECT * FROM saccos WHERE code = ?');
$stmt->execute([$code]);
$sacco = $stmt->fetch() ?: exit("No SACCO with the code '$code'.\n");

$first = $month . '-01';
$last = date('Y-m-t', strtotime($first));

Tenant::actAs($sacco, function (PDO $db) use ($sacco, $month, $first, $last) {
    $has = $db->prepare("SELECT id FROM payroll_batches WHERE kind = 'payroll' AND status = 'posted' AND period = ?");
    $has->execute([$month]);
    if ($id = $has->fetchColumn()) {
        exit("{$sacco['name']}: " . date('F Y', strtotime($first)) . " already has a posted payroll (#$id). Nothing to do.\n");
    }

    // Who to record it under: a super admin of this SACCO
    $who = (int) $db->query("SELECT id FROM users WHERE role = 'super_admin' ORDER BY id LIMIT 1")->fetchColumn();
    if (!$who) {
        $who = (int) $db->query('SELECT id FROM users ORDER BY id LIMIT 1')->fetchColumn();
    }

    $ins = $db->prepare(
        "INSERT INTO payroll_batches
            (kind, period, file_name, row_count, total_savings, total_withdrawn, total_shares, total_loans, quiet, first_date, last_date, status, created_by, created_at)
         VALUES ('payroll', ?, 'Marked up to date (amounts already in the balances)', 0, 0, 0, 0, 0, 1, ?, ?, 'posted', ?, NOW())"
    );
    $ins->execute([$month, $first, $last, $who]);

    echo "{$sacco['name']}: " . date('F Y', strtotime($first)) . " marked as payroll posted (empty upload #{$db->lastInsertId()}).\n";
    echo "No money was recorded and no member was messaged.\n";
});
