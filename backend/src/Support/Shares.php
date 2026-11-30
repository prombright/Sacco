<?php

declare(strict_types=1);

namespace Sacco\Support;

use PDO;

/**
 * Shares counted by the price they were bought at. A share bought for 20,000 before the price rose
 * to 40,000 is still one whole share. The count is worked out from a member's dated purchases - the
 * old system's dated history plus every share entry since - each divided by the price on its date,
 * and kept in users.shares_count.
 *
 * While shares are brought in in bulk (the old-system import), counting is held off (self::$hold)
 * and done once at the end by bin/rebuild-shares.php, because the dated history arrives after the
 * opening balances.
 */
final class Shares
{
    /** True while a bulk import runs: don't recount on every row. */
    public static bool $hold = false;

    /** The price of one share (cents) on a date - the newest price on or before it. */
    public static function priceOn(PDO $db, string $date): int
    {
        $stmt = $db->prepare('SELECT price FROM share_prices WHERE effective_from <= ? ORDER BY effective_from DESC LIMIT 1');
        $stmt->execute([$date]);
        $price = $stmt->fetchColumn();
        if ($price !== false) {
            return (int) $price;
        }
        // Before any recorded price: fall back to the earliest, or the current setting.
        $first = $db->query('SELECT price FROM share_prices ORDER BY effective_from LIMIT 1')->fetchColumn();
        return $first !== false ? (int) $first : (int) Money::parse(Settings::get('share_price', '0'));
    }

    /** The price of one share today (cents): what new shares cost. */
    public static function currentPrice(PDO $db): int
    {
        return self::priceOn($db, date('Y-m-d'));
    }

    /** The price bands [from, price], oldest first. */
    private static function bands(PDO $db): array
    {
        $rows = $db->query('SELECT effective_from, price FROM share_prices ORDER BY effective_from')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn ($r) => ['from' => $r['effective_from'], 'price' => (int) $r['price']], $rows);
    }

    /**
     * Work out a member's whole-share count from their dated purchases and store it.
     * Opening-balance rows are skipped: the old system's dated history stands in for them.
     */
    public static function recount(PDO $db, int $userId): int
    {
        if (self::$hold) {
            return 0;
        }
        $bands = self::bands($db);
        if (!$bands) {
            return 0;
        }

        $sumInBand = function (string $table, string $dateCol, string $valueCol, string $extra, string $from, ?string $to) use ($db, $userId): int {
            $sql = "SELECT COALESCE(ROUND(SUM($valueCol) * 100), 0) FROM $table WHERE user_id = ? AND $dateCol >= ? $extra";
            $args = [$userId, $from];
            if ($to !== null) {
                $sql .= " AND $dateCol < ?";
                $args[] = $to;
            }
            $stmt = $db->prepare($sql);
            $stmt->execute($args);
            return (int) $stmt->fetchColumn();
        };

        $hasHistory = (bool) $db->query('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = \'old_system_history\' LIMIT 1')->fetchColumn();

        $count = 0;
        foreach ($bands as $i => $band) {
            $from = $band['from'];
            $to = $bands[$i + 1]['from'] ?? null; // this band runs until the next one starts
            $price = $band['price'];
            if ($price <= 0) {
                continue;
            }
            $cents = 0;
            // Real share entries (not the opening-balance lump, not reversed/reversals)
            $cents += $sumInBand('transactions', 'value_date', 'amount',
                "AND account = 'shares' AND type NOT IN ('opening_balance', 'reversal') AND reversal_of IS NULL", $from, $to);
            // The old system's dated share purchases (reference rows that stand in for the opening lump)
            if ($hasHistory) {
                $cents += $sumInBand('old_system_history', 'entry_date', 'shares', '', $from, $to);
            }
            $count += intdiv($cents, $price);
        }

        $db->prepare('UPDATE users SET shares_count = ? WHERE id = ?')->execute([$count, $userId]);
        return $count;
    }

    /** Rebuild every member's count (after an import, or a price-history change). Returns how many. */
    public static function rebuildAll(PDO $db): int
    {
        $hold = self::$hold;
        self::$hold = false;
        $ids = $db->query("SELECT id FROM users WHERE role = 'member'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            self::recount($db, (int) $id);
        }
        self::$hold = $hold;
        return count($ids);
    }
}
