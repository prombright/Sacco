<?php

declare(strict_types=1);

namespace Sacco\Support;

use PDO;
use Sacco\Loans\LoanMath;
use Sacco\Loans\Loans;

/**
 * How much of a member's savings is actually theirs to move, and the SACCO's rules around it:
 * the minimum balance that must stay in savings, the withdrawal fee, and the minimum shares.
 */
final class Savings
{
    /**
     * Savings less what is pledged as a loan guarantee and what is already asked for in a
     * withdrawal not yet paid. In cents. $exceptWithdrawal leaves one request out (when paying it).
     */
    public static function free(PDO $db, int $userId, ?int $exceptWithdrawal = null): int
    {
        return max(0, Ledger::balance($db, $userId, 'savings') - Loans::pledged($db, $userId) - self::heldForWithdrawals($db, $userId, $exceptWithdrawal));
    }

    /** What can actually leave savings: free savings less the minimum that must always stay */
    public static function withdrawable(PDO $db, int $userId, ?int $exceptWithdrawal = null): int
    {
        return max(0, self::free($db, $userId, $exceptWithdrawal) - self::minBalance());
    }

    /** Requests waiting or approved hold their amount (and the fee, when it's charged on top) */
    public static function heldForWithdrawals(PDO $db, int $userId, ?int $except = null): int
    {
        $stmt = $db->prepare(
            "SELECT COALESCE(SUM(amount + IF(fee_on_top, fee, 0)), 0) FROM withdrawal_requests
             WHERE user_id = ? AND status IN ('pending', 'approved') AND id <> ?"
        );
        $stmt->execute([$userId, $except ?? 0]);
        return Money::fromDecimal($stmt->fetchColumn());
    }

    /** At least this much stays in savings, in cents */
    public static function minBalance(): int
    {
        return max(0, (int) Money::parse(Settings::get('savings_min_balance', '0')));
    }

    /** The withdrawal fee on an amount, rounded to whole currency units, in cents */
    public static function withdrawalFee(int $amount): int
    {
        $hundredths = (int) Money::parse(Settings::get('withdrawal_fee_percent', '0'));
        return (int) (round($amount * ($hundredths / 10000) / LoanMath::UNIT) * LoanMath::UNIT);
    }

    /** True when the fee is charged on top of the amount; false when it comes out of it */
    public static function feeOnTop(): bool
    {
        return Settings::get('withdrawal_fee_mode', 'from_amount') === 'on_top';
    }

    /** The number of shares every member must hold; 0 = no rule. */
    public static function minShares(): int
    {
        return max(0, (int) Settings::get('min_shares', '0'));
    }

    /**
     * A member's shares, the minimum and the shortfall. Shares are counted by the price they were
     * bought at (users.shares_count), not today's price, so an old 20,000 share is still one share.
     */
    public static function sharePosition(PDO $db, int $userId): array
    {
        $stmt = $db->prepare('SELECT shares_count FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $count = (int) $stmt->fetchColumn();
        $price = Shares::currentPrice($db);
        $min = self::minShares();
        $short = max(0, $min - $count);
        return [
            'share_price' => Money::toDecimal($price),
            'shares' => $count,
            'shares_capital' => Money::toDecimal(Ledger::balance($db, $userId, 'shares')),
            'min_shares' => $min,
            'short' => $short,                                 // shares still to buy to reach the minimum
            'short_capital' => Money::toDecimal($short * $price), // what those would cost at today's price
        ];
    }
}
