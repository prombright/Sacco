<?php

declare(strict_types=1);

namespace Sacco\Controllers;

use Sacco\Support\Approvals;
use Sacco\Support\Periods;
use Sacco\Auth\Auth;
use Sacco\Auth\Roles;
use Sacco\Database;
use Sacco\Http\Request;
use Sacco\Http\Response;
use Sacco\Loans\Credit;
use Sacco\Loans\LoanMath;
use Sacco\Loans\Loans;
use Sacco\Support\Audit;
use Sacco\Support\Ledger;
use Sacco\Support\LedgerException;
use Sacco\Support\Money;
use Sacco\Support\Notify;
use Sacco\Support\Savings;

/**
 * Loans from application to the last repayment.
 *
 * Member: get a quote, apply with guarantors, add a guarantor if one declines, cancel.
 * Guarantor: accept or decline (accepting ties up that much of their savings).
 * Admin: approve or reject, record the disbursement (cheque), record and reverse repayments.
 * Nobody acts as admin on their own loan.
 */
final class LoanController
{
    /** GET /api/loans/quote?product_id=&amount=&months= - products, limit, rules and a schedule to preview */
    public function quote(Request $request): never
    {
        $db = Database::tenant();
        $products = Loans::products($db);
        $productId = (int) $request->query('product_id', 0) ?: ($products[0]['id'] ?? null);
        $rules = Loans::productRules($db, $productId);
        $topUp = (int) $request->query('replaces_loan_id', 0) ?: null;
        if ($topUp && !in_array($topUp, array_column(Loans::topUps($db, (int) Auth::id(), $rules), 'id'), true)) {
            $topUp = null;
        }
        $eligibility = Loans::eligibility((int) Auth::id(), null, $productId, $topUp);
        $amount = Money::parse($request->query('amount', ''));
        $months = (int) $request->query('months', 0);

        $schedule = null;
        if ($amount !== null && $amount > 0 && $amount <= Loans::MAX_CENTS && $months >= 1 && $months <= $rules['max_months']) {
            $rows = LoanMath::schedule($amount, $rules['interest_rate_monthly'], $months, date('Y-m-d'));
            $schedule = [
                'installment' => Money::toDecimal($rows[0]['total']),
                'total_interest' => Money::toDecimal(array_sum(array_column($rows, 'interest'))),
                'total_repayable' => Money::toDecimal(array_sum(array_column($rows, 'total'))),
                'rows' => array_map(fn ($r) => [
                    'number' => $r['number'],
                    'due_date' => $r['due_date'],
                    'principal' => Money::toDecimal($r['principal']),
                    'interest' => Money::toDecimal($r['interest']),
                    'total' => Money::toDecimal($r['total']),
                    'balance_after' => Money::toDecimal($r['balance_after']),
                ], $rows),
            ];
        }

        $membership = Loans::membership(Database::tenant(), (int) Auth::id());
        $fee = $amount ? Loans::processingFee($rules, $amount) : 0;
        if ($schedule) {
            $fromSavings = Loans::feeFromSavings();
            $schedule['processing_fee'] = Money::toDecimal($fee);
            $schedule['fee_from_savings'] = $fromSavings;
            $schedule['you_receive'] = Money::toDecimal($amount - ($fromSavings ? 0 : $fee));
        }
        Response::ok([
            'products' => $products,
            'rules' => $rules,
            'eligibility' => array_map([Money::class, 'toDecimal'], $eligibility + [
                // What the member's own savings can cover; guarantors cover only the rest
                'self_cover' => Savings::free(Database::tenant(), (int) Auth::id()),
            ]),
            'membership' => $membership + ['wait_reason' => Loans::productBlock(Database::tenant(), (int) Auth::id(), $rules, (int) $request->query('replaces_loan_id', 0) ?: null)],
            'top_ups' => Loans::topUps(Database::tenant(), (int) Auth::id(), $rules),
            'schedule' => $schedule,
        ]);
    }

    /** POST /api/loans { amount, months, purpose, guarantors: [{ user_id, amount }] } */
    public function store(Request $request): never
    {
        $me = (int) Auth::id();
        $errors = [];

        $productId = (int) $request->input('product_id', 0);
        $product = $productId ? array_values(array_filter(Loans::products(Database::tenant()), fn ($p) => $p['id'] === $productId))[0] ?? null : null;
        if (!$product) {
            Response::error('Choose a type of loan.', 422, ['product_id' => 'Required']);
        }
        $rules = Loans::productRules(Database::tenant(), $productId);

        // A top-up replaces one of the member's active loans of this type
        $replacing = (int) $request->input('replaces_loan_id', 0) ?: null;
        if ($replacing && !in_array($replacing, array_column(Loans::topUps(Database::tenant(), $me, $rules), 'id'), true)) {
            Response::error('That loan can\'t be topped up with this type of loan.', 422, ['replaces_loan_id' => 'Invalid']);
        }
        if ($block = Loans::productBlock(Database::tenant(), $me, $rules, $replacing)) {
            Response::error($block, 422);
        }

        $amount = Money::parse($request->input('amount'));
        $months = (int) $request->input('months', 0);
        $purpose = mb_substr($request->string('purpose'), 0, 255);

        if ($amount === null || $amount <= 0) {
            $errors['amount'] = 'Enter the amount you want to borrow.';
        } elseif ($amount > Loans::MAX_CENTS) {
            $errors['amount'] = 'That amount is too large.';
        } else {
            $limit = Loans::eligibility($me, null, $productId, $replacing)['limit'];
            $min = $rules['min_amount'] !== null ? Money::fromDecimal($rules['min_amount']) : 0;
            $max = $rules['max_amount'] !== null ? Money::fromDecimal($rules['max_amount']) : null;
            $toClear = $replacing ? Loans::settlementQuote(Database::tenant(), $replacing)['amount'] : 0;
            if ($amount > $limit) {
                $errors['amount'] = 'You can borrow up to ' . number_format($limit / 100) . ' right now.';
            } elseif ($max !== null && $amount > $max) {
                $errors['amount'] = "A {$rules['product_name']} can be at most " . number_format($max / 100) . '.';
            } elseif ($amount < $min) {
                $errors['amount'] = "A {$rules['product_name']} must be at least " . number_format($min / 100) . '.';
            } elseif ($amount <= $toClear) {
                $errors['amount'] = 'A top-up must be more than the ' . number_format($toClear / 100) . ' still owed on the loan it replaces.';
            }
        }
        if ($months < 1 || $months > $rules['max_months']) {
            $errors['months'] = "Choose between 1 and {$rules['max_months']} months.";
        }
        if ($purpose === '') {
            $errors['purpose'] = 'Say briefly what the loan is for.';
        }

        $guarantors = $this->guarantors($request->input('guarantors', []), $me, $errors);
        // The member's own free savings cover the loan first; guarantors cover only the rest
        $selfCover = $amount !== null ? min($amount, Savings::free(Database::tenant(), $me)) : 0;
        if (!$errors && $amount !== null) {
            $needed = Loans::coverNeeded($amount, $selfCover, $rules);
            $pledged = array_sum(array_column($guarantors, 'amount'));
            $people = Loans::guarantorsNeeded($needed, $rules);
            if ($needed === 0) {
                // Borrowing within their own savings: no guarantors at all, nobody is asked
                $guarantors = [];
            } elseif (count($guarantors) < $people) {
                $errors['guarantors'] = 'The loan is ' . number_format($needed / 100) . ' more than your savings: choose at least ' . ($people === 1 ? 'one guarantor' : "$people guarantors") . ' to cover it.';
            } elseif ($pledged < $needed) {
                $errors['guarantors'] = 'Your guarantors\' amounts must add up to at least ' . number_format($needed / 100) . ' (the loan less your savings).';
            }
        }

        $db = Database::tenant();
        $inProgress = $db->prepare("SELECT loan_no FROM loans WHERE user_id = ? AND status IN ('pending_guarantors', 'pending_approval', 'approved') LIMIT 1");
        $inProgress->execute([$me]);
        if ($no = $inProgress->fetchColumn()) {
            Response::error("You already have an application in progress ($no). Wait for it to be decided, or cancel it.", 422);
        }
        if ($errors) {
            Response::error(reset($errors), 422, $errors);
        }

        $loanId = Database::transaction(function (\PDO $db) use ($me, $amount, $months, $purpose, $rules, $guarantors, $replacing, $selfCover) {
            $db->prepare('INSERT INTO loans (user_id, product_id, replaces_loan_id, amount, self_cover, months, interest_rate_monthly, interest_method, purpose) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$me, $rules['product_id'], $replacing, Money::toDecimal($amount), Money::toDecimal($selfCover), $months, $rules['interest_rate_monthly'], $rules['interest_method'], $purpose]);
            $id = (int) $db->lastInsertId();
            $db->prepare('UPDATE loans SET loan_no = ? WHERE id = ?')->execute(['L' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
            $insert = $db->prepare('INSERT INTO loan_guarantors (loan_id, guarantor_id, amount, requested_amount) VALUES (?, ?, ?, ?)');
            foreach ($guarantors as $g) {
                $insert->execute([$id, $g['user_id'], Money::toDecimal($g['amount']), Money::toDecimal($g['amount'])]);
            }
            Loans::advance($db, $id); // straight to approval when the SACCO needs no guarantors
            return $id;
        });
        Audit::log('loan.applied', 'loan', $loanId, ['amount' => Money::toDecimal($amount), 'months' => $months]);
        $borrower = Auth::user()['full_name'];
        $loanNo = 'L' . str_pad((string) $loanId, 5, '0', STR_PAD_LEFT);
        Notify::member($me, 'loan_applied', 'We received your loan application',
            "Your application $loanNo for " . Notify::money(Money::toDecimal($amount)) . " over $months months has been received. "
                . ($guarantors ? 'Your guarantors have been asked; once enough agree, the office will assess it.' : 'The office will assess it.')
                . ' You will get a message at each step.', '/loans/' . $loanId);
        foreach ($guarantors as $g) {
            Notify::member($g['user_id'], 'guarantee_request', "$borrower asks you to guarantee a loan",
                "$borrower has applied for a loan of " . Notify::money(Money::toDecimal($amount)) . " and asks you to guarantee " . Notify::money(Money::toDecimal($g['amount'])) . '. Open it to agree or decline.', '/loans#guarantee-requests');
        }

        Response::ok(['loan' => $this->detail($loanId)], 201);
    }

    /** GET /api/me/loans */
    public function mine(Request $request): never
    {
        $stmt = Database::tenant()->prepare('SELECT id FROM loans WHERE user_id = ? ORDER BY id DESC');
        $stmt->execute([Auth::id()]);
        Response::ok(['loans' => array_map(fn ($id) => $this->summary((int) $id), $stmt->fetchAll(\PDO::FETCH_COLUMN))]);
    }

    /** GET /api/loans?status=&q= (admin) */
    public function index(Request $request): never
    {
        $db = Database::tenant();
        $where = [];
        $args = [];
        $status = $request->string('status');
        if ($status !== '') {
            $where[] = 'l.status = ?';
            $args[] = $status;
        }
        $q = $request->string('q');
        if ($q !== '') {
            $where[] = '(u.full_name LIKE ? OR u.account_no LIKE ? OR l.loan_no LIKE ?)';
            array_push($args, "%$q%", "%$q%", "%$q%");
        }
        $sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        // A quick search (Ctrl + K) asks for a few only
        $limit = max(1, min(200, (int) ($request->string('limit') ?: 200)));
        $stmt = $db->prepare("SELECT l.id FROM loans l JOIN users u ON u.id = l.user_id $sqlWhere ORDER BY l.id DESC LIMIT $limit");
        $stmt->execute($args);

        $counts = $db->query('SELECT status, COUNT(*) FROM loans GROUP BY status')->fetchAll(\PDO::FETCH_KEY_PAIR);

        Response::ok([
            'loans' => array_map(fn ($id) => $this->summary((int) $id), $stmt->fetchAll(\PDO::FETCH_COLUMN)),
            'counts' => array_map('intval', $counts),
        ]);
    }

    /** GET /api/loans/{id} - the borrower and admins see everything; a guarantor sees the outline */
    public function show(Request $request): never
    {
        $loan = $this->find((int) $request->param('id'));
        $user = Auth::user();
        $isOwner = (int) $loan['user_id'] === (int) $user['id'];
        $isAdmin = Roles::allows($user['role'], [Roles::ADMIN]);
        if (!$isOwner && !$isAdmin) {
            $stmt = Database::tenant()->prepare('SELECT 1 FROM loan_guarantors WHERE loan_id = ? AND guarantor_id = ?');
            $stmt->execute([$loan['id'], $user['id']]);
            if (!$stmt->fetchColumn()) {
                Response::error('Loan not found.', 404);
            }
            Response::ok(['loan' => $this->summary((int) $loan['id'])]);
        }
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /** POST /api/loans/{id}/guarantors { user_id, amount } - the borrower asks another member */
    public function addGuarantor(Request $request): never
    {
        $loan = $this->find((int) $request->param('id'));
        if ((int) $loan['user_id'] !== Auth::id()) {
            Response::error('Only the borrower can add guarantors.', 403);
        }
        if ($loan['status'] !== 'pending_guarantors') {
            Response::error('This loan doesn\'t need more guarantors.', 422);
        }
        $errors = [];
        $list = $this->guarantors([['user_id' => $request->input('user_id'), 'amount' => $request->input('amount')]], (int) $loan['user_id'], $errors);
        if ($errors) {
            Response::error(reset($errors), 422, $errors);
        }
        $g = $list[0];

        $db = Database::tenant();
        $existing = $db->prepare('SELECT id, status FROM loan_guarantors WHERE loan_id = ? AND guarantor_id = ?');
        $existing->execute([$loan['id'], $g['user_id']]);
        $existing = $existing->fetch();
        if ($existing && $existing['status'] !== 'declined') {
            Response::error('That member is already a guarantor on this loan.', 422);
        }
        if ($existing) {
            // They declined before; asking again (maybe for a different amount) is a fresh request
            $db->prepare("UPDATE loan_guarantors SET status = 'pending', amount = ?, requested_amount = ?, responded_at = NULL WHERE id = ?")
                ->execute([Money::toDecimal($g['amount']), Money::toDecimal($g['amount']), $existing['id']]);
        } else {
            $db->prepare('INSERT INTO loan_guarantors (loan_id, guarantor_id, amount, requested_amount) VALUES (?, ?, ?, ?)')
                ->execute([$loan['id'], $g['user_id'], Money::toDecimal($g['amount']), Money::toDecimal($g['amount'])]);
        }
        Audit::log('loan.guarantor_added', 'loan', (int) $loan['id'], ['guarantor' => $g['user_id'], 'amount' => Money::toDecimal($g['amount'])]);
        Notify::member($g['user_id'], 'guarantee_request', Auth::user()['full_name'] . ' asks you to guarantee a loan',
            Auth::user()['full_name'] . ' asks you to guarantee ' . Notify::money(Money::toDecimal($g['amount'])) . ' of a ' . Notify::money($loan['amount']) . ' loan. Open it to agree or decline.', '/loans#guarantee-requests');

        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /** POST /api/loans/{id}/cancel - the borrower (or an admin) withdraws it before disbursement */
    public function cancel(Request $request): never
    {
        $loan = $this->find((int) $request->param('id'));
        $user = Auth::user();
        $isOwner = (int) $loan['user_id'] === (int) $user['id'];
        if (!$isOwner && !Roles::allows($user['role'], [Roles::ADMIN])) {
            Response::error('Loan not found.', 404);
        }
        if (!$isOwner && !Roles::can($user, 'loans')) {
            Response::error('Only the super admin can do this.', 403);
        }
        if (!in_array($loan['status'], ['pending_guarantors', 'pending_approval', 'approved'], true)) {
            Response::error('Only a loan that hasn\'t been paid out can be cancelled.', 422);
        }
        $this->close((int) $loan['id'], 'cancelled', null);
        Audit::log('loan.cancelled', 'loan', (int) $loan['id']);
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /**
     * POST /api/loans/{id}/approve { note?, message? } (admin) - approves, and sends the member the
     * message (usually: come and pick up your cheque)
     */
    public function approve(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        if ($loan['status'] !== 'pending_approval') {
            Response::error('Only a loan whose guarantors have all agreed can be approved.', 422);
        }
        if ($why = Loans::cannotDecide(Database::tenant(), $loan, Auth::user())) {
            Response::error($why, 403);
        }
        // The processing fee leaves the borrower's savings on approval (when the SACCO takes fees
        // from savings); off the cheque otherwise, at payout
        $fee = Loans::feeFromSavings()
            ? Loans::processingFee(Loans::productRules(Database::tenant(), $loan['product_id'] ? (int) $loan['product_id'] : null), Money::fromDecimal($loan['amount']))
            : 0;
        $today = date('Y-m-d');
        if ($fee > 0) {
            Periods::check($today);
        }
        $note = mb_substr($request->string('note'), 0, 255) ?: null;
        Database::transaction(function (\PDO $db) use ($loan, $fee, $today, $note) {
            $now = $db->prepare('SELECT status FROM loans WHERE id = ? FOR UPDATE');
            $now->execute([$loan['id']]);
            if ($now->fetchColumn() !== 'pending_approval') {
                throw new LedgerException('This loan has already been decided.');
            }
            $tx = null;
            if ($fee > 0) {
                if (Ledger::balance($db, (int) $loan['user_id'], 'savings') < $fee) {
                    throw new LedgerException('The borrower\'s savings can\'t cover the ' . number_format($fee / 100) . ' processing fee.');
                }
                $tx = Ledger::post($db, (int) $loan['user_id'], 'savings', 'loan_fee', -$fee, [
                    'value_date' => $today, 'reference' => $loan['loan_no'], 'narration' => "Processing fee for loan {$loan['loan_no']}",
                ]);
            }
            $db->prepare("UPDATE loans SET status = 'approved', decided_by = ?, decided_at = NOW(), decision_note = ?, processing_fee = ?, fee_from_savings = ?, fee_charged_on = ?, fee_transaction_id = ? WHERE id = ?")
                ->execute([Auth::id(), $note, Money::toDecimal($fee), $fee > 0 ? 1 : 0, $fee > 0 ? $today : null, $tx['id'] ?? null, $loan['id']]);
        });
        Audit::log('loan.approved', 'loan', (int) $loan['id'], $fee > 0 ? ['fee' => Money::toDecimal($fee)] : []);
        $message = mb_substr($request->string('message'), 0, 2000)
            ?: 'Your loan ' . $loan['loan_no'] . ' of ' . Notify::money($loan['amount']) . ' has been approved. Please pick up your cheque from the SACCO office.';
        if ($fee > 0) {
            $message .= ' The ' . Notify::cents($fee) . ' processing fee has been taken from your savings.';
        }
        Notify::member((int) $loan['user_id'], 'loan_approved', 'Your loan is approved', $message, '/loans/' . $loan['id']);
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /** POST /api/loans/{id}/reject { note } (admin) */
    public function reject(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        if (!in_array($loan['status'], ['pending_guarantors', 'pending_approval', 'approved'], true)) {
            Response::error('This loan can no longer be rejected.', 422);
        }
        if ($why = Loans::cannotDecide(Database::tenant(), $loan, Auth::user())) {
            Response::error($why, 403);
        }
        $note = mb_substr($request->string('note'), 0, 255);
        if ($note === '') {
            Response::error('Give the reason - the member will see it.', 422, ['note' => 'Required']);
        }
        $this->close((int) $loan['id'], 'rejected', $note);
        Audit::log('loan.rejected', 'loan', (int) $loan['id'], ['note' => $note]);
        Notify::member((int) $loan['user_id'], 'loan_rejected', 'Your loan application was not approved',
            'Your application ' . $loan['loan_no'] . ' for ' . Notify::money($loan['amount']) . " was not approved: $note"
            . ($this->refunded ? '. The ' . Notify::cents($this->refunded) . ' processing fee has been put back into your savings.' : ''), '/loans/' . $loan['id']);
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /**
     * POST /api/loans/{id}/more-guarantors { count, note } (admin) - one guarantor was enough to apply;
     * the office wants more. The loan goes back to the borrower, who asks more members on it; once
     * that many have agreed (and the loan is still covered) it comes back for approval by itself.
     */
    public function moreGuarantors(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        if (!in_array($loan['status'], ['pending_guarantors', 'pending_approval'], true)) {
            Response::error('Only an application waiting for guarantors or approval can be sent back for more guarantors.', 422);
        }
        if ($why = Loans::cannotDecide(Database::tenant(), $loan, Auth::user())) {
            Response::error($why, 403);
        }
        $db = Database::tenant();
        $rules = Loans::productRules($db, $loan['product_id'] ? (int) $loan['product_id'] : null);
        if (Loans::coverNeeded(Money::fromDecimal($loan['amount']), Money::fromDecimal((string) $loan['self_cover']), $rules) === 0) {
            Response::error('This loan is within the savings of the borrower, so it needs no guarantors.', 422);
        }
        $have = $db->prepare("SELECT COUNT(*) FROM loan_guarantors WHERE loan_id = ? AND status = 'accepted'");
        $have->execute([$loan['id']]);
        $have = (int) $have->fetchColumn();
        $count = (int) $request->input('count');
        if ($count <= $have || $count > 10) {
            Response::error("Ask for more than the $have who have agreed (at most 10).", 422, ['count' => 'Too few']);
        }
        $note = mb_substr($request->string('note'), 0, 255);
        $db->prepare("UPDATE loans SET guarantors_required = ?, guarantors_note = ?, status = 'pending_guarantors' WHERE id = ?")
            ->execute([$count, $note !== '' ? $note : null, $loan['id']]);
        Audit::log('loan.more_guarantors', 'loan', (int) $loan['id'], ['count' => $count, 'had' => $have, 'note' => $note]);
        $more = $count - $have;
        Notify::member((int) $loan['user_id'], 'guarantors_more', 'The office asks for more guarantors',
            "For your loan {$loan['loan_no']} the SACCO office asks for $count guarantors in all: please ask $more more " . ($more === 1 ? 'member' : 'members')
            . ' on your loan, then it goes back to the office by itself once they agree.' . ($note !== '' ? " The office says: $note" : ''), '/loans/' . $loan['id']);
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /** POST /api/loans/{id}/disburse { disbursed_on, reference } (admin) - the cheque was issued; the schedule starts */
    public function disburse(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        if ($loan['status'] !== 'approved') {
            Response::error('Only an approved loan can be paid out.', 422);
        }
        Approvals::sameApprover(Money::fromDecimal($loan['amount']), $loan['decided_by'] ? (int) $loan['decided_by'] : null, 'pays out a loan');
        $date = $this->date($request->string('disbursed_on') ?: date('Y-m-d'), 'disbursed_on');
        $reference = mb_substr($request->string('reference'), 0, 80);
        if ($reference === '') {
            Response::error('Enter the cheque number or payment reference.', 422, ['reference' => 'Required']);
        }

        // The product's processing fee: from the borrower's savings (the cheque is the full loan), or
        // off the cheque, as the SACCO's rule says; the loan itself is the full amount either way
        $fromSavings = Loans::feeFromSavings();
        $charged = !empty($loan['fee_charged_on']);
        $fee = $charged
            ? Money::fromDecimal((string) $loan['processing_fee'])
            : Loans::processingFee(Loans::productRules(Database::tenant(), $loan['product_id'] ? (int) $loan['product_id'] : null), Money::fromDecimal($loan['amount']));
        if ($charged) {
            $fromSavings = (bool) $loan['fee_from_savings'];
        }
        Periods::check($date);
        $moneyAccount = Periods::moneyAccount($request);
        $cleared = Database::transaction(function (\PDO $db) use ($loan, $date, $reference, $fee, $moneyAccount, $fromSavings, $charged) {
            // Checked again under a lock: two clicks (or two staff) at the same moment pay it out once
            $now = $db->prepare('SELECT status FROM loans WHERE id = ? FOR UPDATE');
            $now->execute([$loan['id']]);
            if ($now->fetchColumn() !== 'approved') {
                throw new LedgerException('This loan has already been paid out.');
            }
            $cleared = 0;
            if ($loan['replaces_loan_id']) {
                $old = $db->prepare("SELECT * FROM loans WHERE id = ? AND status = 'active' FOR UPDATE");
                $old->execute([$loan['replaces_loan_id']]);
                if ($old = $old->fetch()) {
                    $quote = Loans::settlementQuote($db, (int) $old['id']);
                    $cleared = $quote['amount'];
                    if ($cleared + ($fromSavings ? 0 : $fee) > Money::fromDecimal($loan['amount'])) {
                        throw new LedgerException('The new loan no longer covers what is owed on ' . $old['loan_no'] . ' (' . number_format($cleared / 100) . ') and the fee.');
                    }
                    Loans::waiveFutureInterest($db, (int) $old['id'], $quote['keep']);
                    $db->prepare('INSERT INTO loan_payments (loan_id, amount, paid_on, reference, narration, money_account_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
                        ->execute([$old['id'], Money::toDecimal($cleared), $date, $loan['loan_no'], "Cleared by top-up loan {$loan['loan_no']}", $moneyAccount, Auth::id()]);
                    Loans::applyPayments($db, (int) $old['id']);
                    $db->prepare('UPDATE loans SET settled_early_on = ? WHERE id = ?')->execute([$date, $old['id']]);
                }
            }
            if ($fromSavings && $fee > 0 && !$charged) {
                if (Ledger::balance($db, (int) $loan['user_id'], 'savings') < $fee) {
                    throw new LedgerException('The borrower\'s savings can\'t cover the ' . number_format($fee / 100) . ' processing fee.');
                }
                Ledger::post($db, (int) $loan['user_id'], 'savings', 'loan_fee', -$fee, [
                    'value_date' => $date, 'reference' => $loan['loan_no'], 'narration' => "Processing fee for loan {$loan['loan_no']}",
                ]);
            }
            $db->prepare("UPDATE loans SET status = 'active', disbursed_by = ?, disbursed_on = ?, disbursement_ref = ?, money_account_id = ?, processing_fee = ?, fee_from_savings = ?, fee_charged_on = COALESCE(fee_charged_on, IF(? > 0, ?, NULL)), settled_amount = ? WHERE id = ? AND status = 'approved'")
                ->execute([Auth::id(), $date, $reference, $moneyAccount, Money::toDecimal($fee), $fromSavings ? 1 : 0, $fee, $date, Money::toDecimal($cleared), $loan['id']]);
            Loans::createSchedule($db, $loan, $date);
            return $cleared;
        });
        Audit::log('loan.disbursed', 'loan', (int) $loan['id'], ['on' => $date, 'reference' => $reference, 'fee' => Money::toDecimal($fee), 'fee_from_savings' => $fromSavings]);
        $offCheque = ($fromSavings ? 0 : $fee) + $cleared;
        // The heart of the loan form, in the message (and its email copy) itself
        $plan = self::formData(Database::tenant(), (int) $loan['id'])['plan'];
        $repay = array_sum(array_map(fn ($r) => Money::fromDecimal($r['total']), $plan));
        $terms = $plan
            ? ' Repay ' . Notify::money($plan[0]['total']) . ' a month for ' . count($plan) . ' months, from ' . date('j M Y', strtotime($plan[0]['due_date']))
                . ' to ' . date('j M Y', strtotime(end($plan)['due_date'])) . ' (' . Notify::cents($repay) . ' in all).'
            : '';
        Notify::member((int) $loan['user_id'], 'loan_disbursed', 'Your loan has been paid out: your loan form is ready',
            'Cheque ' . $reference . ' for ' . Notify::money(Money::toDecimal(Money::fromDecimal($loan['amount']) - $offCheque)) . ' has been issued for loan ' . $loan['loan_no']
            . ($fromSavings && $fee && !$charged ? '. The ' . Notify::cents($fee) . ' processing fee was taken from your savings' : '')
            . ($cleared ? '. It first cleared the ' . Notify::cents($cleared) . ' still owed on your earlier loan' : '')
            . '.' . $terms . ' Your loan form, approved by the SACCO, with the loan, its terms and the date and amount of every payment, is ready on your loan page to download and keep.', '/loans/' . $loan['id'] . '?form=1');
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /**
     * POST /api/loans/existing (admin) - a loan from the old records, already paid out before this
     * system: { user_id, product_id, amount, months, interest_rate_monthly?, disbursed_on,
     * reference?, purpose?, repaid_so_far? }. It becomes an active loan with its schedule from the
     * real payout date; what was already repaid is recorded as one repayment, so late
     * instalments show as late. No guarantor workflow - the old paperwork covers that.
     */
    public function recordExisting(Request $request): never
    {
        $userId = (int) $request->input('user_id');
        if (Auth::isMe($userId)) {
            Response::error('You can\'t record a loan on your own account. Ask another admin.', 403);
        }
        $db = Database::tenant();
        $u = $db->prepare("SELECT id, full_name FROM users WHERE id = ? AND role = 'member'");
        $u->execute([$userId]);
        $u->fetch() ?: Response::error('Choose the member.', 422, ['user_id' => 'Required']);

        $productId = (int) $request->input('product_id');
        $rules = Loans::productRules($db, $productId ?: null);
        if (!$rules['product_id']) {
            Response::error('Choose the type of loan.', 422, ['product_id' => 'Required']);
        }
        $amount = Money::parse($request->input('amount'));
        if ($amount === null || $amount <= 0 || $amount > Loans::MAX_CENTS) {
            Response::error('Enter the amount that was lent.', 422, ['amount' => 'Required']);
        }
        $months = (int) $request->input('months');
        if ($months < 1 || $months > 120) {
            Response::error('Enter the number of months (1 to 120).', 422, ['months' => 'Invalid']);
        }
        $rateInput = $request->string('interest_rate_monthly');
        $rate = $rateInput !== '' ? Money::parse($rateInput) : Money::parse($rules['interest_rate_monthly']);
        if ($rate === null || $rate < 0 || $rate > 10_00) {
            Response::error('Interest between 0% and 10% a month.', 422, ['interest_rate_monthly' => 'Invalid']);
        }
        $disbursedOn = $this->date($request->string('disbursed_on'), 'disbursed_on');
        Periods::check($disbursedOn);
        $repaid = Money::parse($request->input('repaid_so_far', '0') ?: '0');
        if ($repaid === null || $repaid < 0) {
            Response::error('Enter how much has been repaid (0 if nothing).', 422, ['repaid_so_far' => 'Invalid']);
        }

        $loanId = Database::transaction(function (\PDO $db) use ($userId, $rules, $amount, $months, $rate, $disbursedOn, $repaid, $request) {
            $db->prepare(
                "INSERT INTO loans (user_id, product_id, source, amount, months, interest_rate_monthly, interest_method, purpose, status, decided_by, decided_at, decision_note, disbursed_by, disbursed_on, disbursement_ref)
                 VALUES (?, ?, 'old_records', ?, ?, ?, 'reducing_balance', ?, 'active', ?, NOW(), 'Brought in from the old records', ?, ?, ?)"
            )->execute([
                $userId, $rules['product_id'], Money::toDecimal($amount), $months, Money::toDecimal($rate),
                mb_substr($request->string('purpose'), 0, 255) ?: 'From the old records', Auth::id(), Auth::id(), $disbursedOn,
                mb_substr($request->string('reference'), 0, 80) ?: null,
            ]);
            $id = (int) $db->lastInsertId();
            $db->prepare('UPDATE loans SET loan_no = ? WHERE id = ?')->execute(['L' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $id]);
            $loan = $db->query("SELECT * FROM loans WHERE id = $id")->fetch();
            Loans::createSchedule($db, $loan, $disbursedOn);
            if ($repaid > 0) {
                $left = Loans::position($db, $id)['total_left'];
                if ($repaid > $left) {
                    throw new LedgerException('That is more than the whole loan with its interest (' . number_format($left / 100) . '). If it is fully repaid, there is no need to record it.');
                }
                // Dated at the payout: it stands for repayments made before this system, so it must
                // not clear penalties charged later, and its interest belongs to those earlier months
                $db->prepare("INSERT INTO loan_payments (loan_id, amount, paid_on, reference, narration, created_by) VALUES (?, ?, ?, 'Old records', ?, ?)")
                    ->execute([$id, Money::toDecimal($repaid), $disbursedOn, 'Total repaid before this system, as at ' . date('j M Y'), Auth::id()]);
            }
            Loans::applyPayments($db, $id);
            return $id;
        });
        Audit::log('loan.brought_in', 'loan', $loanId, ['member' => $userId, 'amount' => Money::toDecimal($amount), 'repaid' => Money::toDecimal($repaid)]);
        $this->tellAboutLoan(['id' => $loanId, 'user_id' => $userId], 'loan_disbursed', 'Your loan is now in the app',
            'Your loan of ' . Notify::cents($amount) . " from the SACCO's earlier records has been added, with " . Notify::cents($repaid) . ' already repaid.');
        Response::ok(['loan' => $this->detail($loanId)], 201);
    }

    /**
     * POST /api/loans/{id}/settle { reference? } (admin) - the member pays the loan off today: the
     * principal, unpaid charges, and interest only for instalments already due and the month now
     * running. Later months' interest is taken off the schedule, then the payment closes the loan.
     */
    public function settle(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        if ($loan['status'] !== 'active') {
            Response::error('Only an active loan can be paid off.', 422);
        }
        $reference = mb_substr($request->string('reference'), 0, 80) ?: null;
        $moneyAccount = Periods::moneyAccount($request);
        $result = Database::transaction(function (\PDO $db) use ($loan, $reference, $moneyAccount) {
            $db->prepare('SELECT id FROM loans WHERE id = ? FOR UPDATE')->execute([$loan['id']]);
            $quote = Loans::settlementQuote($db, (int) $loan['id']);
            $waived = Loans::waiveFutureInterest($db, (int) $loan['id'], $quote['keep']);
            $db->prepare('INSERT INTO loan_payments (loan_id, amount, paid_on, reference, narration, money_account_id, created_by) VALUES (?, ?, CURDATE(), ?, ?, ?, ?)')
                ->execute([$loan['id'], Money::toDecimal($quote['amount']), $reference, 'Paid off early', $moneyAccount, Auth::id()]);
            Loans::applyPayments($db, (int) $loan['id']);
            $db->prepare('UPDATE loans SET settled_early_on = CURDATE() WHERE id = ?')->execute([$loan['id']]);
            return ['paid' => $quote['amount'], 'waived' => $waived];
        });
        Audit::log('loan.settled_early', 'loan', (int) $loan['id'], ['amount' => Money::toDecimal($result['paid']), 'interest_waived' => Money::toDecimal($result['waived'])]);
        $this->tellAboutLoan($loan, 'loan_repayment', "Loan {$loan['loan_no']} is paid off",
            'You paid off the loan early with ' . Notify::cents($result['paid']) . ($result['waived'] > 0 ? ', and ' . Notify::cents($result['waived']) . ' of interest for later months was taken off.' : '.'));
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /**
     * POST /api/loans/penalties/run (admin) - charges every active loan with late instalments the
     * penalty % of what is late. At most once per loan per calendar month, so running it twice is safe.
     */
    public function runPenalties(Request $request): never
    {
        $percent = Money::parse(Loans::penaltyPercent());
        if (!$percent) {
            Response::error('The late-payment penalty is set to 0%. Set it on the Rules page first.', 422);
        }
        $result = Database::transaction(function (\PDO $db) use ($percent) {
            $loans = $db->query("SELECT l.id, l.loan_no, l.user_id, u.full_name FROM loans l JOIN users u ON u.id = l.user_id WHERE l.status = 'active'")->fetchAll();
            $already = $db->prepare("SELECT 1 FROM loan_charges WHERE loan_id = ? AND type = 'penalty' AND waived_at IS NULL AND DATE_FORMAT(charged_on, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')");
            $insert = $db->prepare("INSERT INTO loan_charges (loan_id, type, amount, charged_on, note, created_by) VALUES (?, 'penalty', ?, CURDATE(), ?, ?)");
            $charged = [];
            foreach ($loans as $l) {
                $late = Loans::position($db, (int) $l['id'])['overdue_instalments'];
                if ($late <= 0) {
                    continue;
                }
                $already->execute([$l['id']]);
                if ($already->fetchColumn()) {
                    continue;
                }
                $penalty = (int) (ceil($late * ($percent / 10000) / LoanMath::UNIT) * LoanMath::UNIT);
                if ($penalty <= 0) {
                    continue;
                }
                $insert->execute([$l['id'], Money::toDecimal($penalty), Loans::penaltyPercent() . '% of ' . number_format($late / 100) . ' late', Auth::id()]);
                Loans::applyPayments($db, (int) $l['id']);
                $charged[] = ['loan_no' => $l['loan_no'], 'borrower' => $l['full_name'], 'penalty' => Money::toDecimal($penalty), 'id' => (int) $l['id'], 'user_id' => (int) $l['user_id'], 'late' => $late];
            }
            return $charged;
        });
        Audit::log('loan.penalties_charged', null, null, ['count' => count($result)]);
        foreach ($result as $c) {
            $this->tellAboutLoan(['id' => $c['id'], 'user_id' => $c['user_id']], 'loan_penalty', 'Late-payment charge of ' . Notify::money($c['penalty']),
                Notify::cents($c['late']) . " of loan {$c['loan_no']} is late, so a " . Loans::penaltyPercent() . '% charge of ' . Notify::money($c['penalty']) . ' was added.');
        }
        Response::ok(['charged' => $result]);
    }

    /** POST /api/loan-charges/{id}/waive { reason } (admin) */
    public function waiveCharge(Request $request): never
    {
        $db = Database::tenant();
        $stmt = $db->prepare('SELECT * FROM loan_charges WHERE id = ?');
        $stmt->execute([(int) $request->param('id')]);
        $charge = $stmt->fetch() ?: Response::error('Charge not found.', 404);
        $loan = $this->findForAdmin((int) $charge['loan_id']);
        if ($charge['waived_at']) {
            Response::error('This charge has already been waived.', 422);
        }
        $reason = mb_substr($request->string('reason'), 0, 200);
        if ($reason === '') {
            Response::error('Say why this charge is being waived.', 422, ['reason' => 'Required']);
        }
        Database::transaction(function (\PDO $db) use ($charge, $loan, $reason) {
            $db->prepare('UPDATE loan_charges SET waived_at = NOW(), waived_by = ?, note = CONCAT(IFNULL(note, \'\'), ?) WHERE id = ?')
                ->execute([Auth::id(), " · Waived: $reason", $charge['id']]);
            Loans::applyPayments($db, (int) $loan['id']);
        });
        Audit::log('loan.charge_waived', 'loan', (int) $loan['id'], ['charge' => (int) $charge['id'], 'reason' => $reason]);
        $this->tellAboutLoan($loan, 'loan_repayment', 'A charge on your loan was waived',
            'The ' . Notify::money($charge['amount']) . " charge on loan {$loan['loan_no']} was taken off: $reason.");
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /** POST /api/loans/{id}/payments { amount, paid_on, reference?, narration? } (admin) */
    public function recordPayment(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        if ($loan['status'] !== 'active') {
            Response::error('Repayments can only be recorded on an active loan.', 422);
        }
        $cents = Money::parse($request->input('amount'));
        if ($cents === null || $cents <= 0) {
            Response::error('Enter an amount greater than zero.', 422, ['amount' => 'Required']);
        }
        $paidOn = $this->date($request->string('paid_on') ?: date('Y-m-d'), 'paid_on');
        if ($paidOn < $loan['disbursed_on']) {
            Response::error('A repayment can\'t be dated before the loan was paid out.', 422, ['paid_on' => 'Too early']);
        }

        $receipt = Database::transaction(fn (\PDO $db) => $this->postPayment(
            $db, $loan, $cents, $paidOn,
            mb_substr($request->string('reference'), 0, 80) ?: null,
            mb_substr($request->string('narration'), 0, 255) ?: null,
            Periods::moneyAccount($request)
        ));
        Audit::log('loan.payment_recorded', 'loan_payment', $receipt['payment_id'], ['loan' => (int) $loan['id'], 'amount' => Money::toDecimal($cents)]);
        $this->tellAboutLoan($loan, 'loan_repayment', 'Loan repayment of ' . Notify::cents($cents) . ' received',
            'We received ' . Notify::cents($cents) . " for loan {$loan['loan_no']} on " . date('j M Y', strtotime($paidOn)) . '.');
        Response::ok(['loan' => $this->detail((int) $loan['id']), 'receipt' => $receipt], 201);
    }

    /**
     * POST /api/members/{id}/payment (money) - one sum a member paid in (cash, or a bank deposit
     * the office confirmed) split into savings, shares and a loan repayment (principal and
     * interest), all recorded together or not at all. The parts must add up to the sum received:
     * { total, savings?, shares?, loan_id?, loan_principal?, loan_interest?, value_date, reference?,
     *   narration?, money_account_id? }
     */
    public function recordSplit(Request $request): never
    {
        $db = Database::tenant();
        $stmt = $db->prepare('SELECT * FROM users WHERE id = ?');
        $stmt->execute([(int) $request->param('id')]);
        $user = $stmt->fetch() ?: Response::error('Member not found.', 404);
        if ($user['role'] !== 'member') {
            Response::error('This is an office account; record it on the person\'s member account.', 422);
        }
        if (Auth::isMe((int) $user['id'])) {
            Response::error('You can\'t record money on your own account. Ask another admin.', 403);
        }
        $part = function (string $key) use ($request): int {
            $raw = $request->input($key);
            if ($raw === null || $raw === '') {
                return 0;
            }
            $cents = Money::parse($raw);
            if ($cents === null || $cents < 0) {
                Response::error('Enter a valid amount.', 422, [$key => 'Invalid']);
            }
            return $cents;
        };
        $total = $part('total');
        $savings = $part('savings');
        $shares = $part('shares');
        $principal = $part('loan_principal');
        $interest = $part('loan_interest');
        $toLoan = $principal + $interest;
        $sum = $savings + $shares + $toLoan;
        if ($sum <= 0) {
            Response::error('Put an amount against at least one of savings, shares or the loan.', 422);
        }
        if ($total <= 0) {
            Response::error('Enter the amount received (the total on the slip or in cash).', 422, ['total' => 'Required']);
        }
        if ($sum !== $total) {
            Response::error('The parts add up to ' . number_format($sum / 100) . ' but the amount received is ' . number_format($total / 100)
                . '. Make them match before saving.', 422, ['total' => 'Does not match']);
        }
        $valueDate = $this->date($request->string('value_date') ?: date('Y-m-d'), 'value_date');
        $loan = null;
        if ($toLoan > 0) {
            if (!Roles::can(Auth::user(), 'loans')) {
                Response::error('You can\'t record loan repayments. Ask someone who handles loans.', 403);
            }
            $l = $db->prepare("SELECT * FROM loans WHERE id = ? AND user_id = ? AND status = 'active'");
            $l->execute([(int) $request->input('loan_id'), $user['id']]);
            $loan = $l->fetch() ?: Response::error('Choose which of the member\'s running loans this repayment is for.', 422, ['loan_id' => 'Required']);
            if ($valueDate < $loan['disbursed_on']) {
                Response::error('A repayment can\'t be dated before the loan was paid out.', 422, ['value_date' => 'Too early']);
            }
        }
        $reference = mb_substr($request->string('reference'), 0, 80) ?: null;
        $narration = mb_substr($request->string('narration'), 0, 255) ?: null;
        $parts = array_filter([
            $savings ? 'savings ' . Notify::cents($savings) : null,
            $shares ? 'shares ' . Notify::cents($shares) : null,
            $toLoan ? "loan {$loan['loan_no']} " . Notify::cents($toLoan) : null,
        ]);
        Approvals::gate($request, [self::class, 'recordSplit'], 'entry', 'money', $total,
            'Payment of ' . Notify::cents($total) . " from {$user['full_name']}: " . implode(', ', $parts), (int) $user['id']);
        $moneyAccount = Periods::moneyAccount($request);
        Periods::check($valueDate);

        try {
            $result = Database::transaction(function (\PDO $db) use ($user, $savings, $shares, $principal, $interest, $toLoan, $loan, $valueDate, $reference, $narration, $moneyAccount) {
                $meta = ['value_date' => $valueDate, 'money_account_id' => $moneyAccount, 'reference' => $reference, 'narration' => $narration];
                $out = ['transactions' => [], 'loan_receipt' => null];
                foreach (['savings' => $savings, 'shares' => $shares] as $account => $cents) {
                    if ($cents > 0) {
                        $out['transactions'][$account] = (int) Ledger::post($db, (int) $user['id'], $account, 'deposit', $cents, $meta)['id'];
                    }
                }
                if ($toLoan > 0) {
                    // One repayment: the loan takes penalties, then interest, then principal, whatever the split typed
                    $note = trim(($narration ? "$narration. " : '') . ($interest > 0 ? 'Principal ' . number_format($principal / 100) . ' + interest ' . number_format($interest / 100) : ''));
                    $out['loan_receipt'] = $this->postPayment($db, $loan, $toLoan, $valueDate, $reference, $note !== '' ? $note : null, $moneyAccount);
                }
                return $out;
            });
        } catch (LedgerException $e) {
            Response::error($e->getMessage(), 422);
        }
        Audit::log('payment.split_recorded', 'user', (int) $user['id'], [
            'total' => Money::toDecimal($savings + $shares + $toLoan), 'savings' => Money::toDecimal($savings), 'shares' => Money::toDecimal($shares),
            'loan' => $loan['loan_no'] ?? null, 'loan_principal' => Money::toDecimal($principal), 'loan_interest' => Money::toDecimal($interest), 'reference' => $reference,
        ]);
        $balances = Ledger::balances((int) $user['id']);
        $lines = [];
        if ($savings) {
            $lines[] = Notify::cents($savings) . ' to savings (now ' . Notify::money($balances['savings']) . ')';
        }
        if ($shares) {
            $lines[] = Notify::cents($shares) . ' to shares (now ' . Notify::money($balances['shares']) . ')';
        }
        if ($toLoan) {
            $lines[] = Notify::cents($toLoan) . " to loan {$loan['loan_no']} (still to pay " . Notify::money($result['loan_receipt']['owed_after']) . ')';
        }
        Notify::member((int) $user['id'], 'money_in', 'We received ' . Notify::cents($savings + $shares + $toLoan),
            'Dated ' . date('j M Y', strtotime($valueDate)) . ': ' . implode('; ', $lines) . '.', '/statement');
        Response::ok(['balances' => $balances] + $result, 201);
    }

    /**
     * GET /api/loans/{id}/payment-preview?amount=&paid_on= (admin) - what a repayment would do,
     * worked out exactly as recording it would, then undone: how it splits between penalties,
     * interest and principal, what is still owed after it, and the next amount due.
     */
    public function previewPayment(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        if ($loan['status'] !== 'active') {
            Response::error('Repayments can only be recorded on an active loan.', 422);
        }
        $cents = Money::parse($request->query('amount', ''));
        if ($cents === null || $cents <= 0) {
            Response::ok(['receipt' => null]);
        }
        $paidOn = $request->string('paid_on') ?: date('Y-m-d');
        if (!\DateTime::createFromFormat('!Y-m-d', $paidOn) || $paidOn < $loan['disbursed_on'] || $paidOn > date('Y-m-d')) {
            $paidOn = date('Y-m-d');
        }
        $db = Database::tenant();
        $db->beginTransaction();
        try {
            $receipt = $this->postPayment($db, $loan, $cents, $paidOn, null, null);
        } finally {
            $db->rollBack();
        }
        Response::ok(['receipt' => $receipt]);
    }

    /**
     * Records a repayment and applies it. Returns its receipt: the split, what is still owed and
     * what falls due next. Call inside a transaction.
     */
    private function postPayment(\PDO $db, array $loan, int $cents, string $paidOn, ?string $reference, ?string $narration, ?int $moneyAccount = null): array
    {
        Periods::assertOpen($paidOn);
        $db->prepare('SELECT id FROM loans WHERE id = ? FOR UPDATE')->execute([$loan['id']]);
        $before = Loans::position($db, (int) $loan['id']);
        if ($cents > $before['total_left']) {
            throw new LedgerException('That is more than the ' . number_format($before['total_left'] / 100) . ' still owed on this loan.');
        }
        $db->prepare('INSERT INTO loan_payments (loan_id, amount, paid_on, reference, narration, money_account_id, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$loan['id'], Money::toDecimal($cents), $paidOn, $reference, $narration, $moneyAccount, Auth::id()]);
        $paymentId = (int) $db->lastInsertId();
        Loans::applyPayments($db, (int) $loan['id']);
        $after = Loans::position($db, (int) $loan['id']);

        $split = $db->prepare('SELECT part, SUM(amount) FROM loan_payment_allocations WHERE payment_id = ? GROUP BY part');
        $split->execute([$paymentId]);
        $parts = array_map([Money::class, 'fromDecimal'], $split->fetchAll(\PDO::FETCH_KEY_PAIR));
        $status = $db->prepare('SELECT status FROM loans WHERE id = ?');
        $status->execute([$loan['id']]);

        return [
            'payment_id' => $paymentId,
            'amount' => Money::toDecimal($cents),
            'paid_on' => $paidOn,
            'penalties' => Money::toDecimal(($parts['penalty'] ?? 0) + ($parts['fee'] ?? 0)),
            'interest' => Money::toDecimal($parts['interest'] ?? 0),
            'principal' => Money::toDecimal($parts['principal'] ?? 0),
            'owed_before' => Money::toDecimal($before['total_left']),
            'owed_after' => Money::toDecimal($after['total_left']),
            'principal_after' => Money::toDecimal($after['principal_left']),
            'overdue_after' => Money::toDecimal($after['overdue']),
            'next_due_date' => $after['next_due_date'],
            'next_due_amount' => Money::toDecimal($after['next_due_amount']),
            'closed' => $status->fetchColumn() === 'closed',
        ];
    }

    /** POST /api/loan-payments/{id}/reverse { reason } (admin) */
    public function reversePayment(Request $request): never
    {
        $db = Database::tenant();
        $stmt = $db->prepare('SELECT p.*, (SELECT r.id FROM loan_payments r WHERE r.reversal_of = p.id) AS reversed_by FROM loan_payments p WHERE p.id = ?');
        $stmt->execute([(int) $request->param('id')]);
        $payment = $stmt->fetch() ?: Response::error('Repayment not found.', 404);
        $loan = $this->findForAdmin((int) $payment['loan_id']);
        if ($payment['reversal_of'] || $payment['reversed_by']) {
            Response::error('This repayment has already been reversed.', 422);
        }
        $reason = mb_substr($request->string('reason'), 0, 255);
        if ($reason === '') {
            Response::error('Say why this repayment is being reversed.', 422, ['reason' => 'Required']);
        }

        Database::transaction(function (\PDO $db) use ($payment, $loan, $reason) {
            $db->prepare('SELECT id FROM loans WHERE id = ? FOR UPDATE')->execute([$loan['id']]);
            $db->prepare('INSERT INTO loan_payments (loan_id, amount, paid_on, reference, narration, reversal_of, created_by) VALUES (?, ?, CURDATE(), ?, ?, ?, ?)')
                ->execute([$loan['id'], Money::toDecimal(-Money::fromDecimal($payment['amount'])), $payment['reference'], $reason, $payment['id'], Auth::id()]);
            Loans::applyPayments($db, (int) $loan['id']);
        });
        Audit::log('loan.payment_reversed', 'loan_payment', (int) $payment['id'], ['reason' => $reason]);
        $this->tellAboutLoan($loan, 'money_reversed', 'A loan repayment was reversed',
            'The repayment of ' . Notify::money($payment['amount']) . " on loan {$loan['loan_no']} dated " . date('j M Y', strtotime($payment['paid_on'])) . " was reversed: $reason.");
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /**
     * DELETE /api/loan-payments/{id} { reason } (super admin) - the repayment goes as if never
     * made (with its reversal, or the whole transfer that made it) and the loan is worked out
     * again. Nobody is told; the audit log keeps it.
     */
    public function destroyPayment(Request $request): never
    {
        $db = Database::tenant();
        $stmt = $db->prepare('SELECT * FROM loan_payments WHERE id = ?');
        $stmt->execute([(int) $request->param('id')]);
        $payment = $stmt->fetch() ?: Response::error('Repayment not found.', 404);
        $loan = $this->findForAdmin((int) $payment['loan_id']);
        if ($why = \Sacco\Support\Erase::paymentBlock($payment)) {
            Response::error($why, 422);
        }
        $reason = mb_substr($request->string('reason'), 0, 255);
        if ($reason === '') {
            Response::error('Say why it is being deleted: it is kept in the audit report.', 422, ['reason' => 'Required']);
        }
        Periods::check($payment['paid_on']);
        Approvals::gate($request, [self::class, 'destroyPayment'], 'deletion', 'loans', abs(Money::fromDecimal($payment['amount'])),
            'Delete a repayment of ' . Notify::money(ltrim($payment['amount'], '-')) . " on loan {$loan['loan_no']} (" . $this->borrowerName((int) $loan['user_id']) . "): $reason",
            (int) $loan['user_id']);
        try {
            $removed = Database::transaction(function (\PDO $db) use ($payment) {
                $erase = new \Sacco\Support\Erase($db);
                $erase->loanPayment((int) $payment['id']);
                $erase->finish();
                return $erase->removed;
            });
        } catch (LedgerException $e) {
            Response::error($e->getMessage(), 422);
        }
        Audit::log('loan.payment_deleted', 'loan_payment', (int) $payment['id'], [
            'loan' => $loan['loan_no'], 'amount' => $payment['amount'], 'paid_on' => $payment['paid_on'], 'reference' => $payment['reference'], 'reason' => $reason, 'removed' => $removed,
        ]);
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /**
     * DELETE /api/loans/{id} { reason } (super admin) - the whole loan goes as if never applied
     * for: schedule, repayments, charges, guarantors (their savings are free again), its fee, and
     * for a top-up the repayment that cleared the old loan, which opens again. Nobody is told.
     */
    public function destroy(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        $reason = mb_substr($request->string('reason'), 0, 255);
        if ($reason === '') {
            Response::error('Say why it is being deleted: it is kept in the audit report.', 422, ['reason' => 'Required']);
        }
        if ($loan['disbursed_on']) {
            Periods::check($loan['disbursed_on']);
        }
        Approvals::gate($request, [self::class, 'destroy'], 'deletion', 'loans', Money::fromDecimal($loan['amount']),
            "Delete loan {$loan['loan_no']} of " . Notify::money($loan['amount']) . ' (' . $this->borrowerName((int) $loan['user_id']) . "): $reason",
            (int) $loan['user_id']);
        try {
            $removed = Database::transaction(function (\PDO $db) use ($loan) {
                $erase = new \Sacco\Support\Erase($db);
                $erase->loan((int) $loan['id']);
                $erase->finish();
                return $erase->removed;
            });
        } catch (LedgerException $e) {
            Response::error($e->getMessage(), 422);
        }
        Audit::log('loan.deleted', 'loan', (int) $loan['id'], [
            'loan' => $loan['loan_no'], 'member' => (int) $loan['user_id'], 'amount' => $loan['amount'], 'status' => $loan['status'], 'reason' => $reason, 'removed' => $removed,
        ]);
        Response::ok();
    }

    /**
     * POST /api/loans/{id}/guarantors/{gid}/replace { user_id, amount? } - the borrower, or the
     * office, asks another member to take over a guarantee. The old guarantor is released once the
     * new one agrees to cover at least what they pledged.
     */
    public function replaceGuarantor(Request $request): never
    {
        $loan = $this->find((int) $request->param('id'));
        $user = Auth::user();
        $isOwner = (int) $loan['user_id'] === (int) $user['id'];
        if (!$isOwner && !Roles::can($user, 'loans')) {
            Response::error('Loan not found.', 404);
        }
        if (!in_array($loan['status'], ['pending_approval', 'approved', 'active'], true)) {
            Response::error('A guarantor can be replaced on a loan that is approved or running.', 422);
        }
        $db = Database::tenant();
        $stmt = $db->prepare("SELECT g.*, u.full_name FROM loan_guarantors g JOIN users u ON u.id = g.guarantor_id WHERE g.id = ? AND g.loan_id = ? AND g.status = 'accepted'");
        $stmt->execute([(int) $request->param('gid'), $loan['id']]);
        $old = $stmt->fetch() ?: Response::error('That guarantor isn\'t standing behind this loan.', 404);
        $pending = $db->prepare("SELECT 1 FROM loan_guarantors WHERE replaces_id = ? AND status = 'pending'");
        $pending->execute([$old['id']]);
        if ($pending->fetchColumn()) {
            Response::error('Someone has already been asked to take over this guarantee. Wait for their answer.', 422);
        }
        $newId = (int) $request->input('user_id');
        $errors = [];
        $g = $this->guarantors([['user_id' => $newId, 'amount' => $request->input('amount') ?: $old['amount']]], (int) $loan['user_id'], $errors);
        if (!empty($errors)) {
            Response::error(reset($errors), 422, $errors);
        }
        $taken = $db->prepare('SELECT 1 FROM loan_guarantors WHERE loan_id = ? AND guarantor_id = ?');
        $taken->execute([$loan['id'], $newId]);
        if ($taken->fetchColumn()) {
            Response::error('That member is already asked on this loan.', 422);
        }
        $amount = max($g[0]['amount'], Money::fromDecimal($old['amount']));
        $db->prepare('INSERT INTO loan_guarantors (loan_id, guarantor_id, amount, requested_amount, replaces_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$loan['id'], $newId, Money::toDecimal($amount), Money::toDecimal($amount), $old['id']]);
        Audit::log('loan.guarantor_replacing', 'loan', (int) $loan['id'], ['guarantor' => $newId, 'replaces' => (int) $old['guarantor_id'], 'amount' => Money::toDecimal($amount)]);
        $borrower = $isOwner ? $user['full_name'] : $this->borrowerName((int) $loan['user_id']);
        Notify::member($newId, 'guarantee_request', "$borrower asks you to guarantee a loan",
            "$borrower asks you to take over {$old['full_name']}'s guarantee of " . Notify::cents($amount) . " on loan {$loan['loan_no']}. Open it to agree or decline.", '/loans#guarantee-requests');
        Response::ok(['loan' => $this->detail((int) $loan['id'])], 201);
    }

    private function borrowerName(int $userId): string
    {
        $s = Database::tenant()->prepare('SELECT full_name FROM users WHERE id = ?');
        $s->execute([$userId]);
        return (string) $s->fetchColumn();
    }

    /** GET /api/me/guarantees - requests to guarantee others' loans, and what's pledged */
    public function myGuarantees(Request $request): never
    {
        $db = Database::tenant();
        $me = (int) Auth::id();
        $stmt = $db->prepare(
            "SELECT g.id, g.amount, g.requested_amount, g.status, g.created_at, g.responded_at, l.id AS loan_id, l.loan_no, l.amount AS loan_amount,
                    l.months, l.purpose, l.status AS loan_status, l.closed_on, u.full_name AS borrower_name
             FROM loan_guarantors g JOIN loans l ON l.id = g.loan_id JOIN users u ON u.id = l.user_id
             WHERE g.guarantor_id = ? AND g.status <> 'withdrawn'
             ORDER BY g.status = 'pending' DESC, g.id DESC"
        );
        $stmt->execute([$me]);
        $pledges = Loans::pledges($db, $me);
        $guarantees = array_map(function ($g) use ($pledges) {
            $p = $pledges[(int) $g['id']] ?? null;
            $g['held'] = Money::toDecimal($p['held'] ?? 0);
            $g['repaid_percent'] = $g['loan_status'] === 'closed' ? 100 : ($p['repaid_percent'] ?? 0);
            return $g;
        }, $stmt->fetchAll());
        // The other side: who stands behind my own loans, and for how much
        $stmt = $db->prepare(
            "SELECT g.id, g.amount, g.requested_amount, g.status, g.responded_at, l.id AS loan_id, l.loan_no, l.amount AS loan_amount,
                    l.status AS loan_status, l.closed_on, u.full_name AS guarantor_name, u.account_no AS guarantor_account,
                    (SELECT COALESCE(SUM(i.principal - i.principal_paid), 0) FROM loan_installments i WHERE i.loan_id = l.id) AS principal_left
             FROM loan_guarantors g JOIN loans l ON l.id = g.loan_id JOIN users u ON u.id = g.guarantor_id
             WHERE l.user_id = ? AND g.status <> 'withdrawn' AND l.status NOT IN ('rejected', 'cancelled')
             ORDER BY l.id DESC, g.status = 'accepted' DESC, g.amount DESC"
        );
        $stmt->execute([$me]);
        $myGuarantors = array_map(function ($g) {
            $held = 0;
            if ($g['status'] === 'accepted' && in_array($g['loan_status'], Loans::OPEN, true)) {
                $held = Money::fromDecimal($g['amount']);
                $loan = Money::fromDecimal($g['loan_amount']);
                if ($g['loan_status'] === 'active' && $loan > 0) {
                    $held = (int) (ceil($held * min(1, max(0, Money::fromDecimal($g['principal_left']) / $loan)) / LoanMath::UNIT) * LoanMath::UNIT);
                }
            }
            $g['held'] = Money::toDecimal($held);
            unset($g['principal_left']);
            return $g;
        }, $stmt->fetchAll());
        Response::ok([
            'guarantees' => $guarantees,
            'my_guarantors' => $myGuarantors,
            'own_held' => Money::toDecimal(Loans::heldForOwnLoans($db, $me)),
            'savings' => Money::toDecimal(Ledger::balance($db, $me, 'savings')),
            'pledged' => Money::toDecimal(array_sum(array_column($pledges, 'held'))),
            'free_savings' => Money::toDecimal(Savings::free($db, $me)),
            'wait_reason' => Loans::guarantorWaitReason($db, $me, '', true),
        ]);
    }

    /**
     * POST /api/guarantees/{id}/accept { amount? } - the guarantor agrees, to the amount asked or
     * to an amount of their own (up to the loan's size); it must fit in their free savings
     */
    public function accept(Request $request): never
    {
        $guarantee = $this->myPendingGuarantee((int) $request->param('id'));
        $offered = $request->input('amount');
        $pledge = $offered === null || $offered === ''
            ? Money::fromDecimal($guarantee['requested_amount'] ?? $guarantee['amount'])
            : Money::parse($offered);
        if ($pledge === null || $pledge <= 0) {
            Response::error('Enter the amount you will guarantee.', 422, ['amount' => 'Required']);
        }
        $loanAmount = Money::fromDecimal($guarantee['loan_amount']);
        if ($pledge > $loanAmount) {
            Response::error('You can\'t guarantee more than the loan itself (' . number_format($loanAmount / 100) . ').', 422, ['amount' => 'Too much']);
        }

        Database::transaction(function (\PDO $db) use ($guarantee, &$pledge) {
            if ($wait = Loans::guarantorWaitReason($db, (int) Auth::id(), '', true)) {
                throw new LedgerException($wait);
            }
            if (!$guarantee['replaces_id']) {
                // Nobody is held for more than the loan still needs: offering more covers the rest
                $loan = $db->prepare('SELECT * FROM loans WHERE id = ? FOR UPDATE');
                $loan->execute([$guarantee['loan_id']]);
                $short = Loans::guaranteeShortfall($db, $loan->fetch());
                if ($short && $short['amount'] > 0) {
                    $pledge = min($pledge, $short['amount']);
                }
            }
            // Lock the guarantor so two acceptances can't both spend the same free savings
            $db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([Auth::id()]);
            $free = Savings::free($db, (int) Auth::id());
            if ($pledge > $free) {
                throw new LedgerException('You have ' . number_format($free / 100) . ' free in your savings (not already pledged or being withdrawn), so you can guarantee up to that.');
            }
            if ($guarantee['replaces_id'] && $pledge < Money::fromDecimal($guarantee['requested_amount'] ?? $guarantee['amount'])) {
                throw new LedgerException('To take over this guarantee you need to cover at least ' . number_format(Money::fromDecimal($guarantee['requested_amount'] ?? $guarantee['amount']) / 100) . '.');
            }
            $db->prepare("UPDATE loan_guarantors SET status = 'accepted', amount = ?, responded_at = NOW() WHERE id = ? AND status = 'pending'")
                ->execute([Money::toDecimal($pledge), $guarantee['id']]);
            if ($guarantee['replaces_id']) {
                $db->prepare("UPDATE loan_guarantors SET status = 'released', responded_at = NOW() WHERE id = ?")->execute([$guarantee['replaces_id']]);
            } else {
                Loans::advance($db, (int) $guarantee['loan_id']);
            }
        });
        Audit::log('loan.guarantee_accepted', 'loan', (int) $guarantee['loan_id'], ['amount' => Money::toDecimal($pledge), 'asked' => $guarantee['requested_amount']]);
        if ($guarantee['replaces_id']) {
            $old = Database::tenant()->prepare('SELECT g.guarantor_id, l.loan_no FROM loan_guarantors g JOIN loans l ON l.id = g.loan_id WHERE g.id = ?');
            $old->execute([$guarantee['replaces_id']]);
            if ($o = $old->fetch()) {
                Notify::member((int) $o['guarantor_id'], 'account_update', 'You are released from a guarantee',
                    Auth::user()['full_name'] . " has taken over your guarantee on loan {$o['loan_no']}. Those savings are free again.", '/loans');
            }
        }
        $this->tellBorrower((int) $guarantee['loan_id'], Auth::user()['full_name'] . ' agreed to guarantee ' . Notify::money(Money::toDecimal($pledge)) . ' of your loan.');
        Response::ok();
    }

    /** POST /api/guarantees/{id}/decline */
    public function decline(Request $request): never
    {
        $guarantee = $this->myPendingGuarantee((int) $request->param('id'));
        Database::tenant()->prepare("UPDATE loan_guarantors SET status = 'declined', responded_at = NOW() WHERE id = ? AND status = 'pending'")
            ->execute([$guarantee['id']]);
        Audit::log('loan.guarantee_declined', 'loan', (int) $guarantee['loan_id']);
        $this->tellBorrower((int) $guarantee['loan_id'], Auth::user()['full_name'] . ' declined to guarantee your loan. You can ask another member from your loan page.');
        Response::ok();
    }

    /**
     * GET /api/members/search?q= - active members to pick as guarantors (names only, never balances).
     * ?all=1 lists every active member, A to Z, for someone who'd rather scroll and tap than type.
     */
    public function searchMembers(Request $request): never
    {
        $q = $request->string('q');
        $db = Database::tenant();
        // For a guarantor picker: who can't be asked, and why (never anyone's amounts)
        $present = $request->string('for') === 'guarantee'
            ? fn ($m) => ['id' => (int) $m['id'], 'full_name' => $m['full_name'], 'account_no' => $m['account_no'], 'unavailable' => self::cannotGuarantee($db, (int) $m['id'])]
            : fn ($m) => ['id' => (int) $m['id'], 'full_name' => $m['full_name'], 'account_no' => $m['account_no']];
        if ($request->string('all') === '1') {
            $stmt = $db->prepare(
                "SELECT id, full_name, account_no FROM users WHERE status = 'active' AND role = 'member' AND id <> ? ORDER BY full_name LIMIT 2000"
            );
            $stmt->execute([Auth::id()]);
            Response::ok(['members' => array_map($present, $stmt->fetchAll())]);
        }
        if (mb_strlen($q) < 2) {
            Response::ok(['members' => []]);
        }
        $stmt = Database::tenant()->prepare(
            "SELECT id, full_name, account_no FROM users
             WHERE status = 'active' AND role = 'member' AND id <> ? AND (full_name LIKE ? OR account_no LIKE ? OR employee_no LIKE ?)
             ORDER BY full_name LIMIT 10"
        );
        $stmt->execute([Auth::id(), "%$q%", "%$q%", "%$q%"]);
        Response::ok(['members' => array_map($present, $stmt->fetchAll())]);
    }

    /**
     * Why this member can't be asked to guarantee now, or null: nothing of their savings is free
     * (all already guaranteed, or held for their own loan or a withdrawal). Asking them would send
     * a request they couldn't agree to.
     */
    public static function cannotGuarantee(\PDO $db, int $userId): ?string
    {
        if (Savings::free($db, $userId) > 0) {
            return null;
        }
        $pledges = Loans::pledges($db, $userId);
        return array_sum(array_column($pledges, 'held')) > 0
            ? 'Already guaranteed all their savings.'
            : 'No savings free to guarantee.';
    }

    // ----------------------------------------------------------------------

    /** A guarantor's answer, to the borrower */
    /** Tells the borrower what happened to their loan, and where it now stands */
    private function tellAboutLoan(array $loan, string $kind, string $title, string $text): void
    {
        $p = Loans::position(Database::tenant(), (int) $loan['id']);
        $text .= $p['total_left'] > 0
            ? ' Still to pay: ' . Notify::cents($p['total_left'])
                . ($p['next_due_date'] ? '. Next: ' . Notify::cents($p['next_due_amount']) . ' by ' . date('j M Y', strtotime($p['next_due_date'])) : '') . '.'
            : ' The loan is fully repaid.';
        Notify::member((int) $loan['user_id'], $kind, $title, $text, '/loans/' . $loan['id']);
    }

    private function tellBorrower(int $loanId, string $text): void
    {
        $stmt = Database::tenant()->prepare('SELECT * FROM loans WHERE id = ?');
        $stmt->execute([$loanId]);
        $loan = $stmt->fetch();
        if (!$loan) {
            return;
        }
        if ($loan['status'] === 'pending_approval') {
            $text .= ' Your loan is now fully guaranteed, so it goes to the SACCO office for approval.';
        } elseif ($loan['status'] === 'pending_guarantors' && ($short = Loans::guaranteeShortfall(Database::tenant(), $loan))) {
            $text .= $short['amount'] === 0
                ? " The office asked for {$short['guarantors']} more guarantor" . ($short['guarantors'] === 1 ? '' : 's') . ': open your loan and ask them.'
                : ($short['unasked'] > 0
                    ? ' ' . Notify::cents($short['unasked']) . ' still needs a guarantor: open your loan and ask another member for it.'
                    : ' ' . Notify::cents($short['amount']) . ' is still to be guaranteed by the others you asked.');
        }
        Notify::member((int) $loan['user_id'], 'guarantor_answer', 'A guarantor answered', $text, '/loans/' . $loanId);
    }

    /**
     * Does the borrower qualify? Each SACCO rule checked against today's figures, so the admin can
     * see at a glance before approving. level: pass, warn (allowed, but worth a look), fail.
     */
    private function assessment(\PDO $db, array $loan): array
    {
        $userId = (int) $loan['user_id'];
        $rules = Loans::productRules($db, $loan['product_id'] ? (int) $loan['product_id'] : null);
        $checks = [];

        $m = Loans::membership($db, $userId);
        $need = $rules['min_member_months'];
        $checks[] = [
            'label' => 'Saved long enough',
            'level' => $m['months'] >= $need ? 'pass' : 'fail',
            'detail' => $m['since'] ? "Saving for {$m['months']} months (since " . date('j M Y', strtotime($m['since'])) . "); the rule is $need." : 'No savings recorded yet.',
        ];

        $replaced = $loan['replaces_loan_id'] ? (int) $loan['replaces_loan_id'] : null;
        // The application itself isn't owed yet; a loan it tops up is, and clearing it is added
        $e = Loans::eligibility($userId, (int) $loan['id'], $loan['product_id'] ? (int) $loan['product_id'] : null, $replaced);
        $amount = Money::fromDecimal($loan['amount']);
        $checks[] = [
            'label' => 'Within their loan limit',
            'level' => $amount <= $e['limit'] ? 'pass' : 'fail',
            'detail' => "Limit " . number_format($e['limit'] / 100) . " ({$rules['savings_multiplier']} × (savings " . number_format($e['savings'] / 100)
                . ($e['owed'] ? ' − ' . number_format($e['owed'] / 100) . ' still owed' : '') . ')'
                . ($e['to_clear'] ? ' + ' . number_format($e['to_clear'] / 100) . ' to clear the loan it tops up' : '') . '); asking for ' . number_format($amount / 100) . '.',
        ];

        $short = Loans::guaranteeShortfall($db, $loan);
        $checks[] = [
            'label' => 'Guarantors cover the loan',
            'level' => $short === null ? 'pass' : 'fail',
            'detail' => $short === null
                ? 'Enough guarantors have agreed, for enough of the loan.' . ($rules['min_guarantors'] > 1 && !$loan['guarantors_required'] ? " (The {$rules['product_name']} usually has {$rules['min_guarantors']}; use Need more guarantors to ask for more.)" : '')
                : 'Still needs ' . ($short['guarantors'] ? $short['guarantors'] . ' more guarantor(s)' : '') . ($short['guarantors'] && $short['amount'] ? ' and ' : '') . ($short['amount'] ? number_format($short['amount'] / 100) . ' more in guarantees' : '') . '.',
        ];

        $others = $db->prepare("SELECT id, loan_no FROM loans WHERE user_id = ? AND status = 'active' AND id <> ?");
        $others->execute([$userId, $loan['id']]);
        $late = [];
        $count = 0;
        foreach ($others->fetchAll() as $o) {
            $count++;
            $p = Loans::position($db, (int) $o['id']);
            if ($p['overdue'] > 0) {
                $late[] = $o['loan_no'] . ' (' . number_format($p['overdue'] / 100) . ' late)';
            }
        }
        $checks[] = [
            'label' => 'Repaying other loans on time',
            'level' => $late ? 'warn' : 'pass',
            'detail' => $late ? 'Behind on ' . implode(', ', $late) . '.' : ($count ? "$count other loan(s), all up to date." : 'No other loans.'),
        ];

        if (($minCapital = Savings::minShareCapital()) > 0) {
            $sp = Savings::sharePosition($db, $userId);
            $checks[] = [
                'label' => 'Holds the minimum shares',
                'level' => Money::fromDecimal($sp['still_needed']) === 0 ? 'pass' : 'fail',
                'detail' => "Has {$sp['shares']} of the {$sp['min_shares']} shares required"
                    . (Money::fromDecimal($sp['still_needed']) ? '; ' . number_format(Money::fromDecimal($sp['still_needed']) / 100) . ' more in share capital is needed.' : '.'),
            ];
        }

        $fails = count(array_filter($checks, fn ($c) => $c['level'] === 'fail'));
        $warns = count(array_filter($checks, fn ($c) => $c['level'] === 'warn'));
        return [
            'verdict' => $fails ? 'does_not_qualify' : ($warns ? 'qualifies_with_concerns' : 'qualifies'),
            'checks' => $checks,
        ];
    }

    /** A percentage fee on an amount, rounded to whole currency units */
    /**
     * GET /api/loans/{id}/form - the loan form for a loan paid out in this system: the SACCO's
     * letter to the borrower with the loan, who approved and paid it out, and the repayment plan
     * as it was set at payout (the dates and amounts expected). The borrower and the office see it.
     */
    public function form(Request $request): never
    {
        $loan = $this->find((int) $request->param('id'));
        $user = Auth::user();
        if ((int) $loan['user_id'] !== (int) $user['id'] && !Roles::allows($user['role'], [Roles::ADMIN])) {
            Response::error('Loan not found.', 404);
        }
        if (!$loan['disbursed_on'] || $loan['source'] === 'old_records') {
            Response::error('A loan form is made once a loan approved here has been paid out.', 422);
        }
        Response::ok(['form' => self::formData(Database::tenant(), (int) $loan['id'])]);
    }

    /** GET /api/loan-forms?year=&q= (office) - every loan form issued, newest first */
    public function forms(Request $request): never
    {
        $db = Database::tenant();
        $where = ["l.disbursed_on IS NOT NULL", "l.source <> 'old_records'"];
        $args = [];
        $year = $request->string('year');
        if (preg_match('/^\d{4}$/', $year)) {
            $where[] = 'YEAR(l.disbursed_on) = ?';
            $args[] = (int) $year;
        }
        $q = $request->string('q');
        if ($q !== '') {
            $where[] = '(u.full_name LIKE ? OR u.account_no LIKE ? OR l.loan_no LIKE ?)';
            array_push($args, "%$q%", "%$q%", "%$q%");
        }
        $stmt = $db->prepare(
            'SELECT l.id, l.loan_no, l.amount, l.months, l.disbursed_on, l.disbursement_ref, l.status, u.full_name AS borrower_name, u.account_no AS borrower_account_no,
                    p.name AS product_name, ' . Roles::shownNameSql('a') . ' AS approved_by
             FROM loans l JOIN users u ON u.id = l.user_id LEFT JOIN loan_products p ON p.id = l.product_id LEFT JOIN users a ON a.id = l.decided_by
             WHERE ' . implode(' AND ', $where) . ' ORDER BY l.disbursed_on DESC, l.id DESC LIMIT 1000'
        );
        $stmt->execute($args);
        $years = $db->query("SELECT DISTINCT YEAR(disbursed_on) FROM loans WHERE disbursed_on IS NOT NULL AND source <> 'old_records' ORDER BY 1 DESC")->fetchAll(\PDO::FETCH_COLUMN);
        Response::ok(['forms' => array_map(fn ($r) => ['id' => (int) $r['id'], 'months' => (int) $r['months']] + $r, $stmt->fetchAll()), 'years' => array_map('intval', $years)]);
    }

    /** Everything the loan form shows */
    public static function formData(\PDO $db, int $id): array
    {
        $stmt = $db->prepare(
            'SELECT l.*, u.full_name AS borrower_name, u.account_no AS borrower_account_no, u.employee_no, u.department, u.position, u.phone, u.email,
                    p.name AS product_name,
                    ' . Roles::shownNameSql('a') . ' AS approved_by, a.role AS approved_role,
                    ' . Roles::shownNameSql('d') . ' AS paid_by, d.role AS paid_role
             FROM loans l JOIN users u ON u.id = l.user_id LEFT JOIN loan_products p ON p.id = l.product_id
             LEFT JOIN users a ON a.id = l.decided_by LEFT JOIN users d ON d.id = l.disbursed_by WHERE l.id = ?'
        );
        $stmt->execute([$id]);
        $l = $stmt->fetch();
        // The plan as set at payout (later months may change as payments come in)
        $i = $db->prepare('SELECT number, due_date, COALESCE(original_principal, principal) AS principal, COALESCE(original_interest, interest) AS interest FROM loan_installments WHERE loan_id = ? ORDER BY number');
        $i->execute([$id]);
        $balance = Money::fromDecimal($l['amount']);
        $plan = [];
        foreach ($i->fetchAll() as $r) {
            $p = Money::fromDecimal($r['principal']);
            $in = Money::fromDecimal($r['interest']);
            $balance -= $p;
            $plan[] = ['number' => (int) $r['number'], 'due_date' => $r['due_date'], 'principal' => Money::toDecimal($p), 'interest' => Money::toDecimal($in),
                'total' => Money::toDecimal($p + $in), 'balance' => Money::toDecimal(max(0, $balance))];
        }
        $g = $db->prepare("SELECT u.full_name, u.account_no, g.amount FROM loan_guarantors g JOIN users u ON u.id = g.guarantor_id WHERE g.loan_id = ? AND g.status = 'accepted' ORDER BY g.id");
        $g->execute([$id]);
        return [
            'loan_no' => $l['loan_no'],
            'product_name' => $l['product_name'],
            'amount' => $l['amount'],
            'months' => (int) $l['months'],
            'interest_rate_monthly' => rtrim(rtrim($l['interest_rate_monthly'], '0'), '.'),
            'purpose' => $l['purpose'],
            'applied_on' => substr((string) $l['created_at'], 0, 10),
            'approved_on' => $l['decided_at'] ? substr($l['decided_at'], 0, 10) : null,
            'approved_by' => $l['approved_by'],
            'approved_role' => $l['approved_role'] ? Roles::label($l['approved_role']) : null,
            'disbursed_on' => $l['disbursed_on'],
            'paid_by' => $l['paid_by'],
            'disbursement_ref' => $l['disbursement_ref'],
            'processing_fee' => $l['processing_fee'],
            'fee_from_savings' => (bool) $l['fee_from_savings'],
            'settled_amount' => $l['settled_amount'],
            'borrower' => ['name' => $l['borrower_name'], 'account_no' => $l['borrower_account_no'], 'employee_no' => $l['employee_no'],
                'department' => $l['department'], 'position' => $l['position'], 'phone' => $l['phone'], 'email' => $l['email']],
            'guarantors' => $g->fetchAll(),
            'plan' => $plan,
        ];
    }

    private function find(int $id): array
    {
        $stmt = Database::tenant()->prepare('SELECT * FROM loans WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: Response::error('Loan not found.', 404);
    }

    private function findForAdmin(int $id): array
    {
        $loan = $this->find($id);
        if (Auth::isMe((int) $loan['user_id'])) {
            Response::error('This is your own loan. Another admin has to handle it.', 403);
        }
        return $loan;
    }

    private function myPendingGuarantee(int $id): array
    {
        $stmt = Database::tenant()->prepare(
            'SELECT g.*, l.status AS loan_status, l.amount AS loan_amount FROM loan_guarantors g JOIN loans l ON l.id = g.loan_id WHERE g.id = ? AND g.guarantor_id = ?'
        );
        $stmt->execute([$id, Auth::id()]);
        $g = $stmt->fetch() ?: Response::error('Request not found.', 404);
        $open = $g['replaces_id'] ? in_array($g['loan_status'], ['pending_approval', 'approved', 'active'], true) : $g['loan_status'] === 'pending_guarantors';
        if ($g['status'] !== 'pending' || !$open) {
            Response::error('This request has already been answered or is no longer needed.', 422);
        }
        return $g;
    }

    /** Cancel or reject: guarantors who hadn't answered are no longer being asked */
    private function close(int $loanId, string $status, ?string $note): void
    {
        $refunded = Database::transaction(function (\PDO $db) use ($loanId, $status, $note) {
            $l = $db->prepare('SELECT status, fee_transaction_id, processing_fee FROM loans WHERE id = ? FOR UPDATE');
            $l->execute([$loanId]);
            $l = $l->fetch();
            $refunded = 0;
            // A processing fee taken at approval goes back: the loan was never paid out
            if ($l && $l['status'] === 'approved' && $l['fee_transaction_id']) {
                Ledger::reverse($db, (int) $l['fee_transaction_id'], $status === 'rejected' ? 'Loan not paid out: processing fee returned' : 'Loan cancelled: processing fee returned');
                $refunded = Money::fromDecimal((string) $l['processing_fee']);
                $db->prepare('UPDATE loans SET processing_fee = 0, fee_from_savings = 0, fee_charged_on = NULL, fee_transaction_id = NULL WHERE id = ?')->execute([$loanId]);
            }
            $db->prepare('UPDATE loans SET status = ?, decided_by = ?, decided_at = NOW(), decision_note = COALESCE(?, decision_note) WHERE id = ?')
                ->execute([$status, Auth::id(), $note, $loanId]);
            $db->prepare("UPDATE loan_guarantors SET status = 'withdrawn' WHERE loan_id = ? AND status = 'pending'")->execute([$loanId]);
            return $refunded;
        });
        if ($refunded) {
            $this->refunded = $refunded;
        }
    }

    /** The processing fee the last close() gave back, in cents */
    private int $refunded = 0;

    private function date(string $value, string $field): string
    {
        $d = \DateTime::createFromFormat('!Y-m-d', $value);
        if (!$d || $d->format('Y-m-d') !== $value) {
            Response::error('Enter a valid date.', 422, [$field => 'Invalid']);
        }
        if ($value > date('Y-m-d')) {
            Response::error('The date can\'t be in the future.', 422, [$field => 'Future']);
        }
        return $value;
    }

    /**
     * @param array $errors filled with problems
     * @return list<array{user_id: int, amount: int}>
     */
    private function guarantors(mixed $raw, int $borrowerId, array &$errors): array
    {
        if (!is_array($raw)) {
            $errors['guarantors'] = 'Choose your guarantors.';
            return [];
        }
        $list = [];
        $seen = [];
        $db = Database::tenant();
        $lookup = $db->prepare("SELECT full_name FROM users WHERE id = ? AND status = 'active' AND role = 'member'");
        foreach ($raw as $g) {
            $userId = (int) ($g['user_id'] ?? 0);
            $amount = Money::parse($g['amount'] ?? null);
            if ($userId === $borrowerId) {
                $errors['guarantors'] = 'You can\'t guarantee your own loan.';
                continue;
            }
            if (isset($seen[$userId])) {
                $errors['guarantors'] = 'Each guarantor can only be chosen once.';
                continue;
            }
            $lookup->execute([$userId]);
            $name = $lookup->fetchColumn();
            if (!$name) {
                $errors['guarantors'] = 'One of the guarantors isn\'t an active member (office accounts can\'t guarantee).';
                continue;
            }
            if ($wait = Loans::guarantorWaitReason($db, $userId, $name)) {
                $errors['guarantors'] = $wait;
                continue;
            }
            if ($full = self::cannotGuarantee($db, $userId)) {
                $errors['guarantors'] = "$name: $full Choose someone else.";
                continue;
            }
            if ($amount === null || $amount <= 0) {
                $errors['guarantors'] = 'Enter how much each guarantor is guaranteeing.';
                continue;
            }
            $seen[$userId] = true;
            $list[] = ['user_id' => $userId, 'amount' => $amount];
        }
        return $list;
    }

    /** A loan for lists: borrower, amounts and where it stands */
    private function summary(int $id): array
    {
        $db = Database::tenant();
        $stmt = $db->prepare(
            'SELECT l.*, u.full_name AS borrower_name, u.account_no AS borrower_account_no, p.name AS product_name, p.min_guarantors AS usual_guarantors
             FROM loans l JOIN users u ON u.id = l.user_id LEFT JOIN loan_products p ON p.id = l.product_id WHERE l.id = ?'
        );
        $stmt->execute([$id]);
        $l = $stmt->fetch();
        $position = in_array($l['status'], ['active', 'closed'], true) ? Loans::position($db, $id) : null;
        $shortfall = $l['status'] === 'pending_guarantors' ? Loans::guaranteeShortfall($db, $l) : null;

        return [
            'id' => (int) $l['id'],
            'loan_no' => $l['loan_no'],
            'user_id' => (int) $l['user_id'],
            'borrower_name' => $l['borrower_name'],
            'borrower_account_no' => $l['borrower_account_no'],
            'amount' => $l['amount'],
            'months' => (int) $l['months'],
            'interest_rate_monthly' => rtrim(rtrim($l['interest_rate_monthly'], '0'), '.'),
            'purpose' => $l['purpose'],
            'status' => $l['status'],
            'decision_note' => $l['decision_note'],
            'source' => $l['source'],
            'disbursed_on' => $l['disbursed_on'],
            'disbursement_ref' => $l['disbursement_ref'],
            'product_name' => $l['product_name'],
            'processing_fee' => $l['processing_fee'],
            // Paid out: how its fee was taken; not yet: how it will be
            'fee_from_savings' => $l['disbursed_on'] ? (bool) $l['fee_from_savings'] : Loans::feeFromSavings(),
            'settled_early_on' => $l['settled_early_on'],
            'replaces_loan_id' => $l['replaces_loan_id'] ? (int) $l['replaces_loan_id'] : null,
            'settled_amount' => $l['settled_amount'],
            'closed_on' => $l['closed_on'],
            'created_at' => $l['created_at'],
            'position' => $position ? array_map(fn ($v) => is_int($v) ? Money::toDecimal($v) : $v, $position) : null,
            // One guarantor is enough to apply; the office may ask for more (the type's usual number is the suggestion)
            'guarantors_required' => $l['guarantors_required'] !== null ? (int) $l['guarantors_required'] : null,
            'guarantors_note' => $l['guarantors_note'],
            'usual_guarantors' => (int) ($l['usual_guarantors'] ?? \Sacco\Support\Settings::get('loan_min_guarantors', '2')),
            'guarantee_shortfall' => $shortfall ? ['guarantors' => $shortfall['guarantors'], 'amount' => Money::toDecimal($shortfall['amount']), 'unasked' => Money::toDecimal($shortfall['unasked'])] : null,
            'borrower_credit' => Credit::standing($db, (int) $l['user_id']),
        ];
    }

    /** Everything about a loan: guarantors, schedule, repayments */
    private function detail(int $id): array
    {
        $db = Database::tenant();
        $loan = $this->summary($id);

        $g = $db->prepare('SELECT g.id, g.guarantor_id, u.full_name, u.account_no, g.amount, g.requested_amount, g.status, g.responded_at, g.replaces_id FROM loan_guarantors g JOIN users u ON u.id = g.guarantor_id WHERE g.loan_id = ? ORDER BY g.id');
        $g->execute([$id]);
        $loan['guarantors'] = $g->fetchAll();
        $loan['securities'] = LoanSecurityController::forLoan($id);

        $i = $db->prepare('SELECT number, due_date, principal, interest, principal_paid, interest_paid, demanded, paid_in_month, capitalised, short, balance_after, cleared_on, (LAST_DAY(due_date) < CURDATE()) AS month_over FROM loan_installments WHERE loan_id = ? ORDER BY number');
        $i->execute([$id]);
        $loan['installments'] = array_map(fn ($r) => ['month_over' => (bool) $r['month_over']] + $r, $i->fetchAll());

        // Before disbursement, the schedule it would have if paid out today
        if (!$loan['installments'] && in_array($loan['status'], ['pending_guarantors', 'pending_approval', 'approved'], true)) {
            $loan['projected'] = array_map(fn ($r) => [
                'number' => $r['number'],
                'due_date' => $r['due_date'],
                'principal' => Money::toDecimal($r['principal']),
                'interest' => Money::toDecimal($r['interest']),
                'total' => Money::toDecimal($r['total']),
            ], LoanMath::schedule(Money::fromDecimal($loan['amount']), $loan['interest_rate_monthly'], $loan['months'], date('Y-m-d')));
        }

        $p = $db->prepare(
            'SELECT p.id, p.amount, p.paid_on, p.reference, p.narration, p.reversal_of, CASE WHEN u.role = \'super_admin\' AND u.office_via_member = 0 THEN \'System administrator\' ELSE u.full_name END AS created_by_name, p.created_at,
                    (SELECT r.id FROM loan_payments r WHERE r.reversal_of = p.id) AS reversed_by
             FROM loan_payments p LEFT JOIN users u ON u.id = p.created_by WHERE p.loan_id = ? ORDER BY p.id DESC'
        );
        $p->execute([$id]);
        $loan['payments'] = $p->fetchAll();

        // How each repayment that stands was split
        $s = $db->prepare('SELECT payment_id, part, SUM(amount) AS amount FROM loan_payment_allocations WHERE loan_id = ? GROUP BY payment_id, part');
        $s->execute([$id]);
        $splits = [];
        foreach ($s->fetchAll() as $row) {
            $part = $row['part'] === 'fee' ? 'penalty' : $row['part'];
            $splits[$row['payment_id']][$part] = Money::toDecimal(Money::fromDecimal($splits[$row['payment_id']][$part] ?? '0') + Money::fromDecimal($row['amount']));
        }
        foreach ($loan['payments'] as &$payment) {
            $payment['split'] = $splits[$payment['id']] ?? null;
        }
        unset($payment);

        $c = $db->prepare('SELECT id, type, amount, paid, charged_on, note, waived_at FROM loan_charges WHERE loan_id = ? ORDER BY id DESC');
        $c->execute([$id]);
        $loan['charges'] = $c->fetchAll();

        // What paying it all off today would cost (admins, active loans)
        $loan['settlement'] = null;
        if ($loan['status'] === 'active' && Roles::allows(Auth::user()['role'], [Roles::ADMIN])) {
            $q = Loans::settlementQuote($db, $id);
            $loan['settlement'] = ['amount' => Money::toDecimal($q['amount']), 'interest_saved' => Money::toDecimal($q['interest_saved'])];
        }

        // Before payout: the fee that will come off the cheque
        if (in_array($loan['status'], ['pending_guarantors', 'pending_approval', 'approved'], true)) {
            $l = $db->prepare('SELECT product_id FROM loans WHERE id = ?');
            $l->execute([$id]);
            $pid = $l->fetchColumn();
            $loan['processing_fee'] = Money::toDecimal(Loans::processingFee(Loans::productRules($db, $pid ? (int) $pid : null), Money::fromDecimal($loan['amount'])));
        }

        // For admins deciding: does the borrower qualify today?
        $loan['assessment'] = null;
        if (in_array($loan['status'], ['pending_guarantors', 'pending_approval', 'approved'], true) && Roles::allows(Auth::user()['role'], [Roles::ADMIN])) {
            $l = $db->prepare('SELECT * FROM loans WHERE id = ?');
            $l->execute([$id]);
            $loan['assessment'] = $this->assessment($db, $l->fetch());
        }

        $kind = $db->prepare('SELECT product_id, replaces_loan_id FROM loans WHERE id = ?');
        $kind->execute([$id]);
        $kind = $kind->fetch();
        $loan['borrower_eligibility'] = Roles::allows(Auth::user()['role'], [Roles::ADMIN])
            ? array_map(fn ($v) => is_int($v) ? Money::toDecimal($v) : $v, Loans::eligibility((int) $loan['user_id'], $id, $kind['product_id'] ? (int) $kind['product_id'] : null, $kind['replaces_loan_id'] ? (int) $kind['replaces_loan_id'] : null))
            : null;
        // Who approves it, and whether the person looking may
        if (in_array($loan['status'], ['pending_guarantors', 'pending_approval', 'approved'], true) && Roles::allows(Auth::user()['role'], [Roles::ADMIN])) {
            $n = Loans::approvalNeeds($db, $loan);
            $why = Loans::cannotDecide($db, $loan, Auth::user());
            $loan['decision'] = [
                'needs' => $n['needs'],
                'why_needs' => $n['borrower_is_super'] ? 'The borrower is a super admin' : ($n['big'] ? 'More than their savings (' . number_format($n['savings'] / 100) . ')' : 'Within their savings (' . number_format($n['savings'] / 100) . ')'),
                'can' => $why === null,
                'why_not' => $why,
            ];
        }

        return $loan;
    }

    /**
     * GET /api/loans/{id}/guarantee-form?guarantor={loan_guarantors.id} (admins) - what the printed
     * guarantee form needs, for members who can't guarantee online: the borrower, the loan, the
     * cover still needed, and (when given) the guarantor asked.
     */
    public function guaranteeForm(Request $request): never
    {
        $loan = $this->find((int) $request->param('id'));
        $db = Database::tenant();
        $person = $db->prepare('SELECT full_name, account_no, employee_no, phone, department FROM users WHERE id = ?');
        $person->execute([$loan['user_id']]);
        $borrower = $person->fetch();

        $rules = Loans::productRules($db, $loan['product_id'] ? (int) $loan['product_id'] : null);
        $amount = Money::fromDecimal($loan['amount']);
        $selfCover = Money::fromDecimal((string) $loan['self_cover']);
        $needed = Loans::coverNeeded($amount, $selfCover, $rules);
        $agreed = $db->prepare("SELECT COALESCE(SUM(amount), 0) FROM loan_guarantors WHERE loan_id = ? AND status = 'accepted'");
        $agreed->execute([$loan['id']]);
        $agreed = Money::fromDecimal($agreed->fetchColumn());
        // The monthly payment: the schedule's first instalment, or as it would be if paid out today
        $first = $db->prepare('SELECT principal + interest FROM loan_installments WHERE loan_id = ? ORDER BY number LIMIT 1');
        $first->execute([$loan['id']]);
        $monthly = $first->fetchColumn();
        if ($monthly === false) {
            $plan = LoanMath::schedule($amount, $loan['interest_rate_monthly'], (int) $loan['months'], date('Y-m-d'));
            $monthly = $plan ? Money::toDecimal($plan[0]['principal'] + $plan[0]['interest']) : '0';
        }

        $guarantor = null;
        if ($gid = (int) $request->string('guarantor')) {
            $g = $db->prepare(
                'SELECT g.id, COALESCE(g.requested_amount, g.amount) AS amount, u.full_name, u.account_no, u.employee_no, u.phone, u.department
                 FROM loan_guarantors g JOIN users u ON u.id = g.guarantor_id WHERE g.id = ? AND g.loan_id = ?'
            );
            $g->execute([$gid, $loan['id']]);
            $guarantor = $g->fetch() ?: null;
        }

        Response::ok([
            'borrower' => $borrower,
            'loan' => [
                'loan_no' => $loan['loan_no'],
                'product_name' => $rules['product_name'],
                'amount' => $loan['amount'],
                'months' => (int) $loan['months'],
                'interest_rate_monthly' => rtrim(rtrim($loan['interest_rate_monthly'], '0'), '.'),
                'purpose' => $loan['purpose'],
                'applied_on' => substr((string) $loan['created_at'], 0, 10),
                'monthly' => Money::toDecimal(Money::fromDecimal((string) $monthly)),
                'self_cover' => Money::toDecimal($selfCover),
                'cover_needed' => Money::toDecimal($needed),
                'cover_agreed' => Money::toDecimal($agreed),
                'cover_left' => Money::toDecimal(max(0, $needed - $agreed)),
            ],
            'guarantor' => $guarantor,
        ]);
    }

    /**
     * POST /api/loans/{id}/guarantors/paper { user_id, amount, signed_on } (office, loans) - a member
     * who can't use the system signed the printed guarantee form: record it as if they had agreed
     * online, under the same rules (an active member, long enough a member, within their free
     * savings, no more than the loan).
     */
    public function paperGuarantee(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        if (Auth::isMe((int) $request->input('user_id', 0))) {
            Response::error('You can\'t record your own guarantee. Another admin has to.', 403);
        }
        if ($loan['status'] !== 'pending_guarantors') {
            Response::error('This loan isn\'t waiting for guarantors.', 422);
        }
        $signedOn = $request->string('signed_on') ?: date('Y-m-d');
        $d = \DateTime::createFromFormat('!Y-m-d', $signedOn);
        if (!$d || $d->format('Y-m-d') !== $signedOn || $signedOn > date('Y-m-d')) {
            Response::error('Enter the date the form was signed (not in the future).', 422, ['signed_on' => 'Invalid']);
        }
        $errors = [];
        $list = $this->guarantors([['user_id' => $request->input('user_id'), 'amount' => $request->input('amount')]], (int) $loan['user_id'], $errors);
        if ($errors) {
            Response::error(str_replace('You can\'t guarantee your own loan.', 'The borrower can\'t guarantee their own loan.', reset($errors)), 422, $errors);
        }
        $g = $list[0];
        if ($g['amount'] > Money::fromDecimal($loan['amount'])) {
            Response::error('A guarantee can\'t be more than the loan itself (' . number_format(Money::fromDecimal($loan['amount']) / 100) . ').', 422, ['amount' => 'Too much']);
        }

        $name = Database::transaction(function (\PDO $db) use ($loan, $g, $signedOn) {
            // Lock the guarantor so this and an online answer can't both spend the same free savings
            $who = $db->prepare('SELECT full_name FROM users WHERE id = ? FOR UPDATE');
            $who->execute([$g['user_id']]);
            $name = (string) $who->fetchColumn();
            $existing = $db->prepare('SELECT id, status FROM loan_guarantors WHERE loan_id = ? AND guarantor_id = ?');
            $existing->execute([$loan['id'], $g['user_id']]);
            $existing = $existing->fetch();
            if ($existing && $existing['status'] === 'accepted') {
                throw new LedgerException("$name already guarantees this loan.");
            }
            $free = Savings::free($db, $g['user_id']);
            if ($g['amount'] > $free) {
                throw new LedgerException("$name has " . number_format($free / 100) . ' free in their savings (not already pledged or being withdrawn), so they can guarantee up to that.');
            }
            $at = $signedOn . ' ' . date('H:i:s');
            if ($existing) {
                $db->prepare("UPDATE loan_guarantors SET status = 'accepted', amount = ?, requested_amount = COALESCE(requested_amount, ?), responded_at = ? WHERE id = ?")
                    ->execute([Money::toDecimal($g['amount']), Money::toDecimal($g['amount']), $at, $existing['id']]);
            } else {
                $db->prepare("INSERT INTO loan_guarantors (loan_id, guarantor_id, amount, requested_amount, status, responded_at) VALUES (?, ?, ?, ?, 'accepted', ?)")
                    ->execute([$loan['id'], $g['user_id'], Money::toDecimal($g['amount']), Money::toDecimal($g['amount']), $at]);
            }
            Loans::advance($db, (int) $loan['id']);
            return $name;
        });

        Audit::log('loan.guarantee_on_paper', 'loan', (int) $loan['id'], ['guarantor' => $g['user_id'], 'amount' => Money::toDecimal($g['amount']), 'signed_on' => $signedOn]);
        $money = Notify::money(Money::toDecimal($g['amount']));
        Notify::member($g['user_id'], 'account_update', 'Your signed guarantee was recorded',
            "The SACCO office recorded the guarantee form you signed: $money of {$loan['loan_no']}. That part of your savings is held until the loan is repaid.", '/loans');
        $this->tellBorrower((int) $loan['id'], "$name signed a guarantee form for $money of your loan, and the office recorded it.");
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }

    /**
     * POST /api/loans/{id}/months { months, reason, preview? } (super admin, or loans permission) -
     * the super admin sets how long one loan runs. Before payout only the months change; a running
     * loan is re-planned from its payout date with what was repaid applied again. With preview, it
     * only says what the new plan would be.
     */
    public function changeMonths(Request $request): never
    {
        $loan = $this->findForAdmin((int) $request->param('id'));
        $open = ['pending_guarantors', 'pending_approval', 'approved', 'active'];
        if (!in_array($loan['status'], $open, true)) {
            Response::error('Only a loan that is still open can have its duration changed.', 422);
        }
        $months = (int) $request->input('months', 0);
        if ($months < 1 || $months > 120) {
            Response::error('Enter the number of months, from 1 to 120.', 422, ['months' => 'Invalid']);
        }
        $before = (int) $loan['months'];
        if ($months === $before) {
            Response::error("It already runs over $months months.", 422, ['months' => 'Same']);
        }
        $db = Database::tenant();
        $active = $loan['status'] === 'active';
        // A running loan can't end before the instalments already due: those months have passed
        if ($active) {
            $due = $db->prepare('SELECT COUNT(*) FROM loan_installments WHERE loan_id = ? AND due_date <= CURDATE()');
            $due->execute([$loan['id']]);
            $passed = (int) $due->fetchColumn();
            if ($months <= $passed) {
                Response::error("$passed month" . ($passed === 1 ? ' has' : 's have') . ' already passed since the payout, so it needs more than ' . $passed . ' months.', 422, ['months' => 'Too short']);
            }
        }

        $amount = Money::fromDecimal($loan['amount']);
        $start = $loan['disbursed_on'] ?: date('Y-m-d');
        $plan = LoanMath::schedule($amount, $loan['interest_rate_monthly'], $months, $start);
        $oldPlan = LoanMath::schedule($amount, $loan['interest_rate_monthly'], $before, $start);
        $monthly = fn (array $p) => $p ? $p[0]['principal'] + $p[0]['interest'] : 0;
        $interest = fn (array $p) => array_sum(array_column($p, 'interest'));
        $rules = Loans::productRules($db, $loan['product_id'] ? (int) $loan['product_id'] : null);
        $quote = [
            'months' => $months,
            'before' => $before,
            'monthly' => Money::toDecimal($monthly($plan)),
            'monthly_before' => Money::toDecimal($monthly($oldPlan)),
            'interest' => Money::toDecimal($interest($plan)),
            'interest_before' => Money::toDecimal($interest($oldPlan)),
            'last_due' => $plan ? end($plan)['due_date'] : null,
            'paid_out' => $active,
            // Longer than its loan type allows: the super admin may, but should know
            'over_type_max' => $months > (int) $rules['max_months'] ? (int) $rules['max_months'] : null,
            'product_name' => $rules['product_name'],
        ];
        if ($request->input('preview')) {
            Response::ok(['quote' => $quote]);
        }
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            Response::error('Say why the duration is changing (it is kept with the loan).', 422, ['reason' => 'Required']);
        }

        Database::transaction(function (\PDO $db) use ($loan, $months, $active) {
            if ($active) {
                Loans::replan($db, $loan, $months);
            } else {
                $db->prepare('UPDATE loans SET months = ? WHERE id = ?')->execute([$months, $loan['id']]);
            }
        });
        Audit::log('loan.months_changed', 'loan', (int) $loan['id'], ['months_before' => $before, 'months' => $months, 'reason' => $reason]);
        Notify::member((int) $loan['user_id'], 'account_update', "Your loan {$loan['loan_no']} now runs over $months months",
            "The SACCO office changed your loan {$loan['loan_no']} from $before to $months months ($reason). "
            . ($active
                ? 'Your monthly payment is now ' . Notify::money($quote['monthly']) . ', the last one due ' . date('j M Y', strtotime((string) $quote['last_due'])) . '.'
                : 'When it is paid out, the monthly payment will be about ' . Notify::money($quote['monthly']) . '.'),
            '/loans/' . $loan['id']);
        Response::ok(['loan' => $this->detail((int) $loan['id'])]);
    }
}
