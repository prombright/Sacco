<?php

declare(strict_types=1);

/**
 * Checks on the money rules, run against a brand-new throwaway database that is deleted at the
 * end (whatever happens). Never touches a real SACCO's data.
 *
 *   php backend/tests/run.php
 *
 * Prints a tick or a cross for each check and exits with 1 when any fails, so it can run before
 * every push.
 */

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line.\n");
}

// Our own database and no email, whatever .env says (the environment wins over .env)
$testDb = 'sacco_test_' . getmypid();
putenv("PLATFORM_DB_NAME=$testDb");
putenv('MAIL_DRIVER=off');
require __DIR__ . '/../bootstrap.php';

use Sacco\Database;
use Sacco\Loans\Credit;
use Sacco\Loans\Loans;
use Sacco\Loans\Statements;
use Sacco\Support\Books;
use Sacco\Support\Ledger;
use Sacco\Support\LedgerException;
use Sacco\Support\Money;
use Sacco\Support\Notify;
use Sacco\Support\SaccoSetup;
use Sacco\Support\Savings;
use Sacco\Tenant;

$passed = 0;
$failed = [];
function check(string $what, bool $ok, string $detail = ''): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        echo "  \u{2713} $what\n";
    } else {
        $failed[] = $what;
        echo "  \u{2717} $what" . ($detail !== '' ? "  ($detail)" : '') . "\n";
    }
}
function ugx(int $cents): string
{
    return number_format($cents / 100);
}

$server = new PDO(sprintf('mysql:host=%s;port=%d', getenv('DB_HOST') ?: Sacco\Config::get('DB_HOST', '127.0.0.1'), (int) Sacco\Config::get('DB_PORT', 3306)),
    (string) Sacco\Config::get('DB_USER', 'root'), (string) Sacco\Config::get('DB_PASS', ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

echo "Money rules, on a throwaway database ($testDb)\n";
try {
    $made = SaccoSetup::create(['code' => 'test', 'name' => 'Test SACCO', 'admin_name' => 'Test Admin', 'admin_email' => 'admin@test.local']);
    $sacco = Database::platform()->query("SELECT * FROM saccos WHERE code = 'test'")->fetch();
    Notify::$muted = true;

    Tenant::actAs($sacco, function (PDO $db) {
        $set = $db->prepare('INSERT INTO settings (`key`, value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value)');
        $set->execute(['savings_min_balance', '20000']);
        \Sacco\Support\Settings::forget();

        $member = function (string $name, string $acc) use ($db): int {
            $db->prepare("INSERT INTO users (full_name, role, status, password_hash, account_no, employee_no, joined_on) VALUES (?, 'member', 'active', 'x', ?, ?, '2020-01-01')")
                ->execute([$name, $acc, "T$acc"]);
            return (int) $db->lastInsertId();
        };
        $post = function (int $user, string $account, string $type, int $ugx, string $date = '2026-01-15') use ($db): void {
            $db->beginTransaction();
            try {
                Ledger::post($db, $user, $account, $type, $ugx * 100, ['value_date' => $date, 'reference' => 'Test', 'created_by' => null]);
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        };
        $loanOf = function (int $user, int $ugx, int $months, string $rate, string $on) use ($db): array {
            $product = (int) ($db->query('SELECT id FROM loan_products ORDER BY id LIMIT 1')->fetchColumn() ?: 0);
            $db->prepare("INSERT INTO loans (user_id, product_id, source, amount, months, interest_rate_monthly, interest_method, purpose, status, decided_at, disbursed_on, disbursement_ref)
                          VALUES (?, ?, 'old_records', ?, ?, ?, 'reducing_balance', 'Test', 'active', NOW(), ?, 'TEST')")
                ->execute([$user, $product ?: null, Money::toDecimal($ugx * 100), $months, $rate, $on]);
            $id = (int) $db->lastInsertId();
            $db->prepare('UPDATE loans SET loan_no = ? WHERE id = ?')->execute(['L' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
            $loan = $db->query("SELECT * FROM loans WHERE id = $id")->fetch();
            Loans::createSchedule($db, $loan, $on);
            return $loan;
        };
        $pay = function (int $loanId, int $ugx, string $on, ?int $reversalOf = null) use ($db): int {
            $db->prepare('INSERT INTO loan_payments (loan_id, amount, paid_on, reference, reversal_of) VALUES (?, ?, ?, ?, ?)')
                ->execute([$loanId, Money::toDecimal($ugx * 100), $on, 'Test', $reversalOf]);
            $id = (int) $db->lastInsertId();
            Loans::applyPayments($db, $loanId);
            return $id;
        };
        $inst = fn (int $loanId, int $n) => $db->query("SELECT * FROM loan_installments WHERE loan_id = $loanId AND number = $n")->fetch();

        echo "\nSavings\n";
        $amina = $member('Amina Test', '901');
        $post($amina, 'savings', 'deposit', 1_000_000);
        check('A deposit adds to savings', Ledger::balance($db, $amina, 'savings') === 100_000_000);
        $threw = false;
        try {
            $post($amina, 'savings', 'withdrawal', -2_000_000);
        } catch (LedgerException) {
            $threw = true;
        }
        check('Savings can never go below zero', $threw && Ledger::balance($db, $amina, 'savings') === 100_000_000);
        check('The minimum balance (20,000) stays: 980,000 can be withdrawn', Savings::withdrawable($db, $amina) === 98_000_000, ugx(Savings::withdrawable($db, $amina)));

        // The schedule as made (the rule before November 2026): these checks keep it for every month
        \Sacco\Support\Settings::set('loan_rolling_from', '2099-01-01');
        echo "\nLoan schedule (1,200,000 over 12 months at 1% a month, reducing balance)\n";
        $brian = $member('Brian Test', '902');
        $post($brian, 'savings', 'deposit', 800_000);
        $loan = $loanOf($brian, 1_200_000, 12, '1.00', '2026-01-31');
        $rows = $db->query("SELECT * FROM loan_installments WHERE loan_id = {$loan['id']} ORDER BY number")->fetchAll();
        $principal = array_sum(array_map(fn ($r) => Money::fromDecimal($r['principal']), $rows));
        $interest = array_sum(array_map(fn ($r) => Money::fromDecimal($r['interest']), $rows));
        check('12 instalments', count($rows) === 12);
        check('The principal adds up to exactly the amount lent', $principal === 120_000_000, ugx($principal));
        check('First month\'s interest is 1% of 1,200,000 = 12,000', Money::fromDecimal($rows[0]['interest']) === 1_200_000, $rows[0]['interest']);
        check('Interest falls every month as the balance falls', $rows[11]['interest'] < $rows[0]['interest'] && $rows[6]['interest'] < $rows[5]['interest']);
        $payment = fn ($r) => Money::fromDecimal($r['principal']) + Money::fromDecimal($r['interest']);
        $firstEleven = array_unique(array_map($payment, array_slice($rows, 0, 11)));
        check('Every monthly payment is the same (106,619), the last one evens out', count($firstEleven) === 1 && abs(reset($firstEleven) - 10_661_900) <= 100, ugx((int) reset($firstEleven)));
        check('Total interest is about 79,400', abs($interest - 7_942_300) <= 1_000, ugx($interest));

        echo "\nRepayments\n";
        $first = $payment($rows[0]);
        $pay((int) $loan['id'], intdiv($first, 100), '2026-02-27');
        $i1 = $inst((int) $loan['id'], 1);
        check('Paying the first instalment clears it, dated the day it was paid', $i1['cleared_on'] === '2026-02-27' && Money::fromDecimal($i1['principal_paid']) === Money::fromDecimal($i1['principal']));
        $p = Loans::position($db, (int) $loan['id']);
        check('What is left = total to repay - what was paid', $p['total_left'] === $principal + $interest - $first, ugx($p['total_left']));
        $small = $pay((int) $loan['id'], 5_000, '2026-03-10');
        $i2 = $inst((int) $loan['id'], 2);
        check('A payment smaller than the interest goes to interest first', Money::fromDecimal($i2['interest_paid']) === 500_000 && Money::fromDecimal($i2['principal_paid']) === 0);
        $pay((int) $loan['id'], -5_000, '2026-03-11', $small);
        $i2 = $inst((int) $loan['id'], 2);
        check('Reversing that payment puts the instalment back as it was', Money::fromDecimal($i2['interest_paid']) === 0);

        echo "\nGuarantees\n";
        $db->prepare("INSERT INTO loan_guarantors (loan_id, guarantor_id, amount, requested_amount, status, responded_at) VALUES (?, ?, 600000, 600000, 'accepted', NOW())")->execute([$loan['id'], $amina]);
        // The hold shrinks as the borrower repays: 600,000 x the share of the principal still owed
        $owed = Money::fromDecimal((string) $db->query("SELECT SUM(principal - principal_paid) FROM loan_installments WHERE loan_id = {$loan['id']}")->fetchColumn());
        $held = intdiv(60_000_000 * $owed, 120_000_000);
        check('A guarantee holds the guarantor\'s savings, less as the borrower repays (' . ugx($held) . ' held now)', abs(Loans::pledged($db, $amina) - $held) <= 100, ugx(Loans::pledged($db, $amina)));
        check('...so Amina can withdraw only what is not held', abs(Savings::withdrawable($db, $amina) - (98_000_000 - $held)) <= 100, ugx(Savings::withdrawable($db, $amina)));
        $left = Loans::position($db, (int) $loan['id'])['total_left'];
        $pay((int) $loan['id'], intdiv($left, 100) + 1, '2026-04-30');
        $status = $db->query("SELECT status FROM loans WHERE id = {$loan['id']}")->fetchColumn();
        check('Paying everything left closes the loan', $status === 'closed');
        check('A closed loan frees the guarantee: Amina can withdraw 980,000 again', Savings::withdrawable($db, $amina) === 98_000_000, ugx(Savings::withdrawable($db, $amina)));

        echo "\nCredit standing\n";
        $carol = $member('Carol Test', '903');
        $post($carol, 'savings', 'deposit', 500_000);
        $ago = fn (int $days) => date('Y-m-d', strtotime("-$days days"));
        $after = fn (string $date, int $days) => date('Y-m-d', strtotime("$date +$days days"));
        // Carol: two instalments paid over a month late, a third due and still unpaid
        $late = $loanOf($carol, 600_000, 6, '1.00', $ago(110));
        $due = fn (array $l, int $n) => intdiv($payment($inst((int) $l['id'], $n)), 100);
        $pay((int) $late['id'], $due($late, 1), $after($inst((int) $late['id'], 1)['due_date'], 40));
        $pay((int) $late['id'], $due($late, 2), min(date('Y-m-d'), $after($inst((int) $late['id'], 2)['due_date'], 40)));
        $standing = Credit::standing($db, $carol);
        check("Carol's record shows the late repayments (2 late, 1 unpaid)", $standing['late'] >= 2 && $standing['overdue_now'] >= 1, "{$standing['late']} late, {$standing['overdue_now']} unpaid");
        check("...but the system doesn't mark her a slow payer (salaries pay, not her)", $standing['grade'] !== 'poor' && Credit::limitPercent($db, $carol) === 100, $standing['grade']);
        $usual = Loans::eligibility($carol)['limit'];
        // The office marks her (what POST /members/{id}/slow-payer does)
        $set->execute(['slow_payer_limit_percent', '50']);
        \Sacco\Support\Settings::forget();
        $db->prepare('UPDATE users SET slow_payer_since = CURDATE(), slow_payer_note = ? WHERE id = ?')->execute(['Test', $carol]);
        check('Marked by the office: a slow payer, borrowing 50% of the usual limit', Credit::standing($db, $carol)['grade'] === 'poor' && Credit::limitPercent($db, $carol) === 50, Credit::standing($db, $carol)['label']);
        check('...her limit is cut accordingly', Loans::eligibility($carol)['limit'] < $usual, ugx(Loans::eligibility($carol)['limit']) . ' < ' . ugx($usual));
        $db->prepare('UPDATE users SET slow_payer_since = NULL, slow_payer_note = NULL WHERE id = ?')->execute([$carol]);
        check('Mark lifted: the full limit is back', Credit::limitPercent($db, $carol) === 100 && Loans::eligibility($carol)['limit'] === $usual);
        $dave = $member('Dave Test', '904');
        $post($dave, 'savings', 'deposit', 500_000);
        // Dave: one instalment due so far, paid on its due date
        $good = $loanOf($dave, 600_000, 6, '1.00', $ago(40));
        $pay((int) $good['id'], $due($good, 1), $inst((int) $good['id'], 1)['due_date']);
        check('Paying on time keeps a good standing', Credit::standing($db, $dave)['grade'] === 'good', Credit::standing($db, $dave)['grade']);

        echo "\nCommittee rules (November 2026)\n";
        // Withdrawals: the fee on top, so the most you can ask for leaves room for it
        $set->execute(['withdrawal_fee_percent', '3']);
        $set->execute(['withdrawal_fee_mode', 'on_top']);
        \Sacco\Support\Settings::forget();
        $eve = $member('Eve Test', '905');
        $post($eve, 'savings', 'deposit', 1_000_000);
        $max = \Sacco\Controllers\WithdrawalController::maxRequest(Savings::withdrawable($db, $eve));
        $fits = fn (int $a) => $a + Savings::withdrawalFee($a) <= Savings::withdrawable($db, $eve);
        check('Fee on top: the most Eve can ask for (' . ugx($max) . ') plus its 3% fee fits in her 980,000', $fits($max) && !$fits($max + 100), ugx($max));
        check('...a 500,000 request costs 515,000 from savings and the cheque is the full 500,000', Savings::withdrawalFee(50_000_000) === 1_500_000);

        // Guarantors: only the part above the member's savings
        $rules = Loans::productRules($db, null);
        check('Saved 2,000,000, borrowing 4,000,000: guarantors cover only 2,000,000', Loans::coverNeeded(400_000_000, 200_000_000, $rules) === 200_000_000);
        check('...and one guarantor is enough (any number may join)', Loans::guarantorsNeeded(200_000_000, $rules) === 1);
        check('A loan no bigger than your savings needs no guarantor', Loans::coverNeeded(150_000_000, 200_000_000, $rules) === 0 && Loans::guarantorsNeeded(0, $rules) === 0);

        // The member's own savings stand behind their loan, less as it is repaid
        $fred = $member('Fred Test', '906');
        $post($fred, 'savings', 'deposit', 2_000_000);
        $own = $loanOf($fred, 4_000_000, 12, '1.00', date('Y-m-d', strtotime('-40 days')));
        $db->prepare('UPDATE loans SET self_cover = ? WHERE id = ?')->execute(['2000000.00', $own['id']]);
        check('Fred\'s 2,000,000 of savings is held behind his 4,000,000 loan', Loans::pledged($db, $fred) === 200_000_000, ugx(Loans::pledged($db, $fred)));
        $pay((int) $own['id'], intdiv($payment($inst((int) $own['id'], 1)), 100), $inst((int) $own['id'], 1)['due_date']);
        $heldNow = Loans::pledged($db, $fred);
        check('...and less is held once he repays (' . ugx($heldNow) . ' now)', $heldNow < 200_000_000 && $heldNow > 180_000_000, ugx($heldNow));
        check('Loans from the old system hold none of their borrower\'s savings', Loans::heldForOwnLoans($db, $brian) === 0);

        // The processing fee from savings: the cheque is the full loan, the fee is income in the books
        $db->beginTransaction();
        Ledger::post($db, $fred, 'savings', 'loan_fee', -1_000_000, ['value_date' => date('Y-m-d'), 'reference' => $own['loan_no'], 'created_by' => null]);
        $db->prepare('UPDATE loans SET processing_fee = ?, fee_from_savings = 1, source = ? WHERE id = ?')->execute(['10000.00', 'applied', $own['id']]);
        $db->commit();
        check('The 10,000 fee comes off Fred\'s savings', Ledger::balance($db, $fred, 'savings') === 199_000_000);

        // A mistake on the wrong member: hidden from the member, kept for the office
        $gina = $member('Gina Test', '907');
        $post($gina, 'savings', 'deposit', 300_000);
        $post($gina, 'savings', 'deposit', 500_000);
        $wrong = (int) $db->query("SELECT MAX(id) FROM transactions WHERE user_id = $gina")->fetchColumn();
        $db->beginTransaction();
        $fix = Ledger::reverse($db, $wrong, 'Meant for another member');
        $db->prepare('UPDATE transactions SET in_error = 1 WHERE id IN (?, ?)')->execute([$wrong, $fix['id']]);
        $db->commit();
        $seen = Ledger::history($gina, 'savings', 1, 50, true)['transactions'];
        $office = Ledger::history($gina, 'savings', 1, 50)['transactions'];
        check('An entry made by mistake and its correction are hidden from the member', count($seen) === 1 && count($office) === 3);
        check('...and her balance is right: 300,000', Ledger::balance($db, $gina, 'savings') === 30_000_000);

        echo "\nBooks\n";
        Books::sync($db);
        $dr = $cr = 0;
        foreach (Books::totals($db, date('Y-m-d')) as $t) {
            $dr += $t['d'];
            $cr += $t['c'];
        }
        check('The books balance: debits = credits', $dr === $cr && $dr > 0, ugx($dr) . ' / ' . ugx($cr));
        $savingsAccount = Books::account($db, 'member_savings');
        $s = $db->prepare('SELECT COALESCE(SUM(credit - debit), 0) FROM journal_lines WHERE account_id = ?');
        $s->execute([$savingsAccount]);
        $inBooks = Money::fromDecimal((string) $s->fetchColumn());
        $inLedger = Money::fromDecimal((string) $db->query("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE account = 'savings'")->fetchColumn());
        check("Members' savings in the books = every member's savings added up", $inBooks === $inLedger, ugx($inBooks) . ' vs ' . ugx($inLedger));

        echo "\nMonthly statements\n";
        $all = Statements::summaries($db, '2026-01');
        $sum = array_sum(array_column($all, 'savings_end'));
        $janLedger = Money::fromDecimal((string) $db->query("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE account = 'savings' AND value_date <= '2026-01-31'")->fetchColumn());
        check('The January statements add up to all savings at the end of January', $sum === $janLedger, ugx($sum) . ' vs ' . ugx($janLedger));
        $a = array_values(array_filter($all, fn ($m) => $m['user_id'] === $amina))[0] ?? null;
        check('A member\'s statement shows what they saved that month', $a && $a['savings_in'] === 100_000_000 && $a['savings_out'] === 0);

        echo "\nMonth by month (1,000,000 over 10 months at 1%, the new way from its first month)\n";
        \Sacco\Support\Settings::set('loan_rolling_from', '2026-01-01');
        $cate = $member('Cate Test', '913');
        $loan = $loanOf($cate, 1_000_000, 10, '1.00', '2026-01-15');
        $id = (int) $loan['id'];
        Loans::applyPayments($db, $id);
        $m1 = $inst($id, 1);
        check('The first month (February) asks the equal payment: 105,583', Money::fromDecimal($m1['demanded']) === 10_558_300, $m1['demanded']);
        $asked1 = Money::fromDecimal($m1['demanded']);
        // February: pays 4,000 of the 10,000 interest
        $pay($id, 4_000, '2026-02-20');
        $m1 = $inst($id, 1);
        $m2 = $inst($id, 2);
        check('Interest unpaid in a month that is over is added to the principal (6,000)', Money::fromDecimal($m1['capitalised']) === 600_000, $m1['capitalised']);
        check('What is owed after February: 1,006,000', Money::fromDecimal($m1['balance_after']) === 100_600_000, $m1['balance_after']);
        check('March asks more than February did', Money::fromDecimal($m2['demanded']) > $asked1, $m2['demanded']);
        check('A month paid short is "behind" until caught up', $m1['cleared_on'] === null && Money::fromDecimal($m1['short']) > 0);
        // March: pays what March asks -> caught up
        $pay($id, (int) round(Money::fromDecimal($m2['demanded']) / 100), '2026-03-25');
        check('Paying a month in full catches up the months before it', $inst($id, 1)['cleared_on'] === '2026-03-25' && $inst($id, 2)['cleared_on'] === '2026-03-25');
        // April: pays double -> the principal falls more, May asks less
        $m3 = $inst($id, 3);
        $before4 = Money::fromDecimal($inst($id, 4)['demanded']);
        $pay($id, 2 * (int) round(Money::fromDecimal($m3['demanded']) / 100), '2026-04-25');
        check('Paying more cuts the principal, so the next month asks less', Money::fromDecimal($inst($id, 4)['demanded']) < $before4, $inst($id, 4)['demanded']);
        $p = Loans::position($db, $id);
        $sumP = (int) $db->query("SELECT ROUND(SUM(principal) * 100) FROM loan_installments WHERE loan_id = $id")->fetchColumn();
        $cap = (int) $db->query("SELECT ROUND(SUM(capitalised) * 100) FROM loan_installments WHERE loan_id = $id")->fetchColumn();
        check('The principal adds up to the loan plus the interest added to it', $sumP === 100_000_000 + $cap, ugx($sumP) . ' vs ' . ugx(100_000_000 + $cap));
        $paidIn = (int) $db->query("SELECT ROUND(SUM(amount) * 100) FROM loan_payments WHERE loan_id = $id")->fetchColumn();
        check('"Paid" is the money actually paid, not the interest added', $p['paid'] === $paidIn, ugx($p['paid']) . ' vs ' . ugx($paidIn));
        Books::sync($db);
        $t = Books::totals($db, date('Y-m-d'));
        $acc = fn ($k) => Books::balance($db->query("SELECT * FROM gl_accounts WHERE system_key = '$k'")->fetch(), $t);
        check('The books: loans to members include the interest added to the principal', $acc('loans') > 0);
        $reversed = $pay($id, -4_000, '2026-02-21', (int) $db->query("SELECT id FROM loan_payments WHERE loan_id = $id AND amount = 4000.00")->fetchColumn());
        $f = $inst($id, 1);
        check('Reversing the short payment adds all of the February interest instead', Money::fromDecimal($f['capitalised']) === Money::fromDecimal($f['interest']), $f['capitalised'] . ' of ' . $f['interest'] . ', reversal ' . $reversed . ', payments ' . $db->query("SELECT GROUP_CONCAT(CONCAT(id, ':', amount, ':', paid_on, ':', COALESCE(reversal_of, '-'))) FROM loan_payments WHERE loan_id = $id")->fetchColumn());
        \Sacco\Support\Settings::set('loan_rolling_from', '2026-11-01');

        echo "
How much can be borrowed: (2 x savings) - still owed
";
        $dan = $member('Dan Test', '914');
        $post($dan, 'savings', 'deposit', 1_000_000);
        $product = (int) $db->query('SELECT id FROM loan_products ORDER BY id LIMIT 1')->fetchColumn();
        $e = Loans::eligibility($dan, null, $product);
        check('No loan: 2 x savings (2,000,000)', $e['limit'] === 200_000_000, ugx($e['limit']));
        $danLoan = $loanOf($dan, 400_000, 10, '1.00', date('Y-m-d'));
        $e = Loans::eligibility($dan, null, $product);
        check('With 400,000 owed: (2 x 1,000,000) - 400,000 = 1,600,000', $e['limit'] === 160_000_000, ugx($e['limit']));
        $t = Loans::eligibility($dan, null, $product, (int) $danLoan['id']);
        check('A top-up: what clears the old loan + 1,600,000 new money', $t['limit'] === $t['to_clear'] + 160_000_000 && $t['to_clear'] >= 40_000_000, ugx($t['limit']));
        $loanOf($dan, 700_000, 10, '1.00', date('Y-m-d'));
        $e = Loans::eligibility($dan, null, $product);
        check('Owing 1,100,000 (more than saved) still leaves room: 2,000,000 - 1,100,000 = 900,000', $e['limit'] === 90_000_000, ugx($e['limit']));
        $loanOf($dan, 1_000_000, 10, '1.00', date('Y-m-d'));
        $e = Loans::eligibility($dan, null, $product);
        check('Only once owed passes 2 x savings (owing 2,100,000) is there nothing more', $e['limit'] === 0, ugx($e['limit']));

        echo "
Guarantors: one is enough when they cover it; less means asking someone else for the rest
";
        // 2,000,000 asked, 500,000 covered by the borrower's own savings: 1,500,000 for guarantors
        $db->prepare("INSERT INTO loans (user_id, product_id, amount, self_cover, months, interest_rate_monthly, interest_method, purpose, status, loan_no)
                      VALUES (?, ?, 2000000, 500000, 12, '1.00', 'reducing_balance', 'Test', 'pending_guarantors', 'LG001')")->execute([$dan, $product]);
        $gl = (int) $db->lastInsertId();
        $ask = function (int $who, int $cents) use ($db, $gl): int {
            $db->prepare('INSERT INTO loan_guarantors (loan_id, guarantor_id, amount, requested_amount) VALUES (?, ?, ?, ?)')
                ->execute([$gl, $who, Money::toDecimal($cents), Money::toDecimal($cents)]);
            return (int) $db->lastInsertId();
        };
        $answer = function (int $gid, string $status, int $cents = 0) use ($db, $gl): void {
            $db->prepare('UPDATE loan_guarantors SET status = ?, amount = IF(? > 0, ?, amount) WHERE id = ?')->execute([$status, $cents, Money::toDecimal($cents), $gid]);
            Loans::advance($db, $gl);
        };
        $loanRow = fn () => $db->query("SELECT * FROM loans WHERE id = $gl")->fetch();
        $g1 = $ask($member('Guarantor One', '921'), 150_000_000);
        $g2 = $ask($member('Guarantor Two', '922'), 150_000_000);
        $s = Loans::guaranteeShortfall($db, $loanRow());
        check('Two asked for the full 1,500,000: nobody else needs asking yet', $s['amount'] === 150_000_000 && $s['unasked'] === 0, json_encode($s));
        $answer($g1, 'accepted', 60_000_000);
        $s = Loans::guaranteeShortfall($db, $loanRow());
        check('The first agrees to only 600,000: 900,000 still to be guaranteed', $s['amount'] === 90_000_000, json_encode($s));
        $answer($g2, 'declined');
        $s = Loans::guaranteeShortfall($db, $loanRow());
        check('The second declines: 900,000 needs someone new', $s['unasked'] === 90_000_000, json_encode($s));
        $g3 = $ask($member('Guarantor Three', '923'), 90_000_000);
        $g4 = $ask($member('Guarantor Four', '924'), 90_000_000);
        $answer($g3, 'accepted', 90_000_000);
        check('The third covers the 900,000: the loan goes to the office', $loanRow()['status'] === 'pending_approval');
        check('...and the fourth, who had not answered, is no longer asked', $db->query("SELECT status FROM loan_guarantors WHERE id = $g4")->fetchColumn() === 'withdrawn');
        check('One guarantor is enough when they cover it all', Loans::guarantorsNeeded(150_000_000, Loans::productRules($db, $product)) === 1);
        // A loan type that usually has 5 guarantors still takes one who covers it; the office may ask for more
        check('...even when the loan type usually has 5', Loans::guarantorsNeeded(150_000_000, ['min_guarantors' => 5] + Loans::productRules($db, $product)) === 1);
        $db->prepare("UPDATE loans SET guarantors_required = 3, status = 'pending_guarantors' WHERE id = ?")->execute([$gl]);
        $s = Loans::guaranteeShortfall($db, $loanRow());
        check('The office asks for 3 guarantors: with 2 agreed, 1 more person is needed and no more money', $s !== null && $s['guarantors'] === 1 && $s['amount'] === 0, json_encode($s));
        $g5 = $ask($member('Guarantor Five', '925'), 10_000_000);
        $answer($g5, 'accepted', 10_000_000);
        check('...once the third agrees, the loan goes back to the office by itself', $loanRow()['status'] === 'pending_approval');

        echo "\nDeleting (the super admin's undo)\n";
        $erase = function (callable $do) use ($db): ?string {
            $db->beginTransaction();
            try {
                $e = new \Sacco\Support\Erase($db);
                $do($e);
                $e->finish();
                $db->commit();
                return null;
            } catch (\Throwable $ex) {
                $db->rollBack();
                return $ex->getMessage();
            }
        };
        $bal = fn (int $u) => Ledger::balance($db, $u, 'savings');
        $txId = fn (int $u, string $type) => (int) $db->query("SELECT id FROM transactions WHERE user_id = $u AND type = '$type' ORDER BY id LIMIT 1")->fetchColumn();
        $count = fn (string $sql) => (int) $db->query($sql)->fetchColumn();

        $del = $member('Delete Test', '931');
        $post($del, 'savings', 'deposit', 500_000);
        $post($del, 'savings', 'deposit', 300_000);
        $first = $txId($del, 'deposit');
        $err = $erase(fn ($e) => $e->transaction($first));
        $last = $db->query("SELECT balance_after FROM transactions WHERE user_id = $del ORDER BY id DESC LIMIT 1")->fetchColumn();
        check('Deleting a deposit takes it out and works the balance out again', $err === null && $bal($del) === 30_000_000 && Money::fromDecimal($last) === 30_000_000, (string) $err);
        $post($del, 'savings', 'withdrawal', -250_000);
        $second = $txId($del, 'deposit');
        $err = $erase(fn ($e) => $e->transaction($second));
        check('...but not a deposit a later withdrawal needed: nothing changes', $err !== null && $bal($del) === 5_000_000);

        // A paid withdrawal with its fee charged on top
        $wd = $member('Withdraw Test', '932');
        $post($wd, 'savings', 'deposit', 1_000_000);
        $post($wd, 'savings', 'withdrawal', -200_000);
        $wTx = $count("SELECT MAX(id) FROM transactions WHERE user_id = $wd");
        $db->prepare("INSERT INTO withdrawal_requests (request_no, user_id, amount, fee, fee_on_top, status, transaction_id) VALUES ('WR-T1', ?, 200000, 6000, 1, 'paid', ?)")->execute([$wd, $wTx]);
        $db->beginTransaction();
        Ledger::post($db, $wd, 'savings', 'charge', -600_000, ['value_date' => '2026-01-15', 'narration' => 'Withdrawal fee on WR-T1', 'created_by' => null]);
        $db->commit();
        $err = $erase(fn ($e) => $e->transaction($txId($wd, 'charge')));
        check('Deleting a withdrawal fee takes the whole withdrawal away: the savings are as before', $err === null && $bal($wd) === 100_000_000
            && $count("SELECT COUNT(*) FROM withdrawal_requests WHERE request_no = 'WR-T1'") === 0, (string) $err);

        // A loan repayment
        $lp = $member('Repay Test', '933');
        $ln = $loanOf($lp, 1_200_000, 12, '1.00', '2026-01-10');
        $p1 = $pay((int) $ln['id'], 200_000, '2026-02-10');
        $pay((int) $ln['id'], 200_000, '2026-03-10');
        $err = $erase(fn ($e) => $e->loanPayment($p1));
        $paid = Money::fromDecimal($db->query("SELECT COALESCE(SUM(amount), 0) FROM loan_payment_allocations WHERE loan_id = {$ln['id']}")->fetchColumn());
        check('Deleting a repayment takes it off the loan, which is worked out again', $err === null && $paid === 20_000_000
            && $count("SELECT COUNT(*) FROM loan_payments WHERE loan_id = {$ln['id']}") === 1, (string) $err);

        // A whole loan with a guarantor and a fee from savings
        $bw = $member('Borrow Test', '934');
        $gu = $member('Guarantee Test', '935');
        $post($bw, 'savings', 'deposit', 400_000);
        $post($gu, 'savings', 'deposit', 2_000_000);
        $whole = $loanOf($bw, 1_000_000, 10, '1.00', '2026-01-10');
        $db->prepare("INSERT INTO loan_guarantors (loan_id, guarantor_id, amount, requested_amount, status) VALUES (?, ?, 600000, 600000, 'accepted')")->execute([$whole['id'], $gu]);
        $db->beginTransaction();
        Ledger::post($db, $bw, 'savings', 'loan_fee', -1_000_000, ['value_date' => '2026-01-10', 'reference' => $whole['loan_no'], 'created_by' => null]);
        $db->commit();
        $pay((int) $whole['id'], 150_000, '2026-02-10');
        check('(before) the guarantor has savings held for the loan', Loans::pledged($db, $gu) > 0);
        $err = $erase(fn ($e) => $e->loan((int) $whole['id']));
        check('Deleting a loan takes it all away: no loan, schedule, repayments or guarantors left', $err === null
            && $count("SELECT COUNT(*) FROM loans WHERE id = {$whole['id']}") === 0
            && $count("SELECT COUNT(*) FROM loan_installments WHERE loan_id = {$whole['id']}") === 0
            && $count("SELECT COUNT(*) FROM loan_payments WHERE loan_id = {$whole['id']}") === 0
            && $count("SELECT COUNT(*) FROM loan_guarantors WHERE loan_id = {$whole['id']}") === 0, (string) $err);
        check('...its processing fee is back in the savings of the borrower', $bal($bw) === 40_000_000);
        check('...and the savings of the guarantor are free again', Loans::pledged($db, $gu) === 0);

        // A top-up that cleared an old loan
        $tu = $member('Top-up Test', '936');
        $old = $loanOf($tu, 1_200_000, 12, '1.00', '2026-01-10');
        $pay((int) $old['id'], 300_000, '2026-02-10');
        $interestBefore = $db->query("SELECT SUM(interest) FROM loan_installments WHERE loan_id = {$old['id']}")->fetchColumn();
        $new = $loanOf($tu, 2_000_000, 12, '1.00', '2026-03-01');
        $db->prepare('UPDATE loans SET replaces_loan_id = ? WHERE id = ?')->execute([$old['id'], $new['id']]);
        $quote = Loans::settlementQuote($db, (int) $old['id']);
        Loans::waiveFutureInterest($db, (int) $old['id'], $quote['keep']);
        $db->prepare('INSERT INTO loan_payments (loan_id, amount, paid_on, reference, narration) VALUES (?, ?, ?, ?, ?)')
            ->execute([$old['id'], Money::toDecimal($quote['amount']), '2026-03-01', $new['loan_no'], "Cleared by top-up loan {$new['loan_no']}"]);
        Loans::applyPayments($db, (int) $old['id']);
        $db->prepare("UPDATE loans SET settled_early_on = '2026-03-01' WHERE id = ?")->execute([$old['id']]);
        check('(before) the top-up closed the old loan', $db->query("SELECT status FROM loans WHERE id = {$old['id']}")->fetchColumn() === 'closed');
        $clearing = $count("SELECT id FROM loan_payments WHERE loan_id = {$old['id']} AND narration LIKE 'Cleared%'");
        check('The repayment a top-up made cannot be deleted on its own', $erase(fn ($e) => $e->loanPayment($clearing)) !== null);
        check('...nor the old loan while the top-up stands', $erase(fn ($e) => $e->loan((int) $old['id'])) !== null);
        $err = $erase(fn ($e) => $e->loan((int) $new['id']));
        $oldNow = $db->query("SELECT status, settled_early_on FROM loans WHERE id = {$old['id']}")->fetch();
        check('Deleting the top-up opens the old loan again, as it was', $err === null && $oldNow['status'] === 'active' && $oldNow['settled_early_on'] === null
            && $db->query("SELECT SUM(interest) FROM loan_installments WHERE loan_id = {$old['id']}")->fetchColumn() === $interestBefore, (string) $err . json_encode($oldNow));

        // A transfer from savings to a loan
        $tr = $member('Transfer Test', '937');
        $post($tr, 'savings', 'deposit', 800_000);
        $tl = $loanOf($tr, 600_000, 6, '1.00', '2026-01-10');
        $db->beginTransaction();
        $db->prepare("INSERT INTO transfers (transfer_no, from_user_id, from_account, to_user_id, to_account, loan_id, amount, value_date, reason, status) VALUES ('TR-T1', ?, 'savings', ?, 'loan', ?, 100000, '2026-02-10', 'Test', 'posted')")->execute([$tr, $tr, $tl['id']]);
        $tid = (int) $db->lastInsertId();
        $out = Ledger::post($db, $tr, 'savings', 'transfer', -10_000_000, ['value_date' => '2026-02-10', 'transfer_id' => $tid, 'created_by' => null]);
        $db->prepare("INSERT INTO loan_payments (loan_id, amount, paid_on, reference, transfer_id) VALUES (?, 100000, '2026-02-10', 'TR-T1', ?)")->execute([$tl['id'], $tid]);
        $lpid = (int) $db->lastInsertId();
        $db->prepare('UPDATE transfers SET out_transaction_id = ?, loan_payment_id = ? WHERE id = ?')->execute([$out['id'], $lpid, $tid]);
        Loans::applyPayments($db, (int) $tl['id']);
        $db->commit();
        $err = $erase(fn ($e) => $e->transaction((int) $out['id']));
        check('Deleting one side of a transfer takes the whole transfer, and the loan repayment it made', $err === null && $bal($tr) === 80_000_000
            && $count("SELECT COUNT(*) FROM transfers WHERE id = $tid") === 0
            && $count("SELECT COUNT(*) FROM loan_payments WHERE loan_id = {$tl['id']}") === 0, (string) $err);

        // A fee taken from savings
        $fm = $member('Fee Test', '938');
        $post($fm, 'savings', 'deposit', 100_000);
        $db->beginTransaction();
        $feeTx = Ledger::post($db, $fm, 'savings', 'membership_fee', -2_500_000, ['value_date' => '2026-01-20', 'created_by' => null]);
        $db->prepare("INSERT INTO membership_fees (user_id, kind, year, amount, status, method, paid_on, transaction_id) VALUES (?, 'membership', 2026, 25000, 'paid', 'savings', '2026-01-20', ?)")->execute([$fm, $feeTx['id']]);
        $db->commit();
        $err = $erase(fn ($e) => $e->transaction((int) $feeTx['id']));
        check('Deleting a fee taken from savings puts the money back, and the fee is owed again', $err === null && $bal($fm) === 10_000_000
            && $db->query("SELECT status FROM membership_fees WHERE user_id = $fm")->fetchColumn() === 'unpaid', (string) $err);

        echo "\nWhat a loan holds, and who can still guarantee\n";
        $hp = (int) $db->query('SELECT id FROM loan_products ORDER BY id LIMIT 1')->fetchColumn();
        $ho = $member('Hold Test', '941');
        $post($ho, 'savings', 'deposit', 2_000_000);
        // A 1,000,000 loan covered by savings (self cover 1,000,000) at 2x: only 500,000 is held
        $db->prepare("INSERT INTO loans (user_id, product_id, amount, self_cover, months, interest_rate_monthly, interest_method, purpose, status, loan_no)
                      VALUES (?, ?, 1000000, 1000000, 10, '1.00', 'reducing_balance', 'Test', 'pending_approval', 'LH001')")->execute([$ho, $hp ?: null]);
        check('A 1,000,000 loan holds 500,000 of the savings of the borrower (half, at 2x)', Loans::heldForOwnLoans($db, $ho) === 50_000_000, ugx(Loans::heldForOwnLoans($db, $ho)));
        check('...so with 2,000,000 saved, 1,500,000 is free to guarantee', Savings::free($db, $ho) === 150_000_000, ugx(Savings::free($db, $ho)));
        check('...and they can be asked to guarantee', \Sacco\Controllers\LoanController::cannotGuarantee($db, $ho) === null);
        // They guarantee all of the 1,500,000 for a colleague
        $col = $member('Colleague Test', '942');
        $db->prepare("INSERT INTO loans (user_id, product_id, amount, self_cover, months, interest_rate_monthly, interest_method, purpose, status, loan_no)
                      VALUES (?, ?, 3000000, 0, 10, '1.00', 'reducing_balance', 'Test', 'pending_approval', 'LH002')")->execute([$col, $hp ?: null]);
        $colLoan = (int) $db->lastInsertId();
        $limitBefore = Loans::eligibility($ho)['limit'];
        $db->prepare("INSERT INTO loan_guarantors (loan_id, guarantor_id, amount, requested_amount, status) VALUES (?, ?, 1500000, 1500000, 'accepted')")->execute([$colLoan, $ho]);
        check('Once all their free savings are guaranteed, nothing is free', Savings::free($db, $ho) === 0, ugx(Savings::free($db, $ho)));
        check('...they are shown as having guaranteed all their savings, so nobody can ask them', \Sacco\Controllers\LoanController::cannotGuarantee($db, $ho) === 'Already guaranteed all their savings.');
        check('...but guaranteeing never cuts how much they may borrow', Loans::eligibility($ho)['limit'] === $limitBefore, ugx($limitBefore) . ' vs ' . ugx(Loans::eligibility($ho)['limit']));

        echo "\nShares count by the price they were bought at\n";
        // Two price eras: 20,000 up to 31 Mar 2025, then 40,000.
        $db->exec("UPDATE share_prices SET price = 2000000, effective_from = '2000-01-01'");
        $db->exec("INSERT INTO share_prices (effective_from, price) VALUES ('2025-04-01', 4000000)");
        $sh = $member('Share Test', '950');
        $post($sh, 'shares', 'deposit', 20_000, '2024-06-01'); // one share at the old price
        check('A 20,000 share bought before the price rose counts as one share', \Sacco\Support\Shares::recount($db, $sh) === 1);
        $post($sh, 'shares', 'deposit', 40_000, '2026-02-01'); // one share at the new price
        check('...and a 40,000 share bought after counts as one more (two in all, though capital is 60,000)',
            (int) $db->query("SELECT shares_count FROM users WHERE id = $sh")->fetchColumn() === 2);
        check('...the share price today is the newest one (40,000)', \Sacco\Support\Shares::currentPrice($db) === 4000000, ugx(\Sacco\Support\Shares::currentPrice($db)));
        $post($sh, 'shares', 'deposit', 30_000, '2026-03-01'); // one and a half shares at 40,000: only the whole one counts
        check('...a part-share payment does not add a whole share until it is complete', (int) $db->query("SELECT shares_count FROM users WHERE id = $sh")->fetchColumn() === 2);
    });
} catch (\Throwable $e) {
    $failed[] = 'Unexpected error';
    echo "\n  \u{2717} Unexpected error: " . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ")\n";
} finally {
    $server->exec("DROP DATABASE IF EXISTS `$testDb`");
}

echo "\n" . ($failed ? count($failed) . " FAILED, $passed passed" : "All $passed checks passed") . "\n";
exit($failed ? 1 : 0);
