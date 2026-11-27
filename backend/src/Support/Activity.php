<?php

declare(strict_types=1);

namespace Sacco\Support;

use Sacco\Controllers\SettingsController;

/**
 * Audit rows in words, for the office overview, the developer portal and the messages office
 * accounts get when a super admin changes something.
 */
final class Activity
{
    /** An audit row ({action, details, subject_type, subject_id}) as a short phrase: "approved a loan" */
    public static function describe(array $r): string
    {
        $d = self::details($r);
        $amount = fn (string $k) => isset($d[$k]) && is_numeric($d[$k]) ? number_format((float) $d[$k]) : '';
        $role = match ($d['role'] ?? 'member') {
            'super_admin' => 'a super admin',
            'admin' => 'an admin',
            default => 'a member',
        };
        return match ($r['action']) {
            'loan.applied' => "applied for a loan of {$amount('amount')}",
            'loan.approved' => 'approved a loan',
            'loan.rejected' => 'rejected a loan',
            'loan.more_guarantors' => 'asked a borrower for more guarantors',
            'loan.cancelled' => 'cancelled a loan application',
            'loan.disbursed' => 'paid out a loan',
            'loan.security_added' => 'recorded a loan security',
            'loan.security_returned' => 'returned a loan security to the member',
            'loan.security_removed' => 'removed a loan security entered by mistake',
            'loan.brought_in' => "brought in a loan of {$amount('amount')} from the old records",
            'loan.payment_recorded' => "recorded a loan repayment of {$amount('amount')}",
            'loan.payment_reversed' => 'reversed a loan repayment',
            'loan.payment_deleted' => 'deleted a loan repayment made by mistake (the member was not told)',
            'payment.split_recorded' => 'recorded a payment split into savings, shares and a loan',
            'loan.deleted' => 'deleted a loan made by mistake (the member was not told)',
            'loan.settled_early' => "recorded a loan paid off early ({$amount('amount')})",
            'loan.penalties_charged' => 'charged late-payment penalties on ' . ($d['count'] ?? 0) . ' loans',
            'loan.charge_waived' => 'waived a loan charge',
            'loan.guarantor_added' => 'asked another guarantor',
            'loan.guarantor_replacing' => 'asked a member to take over a guarantee',
            'loan.guarantee_accepted' => 'agreed to guarantee a loan',
            'loan.guarantee_declined' => 'declined to guarantee a loan',
            'loan_product.created' => 'added the loan type "' . ($d['name'] ?? '') . '"',
            'loan_product.updated' => 'changed the loan type "' . ($d['after']['name'] ?? $d['before']['name'] ?? '') . '"',
            'withdrawal.requested' => "asked to withdraw {$amount('amount')}",
            'withdrawal.cancelled' => 'cancelled a withdrawal request',
            'withdrawal.approved' => 'approved a withdrawal',
            'withdrawal.rejected' => 'rejected a withdrawal',
            'withdrawal.paid' => 'issued a withdrawal cheque',
            'payroll.posted' => 'posted the payroll for ' . ($d['period'] ?? ''),
            'payroll.reversed' => 'reversed an upload (payroll or transactions)',
            'statements.sent' => 'sent ' . ($d['count'] ?? '') . ' monthly statements for ' . ($d['month'] ?? ''),
            'approval.requested' => 'asked for a second approval: ' . ($d['summary'] ?? ''),
            'approval.approved' => 'approved: ' . ($d['summary'] ?? ''),
            'approval.rejected' => 'rejected: ' . ($d['summary'] ?? '') . (!empty($d['note']) ? " ({$d['note']})" : ''),
            'approval.cancelled' => 'took back a request: ' . ($d['summary'] ?? ''),
            'member.slow_payer_marked' => 'marked a member as a slow payer',
            'member.slow_payer_lifted' => 'lifted a member\'s slow-payer mark',
            'loan.followup' => ($d['kind'] ?? '') === 'promise' ? 'recorded a promise to pay by ' . ($d['promise_date'] ?? '') : 'noted a follow-up on a late loan',
            'loan.reminded' => 'reminded a borrower of a late repayment',
            'loan.guarantors_warned' => 'told the guarantors of a late loan',
            'loan.months_changed' => 'changed how long a loan runs',
            'loan.guarantee_on_paper' => 'recorded a guarantee signed on paper',
            'auth.switched' => 'switched between their office and member accounts',
            'users.office_access' => 'changed a member\'s office access',
            'users.linked' => 'linked an office account to its owner\'s member account',
            'users.unlinked' => 'unlinked an office account from a member account',
            'transaction.entered_in_error' => 'removed an entry made by mistake (hidden from the member)',
            'transactions.imported' => 'imported ' . ($d['rows'] ?? '') . ' transactions from Excel' . (!empty($d['quiet']) ? ' (members not messaged)' : ''),
            'go_live.ticked' => 'marked a switch-over step done',
            'go_live.unticked' => 'marked a switch-over step not done',
            'dividend.posted' => 'credited the ' . ($d['label'] ?? '') . ' dividend',
            'dividend.reversed' => 'reversed a dividend or profit share',
            'profit_share.posted' => 'shared out the ' . ($d['year'] ?? '') . " investment profit ({$amount('pool')})",
            'investment.created' => 'added the investment "' . ($d['name'] ?? '') . "\" ({$amount('amount')})",
            'investment.updated' => 'changed an investment',
            'investment.return' => "recorded an investment return of {$amount('amount')}",
            'investment.return_reversed' => 'reversed an investment return',
            'investment.closed' => 'closed an investment',
            'transaction.recorded' => 'recorded a ' . str_replace('_', ' ', (string) ($d['type'] ?? 'entry')) . " of {$amount('amount')}",
            'transaction.reversed' => 'reversed an entry',
            'transaction.edited' => 'corrected an entry',
            'member.deleted' => 'deleted the member ' . ($d['name'] ?? '') . ' (added by mistake)',
            'savings_interest.paid' => 'paid out savings interest to ' . ($d['members'] ?? '') . ' members (' . (($d['method'] ?? '') === 'cash' ? 'cash' : 'into savings') . ')',
            'transaction.deleted' => 'deleted an entry made by mistake (the member was not told)',
            'cashbook.recorded' => 'recorded SACCO ' . ($d['kind'] ?? 'income or expense') . " of {$amount('amount')}",
            'cashbook.reversed' => 'reversed an income or expense entry',
            'user.created' => "added $role",
            'user.updated' => 'changed an account' . (isset($d['role']) ? "'s role" : (isset($d['status']) ? "'s status" : '')),
            'user.password_reset' => 'reset a password',
            'members.sign_in_slips' => 'made sign-in slips (new temporary passwords) for members',
            'users.imported' => 'imported ' . ($d['count'] ?? '') . ' members',
            'old_system.loans' => 'brought in ' . ($d['count'] ?? '') . ' running loans from the old system',
            'data.cleared' => 'cleared the SACCO data on the server, to bring real data in (a backup was saved first)',
            'old_system.payable' => 'brought in savings interest owed to ' . ($d['count'] ?? '') . ' members from the old system',
            'old_system.journal' => 'brought in the old system\'s opening journal (' . ($d['count'] ?? '') . ' lines)',
            'old_system.history' => 'brought in the old system\'s entries for reference (' . ($d['first_part'] ?? '') . ' in the first part)',
            'next_of_kin.saved' => 'updated next of kin',
            'member.exited' => 'closed a member\'s account',
            'notice.posted' => 'posted the notice "' . ($d['title'] ?? '') . '"',
            'notice.ended' => 'took down a notice',
            'settings.changed' => 'changed the SACCO rules',
            'password.changed' => 'changed their password',
            'platform.sacco_updated' => 'changed the SACCO\'s details',
            'platform.office_account_added' => "added $role",
            'platform.password_reset' => 'reset a password',
            'platform.user_status' => 'changed an account\'s status',
            'platform.user_role' => ($d['changes']['role']['to'] ?? '') === 'member'
                ? 'took away ' . ($d['name'] ?? 'someone') . "'s office access"
                : 'made ' . ($d['name'] ?? 'someone') . ' ' . (($d['changes']['role']['to'] ?? '') === 'super_admin' ? 'a super admin' : 'an admin'),
            'users.unlinked' => 'unlinked an office login from its member account',
            'platform.office_account_removed' => 'removed the office login ' . ($d['name'] ?? ''),
            'platform.migrated' => 'updated the system',
            'sacco.created' => 'set up the SACCO',
            'membership_fee.charged' => 'charged the ' . ($d['year'] ?? '') . ' fee to ' . ($d['count'] ?? '') . ' members',
            'membership_fee.collected' => 'took the ' . ($d['year'] ?? '') . ' fee from ' . ($d['count'] ?? '') . " members' savings",
            'membership_fee.paid' => "recorded a fee of {$amount('amount')} paid in cash",
            'membership_fee.waived' => 'waived a fee',
            'membership_fee.undone' => 'undid a fee payment',
            'bank_rec.started' => 'started a bank reconciliation',
            'bank_rec.completed' => 'completed a bank reconciliation',
            'bank_rec.reopened' => 'reopened a bank reconciliation',
            'bank_rec.deleted' => 'deleted a bank reconciliation in progress',
            'year.closed' => 'closed the books for ' . ($d['year'] ?? ''),
            'year.reopened' => 'reopened the books for ' . ($d['year'] ?? ''),
            'budget.saved' => 'set the budget for ' . ($d['year'] ?? ''),
            'settings.logo' => 'uploaded the SACCO\'s logo',
            'settings.logo_removed' => 'removed the SACCO\'s logo',
            'password.reset_requested' => 'asked for a password reset link',
            'password.reset' => 'chose a new password with a reset link',
            'password.reset_on_server' => 'had their password reset on the server (bin/reset-password.php)',
            'committee.added' => 'added a question for the committee: ' . ($d['topic'] ?? ''),
            'committee.changed' => 'changed the committee question "' . ($d['topic'] ?? '') . '"',
            'committee.decided' => 'recorded the committee\'s decision on ' . ($d['topic'] ?? '') . ': ' . ($d['decision'] ?? '')
                . (!empty($d['meeting']) ? " ({$d['meeting']})" : '') . (!empty($d['rule']) ? ". {$d['rule']}" : ''),
            'committee.reopened' => 'reopened the committee question "' . ($d['topic'] ?? '') . '"',
            'committee.deleted' => 'removed the committee question "' . ($d['topic'] ?? '') . '"',
            'two_step.enabled' => 'turned on two-step login',
            'two_step.disabled' => 'turned off two-step login',
            'user.unlocked' => 'unlocked an account',
            'transfer.posted' => "transferred {$amount('amount')} between accounts",
            'transfer.reversed' => 'reversed a transfer',
            'journal.posted' => "posted a journal entry of {$amount('amount')}",
            'journal.reversed' => 'reversed a journal entry',
            'account.created' => 'added the account "' . ($d['name'] ?? '') . '" to the chart of accounts',
            'account.updated' => 'changed an account in the chart of accounts',
            'backup.offsite_set' => 'changed where the nightly backup is emailed' . (!empty($d['password_changed']) ? ', and its password' : ''),
            'backup.offsite_sent' => 'sent a backup copy by email now',
            'backup.downloaded' => 'downloaded a backup of the database',
            default => str_replace(['.', '_'], [' ', ' '], $r['action']),
        };
    }

    /** The details worth reading in full: what a rule was and is now, the reason given... */
    public static function explain(array $r): string
    {
        $d = self::details($r);
        $lines = [];
        $show = fn ($v) => $v === null || $v === '' ? '—' : (is_scalar($v) ? (string) $v : json_encode($v));
        if ($r['action'] === 'settings.changed') {
            foreach ($d as $key => $change) {
                $lines[] = SettingsController::label((string) $key) . ': ' . $show($change['from'] ?? null) . ' → ' . $show($change['to'] ?? null);
            }
        } elseif (isset($d['before'], $d['after']) && is_array($d['before']) && is_array($d['after'])) {
            foreach ($d['after'] as $k => $v) {
                $was = $d['before'][$k] ?? null;
                // Lists (like the months a loan can be applied for) are compared and shown as text too
                $now = is_array($v) ? implode(', ', $v) : $v;
                $then = is_array($was) ? implode(', ', $was) : $was;
                if ((is_scalar($now) || $now === null) && (string) $then !== (string) $now && !in_array($k, ['id', 'updated_at', 'created_at'], true)) {
                    $lines[] = ucfirst(str_replace('_', ' ', (string) $k)) . ': ' . $show($then) . ' → ' . $show($now);
                }
            }
        } else {
            if (isset($d['changes']) && is_array($d['changes'])) {
                foreach ($d['changes'] as $k => $c) {
                    $lines[] = ucfirst(str_replace('_', ' ', (string) $k)) . ': ' . $show($c['from'] ?? null) . ' → ' . $show($c['to'] ?? null);
                }
            }
            foreach (['name' => 'Name', 'role' => 'Role', 'status' => 'Status', 'reason' => 'Reason', 'note' => 'Note', 'period' => 'Period', 'rate' => 'Rate %'] as $k => $label) {
                if (isset($d[$k]) && is_scalar($d[$k])) {
                    $lines[] = "$label: " . $d[$k];
                }
            }
        }
        return implode("\n", $lines);
    }

    /** Where in the office app the change can be seen */
    public static function link(array $r): ?string
    {
        $d = self::details($r);
        $id = $r['subject_id'] ?? null;
        return match ($r['subject_type'] ?? null) {
            'loan' => "/loans/$id",
            'user' => $r['action'] === 'user.created' || str_starts_with($r['action'], 'platform.') ? '/users' : "/members/$id",
            'dividend_run' => "/admin/dividends/$id",
            'payroll_batch' => "/admin/payroll/$id",
            'investment' => '/admin/investments',
            'loan_product' => '/admin/settings',
            'withdrawal' => '/admin/withdrawals',
            'cashbook' => '/cashbook/payments',
            'notice' => '/admin/notices',
            'transfer' => '/admin/transfers',
            'bank_rec' => '/accounts/bank-reconciliation',
            'membership_fee' => '/admin/membership-fees',
            'journal' => '/accounts/journal',
            'gl_account' => '/accounts/chart',
            'transaction' => isset($d['member']) ? '/members/' . $d['member'] : null,
            default => match (true) {
                $r['action'] === 'settings.changed' => '/admin/settings',
                str_starts_with($r['action'], 'loan.') => '/admin/loans',
                $r['action'] === 'users.imported' => '/users',
                $r['action'] === 'transactions.imported' => '/admin/transaction-import',
                str_starts_with($r['action'], 'membership_fee.') => '/admin/membership-fees',
                default => null,
            },
        };
    }

    private static function details(array $r): array
    {
        $d = $r['details'] ?? null;
        if (is_string($d)) {
            $d = json_decode($d, true);
        }
        return is_array($d) ? $d : [];
    }
}
