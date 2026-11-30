<?php

declare(strict_types=1);

/**
 * Works out every member's whole-share count from their dated purchases and the share-price history,
 * and stores it in users.shares_count. Run it once after bringing in the old system, and again any
 * time the share-price history is corrected. Safe to run as often as you like.
 *
 *   php backend/bin/rebuild-shares.php --sacco=smacon
 *   php backend/bin/rebuild-shares.php                 (every SACCO)
 */

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}

require __DIR__ . '/../bootstrap.php';

use Sacco\Database;
use Sacco\Support\Shares;
use Sacco\Tenant;

$opt = getopt('', ['sacco:']);
$code = $opt['sacco'] ?? null;

$saccos = $code
    ? Database::platform()->prepare('SELECT * FROM saccos WHERE code = ?')
    : Database::platform()->query('SELECT * FROM saccos ORDER BY id');
if ($code) {
    $saccos->execute([$code]);
}
$rows = $saccos->fetchAll();
if (!$rows) {
    exit($code ? "No SACCO with the code '$code'.\n" : "No SACCOs.\n");
}

foreach ($rows as $sacco) {
    Tenant::actAs($sacco, function (\PDO $db) use ($sacco) {
        $has = $db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'shares_count'")->fetchColumn();
        if (!$has) {
            echo "{$sacco['code']}: no shares_count column yet - run migrations first.\n";
            return;
        }
        $n = Shares::rebuildAll($db);
        $held = (int) $db->query("SELECT COALESCE(SUM(shares_count), 0) FROM users")->fetchColumn();
        echo "{$sacco['code']}: recounted $n members, {$held} shares held in all.\n";
    });
}
