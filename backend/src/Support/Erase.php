<?php

declare(strict_types=1);

namespace Sacco\Support;

use PDO;
use Sacco\Loans\Loans;

/**
 * The super admin's delete: a record goes as if it had never been made, with everything that came
 * from it, and every balance and loan it touched is worked out again. Nobody is told (the audit
 * log keeps it). Use one instance inside one database transaction, then call finish().
 *
 *  - a savings or shares entry, with its reversal; when it belongs to something bigger, the whole
 *    of that: a transfer (both sides, and the loan repayment it made), a paid withdrawal (and its
 *    fee), a fee paid from savings (the fee is owed again), a savings interest payout (the
 *    interest is held again);
 *  - a loan repayment, with its reversal (a repayment made by transfer takes the transfer with it;
 *    paying off early is undone, so the later months' interest is back);
 *  - a whole loan: its schedule, repayments, charges, guarantors, securities, follow-ups, its
 *    processing fee, and, for a top-up, the repayment that cleared the old loan (which is open
 *    again, as it was).
 */
final class Erase
{
    /** @var array<string, array{int, string}> member + account to work out again */
    private array $accounts = [];
    /** @var array<int, true> loans to work out again */
    private array $loans = [];
    /** @var list<string> what went, for the audit log */
    public array $removed = [];

    public function __construct(private PDO $db)
    {
    }

    /** What deleting this entry also deletes, or why it can't be deleted on its own; null = only itself */
    public static function transactionNote(array $t): ?string
    {
        if (!empty($t['transfer_id'])) {
            return 'It is part of a transfer: both sides of the transfer are deleted (and the loan repayment, if it paid a loan).';
        }
        if ($t['type'] === 'withdrawal' && !empty($t['linked'])) {
            return 'It is a paid withdrawal: the whole withdrawal goes, with its fee, as if it was never asked for.';
        }
        if ($t['type'] === 'charge' && str_starts_with((string) $t['narration'], 'Withdrawal fee on ')) {
            return 'It is a withdrawal fee: the whole withdrawal goes, with its fee, as if it was never asked for.';
        }
        if (in_array($t['type'], ['membership_fee', 'subscription'], true)) {
            return 'The fee is owed again.';
        }
        if ($t['type'] === 'interest') {
            return 'The savings interest paid out goes back to being held for the member.';
        }
        if ($t['type'] === 'loan_fee') {
            return 'The processing fee comes off the loan; at payout it is taken again unless the loan is deleted.';
        }
        if (!empty($t['reversal_of']) || !empty($t['reversed_by'])) {
            return 'The entry and its reversal both go.';
        }
        return null;
    }

    // --- savings and shares ---------------------------------------------------------------------

    public function transaction(int $id): void
    {
        $t = $this->row('SELECT * FROM transactions WHERE id = ?', [$id]);
        if (!$t) {
            return;
        }
        if ($t['type'] === 'reversal' && $t['reversal_of']) {
            $this->transaction((int) $t['reversal_of']);
            $this->dropTransaction($id);
            return;
        }
        if ($t['transfer_id']) {
            $this->transfer((int) $t['transfer_id']);
            return;
        }
        if ($w = $this->row('SELECT * FROM withdrawal_requests WHERE transaction_id = ?', [$id])) {
            $this->withdrawal((int) $w['id']);
            return;
        }
        if ($t['type'] === 'charge' && str_starts_with((string) $t['narration'], 'Withdrawal fee on ')) {
            $no = substr((string) $t['narration'], strlen('Withdrawal fee on '));
            if ($w = $this->row('SELECT id FROM withdrawal_requests WHERE request_no = ? AND user_id = ?', [$no, $t['user_id']])) {
                $this->withdrawal((int) $w['id']);
                return;
            }
        }
        // A fee taken from savings is owed again; interest paid into savings is held again
        $this->db->prepare("UPDATE membership_fees SET status = 'unpaid', method = NULL, money_account_id = NULL, paid_on = NULL, reference = NULL, transaction_id = NULL, paid_by = NULL WHERE transaction_id = ?")->execute([$id]);
        $this->db->prepare('DELETE FROM savings_interest_payouts WHERE transaction_id = ?')->execute([$id]);
        // The processing fee of a loan: the loan no longer counts it as charged
        $this->db->prepare('UPDATE loans SET fee_transaction_id = NULL, fee_charged_on = NULL WHERE fee_transaction_id = ?')->execute([$id]);
        $this->dropTransaction($id);
    }

    /** A transfer, both sides, its reversal, and the loan repayment it made */
    public function transfer(int $id): void
    {
        $tr = $this->row('SELECT * FROM transfers WHERE id = ?', [$id]);
        if (!$tr) {
            return;
        }
        $ids = $this->db->prepare('SELECT id FROM transactions WHERE transfer_id = ? OR id IN (?, ?) OR reversal_of IN (?, ?)');
        $ids->execute([$id, (int) $tr['out_transaction_id'], (int) $tr['in_transaction_id'], (int) $tr['out_transaction_id'], (int) $tr['in_transaction_id']]);
        foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $this->dropTransaction((int) $tid);
        }
        $pays = $this->db->prepare('SELECT id, loan_id FROM loan_payments WHERE transfer_id = ? OR id = ?');
        $pays->execute([$id, (int) $tr['loan_payment_id']]);
        foreach ($pays->fetchAll() as $p) {
            $this->dropPayment((int) $p['id'], (int) $p['loan_id']);
        }
        $this->db->prepare('DELETE FROM transfers WHERE id = ?')->execute([$id]);
        $this->removed[] = 'transfer ' . $tr['transfer_no'];
    }

    /** A withdrawal request at any stage: if paid, its entry and fee go too */
    public function withdrawal(int $id): void
    {
        $w = $this->row('SELECT * FROM withdrawal_requests WHERE id = ?', [$id]);
        if (!$w) {
            return;
        }
        $this->db->prepare('UPDATE withdrawal_requests SET transaction_id = NULL WHERE id = ?')->execute([$id]);
        if ($w['transaction_id']) {
            $this->dropTransaction((int) $w['transaction_id']);
        }
        $fees = $this->db->prepare("SELECT id FROM transactions WHERE user_id = ? AND type = 'charge' AND narration = ?");
        $fees->execute([$w['user_id'], 'Withdrawal fee on ' . $w['request_no']]);
        foreach ($fees->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $this->dropTransaction((int) $tid);
        }
        $this->db->prepare('DELETE FROM withdrawal_requests WHERE id = ?')->execute([$id]);
        $this->removed[] = 'withdrawal ' . $w['request_no'];
    }

    // --- loans ----------------------------------------------------------------------------------

    /** Why this repayment can't be deleted on its own, or null */
    public static function paymentBlock(array $p): ?string
    {
        if (str_starts_with((string) $p['narration'], 'Cleared by top-up loan ')) {
            return 'This repayment cleared the loan when top-up loan ' . $p['reference'] . ' was paid out. Delete that loan instead: this loan then opens again as it was.';
        }
        return null;
    }

    public function loanPayment(int $id): void
    {
        $p = $this->row('SELECT * FROM loan_payments WHERE id = ?', [$id]);
        if (!$p) {
            return;
        }
        if ($p['reversal_of']) {
            $this->loanPayment((int) $p['reversal_of']);
            $this->dropPayment($id, (int) $p['loan_id']);
            return;
        }
        if ($why = self::paymentBlock($p)) {
            throw new LedgerException($why);
        }
        if ($p['transfer_id']) {
            $this->transfer((int) $p['transfer_id']);
            return;
        }
        if ($p['narration'] === 'Paid off early') {
            $this->undoWaivedInterest((int) $p['loan_id']);
        }
        $this->dropPayment($id, (int) $p['loan_id']);
    }

    /** A whole loan, as if never applied for */
    public function loan(int $id): void
    {
        $l = $this->row('SELECT * FROM loans WHERE id = ?', [$id]);
        if (!$l) {
            return;
        }
        $topUp = $this->row("SELECT loan_no FROM loans WHERE replaces_loan_id = ? AND status NOT IN ('rejected', 'cancelled')", [$id]);
        if ($topUp) {
            throw new LedgerException("Top-up loan {$topUp['loan_no']} cleared this loan. Delete {$topUp['loan_no']} first.");
        }
        // A top-up that was paid out: the old loan's clearing repayment goes, and the old loan is as it was
        if ($l['replaces_loan_id'] && $l['disbursed_on']) {
            $old = (int) $l['replaces_loan_id'];
            $clear = $this->db->prepare("SELECT id FROM loan_payments WHERE loan_id = ? AND reference = ? AND narration LIKE 'Cleared by top-up loan %'");
            $clear->execute([$old, $l['loan_no']]);
            foreach ($clear->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                $this->dropPayment((int) $pid, $old);
            }
            $this->undoWaivedInterest($old);
        }
        // Its repayments (a transfer goes whole)
        $pays = $this->db->prepare('SELECT id, transfer_id FROM loan_payments WHERE loan_id = ?');
        $pays->execute([$id]);
        foreach ($pays->fetchAll() as $p) {
            if ($p['transfer_id']) {
                $this->transfer((int) $p['transfer_id']);
            }
        }
        $trs = $this->db->prepare('SELECT id FROM transfers WHERE loan_id = ?');
        $trs->execute([$id]);
        foreach ($trs->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $this->transfer((int) $tid);
        }
        // Its processing fee (and a refund of it)
        $fees = $this->db->prepare("SELECT id FROM transactions WHERE id = ? OR (user_id = ? AND type = 'loan_fee' AND reference = ?)");
        $fees->execute([(int) $l['fee_transaction_id'], $l['user_id'], $l['loan_no']]);
        foreach ($fees->fetchAll(PDO::FETCH_COLUMN) as $tid) {
            $this->dropTransaction((int) $tid);
        }
        $this->db->prepare('UPDATE loans SET fee_transaction_id = NULL WHERE id = ?')->execute([$id]);
        foreach ([
            'DELETE FROM loan_payment_allocations WHERE loan_id = ?',
            'DELETE r FROM loan_reminders r JOIN loan_installments i ON i.id = r.installment_id WHERE i.loan_id = ?',
            'DELETE FROM loan_payments WHERE loan_id = ? AND reversal_of IS NOT NULL',
            'DELETE FROM loan_payments WHERE loan_id = ?',
            'DELETE FROM loan_installments WHERE loan_id = ?',
            'DELETE FROM loan_charges WHERE loan_id = ?',
            'DELETE FROM loan_guarantors WHERE loan_id = ?',
            'DELETE FROM loan_securities WHERE loan_id = ?',
            'DELETE FROM loan_followups WHERE loan_id = ?',
        ] as $sql) {
            $this->db->prepare($sql)->execute([$id]);
        }
        $this->db->prepare('DELETE FROM notifications WHERE link = ?')->execute(['/loans/' . $id]);
        $this->db->prepare("DELETE FROM approvals WHERE status = 'pending' AND path LIKE ?")->execute(['/api/loans/' . $id . '/%']);
        $this->db->prepare('DELETE FROM loans WHERE id = ?')->execute([$id]);
        unset($this->loans[$id]);
        $this->removed[] = 'loan ' . $l['loan_no'];
    }

    // --- finishing --------------------------------------------------------------------------------

    /** Works out again every balance and loan touched; throws (undoing all) if a balance would go below zero */
    public function finish(): void
    {
        foreach (array_keys($this->loans) as $loanId) {
            if ($this->row('SELECT id FROM loans WHERE id = ?', [$loanId])) {
                Loans::applyPayments($this->db, $loanId);
            }
        }
        foreach ($this->accounts as [$userId, $account]) {
            Ledger::rebalance($this->db, $userId, $account);
        }
    }

    // --- helpers ----------------------------------------------------------------------------------

    private function dropTransaction(int $id): void
    {
        $t = $this->row('SELECT id, user_id, account, type, amount FROM transactions WHERE id = ?', [$id]);
        if (!$t) {
            return;
        }
        $this->db->prepare('UPDATE withdrawal_requests SET transaction_id = NULL WHERE transaction_id IN (SELECT id FROM (SELECT id FROM transactions WHERE id = ? OR reversal_of = ?) x)')->execute([$id, $id]);
        $this->db->prepare('DELETE FROM transactions WHERE reversal_of = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM transactions WHERE id = ?')->execute([$id]);
        $this->accounts[$t['user_id'] . '|' . $t['account']] = [(int) $t['user_id'], $t['account']];
        $this->removed[] = "{$t['type']} {$t['amount']} on {$t['account']}";
    }

    private function dropPayment(int $id, int $loanId): void
    {
        $this->db->prepare('DELETE FROM loan_payment_allocations WHERE payment_id IN (SELECT id FROM (SELECT id FROM loan_payments WHERE id = ? OR reversal_of = ?) x)')->execute([$id, $id]);
        $this->db->prepare('DELETE FROM loan_payments WHERE reversal_of = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM loan_payments WHERE id = ?')->execute([$id]);
        $this->loans[$loanId] = true;
        $this->removed[] = "loan repayment #$id";
    }

    /** Puts back the later months' interest that paying off early (or a top-up) took off */
    private function undoWaivedInterest(int $loanId): void
    {
        $this->db->prepare('UPDATE loan_installments SET interest = original_interest WHERE loan_id = ? AND original_interest IS NOT NULL AND interest = interest_paid AND original_interest > interest')->execute([$loanId]);
        $this->db->prepare('UPDATE loans SET settled_early_on = NULL WHERE id = ?')->execute([$loanId]);
        $this->loans[$loanId] = true;
    }

    private function row(string $sql, array $args): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetch() ?: null;
    }
}
