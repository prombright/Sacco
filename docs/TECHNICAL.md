# SMACON SACCO Management System: Technical Documentation

**Version:** 1.0, 21 November 2026
**Authors:** Bright Arinaitwe and Namara Rauben
**Repository:** github.com/prombright/Sacco (branch `main`)
**Live address:** https://staffsacco.stmark.sc.ug

This document is the system's reference for anyone who will maintain it, extend it or hand it on.
It covers the system from end to end:

- the technologies and how the code is laid out;
- how a request travels from the browser to the database and back;
- the database and how it changes over time;
- every module and the money rules each one follows;
- security, scheduled jobs, backups, deployment and testing;
- the decisions that the code alone does not explain.

Three appendices are generated from the code and the database, so they match this version
exactly. Appendix A lists every API route, Appendix B every database table and column, and
Appendix C every SACCO setting.

> **The repository is public.** Nothing in this document, and nothing committed to the
> repository, may contain a password, key, token or member's personal data. Secrets live only in
> `backend/.env` on each machine and on the server.

---

## Contents

1. [What the system is](#1-what-the-system-is)
2. [Technologies](#2-technologies)
3. [Repository layout](#3-repository-layout)
4. [Architecture and the life of a request](#4-architecture-and-the-life-of-a-request)
5. [Multi-SACCO tenancy](#5-multi-sacco-tenancy)
6. [The database](#6-the-database)
7. [Users, roles and rights](#7-users-roles-and-rights)
8. [Modules](#8-modules)
9. [The books (double-entry accounting)](#9-the-books-double-entry-accounting)
10. [Security](#10-security)
11. [Notifications and email](#11-notifications-and-email)
12. [Scheduled work](#12-scheduled-work)
13. [Backups and recovery](#13-backups-and-recovery)
14. [The front end](#14-the-front-end)
15. [Configuration](#15-configuration)
16. [Local development](#16-local-development)
17. [Testing](#17-testing)
18. [Deployment](#18-deployment)
19. [Command-line scripts](#19-command-line-scripts)
20. [Conventions and rules for changing the code](#20-conventions-and-rules-for-changing-the-code)
21. [Known issues and continuity notes](#21-known-issues-and-continuity-notes)
- [Appendix A: API routes](#appendix-a-api-routes)
- [Appendix B: Database tables](#appendix-b-database-tables)
- [Appendix C: SACCO settings](#appendix-c-sacco-settings)

---

## 1. What the system is

The SMACON SACCO Management System runs a staff savings and credit cooperative online.
St. Mark's School staff SACCO (SMACON) is the first SACCO on it. It replaced an older Microsoft
Access system, whose data was migrated in.

| Area | What it does |
|---|---|
| Members | Records, next of kin, bulk import from Excel, membership and subscription fees, exit, member cards and share certificates |
| Savings and shares | An append-only ledger with running balances: deposits, withdrawals by cheque, transfers, payroll deductions, edits and reversals |
| Payroll | Monthly payroll files (Excel/CSV) uploaded, checked, then posted as one batch; a deduction schedule for the payroll office |
| Loans | Products, eligibility (2 × savings), guarantors, approval, payout, month-by-month interest, top-ups, penalties, early settlement, arrears follow-up, collateral |
| Earnings | Dividends on shares, profit share from investments, interest on savings held for members |
| Books | A full double-entry general ledger rebuilt from the records, cash book, journals, bank reconciliation, budgets, year-end closing |
| Reports | Member, loan, arrears/PAR, income, trial balance, balance sheet, income statement, board pack, annual report; all to Excel, PDF and print |
| Communication | In-app messages (the bell), email copies, notices, monthly statements, members writing to the office |
| Control | Roles, maker-checker approvals, audit log, two-step login, usage monitoring, backups |
| Developer portal | The people who run the installation manage every SACCO on it |

Members use it from a browser or install it on their phone as a Progressive Web App (PWA).

---

## 2. Technologies

| Layer | Technology | Notes |
|---|---|---|
| Server language | **PHP 8.2** | Plain PHP with no framework and no Composer packages. `declare(strict_types=1)` everywhere |
| Database | **MySQL / MariaDB** (InnoDB, utf8mb4) | Strict SQL mode; money as `DECIMAL(15,2)`; time zone Africa/Kampala |
| Web server | **Apache** (XAMPP locally, cPanel live) | `.htaccess` rewrite rules route the API and the app |
| Front end | **Vue 3.5** + **TypeScript 5.6** | Single-page application, `<script setup>` components |
| Build tool | **Vite 5** | Dev server on port 5174 proxies `/api` to Apache |
| State | **Pinia 2** | Stores: `auth`, `dev`, `messages`, `office`, `theme` |
| Routing | **Vue Router 4** | 85 routes, guarded by role |
| Styling | **Tailwind CSS 3** + `style.css` | Design tokens in `tailwind.config.js`; Inter and Space Grotesk fonts (bundled, not from a CDN) |
| HTTP client | **Axios** (wrapped in `src/api.ts`) | Adds the CSRF header and turns errors into `ApiError` |
| Documents | **jsPDF** + **jspdf-autotable**, **xlsx** (SheetJS), **ExcelJS**, **qrcode** | PDFs, Excel files and QR codes are made in the browser |
| Icons | **Heroicons** | |
| Phone app | **PWA**: web manifest + service worker (`public/sw.js`) | Caches the app's own files only, never member data |
| Email | Own SMTP client (`Support/Mailer.php`) | No library; SMTP, PHP `mail()`, log-to-file or off |
| Two-step login | Own TOTP (RFC 6238) implementation | Works with any authenticator app |
| Backups | `mysqldump` + AES-256 zip (PHP `ZipArchive`) | Emailed off the server nightly |
| Version control | **Git** / GitHub | Deployed with cPanel Git Version Control |

There are no third-party PHP libraries at all. This was a deliberate choice: there is nothing to
update, nothing to audit from outside, and the code runs on any ordinary shared host.

The size of the code (November 2026):

- back end: about 17,000 lines of PHP;
- front end: about 23,000 lines of Vue and TypeScript;
- database: 7 platform migrations, 37 SACCO migrations, 48 tables;
- API: 228 routes.

---

## 3. Repository layout

```
.htaccess                 Routes /api to the PHP API and everything else to the built app; HTTPS; security headers
.cpanel.yml               cPanel "Deploy HEAD Commit": runs the server's deploy script
README.md                 Short introduction and the original money rules
docs/
  TECHNICAL.md            This document
  CONTRIBUTING.md         How we work together (branches, money code, style)
  DEPLOY.md               Older manual deployment notes (see section 18 for the current way)
backend/
  .htaccess               "Require all denied": nothing in backend/ is served except public/
  .env.example            Every setting the server reads, with explanations (copy to .env)
  bootstrap.php           Autoloader (Sacco\ -> src/), error handling, time zone
  routes.php              Every API route and who may call it
  public/index.php        The API's single entry point
  src/
    Config.php            Reads backend/.env (real environment variables win)
    Database.php          Connections: the platform DB and the current SACCO's DB
    Tenant.php            Which SACCO a request belongs to
    Http/                 Request, Response, Router
    Auth/                 Auth (sessions), DevAuth, Roles, OfficeAccess, Passwords, Throttle, Totp
    Controllers/          41 controllers, one per area
    Loans/                Loans (rules + engine), LoanMath, Credit, Reminders, Statements
    Support/              Ledger, Books, Approvals, Audit, Notify, Outbox, Mailer, Backup, OffsiteBackup,
                          Migrator, Money, Periods, Savings, SavingsInterest, Earnings, Settings, ...
  database/
    platform/             001-007: SQL for the platform tables
    tenant/               001-037: SQL for each SACCO's tables
  bin/                    Command-line scripts (section 19)
  tests/run.php           The money-rules test suite (section 17)
  storage/                Not in git: sessions, backups, logos, photos, mail
frontend/
  index.html, vite.config.ts, tailwind.config.js, tsconfig.json, package.json
  public/                 sw.js, brand/ (logos, icons, theme-init.js, splash.js)
  src/
    main.ts, App.vue, router.ts, api.ts, types.ts, style.css
    layouts/              AppLayout (SACCO app), DevLayout (developer portal)
    pages/                Screens: member pages at the top level; admin/, accounts/, loans/, withdrawals/, dev/
    components/           Shared pieces (PageHeader, ReportView, Modal, MonthChart, ChatThread, ...)
    stores/               Pinia stores
    *.ts                  Helpers: money, exporters (PDF/Excel), payroll file reading, imports, receipts, documents, i18n
tools/old-system/         Scripts used once to read the old Access database for the migration
```

---

## 4. Architecture and the life of a request

The system has two parts that talk only through JSON over HTTPS:

```
 Browser / phone (Vue SPA, PWA)
        |  HTTPS, JSON, session cookie + X-CSRF-Token header
        v
 Apache  .htaccess
   /api/...           -> backend/public/index.php  (the API)
   /assets, /brand    -> frontend/dist/...          (built files)
   anything else      -> frontend/dist/index.html   (the app; Vue Router takes over)
        |
        v
 public/index.php -> bootstrap.php -> Router (routes.php) -> guards -> Controller -> Response (JSON)
                                                                  |
                                       Database::platform()  +  Database::sacco()  (PDO, MySQL)
```

### 4.1 Steps of one API request

1. **Apache** sends `/api/...` to `backend/public/index.php`. On the live server it first sends
   any plain-HTTP request to HTTPS.
2. **`index.php`** does the following:
   - sets the API's security headers (section 10);
   - loads `bootstrap.php` (autoloader, `.env`, time zone `Africa/Kampala`, error handler);
   - starts the session, using a separate cookie for the developer portal;
   - hands the request to the router.
3. **`Router`** does the following:
   - matches the method and path against `routes.php` (`{id}` matches digits only);
   - applies the route's guards in order:
     1. signed in, unless `'auth' => false`;
     2. has changed the temporary password, unless `'before_password' => true`;
     3. role (`'roles' => [...]`);
     4. `'members_only'`;
     5. the area right (`'can' => 'money'`, etc.);
     6. developer (`'dev' => true`);
   - checks the CSRF token on every signed-in `POST`, `PATCH`, `PUT` and `DELETE`.
4. **`Tenant`** picks the SACCO's database (section 5).
5. **The controller method** reads input through `Request` and checks it. Money changes run
   through `Ledger`, `Loans`, `Books`, etc. inside one database transaction, and are written to
   the audit log.
6. **`Response`** returns either `{ "success": true, "data": ... }` or
   `{ "success": false, "message": "...", "errors": {...} }`:
   - a `LedgerException` (a rule the user broke) becomes HTTP 422 with its message;
   - any other error becomes HTTP 500 with a generic message, unless `APP_DEBUG=true`.

### 4.2 Route guards in `routes.php`

The file defines short names for the usual guards:

| Name | Meaning |
|---|---|
| `$admins` | Office accounts: super admin, admin and staff. `Roles::allows` lets staff through wherever admin is allowed, for viewing |
| `$edit('area')` | Office, and the user must hold the right for that area: `members`, `money`, `loans` or `notices` (`Roles::can`) |
| `$super` | Super admin only |
| `$members` | Members only: their own money. Office accounts are refused |
| `$dev` | The developer portal |
| `'auth' => false` | Public: login, the SACCO's name and look, public loan calculator, password reset |

Appendix A lists every route with its guard.

---

## 5. Multi-SACCO tenancy

One installation can serve many SACCOs. Each SACCO has its **own database**. A **platform
database** lists the SACCOs and holds what belongs to the installation rather than to any SACCO.

| Platform table | Holds |
|---|---|
| `saccos` | Each SACCO: code, name, short name, database name, web address, colours, logo, login picture, about text |
| `developers` | The people who run the installation (developer portal accounts) |
| `platform_audit` | What developers did |
| `login_throttle` | Failed logins per internet address (all SACCOs) |

`Tenant` decides which SACCO a request belongs to, in this order:

1. the signed-in session (the SACCO chosen at login);
2. the web address (`saccos.domain`);
3. `DEFAULT_SACCO_CODE` in `.env`.

`Tenant::actAs($sacco, fn)` runs code against one SACCO. The command-line scripts use it to go
through every SACCO in turn.

**Today there is one SACCO, so one database holds both.** On the live server and locally,
`PLATFORM_DB_NAME` and the SMACON row's `db_name` point to the same database. The platform
tables and the SACCO tables sit side by side in it.

`bin/create-sacco.php`, or the developer portal, adds a second SACCO with its own new database.
`SaccoSetup` does the work: the platform row, a database with every tenant migration applied,
and a first super admin with a temporary password.

---

## 6. The database

### 6.1 Rules the whole schema follows

- **Money is never a float.**
  - Columns are `DECIMAL(15,2)`.
  - PHP handles amounts as whole cents in an `int` (`Support/Money.php`). The largest amount is
    `Money::MAX`.
  - Display rounds to whole shillings.
- **Balances are never edited directly.** A member's savings and shares balance is the running
  balance on their latest row in `transactions`. Everything is added; mistakes are reversed by a
  new row. The super admin's edit and delete (section 8.3) recompute the running balances after
  the changed row with `Ledger::rebalance`.
- **Strict SQL mode.** `Database.php` sets the session `sql_mode` so that the local and live
  servers behave the same. Invalid dates or truncated values are errors, not warnings.
- **Foreign keys** are used throughout (Appendix B shows them as `→ table.column`).
- **Time zone:** PHP and the MySQL session both use `Africa/Kampala` (UTC+3).

### 6.2 Migrations

The schema is built only by numbered SQL files:

- `backend/database/platform/NNN_name.sql` for the platform tables;
- `backend/database/tenant/NNN_name.sql` for each SACCO's tables.

`Support/Migrator.php` (run by `bin/migrate.php`) applies the files that a database has not had
yet. It records each file in that database's `schema_migrations` table, with the file name and
when it was applied. It applies the platform files to the platform database, then the tenant
files to every SACCO's database.

> **A committed migration is never edited.** Every change, even a fix to an earlier migration, is
> a new file with the next number. The live database has already run the old file and would never
> see an edit.

Migrations that change data (not just structure) are written so that running them on a database
that already has the change does no harm.

| No. | Tenant migration | What it added |
|---|---|---|
| 001 | users_and_auth | Users, roles, temporary passwords, password history, login log, audit log, settings |
| 002 | ledger | `transactions`: savings and shares with running balances |
| 003 | loans | Loans, instalments, repayments, guarantors |
| 004 | withdrawals_and_payroll | Withdrawal requests and cheques; payroll batches |
| 005 | loan_membership_rules | Months saved and months of membership before borrowing or guaranteeing |
| 006 | dividends | Dividend runs |
| 007 | products_kyc_finance | Loan products, member details (ID, birth date, department...), next of kin, cash book, penalties, early settlement |
| 008 | notifications | The bell |
| 009 | withdrawal_fee_min_balance_shares | Withdrawal fee, minimum savings, minimum shares |
| 010 | investments_profit_share | Investments, returns, sales, profit-share runs |
| 011 | accounting | Chart of accounts, journal entries and lines |
| 012 | membership_fees | Membership fee charges and payments |
| 013 | admin_permissions | The area rights (`admins_can_*`) |
| 014 | bank_reconciliation | Bank reconciliations and the ticked entries |
| 015 | two_step_sign_in | TOTP secrets and used steps |
| 016 | loans_cash_accounts_year_end_budgets | Top-ups, several bank/cash accounts, closed years, budgets |
| 017 | credit_reminders_photos | Credit standing, reminders sent, profile photos |
| 018 | messages_password_reset_committee | Email copies of messages, password reset tokens, committee questions |
| 019 | old_system_import | Old-system loans, savings interest owed, the old transaction history |
| 020 | fees_membership_subscription | Membership fee (once) and the yearly subscription as separate kinds |
| 021 | processing_fee_types | Processing fee flat or a percentage, per product |
| 022 | loan_securities | Collateral (land titles, logbooks) |
| 023 | transaction_imports | Dated transactions from Excel, and undoing an import |
| 024 | member_welcome | The welcome tour |
| 025 | committee_rules_nov | Committee decisions of November 2026: withdrawal fee on top, processing fee from savings, guarantors only for the uncovered part, "entered in error" |
| 026 | linked_accounts | Linking an office account to a member |
| 027 | office_via_member | Office accounts that are reached from a member's own login |
| 028 | promoted_members | Members given office rights |
| 029 | slow_payer_mark | The office's slow-payer mark, with a reason |
| 030 | approvals | Maker-checker requests |
| 031 | loan_followups | Arrears notes, promises to pay, guarantors told |
| 032 | fee_at_approval | Processing fee taken at approval, with refunds |
| 033 | rolling_loans | The month-by-month loan engine (`capitalised`, `short`, `demanded`, `paid_in_month`, `balance_after`; setting `loan_rolling_from`) |
| 034 | savings_interest | Savings interest earned each month and held; GL account 5070 |
| 035 | staff_role | The Staff role. Admins who could change nothing became Staff |
| 036 | savings_interest_payouts | Paying savings interest in cash or into savings; transaction type `interest` |
| 037 | office_chat | Members writing to the office |

The platform migrations are:

- 001 `saccos`;
- 002–004 and 007: each SACCO's look (colour, logo, login picture, about text);
- 005 developers and the platform audit log;
- 006 the login throttle.

### 6.3 The main tables, by area

| Area | Tables |
|---|---|
| People | `users` (including the two-step login columns `totp_*`), `next_of_kin`, `password_history`, `password_resets`, `login_log`, `member_exits` |
| Savings and shares | `transactions` (savings and shares, with running balances), `transfers`, `withdrawal_requests`, `payroll_batches` |
| Loans | `loan_products`, `loans`, `loan_installments`, `loan_payments`, `loan_payment_allocations`, `loan_guarantors`, `loan_charges` (penalties), `loan_securities`, `loan_followups`, `loan_reminders` |
| Earnings | `dividend_runs`, `investments`, `investment_returns`, `savings_interest`, `savings_interest_payouts`, `old_system_interest_payable` |
| Books | `gl_accounts`, `journal_entries`, `journal_lines`, `cashbook`, `bank_reconciliations`, `bank_rec_items`, `closed_years`, `budgets` |
| Fees | `membership_fees` |
| Communication | `notifications` (also each message's email copy and its state), `notices`, `office_messages` |
| Control | `audit_log`, `approvals`, `committee_questions`, `settings`, `schema_migrations`, `old_system_history` |
| Platform | `saccos`, `developers`, `platform_audit`, `login_throttle` |

Appendix B lists every column of every table.

---

## 7. Users, roles and rights

### 7.1 Roles

| Role | What it may do |
|---|---|
| **Developer** | Not a SACCO user. Signs in at `/devportal` with an account in the platform `developers` table, made only with `bin/create-developer.php`. Sees and looks after every SACCO: its details and look, its office logins, passwords, roles and updates |
| **Super admin** | Everything in the SACCO: the rules (Setup), the books, edits and deletions, approvals, office rights |
| **Admin** | Runs the SACCO day to day. Sees everything; approves loans by role; changes things only in the areas the super admin opened to admins |
| **Staff** | Sees everything the office sees and downloads reports. Changes and approves nothing |
| **Member** | Their own savings, shares, loans, guarantees, statements, messages |

The rights for each area are in `Roles::PERMISSIONS` and the settings `admins_can_members`,
`admins_can_money`, `admins_can_loans` and `admins_can_notices`. A super admin always has them.
An admin has one only when the super admin turned it on.

### 7.2 Office accounts, and the main super admin

Office work is done from an **office account**, separate from the member account, so that the
office's actions on money are never mixed with the person's own savings. Office accounts cannot
borrow or guarantee.

- **Office access through a member** (`users.office_via_member = 1`, `Auth/OfficeAccess.php`).
  When a member is given the Admin or Super admin role, they keep their own login. A linked office
  account is created quietly for them, and they move between the two with the round switch in the
  top bar.
- **The main super admin** (`role = super_admin`, `office_via_member = 0`) is made in the
  developer portal. It is a login of its own, never linked to a member, and it has no switch. Its
  job is to give members the Super admin or Admin role and take it away. It is **hidden**:
  - it is left out of every office list;
  - nobody in the office can edit, reset or unlock it;
  - wherever its name would appear ("done by", "approved by") the system shows
    "System administrator" (`Roles::isMain`, `Roles::MAIN_NAME`, `Roles::shownNameSql`).
- **A member super admin** can give and take away the **Admin** role only.
- **The developer portal** can do all of the following:
  - create, reset, suspend and delete office logins;
  - link a login to a member;
  - give anyone any role.

  Nothing in the SACCO app itself creates office logins or links accounts.

> **Rule for new code:** any query that shows the name of the person who did something must use
> `Roles::shownNameSql()` (or `Ledger::SELECT`, which already does), so that the main super admin
> stays hidden.

### 7.3 Who approves a loan

These rules are in `Loans::approvalNeeds` and `Loans::cannotDecide`:

| Loan | Approved by |
|---|---|
| Up to the borrower's own savings | A super admin |
| Above the borrower's savings, or to a member who is also a super admin | An admin. A super admin may step in on these; the main super admin may approve any loan |
| Anyone's own loan, or a loan they guarantee | Never the same person |

---

## 8. Modules

Each module below names its controller(s) and the classes that hold its rules. "Office" means
super admin, admin and staff together.

### 8.1 Sign-in and accounts (`AuthController`, `PasswordResetController`, `TwoStepController`, `Auth/*`)

- **Logging in.** People sign in with their email or employee number and a password. A member's
  phone may "keep me signed in" for 30 days (`Auth::REMEMBER_SECONDS`).
- **Temporary passwords.**
  - Every new user and every reset gets its own random password (`Passwords`), shown once to the
    person who made it.
  - It must be changed at first login: until then only `before_password` routes work.
- **Password rules.**
  - At least 8 characters, letters and numbers.
  - Not the person's email or employee number.
  - Not one of their last 5 (`password_history`).
- **Locking.**
  - Five wrong passwords lock an account for 15 minutes; an office account can unlock it
    (`UsageController::unlock`).
  - Thirty failures from one internet address in 10 minutes slow that address down (`Throttle`).
    The limit is generous because a whole school shares one address.
- **Forgot password.**
  - The link is emailed, works once and lasts one hour.
  - The reply is the same whether or not the email exists, so nobody can use it to find out who is
    a member.
- **Two-step login.**
  - A six-digit code from an authenticator app (TOTP, 30-second steps, one step of clock drift
    allowed).
  - A used step cannot be replayed (`users.totp_last_step`). Recovery codes cover a lost phone.
  - It is optional for each account. The office's Usage page shows who has it on.
- **Changes take effect at once.** The session holds only the user's id and SACCO. The user row is
  read again on every request, so a suspension, role change or password change takes effect
  immediately. A password changed elsewhere ends older sessions.

### 8.2 Members (`UserController`, `MemberDetailsController`, `MemberImportController`, `MemberExitController`, `PhotoController`)

- **Records.** Each member has:
  - name, employee number (the account number), email, phone;
  - national ID, date of birth, gender, department, position, address;
  - "member since", and a profile photo.
- **Next of kin.** Who receives the savings and shares if the member dies. The shares must add up
  to 100%.
- **Import from Excel.** Every row is checked first. The import saves everything or nothing, in
  one transaction. Each new member gets a temporary password and their opening savings and share
  balances. The office downloads everyone's sign-in details afterwards.
- **Photos.** Every upload is redrawn as a 400 × 400 JPEG. Nothing hidden in the file is kept
  (camera details, location).
- **Leaving the SACCO.**
  - Allowed only when the member owes nothing and guarantees nobody.
  - Savings and shares are paid out by cheque, both accounts go to zero, and the account is marked
    "left".
- **Deleting a member** (super admin only). For a member added by mistake or twice.
  - It is allowed only when the member has **no money history**: no entries, loans, guarantees,
    transfers, withdrawals, fees paid, savings interest or exit. Anyone with records keeps them, and
    their account is closed instead (member exit).
  - A member who is a super admin must have that role taken away first. Their Admin or Staff office
    access goes with them.
  - The audit log keeps who they were.
- **Who manages whom.** Admins manage members. Only a super admin manages office accounts
  (`Roles::canManage`), within the limits of section 7.2.

### 8.3 Savings, shares and the ledger (`TransactionController`, `TransferController`, `WithdrawalController`, `Support/Ledger`, `Support/Savings`)

**`Ledger` is the only way money moves.** Every posting does the following:

1. locks the member's row (`SELECT ... FOR UPDATE`), so two postings at once queue up instead of
   reading the same old balance;
2. refuses anything that would take a balance below zero;
3. writes a `transactions` row with the new running balance.

The two accounts are `savings` and `shares`.

| Movement | How it is made |
|---|---|
| Deposit, share purchase | An office entry, a payroll batch, or an Excel import of dated transactions |
| Withdrawal | The member asks online → an office person approves → the cheque is recorded; only then does money leave savings |
| Transfer | Savings to own shares; savings to another member's savings or shares |
| Charge, fee | Membership fee or subscription taken from savings; loan processing fee; withdrawal fee |
| Adjustment, opening balance | Corrections and balances brought in at go-live |
| Dividend, profit share, savings interest payout | From the earnings runs (section 8.7) |

**One sum split** (`LoanController::recordSplit`, `POST /api/members/{id}/payment`, page
"Record a payment"). A sum a member paid in is split into savings and shares deposits and one loan
repayment (principal + interest typed separately, posted as one payment the engine splits as
usual). The parts must equal `total` or nothing is saved; all parts go in one transaction, gated by
`approval_limit` on the total; the member gets one message. A loan part needs the loans right.

**Correcting a mistake.** There are four ways:

- **Reverse.** A new opposite entry. Both stay visible.
- **Entered in error.** A reversal marked `in_error`. The member sees neither the mistake nor the
  correction.
- **Edit** (super admin, entry types in `Ledger::FIXABLE`: deposit, withdrawal, adjustment,
  opening balance).
  - The amount or date changes in place.
  - Running balances after it are recomputed (`Ledger::rebalance`).
  - The member is told.
  - The audit log keeps the old and new values.
- **Delete** (super admin only, any entry, `Support/Erase`). The record goes as if never made,
  with everything that came from it, then every balance touched is recomputed
  (`Ledger::rebalance`, which refuses, undoing all, if a balance would go below zero) and every
  loan touched is worked out again (`Loans::applyPayments`). The member and guarantors are not
  told; office accounts get the usual accountability note and the audit log keeps the details and
  the list of what went (`removed`).
  - A reversal pair goes together.
  - One side of a transfer takes the whole transfer, both sides and the loan repayment it made.
  - A paid withdrawal, or its fee charge, takes the whole withdrawal request and its fee.
  - A fee paid from savings: the fee row is unpaid again. Interest paid into savings: the payout
    row goes, so the interest is held again. A loan fee: the loan no longer counts it as charged.
  - `DELETE /api/loan-payments/{id}`: a repayment with its reversal (or its transfer). Deleting a
    "Paid off early" repayment puts back the waived interest (`interest = original_interest`) and
    clears `settled_early_on`. The repayment a top-up made on the old loan can't be deleted alone.
  - `DELETE /api/loans/{id}`: the whole loan, with its schedule, repayments, allocations,
    reminders, charges, guarantors, securities, follow-ups, notifications linking to it, pending
    approvals on it and its processing fee. For a paid-out top-up, the old loan's clearing
    repayment goes and its waived interest is put back, so it opens again as it was. A loan a
    top-up cleared can't be deleted while the top-up stands.
  - All deletes need a reason, respect closed years (`Periods::check`), never touch the deleter's
    own account, and above `approval_limit` wait for a second person (`Approvals::gate`).
  - Tests: "Deleting (the super admin's undo)" in `backend/tests/run.php`.

**Savings rules** (`Support/Savings`):

- A minimum balance (20,000) must always stay in savings.
- Savings promised to guarantee someone's loan, or already asked for in a withdrawal, cannot be
  moved.
- The withdrawal fee is 3%, on top of the amount: the cheque is the amount asked for.
- Shares cost 40,000 each, and every member must hold at least 5. Shares cannot be reduced below
  that except when the member leaves.

**Office rule.** An office person never records or reverses entries on their own member account.
Another person must do it.

**Receipts** (`ReceiptController`). Every movement has a receipt whose number comes from the
record itself:

- `RCT-T…` for a savings or shares entry;
- `RCT-L…` for a loan repayment;
- `RCT-F…` for a fee paid in cash.

A receipt can therefore always be printed again and always matches.

### 8.4 Payroll (`PayrollController`, `frontend/src/payroll.ts`)

1. The **browser** reads the payroll Excel/CSV file:
   - it finds the header row by itself (title rows above it are fine);
   - it matches columns by name (`COLUMNS` in `payroll.ts`);
   - it skips blank and TOTAL lines.

   It sends rows of `{ account_no, name, savings, shares, loan, loan_no }`.
2. The **server** checks every row against the members and their loans. Nothing is saved yet.
3. **Posting** saves the whole batch in one transaction, all or nothing:
   - savings and share deposits go through `Ledger`;
   - loan repayments go through the loan engine.

   A posted batch can be reversed as a whole. A batch can be posted "quietly" (no messages) when
   catching up old months, and to a chosen money account.
4. Two outputs serve the payroll office:
   - the **deduction schedule**: what each member should have deducted next month, using each
     loan's `demanded` amount;
   - **shortfalls**: who was deducted less than asked.

When the SACCO's real payroll sheet has different column headings, add them to `COLUMNS` in
`payroll.ts`. Nothing else needs to change.

### 8.5 Loans (`LoanController`, `ProductController`, `LoanSecurityController`, `ArrearsController`, `Loans/*`)

#### Products

Each loan product has its own:

- interest rate (1% a month, reducing balance, for the normal loan);
- longest term;
- limit;
- processing fee (flat or a percentage; 10,000 flat today);
- guarantor rules;
- how many may be open at once.

Changing a product affects new applications only. Every loan keeps the terms it was given.

#### How much a member may borrow (`Loans::eligibility`)

```
limit = to_clear + multiplier × slow_payer_percent × max(0, savings − owed)
```

- `multiplier` is 2 (`savings_multiplier`), so a member with no loan may borrow 2 × savings.
- `owed` is what they still owe on open loans.
- A **top-up** loan first clears the old loan. `to_clear` is that amount, and the new money on top
  is 2 × (savings − owed).
- A member the office marked as a **slow payer** gets `slow_payer_limit_percent` of the usual
  limit (`Credit`).
- A borrower must have saved for `loan_min_member_months`, and a guarantor been a member for
  `guarantor_min_member_months` (both set in Setup; 0 = no wait).

#### Guarantors

- Guarantors cover only the part of the loan that the borrower's own free savings do not cover
  (`Loans::coverNeeded`, on `self_cover` = min(loan, free savings) at application).
- What is **held** behind the borrower's own loan (`Loans::heldForOwnLoans`) is the loan over the
  product's savings multiplier (half at 2x: a 1,000,000 loan holds 500,000), at most `self_cover`,
  shrinking as the principal is repaid. So 2,000,000 saved with a 1,000,000 loan leaves 1,500,000
  free to guarantee. Pledges never reduce the borrowing limit (`Loans::eligibility`).
- A member with no free savings can't be asked to guarantee (`LoanController::cannotGuarantee`):
  `GET /api/members/search?for=guarantee` flags them (`unavailable`, never amounts) and the
  picker greys them out; the shared guarantor check refuses them on apply, add, replace and paper
  guarantees.
- A loan no bigger than the borrower's savings needs no guarantor. Otherwise at least one is
  needed.
- A loan within the member's own savings has **no guarantors at all**: the application skips the
  step and nobody is asked.
- One guarantor is enough when they cover what is needed. A guarantor accepts or declines online,
  and may agree to less than asked. Accepting ties up that much of their free savings, never more
  than the loan still needs.
- When a guarantor agrees to less or declines, the borrower is told how much still needs a
  guarantor (`Loans::guaranteeShortfall`, `unasked`) and asks another member from the loan page.
- Once the loan is covered it goes to the office, and anyone asked who has not answered is
  released and told (`Loans::advance`).
- What is held goes down as the borrower repays, and is released when the loan closes.

#### The life of a loan

```
pending_guarantors -> pending_approval -> approved (fee taken) -> active (paid out) -> closed
                                     \-> rejected      \-> cancelled
```

- **The processing fee** comes off the borrower's savings at approval. It is refunded if the loan
  is rejected or cancelled before payout.
- **Payout** creates the repayment schedule (`LoanMath`): equal monthly instalments, interest on
  the reducing balance, rounded up to whole shillings, with the last instalment taking what is
  left so that the principal adds up exactly.
- **Repayments** come from payroll, a cash or bank payment, or savings. Each is split into
  penalties, interest and principal.
- **Penalties.** A percentage of what is late, at most once a month per loan. The office can waive
  them.
- **Paying off early.** Interest is charged only up to the current month.
- **Collateral** (land titles, logbooks) is recorded and marked returned when the loan is repaid.
- **Approval letters** are made as PDFs in the browser, while a loan is approved and waiting for
  its cheque.
- **The loan form.** When a loan approved in this system is paid out, the member is sent a message
  (and its email copy) with the monthly payment, the first and last due dates and the total to
  repay, and their loan page offers the loan form (PDF, `documents.ts: downloadLoanForm`): the
  SACCO's letter addressed to them, the loan and its terms, who approved and paid it out, the
  guarantors, every payment by due date as set at payout, and signature lines. The data comes
  from `GET /api/loans/{id}/form` (`LoanController::formData`). The office finds every form under
  Loans > Loan forms (`GET /api/loan-forms`). Loans brought in from the old records have none.

#### The month-by-month engine (`Loans::applyPayments`)

This applies to loans from `loan_rolling_from`, set to 2026-11-01. Each month:

1. Interest is charged on the month's opening balance.
2. The month asks for (`demanded`) the equal payment that clears the balance by the loan's fixed
   end date.
3. What is paid in the month (`paid_in_month`) goes to interest first, then principal.
4. **Paid short:** at month end the unpaid interest is added to the principal (`capitalised`), and
   the balance is spread again over the months left. The month stays **behind** (`short`) until a
   later month is paid in full.
5. **Paid more:** the extra cuts the principal, so the next month asks less.
6. `balance_after` records what is owed at the month's end.

Some points that matter when working with it:

- Months before `loan_rolling_from` keep the old fixed schedule. This protects loans from the old
  system, whose past repayments came in as one lump.
- "Paid" in every report means money actually paid. It never includes interest added to the
  principal (`interest_added` is shown separately).
- `Loans::LATE` and `Loans::LATE_AMOUNT` are the one SQL definition of a late instalment. Arrears,
  PAR, credit standing and reminders all use them.
- `Loans::recalculateAll` runs every day (section 12), so months that end are closed even when no
  payment arrives.
- `bin/rebuild-loans.php` rebuilds every loan's schedule from its repayments, and
  `bin/cap-loan-months.php` caps the months of imported loans. Run them only on purpose.

#### Credit standing (`Loans/Credit`)

The record comes from the member's last 12 instalments that have fallen due:

- how many were paid within 7 days of the due date, and how many later;
- the longest delay;
- how many are unpaid now.

It informs the office and changes nothing by itself. Only the office's slow-payer mark, given
with a reason, cuts the limit. Repayments come off salaries, so a late one is often not the
member's doing.

#### Arrears follow-up (`ArrearsController`)

Every late loan is listed with notes, promises to pay, reminders and guarantors told. Guarantors
can be told automatically after a set number of days. This is off until the committee sets it.
Portfolio-at-risk (PAR) is reported by age band.

### 8.6 Fees (`MembershipFeeController`)

- **Membership fee:** 25,000, paid once.
- **Annual subscription:** 20,000 a year.
- Each is charged to the active members who owe it. It is then taken from savings, paid in cash
  (with a receipt), or waived.

### 8.7 Earnings: dividends, profit share, savings interest

**Dividends** (`DividendController`):

- They are paid **on shares only**. The rate is `dividend_rate_percent`.
- Each member's share balance at the end of the record date earns the rate, rounded down to whole
  shillings, credited to shares.
- The office previews the run, posts it, and can reverse it as a whole.

**Investments and profit share** (`InvestmentController`, `Support/Earnings`):

- The super admin records investments (for example a unit trust), their returns, and any sales
  (with the gain or loss).
- The year's profit is shared among members in proportion to their average month-end savings
  (or year-end savings, by setting), credited to savings.
- Members see estimates on their dashboard during the year.

**Savings interest** (`SavingsInterestController`, `Support/SavingsInterest`):

- The super admin sets a rate per year (earned a twelfth each month) or per month.
- At each month end every member earns it on that day's savings, rounded down.
- It is **held apart**: it does not count for loans or withdrawals.
- What the old system owed members in savings interest is held the same way. The amount held is
  old payable + earned − paid out.
- The super admin pays it out, member by member or all at once:
  - **in cash:** it leaves the SACCO's money;
  - **into savings:** a transaction of type `interest`, which counts for loans and withdrawals from
    then on.
- It runs by itself (`SavingsInterest::runIfDue`) on the daily run.

### 8.8 Statements and reports (`ReportController`, `MonthlyStatementController`, `TransactionController::ledger`, `Loans/Statements`)

- **The member statement** (`StatementPrintPage`, `TransactionController::ledger`): one ledger, laid
  out the way the old system printed it, for any period. Members open it as "My statement"; the
  office opens it from a member's Documents menu and from the monthly statements. It shows:
  - every entry on shares, savings and loans in date order, with the running savings balance
    (Run Bal), loan interest still owed (Run Int.) and loan plus interest owed (Ln + Int.);
  - the old system's history, entry by entry, running on into the new;
  - in the Interest column, the savings interest **held** for the member: each month's interest,
    what the old system owed, and payouts (in cash, or into savings, which also shows in the
    Savings column). "Savings interest held" at the top is what is held at the end of the period;
  - the period's totals, on screen, in PDF and in Excel.
- **Monthly statement:** each member's month in a few lines. It is sent automatically on the first
  daily run of a month when the office has turned it on, and the office can print it.
- **Reports:**
  - member summary;
  - loans, arrears and PAR, guarantees;
  - savings and shares;
  - income (section 8.9);
  - trial balance, balance sheet, income statement;
  - account ledger, monthly loan interest;
  - budget against actual;
  - board pack, annual report.
- **Report shape.** Every report returns `{ title, subtitle, columns, rows, totals }`. One Vue
  component (`ReportView`) shows any report and turns it into Excel, PDF or print. Adding a report
  means one method in `ReportController` and one line in the list of reports.

### 8.9 Income (`ReportController::income`, `accounts/IncomePage.vue`)

The SACCO's own income, one card per source:

- membership fees;
- annual subscriptions;
- loan processing fees;
- loan interest (as the books earn it);
- investment returns.

Each card opens what is behind it: who paid, when, on which loan or investment, month by month.
Amounts brought in from the old records are counted on the day they were brought in.

### 8.10 Approvals: maker-checker (`ApprovalController`, `Support/Approvals`)

1. **Which requests wait.** An entry, reversal, transfer, cash book entry or journal **at or above
   `approval_limit`** is not carried out when it is made. It waits in Approvals.
2. **Who may approve.** A second office person with the right for that area approves or rejects
   it. Nobody approves their own request or one on their own money.
3. **What happens on approval.** The request is replayed exactly as it was made
   (`Request::replay`), in the approver's name.
4. **Requests that already have two steps.** Withdrawal cheques and loan payouts above the limit
   already have two steps (approve, then pay). There, the two steps must be done by two different
   people (`Approvals::sameApprover`).

`approval_limit = 0` turns this off.

### 8.11 Communication (`NotificationController`, `NoticeController`, `OfficeChatController`, `Support/Notify`)

- **The bell / Messages:**
  - members hear about their own money: deposits, withdrawals, repayments, dividends, changes the
    office made;
  - office accounts hear about every change a super admin makes, so nobody changes the rules or the
    books unseen.

  Each message can also be emailed (section 11).
- **Notices:** the office posts notices (AGM dates, new rules) on every member's dashboard.
- **Write to the office:** each member has one conversation with the office.
  - Members see the answers as from "SACCO office".
  - Inside the office the inbox shows who answered.
  - Super admins and admins answer and hear of each new message; staff can read but not answer.
    Nobody answers their own conversation. The member hears of each answer.
  - Members reach it from "Write to the office" on their dashboard and in the menu.

### 8.12 The office's own books and controls (`CashbookController`, `BankRecController`, `FinanceController`, `AccountingController`)

See section 9.

### 8.13 Committee, go-live, usage, audit

- **Committee** (`CommitteeController`): open rule questions. Each one says what the system does
  meanwhile (read live from Setup). Once decided, it records what was decided, at which meeting,
  and the value applied to the setting.
- **Go-live checklist** (`GoLiveController`): the switch from the old system. Each step is worked
  out from the records where it can be, and ticked by hand where only a person knows.
- **Old-system import** (`OldSystemImportController`, `TransactionImportController`,
  `tools/old-system/`): brought the following in from the Access database:
  - each borrower's loan as it stood;
  - savings interest owed;
  - an opening journal;
  - the old transaction history;
  - dated transactions after the balance date, which can be undone as an import.
- **Usage** (`UsageController`): who uses the system, when and on what; failed logins; how well
  accounts are protected (two-step, temporary passwords).
- **Audit log** (`Support/Audit`, `Support/AuditView`):
  - It records who did what, to what, from which address. Rows are only added, never changed.
  - `AuditView` turns it into words for the office, the committee and the auditors, and flags what
    needs a look (reversals, rule changes, roles).

### 8.14 Setup: the SACCO's rules (`SettingsController`)

Every money rule is a row in the `settings` table, so it changes without code: rates, limits,
fees, share price, minimum balance, approval limit, area rights and more. Admins can see the
rules; only a super admin changes them, and every change is audited and announced to the office.
Appendix C lists every setting.

The SACCO's name, colours, logo and login picture are in the platform `saccos` row. The developer
portal changes them, and the logo appears on every PDF.

### 8.15 The developer portal (`DevController`, `Auth/DevAuth`, `pages/dev/*`)

At `/devportal`, with its own session cookie, separate from SACCO logins. It is limited to
`DEV_ALLOWED_IPS` when that setting is used. It can:

- see every SACCO: its figures, people and activity;
- change a SACCO's details and look;
- manage office logins: create, reset, suspend, delete, link to a member, set roles; create the
  main super admin;
- add new SACCOs;
- see the platform audit (`platform_audit`).

Developer accounts are made only from the command line with `bin/create-developer.php`. There is
no screen that creates one.

### 8.16 Public pages (`PublicController`)

What anyone may see before logging in:

- the SACCO's name and look;
- its rates and rules for the public loan calculator;
- the web manifest that lets phones install the app.

Public pages never show members, balances or totals.

---

## 9. The books (double-entry accounting)

`Support/Books.php` keeps a full double-entry general ledger, in which every entry balances
(debits = credits).

**Automatic entries.** Every money record in the system becomes a balanced journal entry:

- deposits and payroll;
- withdrawals and their fees;
- charges, adjustments (to suspense) and opening balances;
- dividends and profit shares;
- transfers;
- loan payouts and processing fees;
- interest as each instalment falls due (receivable/income);
- interest added to the principal;
- penalties;
- repayments split into principal, interest and penalties;
- investments, their returns and sales;
- savings interest (expense/payable) and its payouts.

**They are rebuilt, never kept by hand.** The records themselves are only added to and reversed.
`Books::sync` rebuilds the automatic entries whenever the records change, keyed on a fingerprint
of the records. The books therefore cannot drift from members' accounts.

**Manual entries.** Journal entries typed in by the office are kept as they are. Member control
accounts (members' savings, share capital, loans to members) cannot take manual journals; those
change only through member records.

**Chart of accounts:**

| Code | Account | Type |
|---|---|---|
| 1000 | Bank account | Asset |
| 1010 | Cash on hand | Asset |
| 1020 | Funds in transit | Asset |
| 1100 | Loans to members | Asset |
| 1110 | Loan interest receivable | Asset |
| 1120 | Penalties receivable | Asset |
| 1130 | Loan fees receivable | Asset |
| 1200 | Investments | Asset |
| 1300 | Projects | Asset |
| 2000 | Members' savings | Liability |
| 2010 | Savings interest payable | Liability |
| 2100 | Accounts payable | Liability |
| 2900 | Suspense | Liability |
| 3000 | Share capital | Equity |
| 3100 | Retained surplus | Equity |
| 3200 | Dividends and profit paid to members | Equity |
| 3900 | Opening balances | Equity |
| 4000 | Loan interest | Income |
| 4010 | Loan penalties | Income |
| 4020 | Loan processing fees | Income |
| 4030 | Withdrawal fees | Income |
| 4100 | Investment income | Income |
| 4200 | Membership fees | Income |
| 4205 | Annual subscriptions | Income |
| 4210 | Bank interest | Income |
| 4220 | Grants and donations | Income |
| 4900 | Other income | Income |
| 5000–5060 | Stationery, bank charges, meetings and AGM, allowances, audit fees, transport, communication | Expense |
| 5070 | Interest on members' savings | Expense |
| 5900 | Other expenses | Expense |

The office can add accounts. Several accounts can be marked as **money accounts** (bank, cash,
funds in transit) for choosing where money came in or went out.

**Related functions:**

- **Cash book:** the SACCO's own income and expenses besides loans (bank interest, stationery,
  AGM). Rows are only added; mistakes are reversed.
- **Bank reconciliation:** enter the statement date and closing balance, then tick the entries that
  appear on it. It completes when the ticked entries add up; what is left unticked is explained.
- **Year-end closing** (`FinanceController`, `Support/Periods`):
  - One journal dated 31 December moves the year's income, expenses and payouts into Retained
    surplus.
  - The year is then locked, and nothing can be dated in it. A correction goes in the open year.
- **Budgets:** for each account and year, reported against actual.
- **Board pack:** the month's figures for the committee in one document.

---

## 10. Security

### 10.1 In transit and in the browser

- **HTTPS only on the live server.** HTTP is redirected to HTTPS (`.htaccess`), and
  `Strict-Transport-Security` is set for one year.
- **Security headers** are set for both the app and the API:

  | Header | App pages | API |
  |---|---|---|
  | `Content-Security-Policy` | Only the site's own scripts, no inline scripts, no frames | `default-src 'none'` |
  | `X-Frame-Options` | `DENY` | `DENY` |
  | `X-Content-Type-Options` | `nosniff` | `nosniff` |
  | `Referrer-Policy` | `same-origin` | `same-origin` |
  | `Permissions-Policy` | No camera, microphone or location | |
- **Session cookies** are `HttpOnly`, `SameSite=Lax`, and `Secure` on HTTPS. Session files are kept
  in `backend/storage/sessions`, outside anything served.
- **CSRF.** Every signed-in request that changes something must carry the session's token in the
  `X-CSRF-Token` header. `api.ts` adds it.
- **Fonts and scripts are bundled.** The app loads nothing from other sites.

### 10.2 On the server

- **Nothing in `backend/` is served** except `public/index.php` (`backend/.htaccess`:
  `Require all denied`). `.env`, source code, SQL files and `storage/` cannot be fetched.
- **SQL injection.** Every query uses PDO prepared statements. Values never go into SQL text.
- **Errors.** With `APP_DEBUG=false` (live), errors return a generic message; details go to the
  server's PHP error log.
- **Uploads.** Photos and logos are decoded and redrawn as new images, so only plain pictures are
  stored. Spreadsheets are read in the browser; the server receives only checked rows.

### 10.3 Accounts and rights

- **Passwords** use `password_hash` (bcrypt), with rules, history and locking (section 8.1). Every
  temporary password is unique and must be changed.
- **Two-step login (TOTP)** is available on every account and strongly advised for office
  accounts.
- **Sessions** sign out after `SESSION_IDLE_MINUTES` without activity (30), except a member's
  "keep me signed in". The session id is renewed at login. A role, status or password change takes
  effect on the next request.
- **Roles** are checked on the server at every route (section 4.2) and again inside controllers
  for finer rules. The front end hides what a role cannot do, but it is never the guard.
- **Rights** are given in a chain (section 7.2). The main super admin is hidden, and only the
  developer portal creates office logins.
- **The developer portal** has its own login and cookie, can be limited by internet address
  (`DEV_ALLOWED_IPS`), and its actions are recorded in `platform_audit`.

### 10.4 Money controls

| Control | Where it is enforced |
|---|---|
| Append-only ledger with row locks; balances never below zero | `Ledger` |
| One database transaction per money action (all or nothing) | `Database::transaction` |
| Nobody records, reverses or approves on their own account or their own request | Controllers, `Approvals`, `Loans::cannotDecide` |
| Maker-checker for amounts at or above the approval limit | `Approvals` |
| Withdrawals and payouts in two steps by two people | `Approvals::sameApprover` |
| Closed years locked | `Periods` |
| Books rebuilt from records, always balanced | `Books` |
| Everything recorded in the audit log, which is only added to; super admin actions announced to the office | `Audit`, `Notify` |

### 10.5 Privacy

- Members see only their own money. `members_only` routes take the member's id from the session,
  never from the request.
- The public pages show rules, never people or totals.
- The service worker never stores API replies.
- Password reset never reveals whether an email exists.
- Photos lose their hidden details (camera, location) when redrawn.
- Backups that leave the server are encrypted (section 13).

---

## 11. Notifications and email

- `Notify` writes in-app messages (the bell, table `notifications`). When the person has an email,
  the message's email copy is queued on the same row (`email_status`, `email_tries`,
  `email_error`).
- `Outbox` sends a few at a time:
  - after the reply, where the server allows it;
  - on the bell's next check;
  - from the daily run or `bin/send-mail.php`.

  A failed email is tried three times in all.
- `Mailer` sends email without a library. `MAIL_DRIVER` picks how:

  | Driver | Sends through |
  |---|---|
  | `smtp` | A mailbox's server (`MAIL_HOST`, `MAIL_PORT`, `MAIL_ENCRYPTION`, `MAIL_USERNAME`, `MAIL_PASSWORD`) |
  | `mail` | PHP `mail()`, which works on most cPanel hosts |
  | `log` | Nothing is sent: messages are written to `backend/storage/mail/*.eml` (for development) |
  | `off` | Nothing is sent or written |
- `APP_URL` is used for links in emails.

---

## 12. Scheduled work

The daily run (`Loans/Reminders::run`, `bin/daily.php`) does the following for every SACCO:

- reminders of instalments falling due and of late ones;
- the super admin's list of what falls due;
- every borrower's credit standing;
- `Loans::recalculateAll`: closing the months that ended (section 8.5);
- savings interest for months that ended (`SavingsInterest::runIfDue`);
- monthly statements on the first run of a month (`Statements::runIfDue`, when turned on);
- the off-site backup (`OffsiteBackup::runIfDue`, when set up);
- telling guarantors of late loans, when the office turned that on (`ArrearsController::runIfDue`);
- sending queued email.

It records the day in the setting `daily_run_on`.

**No cron job is strictly needed.** The run starts by itself on the first look at the bell each
day. A cron job makes it happen at a fixed time even when nobody signs in, and is recommended on
the live server:

```
0 7 * * * /usr/local/bin/php /home/<account>/<site folder>/backend/bin/daily.php >/dev/null 2>&1
```

---

## 13. Backups and recovery

| Backup | How it is made | Where it goes |
|---|---|---|
| Download | Super admin: Backup page → gzipped `.sql` of the whole SACCO database (`Support/Backup`, `mysqldump`) | The super admin's computer |
| Nightly, off-site | `OffsiteBackup`: the whole database in a zip encrypted with **AES-256** under the SACCO's backup password (at least 12 characters, kept in Setup), emailed to the addresses set on the Backup page. Emails carry about 20 MB at most | A mailbox on another server. Opens with 7-Zip or WinRAR (Windows' own zip cannot open AES) |
| On every deploy | The deploy script backs up the databases before running migrations | The server, outside the site |
| Command line | `bin/backup.php` | `backend/storage/backups/` |

**To restore:**

1. Unzip the backup with the backup password.
2. Import the `.sql` file into an empty database (phpMyAdmin → Import, or `mysql`).
3. Point `PLATFORM_DB_NAME` (and the SACCO's `db_name`) at that database.
4. Run `bin/migrate.php`, which applies anything newer than the backup.

Test a restore on a copy from time to time. A backup that has never been restored is not yet
known to work.

---

## 14. The front end

- **Entry:** `main.ts` mounts `App.vue` with Pinia and the router. `pwa.ts` registers the service
  worker.
- **Layouts:**
  - `AppLayout` (the SACCO app): sidebar by section (`sections.ts`), top bar with search, the bell,
    the account switch and the theme switch;
  - `DevLayout` (the developer portal).
- **Routing** (`router.ts`): 85 routes. Each says who may open it (member, office, super admin,
  developer). The router sends people who may not open a page to their home page, and sends a user
  with a temporary password to "Change password". The server checks everything again.
- **The API client** (`api.ts`):
  - `api.get/post/patch/delete`;
  - adds the CSRF token;
  - unwraps `{ success, data }`;
  - throws `ApiError` with the server's message;
  - sends the user to the login page when the session has ended.
- **Stores:** `auth` (the user, role helpers such as `isStaff` and `isMain`), `office` (menu
  counts), `messages` (the bell), `theme` (light/dark), `dev` (developer portal).
- **Pages:**
  - member pages at the top of `pages/` (dashboard, statements, full statement, messages, writing
    to the office, profile, receipts);
  - `pages/loans` and `pages/withdrawals` (the member's side of loans and withdrawals);
  - `pages/admin` (the office: members, money, payroll, loans, approvals, arrears, earnings,
    settings, audit, backup);
  - `pages/accounts` (the books and financial reports);
  - `pages/dev` (developer portal).
- **Documents in the browser:**
  - `exporters.ts` makes PDF and Excel from any report;
  - `documents.ts` makes member cards (with QR code), share certificates and loan letters;
  - `receipts.ts` makes receipts.

  Each uses the SACCO's logo.
- **Look:**
  - Tailwind with the tokens in `tailwind.config.js`; shared classes in `style.css` (`.card`,
    `.btn-*`, `.input`, `.label`, the required-field star, row hover, card hover spotlight);
  - motion in `motion.ts` (entrances, count-up, hover spotlight), respecting "reduce motion";
  - light and dark mode;
  - Luganda and Kiswahili for the member side (`i18n.ts`). These still need checking by a native
    speaker.
- **PWA:** `public/sw.js` caches the app's own files so it opens fast and works from the home
  screen. It never caches `/api/` replies. Raise `VERSION` in `sw.js` when its caching rules
  change.

---

## 15. Configuration

All server settings are in `backend/.env`, never committed. Copy `backend/.env.example`, which
explains each one. Real environment variables override the file.

| Key | Meaning |
|---|---|
| `APP_ENV` | `local` or `production` |
| `APP_DEBUG` | `true` shows real error messages in API replies. **Never true on the live server** |
| `APP_TIMEZONE` | `Africa/Kampala` |
| `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS` | The MySQL connection |
| `PLATFORM_DB_NAME` | The platform database (on cPanel it has the account's prefix) |
| `DEFAULT_SACCO_CODE` | The SACCO shown when the web address does not pick one |
| `SESSION_IDLE_MINUTES` | Sign out after this long without activity (30) |
| `DEV_ALLOWED_IPS` | Optional: only these addresses reach the developer portal |
| `APP_URL` | The app's address, for links in emails |
| `MAIL_*` | Email (section 11) |
| `MYSQLDUMP_PATH` | Optional: where `mysqldump` is when it is not on the PATH |

The SACCO's rules are not in `.env`. They are in its `settings` table (Appendix C), changed from
Setup.

---

## 16. Local development

Requirements: XAMPP (Apache, PHP 8.2, MySQL/MariaDB), Node.js 20 and Git.

```
git clone https://github.com/prombright/Sacco.git C:\xampp\htdocs\sacco
copy backend\.env.example backend\.env            (the defaults suit XAMPP)
php backend\bin\create-sacco.php --code=smacon --name="SMACON SACCO" --short=SMACON --admin-name="Your Name" --admin-email=you@example.com
php backend\bin\create-developer.php ...          (for the developer portal)
cd frontend
npm install
npm run dev                                       (http://localhost:5174, /api goes to XAMPP)
```

- **After every pull:** run `php backend/bin/migrate.php` and `npm install` in `frontend`.
- **To see the built app through Apache** at http://localhost/sacco, run `npm run build:local`
  (it writes `frontend/dist`, which is not committed). In Git Bash, prefix it with
  `MSYS_NO_PATHCONV=1`, or `--base=/sacco/` is turned into a Windows path.
- **Before committing any front-end change, run `npm run build`** (it writes the live build,
  `frontend/dist-live`, with its fingerprint) and commit `dist-live` with the change.
  `npm run check:live` tells you whether it is up to date; `npm run build:both` makes both builds.
- **Type check:** `npm run type-check`, which is part of every build.

**Rule for money changes:** test them on a **copy** of the database, never on real data.

1. Copy the database (`sacco` → `sacco_scratch`).
2. Point `PLATFORM_DB_NAME` at the copy and update that SACCO's `db_name` in the copy.
3. Test.
4. Put `.env` back.

---

## 17. Testing

`php backend/tests/run.php` runs the money-rules suite, 53 checks today.

- **It never touches real data.** It creates a throwaway database, runs every migration, turns off
  email, and drops the database at the end.
- **What it covers:**
  - **ledger:** savings never below zero, minimum balance, withdrawal fee on top;
  - **loan schedule:** instalments, rounding, total interest;
  - **repayments:** interest first, reversals, closing a loan;
  - **guarantees:** what is held and released, cover needed, own savings held;
  - **credit:** slow-payer mark and its limit;
  - **processing fee** from savings;
  - **"entered in error"**;
  - **the books balance;**
  - **monthly statements;**
  - **the month-by-month engine:** demanded amounts, interest added to principal, catching up,
    overpaying, reversals;
  - **borrowing limits and top-ups.**
- **Expected result:** `All 53 checks passed`. Run it before every commit that touches money.
  Add a check for every new money rule.

The front end is checked by `vue-tsc` (types). Pages were also checked by eye in light and dark
mode, on phone and desktop widths, with headless Edge screenshots.

---

## 18. Deployment

**The live site** is `https://staffsacco.stmark.sc.ug`, on the school's cPanel server. It is
deployed by cPanel **Git Version Control**.

**The app is not built on the server.** cPanel limits a process to about 4 GB of memory and the
Vite build needs far more, so the build is made on a developer's machine and committed:

- `npm run build` (in `frontend/`) builds the live app into **`frontend/dist-live`**, and writes
  `dist-live/source-hash.txt`: a fingerprint of everything the app is built from
  (`frontend/scripts/source-hash.mjs`: git's blob ids of the front-end sources and build settings).
- `dist-live` is committed with the change. `frontend/dist` (the localhost build) is not.

**To deploy:**

1. Test on localhost. Run `npm run build` and commit the change together with `frontend/dist-live`.
   Push to `main` on GitHub.
2. In cPanel, Git Version Control: "Update from Remote", then "Deploy HEAD Commit". Or over SSH:

   ```
   uapi VersionControl update repository_root=<repository folder> branch=main
   uapi VersionControlDeployment create repository_root=<repository folder>
   ```

   "Update from Remote" (the first command) is required. Without it, the server deploys its old
   checkout.
3. `.cpanel.yml` runs **`tools/deploy-staffsacco.sh`**, kept in the repository. It:
   1. works out the fingerprint of the code it was given, the same way, and **refuses to deploy**
      (changing nothing) if `dist-live` was built from older code. The fix is to run
      `npm run build`, commit `dist-live`, push and deploy again;
   2. copies `backend/` and `frontend/dist-live` (as `frontend/dist`) into the site's folder;
   3. keeps the server's own files (`backend/.env`, `backend/storage`, `.htaccess` parts);
   4. backs up the databases into `~/private_backups`;
   5. runs the migrations.

The deployment log is in `~/.cpanel/logs/` (`vc_*_git_deploy.log`).

**After a deploy:**

1. Check the deploy log.
2. Open the site, sign in, and look at a statement and the Overview.
3. Check that the latest migration is in `schema_migrations`.

**Setting up a new server:**

1. Create the database and its user in cPanel.
2. Clone the repository with cPanel Git Version Control, and adjust the paths and database names at
   the top of `tools/deploy-staffsacco.sh` (and the path in `.cpanel.yml`) if they differ.
3. Write `backend/.env` with `APP_ENV=production`, `APP_DEBUG=false`, the database settings and
   `APP_URL`.
4. Create the SACCO and a developer account with `bin/create-sacco.php` and
   `bin/create-developer.php`.
5. Turn on SSL for the domain (AutoSSL).
6. Add the daily cron job (section 12).
7. Set up email (`MAIL_DRIVER`) and the off-site backup on the Backup page.

---

## 19. Command-line scripts

All scripts are in `backend/bin/` and run with `php backend/bin/<script>`. They refuse to run from
a browser.

| Script | What it does |
|---|---|
| `migrate.php` | Applies new migrations to the platform database and every SACCO's database |
| `create-sacco.php` | Adds a SACCO: platform row, its database and first super admin (prints a temporary password) |
| `create-developer.php` | Adds a developer portal account (the only way to make one) |
| `reset-password.php` | Gives a user a new temporary password from the command line |
| `daily.php` | The daily run (section 12) for every SACCO |
| `send-mail.php` | Sends queued email now |
| `backup.php` | A database backup into `backend/storage/backups/` |
| `rebuild-loans.php` | Rebuilds every loan's schedule from its repayments. Back up first |
| `cap-loan-months.php` | Caps the months of loans brought from the old system. Back up first |
| `clear-data.php` | **Destructive.** Empties a SACCO's members, money and history (keeping its rules, products and chart of accounts) to start again with real data. It takes a backup first, then asks for the SACCO's code and the word CLEAR. Run it only on the committee's decision, and give office rights again afterwards |

---

## 20. Conventions and rules for changing the code

- **Branches.** `main` is always working code. Larger work goes on `feature/...` or `fix/...`
  branches with a pull request (see `CONTRIBUTING.md`). Test on localhost before pushing, and push
  before deploying.
- **PHP:**
  - `declare(strict_types=1)`, 4-space indent, one class per file under `src/` (namespace
    `Sacco\`);
  - controllers stay thin; rules live in `Loans/` and `Support/`.
- **Money code:**
  - amounts in cents (`Money`) in PHP and `DECIMAL(15,2)` in SQL, never float;
  - every movement goes through `Ledger` or the loan engine, inside `Database::transaction`;
  - every office action goes to `Audit::log`;
  - a new kind of money record needs its journal entry in `Books`, or the books stop balancing;
  - a new check goes in `tests/run.php`.
- **Database:** only new numbered migration files, never edits to committed ones.
- **New screens that show who did something** use `Roles::shownNameSql()`.
- **Vue:**
  - `<script setup lang="ts">`;
  - the shared classes and components (`PageHeader`, `ReportView`, `Modal`, `Money`);
  - text in plain words for SACCO members, not accounting or computer jargon.
- **Front-end build:** the live build, `frontend/dist-live`, is committed with every front-end
  change (`npm run build`); the server never builds. `frontend/dist` (localhost) is not committed.
- **Secrets:** never in git. The repository is public.
- **Plain language.** Messages, labels and errors are written for the office and members, in plain
  English.

---

## 21. Known issues and continuity notes

These are the points a new maintainer most needs to know:

1. **One database holds the platform and SMACON.** This is correct, and the code expects it.
   A second SACCO would get its own database.
2. **Old-system loans** keep their fixed schedules up to `loan_rolling_from` (2026-11-01). Their
   past repayments came in as one lump on the old system's balance date. Do not move that setting
   earlier.
3. **A deploy refuses an out-of-date build.** If someone forgets `npm run build` before
   committing, nothing changes on the live site; build, commit `dist-live` and deploy again.
4. **The daily cron job** should be set on the live server so reminders, month closing, savings
   interest and backups happen even on days nobody signs in.
5. **The off-site backup** needs email set up (`MAIL_DRIVER`), a backup password and at least one
   address on the Backup page. Until then the only backups are the deploy-time ones and manual
   downloads.
6. **Office accounts should turn on two-step login.**
7. **One member statement.** The separate office "Full statement" was retired in November 2026;
   its savings-interest detail moved into the member statement.
8. **The Luganda and Kiswahili translations** need checking by a native speaker.
9. **Mobile money (MTN, Airtel) and SMS gateways** are not yet connected. Payments are recorded by
   the office, and messages go in the app and by email. When gateways are added, payments must
   post through `Ledger`, and the gateways' callbacks must be verified and idempotent.
10. **`docs/DEPLOY.md`** now only points to section 18.
11. **Clearing the data for a fresh start** (`clear-data.php`) is a one-time, committee-approved
    step. A backup is the only undo.

---

## Appendix A: API routes

Generated from `backend/routes.php`. "Who may call it" is the route's guard (section 4.2).
Controllers may apply finer rules inside.

| Area | Method | Path | Handler | Who may call it |
|---|---|---|---|---|
| Public | `GET` | `/api/sacco` | `AuthController::sacco` | Public |
| Public | `GET` | `/api/auth/me` | `AuthController::me` | Public |
| Public | `POST` | `/api/auth/login` | `AuthController::login` | Public |
| Forgot password: a link by email | `POST` | `/api/auth/forgot` | `PasswordResetController::forgot` | Public |
| Forgot password: a link by email | `GET` | `/api/auth/reset` | `PasswordResetController::check` | Public |
| Forgot password: a link by email | `POST` | `/api/auth/reset` | `PasswordResetController::reset` | Public |
| Forgot password: a link by email | `GET` | `/api/public/terms` | `PublicController::terms` | Public |
| Forgot password: a link by email | `GET` | `/api/public/manifest` | `PublicController::manifest` | Public |
| Forgot password: a link by email | `GET` | `/api/public/logo` | `PublicController::logo` | Public |
| Forgot password: a link by email | `POST` | `/api/auth/two-step` | `AuthController::twoStep` | Public |
| Signed in, even before the temporary password is changed | `POST` | `/api/auth/logout` | `AuthController::logout` | Signed in (also before the temporary password is changed) |
| Signed in, even before the temporary password is changed | `POST` | `/api/auth/switch` | `AuthController::switchAccount` | Signed in |
| Signed in, even before the temporary password is changed | `POST` | `/api/users/{id}/link-member` | `UserController::linkMember` | Super admin |
| Signed in, even before the temporary password is changed | `POST` | `/api/auth/change-password` | `AuthController::changePassword` | Signed in (also before the temporary password is changed) |
| Users (admins manage members; super admins manage everyone) | `GET` | `/api/users` | `UserController::index` | Office (super admin, admin, staff) |
| Users (admins manage members; super admins manage everyone) | `POST` | `/api/users` | `UserController::store` | Office, with the 'members' right |
| Users (admins manage members; super admins manage everyone) | `PATCH` | `/api/users/{id}` | `UserController::update` | Office, with the 'members' right |
| Users (admins manage members; super admins manage everyone) | `DELETE` | `/api/users/{id}` | `UserController::destroy` | Super admin |
| Users (admins manage members; super admins manage everyone) | `POST` | `/api/users/{id}/reset-password` | `UserController::resetPassword` | Office, with the 'members' right |
| A member's own savings and shares | `GET` | `/api/me/summary` | `TransactionController::mySummary` | Members only (own money) |
| A member's own savings and shares | `GET` | `/api/me/transactions` | `TransactionController::myTransactions` | Members only (own money) |
| Admins: members' accounts and recording entries | `GET` | `/api/members/{id}` | `TransactionController::member` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `GET` | `/api/audit` | `ReportController::auditLog` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `GET` | `/api/reports/portfolio-risk` | `ReportController::portfolioRisk` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `GET` | `/api/reports/income` | `ReportController::incomeSummary` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `GET` | `/api/reports/income/{source}` | `ReportController::incomeDetail` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `GET` | `/api/arrears` | `ArrearsController::index` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `POST` | `/api/loans/{id}/followups` | `ArrearsController::note` | Office, with the 'loans' right |
| Admins: members' accounts and recording entries | `POST` | `/api/loans/{id}/remind` | `ArrearsController::remind` | Office, with the 'loans' right |
| Admins: members' accounts and recording entries | `POST` | `/api/loans/{id}/warn-guarantors` | `ArrearsController::warnGuarantors` | Office, with the 'loans' right |
| Admins: members' accounts and recording entries | `GET` | `/api/approvals` | `ApprovalController::index` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `POST` | `/api/approvals/{id}/approve` | `ApprovalController::approve` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `POST` | `/api/approvals/{id}/reject` | `ApprovalController::reject` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `POST` | `/api/approvals/{id}/cancel` | `ApprovalController::cancel` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `POST` | `/api/members/{id}/slow-payer` | `TransactionController::markSlowPayer` | Office, with the 'loans' right |
| Admins: members' accounts and recording entries | `GET` | `/api/members/{id}/transactions` | `TransactionController::memberTransactions` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `POST` | `/api/members/{id}/transactions` | `TransactionController::store` | Office, with the 'money' right |
| Admins: members' accounts and recording entries | `POST` | `/api/transactions/{id}/reverse` | `TransactionController::reverse` | Office, with the 'money' right |
| Admins: members' accounts and recording entries | `GET` | `/api/savings-interest` | `SavingsInterestController::index` | Office (super admin, admin, staff) |
| Admins: members' accounts and recording entries | `POST` | `/api/savings-interest/pay` | `SavingsInterestController::pay` | Super admin |
| Admins: members' accounts and recording entries | `PATCH` | `/api/transactions/{id}` | `TransactionController::edit` | Super admin |
| Admins: members' accounts and recording entries | `DELETE` | `/api/transactions/{id}` | `TransactionController::destroy` | Super admin |
| Loans - members | `GET` | `/api/loans/quote` | `LoanController::quote` | Members only (own money) |
| Loans - members | `GET` | `/api/me/loans` | `LoanController::mine` | Members only (own money) |
| Loans - members | `POST` | `/api/loans` | `LoanController::store` | Members only (own money) |
| Loans - members | `GET` | `/api/loans/{id}` | `LoanController::show` | Signed in |
| Loans - members | `GET` | `/api/loans/{id}/form` | `LoanController::form` | Signed in |
| Loans - members | `POST` | `/api/loans/{id}/guarantors` | `LoanController::addGuarantor` | Members only (own money) |
| Loans - members | `POST` | `/api/loans/{id}/guarantors/{gid}/replace` | `LoanController::replaceGuarantor` | Signed in |
| Loans - members | `POST` | `/api/loans/{id}/cancel` | `LoanController::cancel` | Signed in |
| Loans - members | `GET` | `/api/members/search` | `LoanController::searchMembers` | Signed in |
| Loans - members | `GET` | `/api/me/guarantees` | `LoanController::myGuarantees` | Members only (own money) |
| Loans - members | `POST` | `/api/guarantees/{id}/accept` | `LoanController::accept` | Members only (own money) |
| Loans - members | `POST` | `/api/guarantees/{id}/decline` | `LoanController::decline` | Members only (own money) |
| Loans - admins | `GET` | `/api/loans` | `LoanController::index` | Office (super admin, admin, staff) |
| Loans - admins | `GET` | `/api/loan-forms` | `LoanController::forms` | Office (super admin, admin, staff) |
| Loans - admins | `POST` | `/api/loans/{id}/approve` | `LoanController::approve` | Office (super admin, admin, staff) |
| Loans - admins | `POST` | `/api/loans/{id}/reject` | `LoanController::reject` | Office (super admin, admin, staff) |
| Loans - admins | `POST` | `/api/loans/{id}/disburse` | `LoanController::disburse` | Office, with the 'loans' right |
| Loans - admins | `POST` | `/api/loans/{id}/securities` | `LoanSecurityController::store` | Office, with the 'loans' right |
| Loans - admins | `GET` | `/api/loans/{id}/guarantee-form` | `LoanController::guaranteeForm` | Office (super admin, admin, staff) |
| Loans - admins | `POST` | `/api/loans/{id}/guarantors/paper` | `LoanController::paperGuarantee` | Office, with the 'loans' right |
| Loans - admins | `POST` | `/api/loans/{id}/months` | `LoanController::changeMonths` | Office, with the 'loans' right |
| Loans - admins | `POST` | `/api/loans/{id}/securities/{sid}/return` | `LoanSecurityController::markReturned` | Office, with the 'loans' right |
| Loans - admins | `DELETE` | `/api/loans/{id}/securities/{sid}` | `LoanSecurityController::destroy` | Office, with the 'loans' right |
| Loans - admins | `POST` | `/api/loans/{id}/payments` | `LoanController::recordPayment` | Office, with the 'loans' right |
| Loans - admins | `GET` | `/api/loans/{id}/payment-preview` | `LoanController::previewPayment` | Office (super admin, admin, staff) |
| Loans - admins | `POST` | `/api/loan-payments/{id}/reverse` | `LoanController::reversePayment` | Office, with the 'loans' right |
| Savings withdrawals (paid by cheque) | `GET` | `/api/me/withdrawals` | `WithdrawalController::mine` | Members only (own money) |
| Savings withdrawals (paid by cheque) | `POST` | `/api/withdrawals` | `WithdrawalController::store` | Members only (own money) |
| Savings withdrawals (paid by cheque) | `GET` | `/api/withdrawals/{id}` | `WithdrawalController::show` | Signed in |
| Savings withdrawals (paid by cheque) | `POST` | `/api/withdrawals/{id}/cancel` | `WithdrawalController::cancel` | Members only (own money) |
| Savings withdrawals (paid by cheque) | `GET` | `/api/withdrawals` | `WithdrawalController::index` | Office (super admin, admin, staff) |
| Savings withdrawals (paid by cheque) | `POST` | `/api/withdrawals/{id}/approve` | `WithdrawalController::approve` | Office, with the 'money' right |
| Savings withdrawals (paid by cheque) | `POST` | `/api/withdrawals/{id}/reject` | `WithdrawalController::reject` | Office, with the 'money' right |
| Savings withdrawals (paid by cheque) | `POST` | `/api/withdrawals/{id}/pay` | `WithdrawalController::pay` | Office, with the 'money' right |
| Payroll uploads | `GET` | `/api/payroll/members` | `PayrollController::members` | Office (super admin, admin, staff) |
| Payroll uploads | `POST` | `/api/payroll/preview` | `PayrollController::preview` | Office (super admin, admin, staff) |
| Payroll uploads | `GET` | `/api/payroll/schedule` | `PayrollController::schedule` | Office (super admin, admin, staff) |
| Payroll uploads | `GET` | `/api/payroll/batches/{id}/shortfalls` | `PayrollController::shortfalls` | Office (super admin, admin, staff) |
| Payroll uploads | `GET` | `/api/payroll/batches` | `PayrollController::index` | Office (super admin, admin, staff) |
| Payroll uploads | `POST` | `/api/payroll/batches` | `PayrollController::post` | Office, with the 'money' right |
| Payroll uploads | `GET` | `/api/payroll/batches/{id}` | `PayrollController::show` | Office (super admin, admin, staff) |
| Payroll uploads | `POST` | `/api/payroll/batches/{id}/reverse` | `PayrollController::reverse` | Office, with the 'money' right |
| The office at a glance | `GET` | `/api/office/counts` | `OfficeController::counts` | Office (super admin, admin, staff) |
| The office at a glance | `GET` | `/api/office/overview` | `OfficeController::overview` | Office (super admin, admin, staff) |
| Printable statements | `GET` | `/api/me/statement` | `TransactionController::myStatement` | Members only (own money) |
| Printable statements | `GET` | `/api/members/{id}/statement` | `TransactionController::memberStatement` | Office (super admin, admin, staff) |
| Bringing in many members at once from Excel | `POST` | `/api/members/import/preview` | `MemberImportController::preview` | Office (super admin, admin, staff) |
| Bringing in many members at once from Excel | `POST` | `/api/members/import` | `MemberImportController::import` | Office, with the 'members' right |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/old-system/history` | `OldSystemImportController::history` | Super admin |
| Bringing a SACCO in from its old accounting system | `GET` | `/api/transaction-imports` | `TransactionImportController::index` | Super admin |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/transaction-imports/preview` | `TransactionImportController::preview` | Super admin |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/transaction-imports` | `TransactionImportController::import` | Super admin |
| Bringing a SACCO in from its old accounting system | `GET` | `/api/go-live` | `GoLiveController::show` | Super admin |
| Bringing a SACCO in from its old accounting system | `GET` | `/api/statements/monthly` | `MonthlyStatementController::index` | Office (super admin, admin, staff) |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/statements/monthly/send` | `MonthlyStatementController::send` | Super admin |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/go-live/{step}` | `GoLiveController::tick` | Super admin |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/old-system/{kind}/preview` | `OldSystemImportController::preview` | Super admin |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/old-system/{kind}` | `OldSystemImportController::import` | Super admin |
| Bringing a SACCO in from its old accounting system | `GET` | `/api/me/old-history` | `OldSystemImportController::myHistory` | Members only (own money) |
| Bringing a SACCO in from its old accounting system | `GET` | `/api/members/{id}/old-history` | `OldSystemImportController::memberHistory` | Office (super admin, admin, staff) |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/dividends/preview` | `DividendController::preview` | Office (super admin, admin, staff) |
| Bringing a SACCO in from its old accounting system | `GET` | `/api/dividends` | `DividendController::index` | Office (super admin, admin, staff) |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/dividends` | `DividendController::post` | Super admin |
| Bringing a SACCO in from its old accounting system | `GET` | `/api/dividends/{id}` | `DividendController::show` | Office (super admin, admin, staff) |
| Bringing a SACCO in from its old accounting system | `POST` | `/api/dividends/{id}/reverse` | `DividendController::reverse` | Super admin |
| Investments and sharing their profit (set up by the super admin; admins can see) | `GET` | `/api/investments` | `InvestmentController::index` | Office (super admin, admin, staff) |
| Investments and sharing their profit (set up by the super admin; admins can see) | `POST` | `/api/investments` | `InvestmentController::store` | Super admin |
| Investments and sharing their profit (set up by the super admin; admins can see) | `PATCH` | `/api/investments/{id}` | `InvestmentController::update` | Super admin |
| Investments and sharing their profit (set up by the super admin; admins can see) | `POST` | `/api/investments/{id}/returns` | `InvestmentController::addReturn` | Super admin |
| Investments and sharing their profit (set up by the super admin; admins can see) | `POST` | `/api/investments/{id}/close` | `InvestmentController::close` | Super admin |
| Investments and sharing their profit (set up by the super admin; admins can see) | `POST` | `/api/investment-returns/{id}/reverse` | `InvestmentController::reverseReturn` | Super admin |
| Investments and sharing their profit (set up by the super admin; admins can see) | `POST` | `/api/profit-share/preview` | `InvestmentController::previewShare` | Office (super admin, admin, staff) |
| Investments and sharing their profit (set up by the super admin; admins can see) | `POST` | `/api/profit-share` | `InvestmentController::postShare` | Super admin |
| Investments and sharing their profit (set up by the super admin; admins can see) | `GET` | `/api/me/earnings` | `InvestmentController::myEarnings` | Members only (own money) |
| Reports (shown on screen and downloaded as Excel) | `GET` | `/api/reports` | `ReportController::index` | Office (super admin, admin, staff) |
| Reports (shown on screen and downloaded as Excel) | `GET` | `/api/reports/{name}` | `ReportController::show` | Office (super admin, admin, staff) |
| Loan products, penalties, early settlement | `GET` | `/api/loan-products` | `ProductController::index` | Signed in |
| Loan products, penalties, early settlement | `POST` | `/api/loan-products` | `ProductController::store` | Super admin |
| Loan products, penalties, early settlement | `PATCH` | `/api/loan-products/{id}` | `ProductController::update` | Super admin |
| Loan products, penalties, early settlement | `POST` | `/api/loans/penalties/run` | `LoanController::runPenalties` | Office, with the 'loans' right |
| Loan products, penalties, early settlement | `POST` | `/api/loans/existing` | `LoanController::recordExisting` | Office, with the 'loans' right |
| Loan products, penalties, early settlement | `POST` | `/api/loans/{id}/settle` | `LoanController::settle` | Office, with the 'loans' right |
| Loan products, penalties, early settlement | `POST` | `/api/loan-charges/{id}/waive` | `LoanController::waiveCharge` | Office, with the 'loans' right |
| Member details: next of kin, own profile, leaving the SACCO | `GET` | `/api/me/profile` | `MemberDetailsController::myProfile` | Members only (own money) |
| Member details: next of kin, own profile, leaving the SACCO | `POST` | `/api/me/next-of-kin` | `MemberDetailsController::save` | Members only (own money) |
| Member details: next of kin, own profile, leaving the SACCO | `GET` | `/api/members/{id}/next-of-kin` | `MemberDetailsController::index` | Office (super admin, admin, staff) |
| Member details: next of kin, own profile, leaving the SACCO | `POST` | `/api/members/{id}/next-of-kin` | `MemberDetailsController::save` | Office, with the 'members' right |
| Member details: next of kin, own profile, leaving the SACCO | `GET` | `/api/members/{id}/exit` | `MemberExitController::quote` | Office (super admin, admin, staff) |
| Member details: next of kin, own profile, leaving the SACCO | `POST` | `/api/members/{id}/exit` | `MemberExitController::close` | Office, with the 'members' right |
| The SACCO's own income and expenses | `GET` | `/api/cashbook` | `CashbookController::index` | Office (super admin, admin, staff) |
| The SACCO's own income and expenses | `POST` | `/api/cashbook` | `CashbookController::store` | Office, with the 'money' right |
| The SACCO's own income and expenses | `POST` | `/api/cashbook/{id}/reverse` | `CashbookController::reverse` | Office, with the 'money' right |
| Notices to members | `GET` | `/api/notices/current` | `NoticeController::current` | Signed in |
| Notices to members | `GET` | `/api/notices` | `NoticeController::index` | Office (super admin, admin, staff) |
| Notices to members | `POST` | `/api/notices` | `NoticeController::store` | Office, with the 'notices' right |
| Notices to members | `DELETE` | `/api/notices/{id}` | `NoticeController::end` | Office, with the 'notices' right |
| Messages to members (the bell) | `GET` | `/api/me/notifications` | `NotificationController::index` | Signed in |
| Messages to members (the bell) | `POST` | `/api/me/notifications/read` | `NotificationController::read` | Signed in |
| Messages to members (the bell) | `POST` | `/api/me/welcomed` | `AuthController::welcomed` | Signed in |
| Members write to the office; the office answers | `GET` | `/api/me/office-chat` | `OfficeChatController::mine` | Members only (own money) |
| Members write to the office; the office answers | `POST` | `/api/me/office-chat` | `OfficeChatController::send` | Members only (own money) |
| Members write to the office; the office answers | `GET` | `/api/office-chat` | `OfficeChatController::inbox` | Office (super admin, admin, staff) |
| Members write to the office; the office answers | `GET` | `/api/office-chat/{member}` | `OfficeChatController::show` | Office (super admin, admin, staff) |
| Members write to the office; the office answers | `POST` | `/api/office-chat/{member}` | `OfficeChatController::reply` | Office (super admin, admin, staff) |
| Members write to the office; the office answers | `GET` | `/api/me/message-settings` | `NotificationController::settings` | Signed in |
| Members write to the office; the office answers | `PATCH` | `/api/me/message-settings` | `NotificationController::saveSettings` | Signed in |
| The developer portal: every SACCO on this installation | `GET` | `/api/dev/me` | `DevController::me` | Public |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/login` | `DevController::login` | Public |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/logout` | `DevController::logout` | Signed in (also before the temporary password is changed) · developer |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/change-password` | `DevController::changePassword` | Signed in (also before the temporary password is changed) · developer |
| The developer portal: every SACCO on this installation | `GET` | `/api/dev/overview` | `DevController::overview` | Developer portal |
| The developer portal: every SACCO on this installation | `GET` | `/api/dev/log` | `DevController::log` | Developer portal |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/saccos` | `DevController::create` | Developer portal |
| The developer portal: every SACCO on this installation | `GET` | `/api/dev/saccos/{id}` | `DevController::show` | Developer portal |
| The developer portal: every SACCO on this installation | `PATCH` | `/api/dev/saccos/{id}` | `DevController::update` | Developer portal |
| The developer portal: every SACCO on this installation | `GET` | `/api/dev/saccos/{id}/members` | `DevController::members` | Developer portal |
| The developer portal: every SACCO on this installation | `GET` | `/api/dev/saccos/{id}/activity` | `DevController::activity` | Developer portal |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/saccos/{id}/office-accounts` | `DevController::addOfficeAccount` | Developer portal |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/saccos/{id}/users/{user}/reset-password` | `DevController::resetPassword` | Developer portal |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/saccos/{id}/users/{user}/status` | `DevController::setUserStatus` | Developer portal |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/saccos/{id}/users/{user}/role` | `DevController::setRole` | Developer portal |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/saccos/{id}/users/{user}/link` | `DevController::linkMember` | Developer portal |
| The developer portal: every SACCO on this installation | `DELETE` | `/api/dev/saccos/{id}/users/{user}` | `DevController::deleteOfficeAccount` | Developer portal |
| The developer portal: every SACCO on this installation | `POST` | `/api/dev/saccos/{id}/update-system` | `DevController::updateSystem` | Developer portal |
| The books: chart of accounts, journal entries, statements | `GET` | `/api/accounting/accounts` | `AccountingController::accounts` | Office (super admin, admin, staff) |
| The books: chart of accounts, journal entries, statements | `GET` | `/api/money-accounts` | `AccountingController::moneyAccounts` | Office (super admin, admin, staff) |
| The books: chart of accounts, journal entries, statements | `POST` | `/api/accounting/accounts` | `AccountingController::createAccount` | Super admin |
| The books: chart of accounts, journal entries, statements | `PATCH` | `/api/accounting/accounts/{id}` | `AccountingController::updateAccount` | Super admin |
| The books: chart of accounts, journal entries, statements | `GET` | `/api/accounting/journal` | `AccountingController::journal` | Office (super admin, admin, staff) |
| The books: chart of accounts, journal entries, statements | `POST` | `/api/accounting/journal` | `AccountingController::createJournal` | Office, with the 'money' right |
| The books: chart of accounts, journal entries, statements | `POST` | `/api/accounting/journal/{id}/reverse` | `AccountingController::reverseJournal` | Office, with the 'money' right |
| The books: chart of accounts, journal entries, statements | `POST` | `/api/accounting/rebuild` | `AccountingController::rebuild` | Super admin |
| The books: chart of accounts, journal entries, statements | `GET` | `/api/accounting/reports/{name}` | `AccountingController::report` | Office (super admin, admin, staff) |
| The books: chart of accounts, journal entries, statements | `GET` | `/api/accounting/annual` | `AccountingController::annual` | Office (super admin, admin, staff) |
| The books: chart of accounts, journal entries, statements | `GET` | `/api/accounting/board-pack` | `AccountingController::boardPack` | Office (super admin, admin, staff) |
| Internal transfers, every transaction, and backups | `GET` | `/api/transfers` | `TransferController::index` | Office (super admin, admin, staff) |
| Internal transfers, every transaction, and backups | `POST` | `/api/transfers` | `TransferController::store` | Office, with the 'money' right |
| Internal transfers, every transaction, and backups | `POST` | `/api/transfers/{id}/reverse` | `TransferController::reverse` | Office, with the 'money' right |
| Internal transfers, every transaction, and backups | `GET` | `/api/transactions` | `TransactionController::all` | Office (super admin, admin, staff) |
| Internal transfers, every transaction, and backups | `GET` | `/api/backup` | `BackupController::download` | Super admin |
| Internal transfers, every transaction, and backups | `GET` | `/api/backup/offsite` | `BackupController::offsite` | Super admin |
| Internal transfers, every transaction, and backups | `PATCH` | `/api/backup/offsite` | `BackupController::saveOffsite` | Super admin |
| Internal transfers, every transaction, and backups | `POST` | `/api/backup/offsite/send` | `BackupController::sendOffsite` | Super admin |
| The yearly membership fee | `GET` | `/api/membership-fees` | `MembershipFeeController::index` | Office (super admin, admin, staff) |
| The yearly membership fee | `POST` | `/api/membership-fees/charge` | `MembershipFeeController::charge` | Office, with the 'money' right |
| The yearly membership fee | `POST` | `/api/membership-fees/collect` | `MembershipFeeController::collect` | Office, with the 'money' right |
| The yearly membership fee | `POST` | `/api/membership-fees/{id}/pay` | `MembershipFeeController::pay` | Office, with the 'money' right |
| The yearly membership fee | `POST` | `/api/membership-fees/{id}/waive` | `MembershipFeeController::waive` | Office, with the 'money' right |
| The yearly membership fee | `POST` | `/api/membership-fees/{id}/undo` | `MembershipFeeController::undo` | Office, with the 'money' right |
| The yearly membership fee | `GET` | `/api/me/membership-fees` | `MembershipFeeController::mine` | Members only (own money) |
| The yearly membership fee | `GET` | `/api/office/sections` | `OfficeController::sections` | Office (super admin, admin, staff) |
| Bank reconciliation | `GET` | `/api/bank-recs` | `BankRecController::index` | Office (super admin, admin, staff) |
| Bank reconciliation | `POST` | `/api/bank-recs` | `BankRecController::store` | Office, with the 'money' right |
| Bank reconciliation | `GET` | `/api/bank-recs/{id}` | `BankRecController::show` | Office (super admin, admin, staff) |
| Bank reconciliation | `PATCH` | `/api/bank-recs/{id}` | `BankRecController::update` | Office, with the 'money' right |
| Bank reconciliation | `POST` | `/api/bank-recs/{id}/tick` | `BankRecController::tick` | Office, with the 'money' right |
| Bank reconciliation | `POST` | `/api/bank-recs/{id}/complete` | `BankRecController::complete` | Office, with the 'money' right |
| Bank reconciliation | `POST` | `/api/bank-recs/{id}/reopen` | `BankRecController::reopen` | Super admin |
| Bank reconciliation | `DELETE` | `/api/bank-recs/{id}` | `BankRecController::destroy` | Office, with the 'money' right |
| Receipts | `GET` | `/api/me/receipts` | `ReceiptController::mine` | Members only (own money) |
| Receipts | `GET` | `/api/members/{id}/receipts` | `ReceiptController::member` | Office (super admin, admin, staff) |
| Receipts | `GET` | `/api/receipts/{no}` | `ReceiptController::show` | Signed in |
| Usage, and two-step sign-in for your own account | `GET` | `/api/office/usage` | `UsageController::index` | Office (super admin, admin, staff) |
| Usage, and two-step sign-in for your own account | `POST` | `/api/users/{id}/unlock` | `UsageController::unlock` | Office, with the 'members' right |
| Usage, and two-step sign-in for your own account | `GET` | `/api/me/two-step` | `TwoStepController::status` | Signed in |
| Usage, and two-step sign-in for your own account | `POST` | `/api/me/two-step/start` | `TwoStepController::start` | Signed in |
| Usage, and two-step sign-in for your own account | `POST` | `/api/me/two-step/confirm` | `TwoStepController::confirm` | Signed in |
| Usage, and two-step sign-in for your own account | `POST` | `/api/me/two-step/disable` | `TwoStepController::disable` | Signed in |
| Year-end closing and budgets | `GET` | `/api/finance/years` | `FinanceController::years` | Office (super admin, admin, staff) |
| Year-end closing and budgets | `POST` | `/api/finance/years/{year}/close` | `FinanceController::close` | Super admin |
| Year-end closing and budgets | `POST` | `/api/finance/years/{year}/reopen` | `FinanceController::reopen` | Super admin |
| Year-end closing and budgets | `GET` | `/api/finance/budget` | `FinanceController::budget` | Office (super admin, admin, staff) |
| Year-end closing and budgets | `PATCH` | `/api/finance/budget` | `FinanceController::saveBudget` | Super admin |
| The SACCO's rules | `GET` | `/api/settings` | `SettingsController::index` | Office (super admin, admin, staff) |
| The SACCO's rules | `PATCH` | `/api/settings` | `SettingsController::update` | Super admin |
| Questions for the committee: the office sees them, the super admin keeps them | `GET` | `/api/committee` | `CommitteeController::index` | Office (super admin, admin, staff) |
| Questions for the committee: the office sees them, the super admin keeps them | `POST` | `/api/committee` | `CommitteeController::store` | Super admin |
| Questions for the committee: the office sees them, the super admin keeps them | `PATCH` | `/api/committee/{id}` | `CommitteeController::update` | Super admin |
| Questions for the committee: the office sees them, the super admin keeps them | `POST` | `/api/committee/{id}/decide` | `CommitteeController::decide` | Super admin |
| Questions for the committee: the office sees them, the super admin keeps them | `POST` | `/api/committee/{id}/reopen` | `CommitteeController::reopen` | Super admin |
| Questions for the committee: the office sees them, the super admin keeps them | `DELETE` | `/api/committee/{id}` | `CommitteeController::destroy` | Super admin |
| Profile photos: anyone signed in sets their own; members see their own, the office sees all | `POST` | `/api/me/photo` | `PhotoController::upload` | Signed in |
| Profile photos: anyone signed in sets their own; members see their own, the office sees all | `DELETE` | `/api/me/photo` | `PhotoController::remove` | Signed in |
| Profile photos: anyone signed in sets their own; members see their own, the office sees all | `GET` | `/api/users/{id}/photo` | `PhotoController::show` | Signed in |
| Profile photos: anyone signed in sets their own; members see their own, the office sees all | `POST` | `/api/settings/logo` | `PublicController::uploadLogo` | Super admin |
| Profile photos: anyone signed in sets their own; members see their own, the office sees all | `DELETE` | `/api/settings/logo` | `PublicController::removeLogo` | Super admin |

## Appendix B: Database tables

Generated from the development database (all migrations applied). Tables marked *(platform)* are
in the platform database; the rest are in each SACCO's database.

#### `approvals`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `kind` | varchar(30) |  |
| `area` | varchar(20) |  |
| `handler` | varchar(190) |  |
| `method` | varchar(8) |  |
| `path` | varchar(190) |  |
| `params` | text |  |
| `body` | mediumtext |  |
| `amount` | decimal(15,2) |  |
| `summary` | varchar(255) |  |
| `member_id` | int(10) unsigned | nullable |
| `status` | enum('pending','approving','approved','rejected','cancelled') |  |
| `requested_by` | int(10) unsigned |  |
| `requested_at` | datetime |  |
| `decided_by` | int(10) unsigned | nullable |
| `decided_at` | datetime | nullable |
| `note` | varchar(255) | nullable |

#### `audit_log`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `actor_id` | int(10) unsigned | nullable |
| `action` | varchar(60) |  |
| `subject_type` | varchar(40) | nullable |
| `subject_id` | int(10) unsigned | nullable |
| `details` | longtext | nullable |
| `ip` | varchar(45) | nullable |
| `created_at` | timestamp |  |

#### `bank_rec_items`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `reconciliation_id` | int(10) unsigned | → bank_reconciliations.id |
| `line_key` | varchar(120) |  |
| `amount` | decimal(15,2) |  |

#### `bank_reconciliations`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `account_id` | int(10) unsigned | → gl_accounts.id |
| `statement_date` | date |  |
| `statement_balance` | decimal(15,2) |  |
| `status` | enum('open','completed') |  |
| `created_by` | int(10) unsigned | nullable |
| `completed_by` | int(10) unsigned | nullable |
| `completed_at` | datetime | nullable |
| `created_at` | timestamp |  |

#### `budgets`

| Column | Type | Notes |
|---|---|---|
| `year` | smallint(5) unsigned | primary key |
| `account_id` | int(10) unsigned | primary key, → gl_accounts.id |
| `amount` | decimal(15,2) |  |
| `updated_by` | int(10) unsigned | nullable |
| `updated_at` | timestamp |  |

#### `cashbook`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `kind` | enum('income','expense') |  |
| `category` | varchar(60) |  |
| `account_id` | int(10) unsigned | nullable |
| `money_account_id` | int(10) unsigned | nullable |
| `amount` | decimal(15,2) |  |
| `entry_date` | date |  |
| `description` | varchar(255) | nullable |
| `reference` | varchar(80) | nullable |
| `reversal_of` | int(10) unsigned | unique, nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `closed_years`

| Column | Type | Notes |
|---|---|---|
| `year` | smallint(5) unsigned | primary key |
| `journal_id` | bigint(20) unsigned | nullable |
| `surplus` | decimal(15,2) |  |
| `snapshot` | text |  |
| `closed_by` | int(10) unsigned | nullable |
| `closed_at` | timestamp |  |

#### `committee_questions`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `topic` | varchar(120) |  |
| `question` | text |  |
| `setting_key` | varchar(60) | nullable |
| `status` | enum('open','decided') |  |
| `decision` | text | nullable |
| `decided_value` | varchar(255) | nullable |
| `meeting` | varchar(160) | nullable |
| `decided_on` | date | nullable |
| `decided_by` | int(10) unsigned | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |
| `updated_at` | timestamp |  |

#### `developers` (platform)

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `full_name` | varchar(160) |  |
| `email` | varchar(190) | unique |
| `password_hash` | varchar(255) |  |
| `must_change_password` | tinyint(1) |  |
| `status` | enum('active','suspended') |  |
| `failed_attempts` | int(10) unsigned |  |
| `locked_until` | datetime | nullable |
| `last_login_at` | datetime | nullable |
| `created_at` | timestamp |  |

#### `dividend_runs`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `kind` | enum('dividend','profit') |  |
| `label` | varchar(80) |  |
| `year` | smallint(5) unsigned | nullable |
| `rate_percent` | decimal(6,3) |  |
| `pool` | decimal(15,2) | nullable |
| `basis` | varchar(40) | nullable |
| `credit_account` | enum('savings','shares') |  |
| `record_date` | date |  |
| `value_date` | date |  |
| `member_count` | int(10) unsigned |  |
| `total_shares` | decimal(15,2) |  |
| `total_dividend` | decimal(15,2) |  |
| `status` | enum('posted','reversed') |  |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |
| `reversed_by` | int(10) unsigned | nullable |
| `reversed_at` | datetime | nullable |
| `reversal_reason` | varchar(255) | nullable |

#### `gl_accounts`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `code` | varchar(10) | unique |
| `name` | varchar(120) |  |
| `type` | enum('asset','liability','equity','income','expense') |  |
| `is_money` | tinyint(1) |  |
| `system_key` | varchar(40) | unique, nullable |
| `description` | varchar(255) | nullable |
| `status` | enum('active','archived') |  |
| `created_at` | timestamp |  |

#### `investment_returns`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `investment_id` | int(10) unsigned | → investments.id |
| `kind` | enum('income','gain') |  |
| `amount` | decimal(15,2) |  |
| `received_on` | date |  |
| `note` | varchar(255) | nullable |
| `reversal_of` | int(10) unsigned | unique, nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `investments`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `name` | varchar(120) |  |
| `kind` | enum('mutual_fund','fixed_deposit','treasury','shares','property','business','other') |  |
| `institution` | varchar(120) | nullable |
| `amount` | decimal(15,2) |  |
| `started_on` | date |  |
| `expected_return_percent` | decimal(6,3) |  |
| `status` | enum('active','closed') |  |
| `closed_on` | date | nullable |
| `closing_value` | decimal(15,2) | nullable |
| `notes` | varchar(255) | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |
| `updated_at` | timestamp |  |

#### `journal_entries`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `entry_no` | varchar(20) | unique, nullable |
| `entry_date` | date |  |
| `narration` | varchar(255) |  |
| `reference` | varchar(80) | nullable |
| `auto` | tinyint(1) |  |
| `source` | varchar(40) |  |
| `source_id` | bigint(20) unsigned | nullable |
| `reversal_of` | bigint(20) unsigned | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `journal_lines`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `entry_id` | bigint(20) unsigned | → journal_entries.id |
| `account_id` | int(10) unsigned | → gl_accounts.id |
| `debit` | decimal(15,2) |  |
| `credit` | decimal(15,2) |  |
| `member_id` | int(10) unsigned | nullable |
| `memo` | varchar(255) | nullable |

#### `loan_charges`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `loan_id` | int(10) unsigned | → loans.id |
| `type` | enum('penalty','fee') |  |
| `amount` | decimal(15,2) |  |
| `paid` | decimal(15,2) |  |
| `charged_on` | date |  |
| `note` | varchar(255) | nullable |
| `waived_at` | datetime | nullable |
| `waived_by` | int(10) unsigned | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `loan_followups`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `loan_id` | int(10) unsigned |  |
| `kind` | enum('note','promise','reminder','guarantors') |  |
| `note` | varchar(500) | nullable |
| `promise_date` | date | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | datetime |  |

#### `loan_guarantors`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `loan_id` | int(10) unsigned | → loans.id |
| `guarantor_id` | int(10) unsigned | → users.id |
| `amount` | decimal(15,2) |  |
| `requested_amount` | decimal(15,2) | nullable |
| `replaces_id` | int(10) unsigned | nullable |
| `status` | enum('pending','accepted','declined','withdrawn','released') |  |
| `responded_at` | datetime | nullable |
| `created_at` | timestamp |  |

#### `loan_installments`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `loan_id` | int(10) unsigned | → loans.id |
| `number` | smallint(5) unsigned |  |
| `due_date` | date |  |
| `principal` | decimal(15,2) |  |
| `interest` | decimal(15,2) |  |
| `original_principal` | decimal(15,2) | nullable |
| `original_interest` | decimal(15,2) | nullable |
| `principal_paid` | decimal(15,2) |  |
| `interest_paid` | decimal(15,2) |  |
| `demanded` | decimal(15,2) | nullable |
| `paid_in_month` | decimal(15,2) | nullable |
| `capitalised` | decimal(15,2) |  |
| `short` | decimal(15,2) |  |
| `balance_after` | decimal(15,2) | nullable |
| `cleared_on` | date | nullable |

#### `loan_payment_allocations`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `payment_id` | bigint(20) unsigned |  |
| `loan_id` | int(10) unsigned |  |
| `part` | enum('principal','interest','penalty','fee') |  |
| `amount` | decimal(15,2) |  |

#### `loan_payments`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `loan_id` | int(10) unsigned | → loans.id |
| `amount` | decimal(15,2) |  |
| `paid_on` | date |  |
| `reference` | varchar(80) | nullable |
| `narration` | varchar(255) | nullable |
| `reversal_of` | bigint(20) unsigned | unique, → loan_payments.id, nullable |
| `batch_id` | int(10) unsigned | → payroll_batches.id, nullable |
| `transfer_id` | int(10) unsigned | nullable |
| `money_account_id` | int(10) unsigned | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `loan_products`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `name` | varchar(80) |  |
| `description` | varchar(255) | nullable |
| `interest_rate_monthly` | decimal(5,2) |  |
| `max_months` | smallint(5) unsigned |  |
| `savings_multiplier` | decimal(5,2) |  |
| `processing_fee_type` | enum('flat','percent','bands') |  |
| `processing_fee` | decimal(15,2) |  |
| `processing_fee_percent` | decimal(5,2) |  |
| `processing_fee_bands` | text | nullable |
| `min_amount` | decimal(15,2) | nullable |
| `max_amount` | decimal(15,2) | nullable |
| `min_member_months` | smallint(5) unsigned | nullable |
| `max_open` | tinyint(3) unsigned |  |
| `open_months` | varchar(40) | nullable |
| `allow_top_up` | tinyint(1) |  |
| `min_guarantors` | tinyint(3) unsigned |  |
| `guarantee_cover_percent` | smallint(5) unsigned |  |
| `status` | enum('active','archived') |  |
| `created_at` | timestamp |  |
| `updated_at` | timestamp |  |

#### `loan_reminders`

| Column | Type | Notes |
|---|---|---|
| `installment_id` | int(10) unsigned | primary key |
| `kind` | enum('due_soon','overdue') | primary key |
| `sent_on` | date |  |

#### `loan_securities`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `loan_id` | int(10) unsigned | → loans.id |
| `kind` | varchar(40) |  |
| `description` | varchar(255) |  |
| `value` | decimal(14,2) | nullable |
| `reference` | varchar(80) | nullable |
| `kept_at` | varchar(120) | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |
| `returned_on` | date | nullable |
| `returned_by` | int(10) unsigned | nullable |

#### `loans`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `loan_no` | varchar(20) | unique, nullable |
| `user_id` | int(10) unsigned | → users.id |
| `product_id` | int(10) unsigned | → loan_products.id, nullable |
| `replaces_loan_id` | int(10) unsigned | nullable |
| `source` | enum('applied','old_records') |  |
| `amount` | decimal(15,2) |  |
| `self_cover` | decimal(15,2) |  |
| `months` | smallint(5) unsigned |  |
| `interest_rate_monthly` | decimal(5,2) |  |
| `interest_method` | enum('reducing_balance') |  |
| `purpose` | varchar(255) | nullable |
| `status` | enum('pending_guarantors','pending_approval','approved','active','closed','rejected','cancelled') |  |
| `decided_by` | int(10) unsigned | nullable |
| `decided_at` | datetime | nullable |
| `decision_note` | varchar(255) | nullable |
| `disbursed_by` | int(10) unsigned | nullable |
| `disbursed_on` | date | nullable |
| `disbursement_ref` | varchar(80) | nullable |
| `money_account_id` | int(10) unsigned | nullable |
| `processing_fee` | decimal(15,2) |  |
| `fee_from_savings` | tinyint(1) |  |
| `fee_charged_on` | date | nullable |
| `fee_transaction_id` | bigint(20) unsigned | nullable |
| `settled_amount` | decimal(15,2) |  |
| `closed_on` | date | nullable |
| `settled_early_on` | date | nullable |
| `created_at` | timestamp |  |
| `updated_at` | timestamp |  |

#### `login_log`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | nullable |
| `login` | varchar(190) |  |
| `success` | tinyint(1) |  |
| `reason` | varchar(40) | nullable |
| `ip` | varchar(45) | nullable |
| `user_agent` | varchar(255) | nullable |
| `created_at` | timestamp |  |

#### `login_throttle` (platform)

| Column | Type | Notes |
|---|---|---|
| `ip` | varchar(45) | primary key |
| `failures` | int(10) unsigned |  |
| `window_start` | datetime |  |

#### `member_exits`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | → users.id |
| `reason` | varchar(255) |  |
| `savings_paid` | decimal(15,2) |  |
| `shares_paid` | decimal(15,2) |  |
| `cheque_no` | varchar(80) | nullable |
| `exit_date` | date |  |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `membership_fees`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | → users.id |
| `kind` | enum('subscription','membership') |  |
| `year` | smallint(5) unsigned |  |
| `amount` | decimal(15,2) |  |
| `status` | enum('unpaid','paid','waived') |  |
| `method` | enum('savings','cash','old_system') | nullable |
| `money_account_id` | int(10) unsigned | nullable |
| `paid_on` | date | nullable |
| `reference` | varchar(80) | nullable |
| `transaction_id` | bigint(20) unsigned | nullable |
| `note` | varchar(255) | nullable |
| `created_by` | int(10) unsigned | nullable |
| `paid_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |
| `updated_at` | timestamp |  |

#### `next_of_kin`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | → users.id |
| `full_name` | varchar(160) |  |
| `relationship` | varchar(40) |  |
| `phone` | varchar(30) | nullable |
| `share_percent` | decimal(5,2) |  |
| `created_at` | timestamp |  |

#### `notices`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `title` | varchar(120) |  |
| `body` | text |  |
| `starts_on` | date |  |
| `ends_on` | date | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `notifications`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | → users.id |
| `title` | varchar(160) |  |
| `body` | text |  |
| `link` | varchar(160) | nullable |
| `kind` | varchar(40) |  |
| `created_by` | int(10) unsigned | nullable |
| `read_at` | datetime | nullable |
| `email_status` | enum('none','queued','sending','sent','failed') |  |
| `email_claim` | char(16) | nullable |
| `email_tries` | tinyint(3) unsigned |  |
| `emailed_at` | datetime | nullable |
| `email_error` | varchar(255) | nullable |
| `created_at` | timestamp |  |

#### `office_messages`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `member_id` | int(10) unsigned |  |
| `sender_id` | int(10) unsigned |  |
| `from_office` | tinyint(1) |  |
| `body` | text |  |
| `read_at` | datetime | nullable |
| `created_at` | timestamp |  |

#### `old_system_history`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | → users.id, nullable |
| `old_code` | varchar(20) |  |
| `entry_date` | date |  |
| `details` | varchar(255) | nullable |
| `voucher` | varchar(60) | nullable |
| `savings` | decimal(15,2) |  |
| `shares` | decimal(15,2) |  |
| `loan` | decimal(15,2) |  |
| `loan_interest` | decimal(15,2) |  |
| `savings_interest` | decimal(15,2) |  |
| `other` | decimal(15,2) |  |

#### `old_system_interest_payable`

| Column | Type | Notes |
|---|---|---|
| `user_id` | int(10) unsigned | primary key, → users.id |
| `amount` | decimal(15,2) |  |
| `as_at` | date |  |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `password_history`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | → users.id |
| `password_hash` | varchar(255) |  |
| `created_at` | timestamp |  |

#### `password_resets`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | → users.id, nullable |
| `token_hash` | char(64) | unique |
| `ip` | varchar(45) |  |
| `expires_at` | datetime |  |
| `used_at` | datetime | nullable |
| `created_at` | timestamp |  |

#### `payroll_batches`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `kind` | enum('payroll','transactions') |  |
| `period` | char(7) |  |
| `file_name` | varchar(190) | nullable |
| `file_hash` | char(64) | nullable |
| `row_count` | int(10) unsigned |  |
| `total_savings` | decimal(15,2) |  |
| `total_withdrawn` | decimal(15,2) |  |
| `total_shares` | decimal(15,2) |  |
| `total_loans` | decimal(15,2) |  |
| `money_account_id` | int(10) unsigned | nullable |
| `quiet` | tinyint(1) |  |
| `first_date` | date | nullable |
| `last_date` | date | nullable |
| `status` | enum('posted','reversed') |  |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |
| `reversed_by` | int(10) unsigned | nullable |
| `reversed_at` | datetime | nullable |
| `reversal_reason` | varchar(255) | nullable |

#### `platform_audit` (platform)

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `developer_id` | int(10) unsigned | nullable |
| `sacco_id` | int(10) unsigned | nullable |
| `action` | varchar(60) |  |
| `details` | text | nullable |
| `ip` | varchar(45) | nullable |
| `created_at` | timestamp |  |

#### `saccos` (platform)

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `code` | varchar(40) | unique |
| `name` | varchar(160) |  |
| `short_name` | varchar(40) | nullable |
| `domain` | varchar(190) | unique, nullable |
| `db_name` | varchar(64) | unique |
| `logo_url` | varchar(255) | nullable |
| `login_image` | varchar(255) | nullable |
| `slogan` | varchar(160) | nullable |
| `about` | varchar(255) | nullable |
| `brand_color` | char(7) |  |
| `currency` | char(3) |  |
| `status` | enum('active','paused') |  |
| `created_at` | timestamp |  |
| `updated_at` | timestamp |  |

#### `savings_interest`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned |  |
| `month` | char(7) |  |
| `balance` | decimal(15,2) |  |
| `rate_percent_month` | decimal(9,5) |  |
| `amount` | decimal(15,2) |  |
| `created_at` | timestamp |  |

#### `savings_interest_payouts`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned |  |
| `amount` | decimal(15,2) |  |
| `method` | enum('cash','savings') |  |
| `paid_on` | date |  |
| `transaction_id` | bigint(20) unsigned | nullable |
| `money_account_id` | int(10) unsigned | nullable |
| `reference` | varchar(80) | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `schema_migrations`

| Column | Type | Notes |
|---|---|---|
| `filename` | varchar(190) | primary key |
| `applied_at` | timestamp |  |

#### `settings`

| Column | Type | Notes |
|---|---|---|
| `key` | varchar(60) | primary key |
| `value` | varchar(255) |  |
| `updated_by` | int(10) unsigned | nullable |
| `updated_at` | timestamp |  |

#### `transactions`

| Column | Type | Notes |
|---|---|---|
| `id` | bigint(20) unsigned | primary key, auto increment |
| `user_id` | int(10) unsigned | → users.id |
| `account` | enum('savings','shares') |  |
| `type` | enum('opening_balance','deposit','withdrawal','adjustment','dividend','reversal','charge','profit','transfer','membership_fee','subscription','loan_fee','interest') |  |
| `amount` | decimal(15,2) |  |
| `balance_after` | decimal(15,2) |  |
| `value_date` | date |  |
| `reference` | varchar(80) | nullable |
| `narration` | varchar(255) | nullable |
| `reversal_of` | bigint(20) unsigned | unique, → transactions.id, nullable |
| `in_error` | tinyint(1) |  |
| `batch_id` | int(10) unsigned | → payroll_batches.id, nullable |
| `dividend_run_id` | int(10) unsigned | → dividend_runs.id, nullable |
| `transfer_id` | int(10) unsigned | nullable |
| `money_account_id` | int(10) unsigned | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |

#### `transfers`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `transfer_no` | varchar(20) | unique, nullable |
| `from_user_id` | int(10) unsigned | → users.id |
| `from_account` | enum('savings','shares') |  |
| `to_user_id` | int(10) unsigned | → users.id |
| `to_account` | enum('savings','shares','loan') |  |
| `loan_id` | int(10) unsigned | nullable |
| `amount` | decimal(15,2) |  |
| `value_date` | date |  |
| `reason` | varchar(255) |  |
| `status` | enum('posted','reversed') |  |
| `out_transaction_id` | bigint(20) unsigned | nullable |
| `in_transaction_id` | bigint(20) unsigned | nullable |
| `loan_payment_id` | bigint(20) unsigned | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |
| `reversed_by` | int(10) unsigned | nullable |
| `reversed_on` | date | nullable |
| `reversal_reason` | varchar(255) | nullable |

#### `users`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `full_name` | varchar(160) |  |
| `email` | varchar(190) | unique, nullable |
| `email_alerts` | tinyint(1) |  |
| `employee_no` | varchar(40) | unique, nullable |
| `account_no` | varchar(40) | unique, nullable |
| `joined_on` | date | nullable |
| `phone` | varchar(30) | nullable |
| `national_id` | varchar(30) | nullable |
| `date_of_birth` | date | nullable |
| `gender` | enum('female','male') | nullable |
| `department` | varchar(80) | nullable |
| `position` | varchar(80) | nullable |
| `address` | varchar(255) | nullable |
| `photo` | varchar(20) | nullable |
| `credit_grade` | enum('new','good','fair','poor') | nullable |
| `slow_payer_since` | date | nullable |
| `slow_payer_note` | varchar(255) | nullable |
| `slow_payer_by` | int(10) unsigned | nullable |
| `role` | enum('super_admin','admin','staff','member') |  |
| `linked_member_id` | int(10) unsigned | unique, nullable |
| `office_via_member` | tinyint(1) |  |
| `status` | enum('active','suspended','left') |  |
| `source` | enum('manual','api') |  |
| `external_id` | varchar(64) | unique, nullable |
| `password_hash` | varchar(255) |  |
| `must_change_password` | tinyint(1) |  |
| `password_changed_at` | datetime | nullable |
| `totp_secret` | varchar(64) | nullable |
| `totp_enabled_at` | datetime | nullable |
| `totp_last_step` | bigint(20) unsigned | nullable |
| `totp_recovery` | text | nullable |
| `failed_attempts` | tinyint(3) unsigned |  |
| `locked_until` | datetime | nullable |
| `last_login_at` | datetime | nullable |
| `welcomed_at` | datetime | nullable |
| `created_by` | int(10) unsigned | nullable |
| `created_at` | timestamp |  |
| `updated_at` | timestamp |  |

#### `withdrawal_requests`

| Column | Type | Notes |
|---|---|---|
| `id` | int(10) unsigned | primary key, auto increment |
| `request_no` | varchar(20) | unique, nullable |
| `user_id` | int(10) unsigned | → users.id |
| `amount` | decimal(15,2) |  |
| `fee` | decimal(15,2) |  |
| `fee_on_top` | tinyint(1) |  |
| `reason` | varchar(255) | nullable |
| `status` | enum('pending','approved','paid','rejected','cancelled') |  |
| `decided_by` | int(10) unsigned | nullable |
| `decided_at` | datetime | nullable |
| `decision_note` | varchar(255) | nullable |
| `cheque_no` | varchar(80) | nullable |
| `paid_on` | date | nullable |
| `paid_by` | int(10) unsigned | nullable |
| `transaction_id` | bigint(20) unsigned | → transactions.id, nullable |
| `created_at` | timestamp |  |
| `updated_at` | timestamp |  |

## Appendix C: SACCO settings

Generated from `SettingsController`. These are the rules a super admin changes on the Setup page.
The value column shows the development copy, not necessarily the live values. Some settings the
system keeps for its own bookkeeping (such as `daily_run_on` and `loan_rolling_from`) are not
shown on Setup.

| Setting (key) | What it controls | Value in the development copy |
|---|---|---|
| `approval_limit` | A second office person approves money actions of this amount or more (0 = off) | 0 |
| `guarantor_warning_days` | Tell the guarantors of a loan automatically once it is this many days late (0 = off) | 0 |
| `loan_max_months` | Longest a member can choose to repay a loan over, in months (a loan type may be shorter) | 24 |
| `loan_min_member_months` | Months of saving before a loan | 0 |
| `guarantor_min_member_months` | Months of membership to be a guarantor | 0 |
| `loan_penalty_percent` | Late-payment penalty, % of what is late (0 = none) | 0 |
| `slow_payer_limit_percent` | Borrowing limit for a member the office marks as a slow payer, % of the usual limit (100 = no cut) | 50 |
| `loan_reminder_days` | Remind members this many days before an instalment is due | 3 |
| `monthly_statements` | A short statement to every member on the 1st of each month | off |
| `loan_reminders` | Loan reminders (due soon and late) to members and the super admin | on |
| `loan_fee_from` | Where a loan's processing fee is taken from | savings |
| `withdrawal_fee_percent` | Withdrawal fee, % of the amount withdrawn | 3 |
| `withdrawal_fee_mode` | How the withdrawal fee is taken | on_top |
| `savings_min_balance` | Savings that must always stay in the account | 20000 |
| `share_price` | Price of one share | 40000 |
| `min_shares` | Shares every member must hold | 5 |
| `membership_fee_once` | Membership fee, paid once (0 = none) | 25000 |
| `subscription_fee_annual` | Subscription every year (0 = none) | 20000 |
| `dividend_rate_percent` | Dividend a year, % of each member's share capital | 40 |
| `savings_interest_rate` | Interest members' savings earn, % (0 = none) | 6 |
| `savings_interest_per` | That savings interest rate is | year |
| `profit_basis` | Investment profit is shared by | average_savings |
| `admins_can_members` | Admins may add and change members | no |
| `admins_can_money` | Admins may record and reverse money (deposits, payroll, transfers, withdrawals, fees, income, expenses, journals) | no |
| `admins_can_loans` | Admins may pay out and manage loans (approving is by role: admins approve loans above savings and super admins loans) | no |
| `admins_can_notices` | Admins may post notices | no |
| `profit_credit_account` | Members' profit share is added to | savings |
