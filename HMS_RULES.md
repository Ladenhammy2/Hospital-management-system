# HMS Non-Negotiable Rules

**Audience**: the AI engineer (Devin) and every human reviewer.
**Status**: these rules override convenience, speed and personal preference. They apply to every page, API, job, report, migration and test in the system.

## 0. How to Use This File

- **0.1** Read this file in full before starting any task, and re-read the relevant sections before implementing each page or slice.
- **0.2** Every rule has an ID (for example S-4). Every pull request description MUST list the rule IDs it relies on and confirm each one is met or explain why it does not apply.
- **0.3** Precedence when sources conflict: (1) this file, (2) `HMS_Page_Specifications.docx`, (3) `HMS_Development_Plan.docx`, (4) the AI's own judgement. A weaker source never overrides a stronger one.
- **0.4** If a requirement cannot be met without breaking a rule here, STOP and ask. Never weaken a rule to finish faster, never leave a silent workaround, never mark a rule "done" without a test that proves it.
- **0.5** Words: MUST and MUST NOT are absolute. SHOULD means required unless a written, approved exception exists.
- **0.6** Do not invent features. If it is not in the specification or an approved change, do not build it.

## 1. Locked Work (L)

- **L-1** The existing technology stack (frameworks, language versions, database, UI library, build tools, project structure) is fixed. MUST NOT replace, upgrade or add alternatives to it.
- **L-2** The existing login page and dashboard are fixed in design, layout, styling, components, routes and copy. MUST NOT redesign, restyle, restructure or rename them.
- **L-3** New code MUST match existing conventions exactly: folder layout, naming, code style, component patterns, API style, error handling, theming and design tokens. New pages MUST reuse existing components and styles.
- **L-4** The login page may be wired to real authentication endpoints only. Any new screen it needs (MFA code, forced password change, reset) is a separate screen in the same style, shown only after the design is approved.
- **L-5** The dashboard grows by adding menu items and widgets driven by permissions. It is never restructured.
- **L-6** New dependencies need written approval with reason, alternatives, licence and security record.
- **L-7** If a rule here appears to conflict with locked work, do not edit the locked work. Describe the conflict, propose the smallest change, and wait.
- **L-8** Visual or snapshot tests for the login page and dashboard MUST exist and pass. Any difference fails the build.

## 2. Architecture and Data Model (D)

- **D-1** Modular monolith. One module per domain (identity, patient, scheduling, clinical, laboratory, radiology, pharmacy, inventory, billing, reporting, admin). Modules talk through defined service interfaces, not by reaching into each other's tables.
- **D-2** Core chain: Patient, Visit, Encounter. Every order, note, diagnosis, prescription, result, charge and document attaches to an Encounter that belongs to a Visit. Visit has visit_type (OPD, IPD, Emergency). This keeps inpatient an extension, not a rewrite.
- **D-3** Reserve inpatient now: Ward, Bed and Bed Category masters (simple CRUD), OPD/IPD flags on departments and services, and the OPD-to-admission conversion path. Do not build inpatient workflows yet.
- **D-4** Every table that holds facility-owned data MUST carry `facility_id`. Every table MUST carry `created_by`, `created_at`, `updated_by`, `updated_at`. Use database-generated, non-guessable identifiers (UUID or equivalent) for anything exposed outside the server.
- **D-5** Money and quantities use exact decimal types. Never floating point. Currency is stored with every monetary value. Rounding rules are explicit and centralised.
- **D-6** All timestamps are stored in UTC with time zone and displayed in the facility time zone. Dates of birth that are estimated carry an `is_estimated` flag.
- **D-7** Soft state, not hard deletion: clinical, financial, stock, audit and master records are never physically deleted once used. They are deactivated, voided, reversed or amended.
- **D-8** Transactions copy what they need at the moment they happen (price, drug name and strength, test name, reference range used, tariff applied). Later master changes MUST NOT alter past records.
- **D-9** Status fields use controlled lists from the specification, with enforced transitions. Illegal transitions are rejected server-side.
- **D-10** Number sequences (MRN, visit, receipt, invoice, lab number, token, GRN, PO) are generated atomically in the database, never reused, never client-generated, and are unique per rule in the Number Sequence master.
- **D-11** Schema changes only through reviewed, reversible migrations. The application database account MUST NOT have schema-change rights.
- **D-12** Dropdown values come from masters, never hard-coded lists, except fixed status lists defined in the specification.

## 3. Scoping Rules (S)

Scoping decides which records a user may see or touch. It is enforced on the server, in one central place, on every read and write. It is the most important rule set in this file.

### 3.1 Principles

- **S-1** Deny by default. A user sees nothing unless a rule grants it. A missing scope is "no access", never "all access".
- **S-2** Server derived. Scope is computed on the server from the authenticated user's role, facility assignments, department assignments, store assignments and active status. Scope MUST NEVER come from client input (query string, body, header, hidden field, token claim that the client can change). Client filters may only narrow results further.
- **S-3** One enforcement point. All data access goes through a central scoped data layer (policy and query-scope component). Controllers, services, reports, exports, search, jobs and notifications MUST use it. Raw queries or ORM calls that bypass the scope layer are forbidden unless explicitly approved and tested.
- **S-4** Every endpoint, every verb. List, detail, create, update, status change, print, export, attachment download, search, autocomplete and report: all are scoped. Checking only the list endpoint is a defect.
- **S-5** Object-level check. When a record is fetched by ID, verify the user is allowed that specific record. Guessing or changing an ID MUST return "not found" (not "forbidden") so that existence is not leaked.
- **S-6** Defence in depth. Where the database supports row-level security, enable it for facility scope in addition to application checks. Background jobs, reports and exports run under an explicit service identity with its own limited scope.
- **S-7** Write scope equals read scope or narrower. A user can never create or move a record into a facility, department, store or counter outside their scope.

### 3.2 The Scope Dimensions

Every request is evaluated against all dimensions that apply. All must pass.

| Dimension | Rule |
|---|---|
| Facility | A user acts only inside the facilities assigned to them. Every facility-owned row is filtered by `facility_id`. A user with several facilities works in one selected facility at a time (the active facility), and cross-facility views are an explicit permission. |
| Role data scope | Each role has a data scope: Own records, Own department, Own facility, or All facilities. The scope is the ceiling for that role in every module. |
| Department / clinic | Clinical worklists, orders and notes are limited to the user's assigned departments and clinics. |
| Care relationship | Clinical detail of a patient is visible to staff who are involved in the patient's care now (open visit or encounter in the user's scope, a pending order for the user's section, or a prior encounter in the user's department) or who hold a record-wide permission. |
| Record ownership | Draft notes and unsigned results are editable only by their author. Finalised records are never editable by anyone (see C-5, D-7). |
| Sensitivity class | Restricted categories need an extra, specific permission regardless of role (see 3.4). |
| Store / location | Inventory and pharmacy users act only on stores assigned to them. Cost prices and valuation need a separate permission. |
| Counter / shift | A cashier sees and changes only payments, receipts and shift data of their own open shift and counter. Supervisors see their counters. |
| Section / modality | Lab users are limited to their lab sections, radiology users to their modalities, unless granted wider scope. |
| Time | Accounts have valid-from and valid-to. Back-dating and late-editing windows are limited by permission limits (A1.3). Closed fiscal periods and closed shifts are read-only. |
| Payer / category | Insurer, sponsor and corporate data (member lists, balances, contract terms) is visible only to finance roles with that permission. |

> **Enforcement status (Dec 2026).** Dimensions live in the codebase
> today: **Facility** (= the user's active branch — `TenantContext`
> global scopes on every tenant model), **Record ownership**
> (author-only draft edits, C-5), **Time** (account validity at
> login), and **Care relationship** *for restricted lab data only*
> (`RestrictedLab::careFor`, below — the general clinical-read
> dimension is still unenforced). Stored or designed but **not yet
> enforced**: `Role.data_scope` (the column exists; it does not
> narrow queries), Department/clinic (the worklist Mine/All toggle
> is a view choice, not an enforcement), Store/counter,
> Section/modality, Payer, and Care relationship outside the lab.
> Effective scope is therefore **own-branch + page capability** —
> narrower than the model above, so it fails closed. Multi-facility
> assignment and department lanes are phase-2 work; a slice that
> needs an unenforced dimension must say so explicitly rather than
> assume it exists.
>
> **Laboratory module status (Dec 2026).** Full pipeline live:
> B5.7 order (with C-11 consent flags — `consent_required` on the
> test master, `consent_obtained`/`consent_note` per line, enforced
> at ordering) → B6.1–B6.3 sample lifecycle → B6.5 entry → B6.6
> validation (SoD; `B6.6S` is the assignable self-validation
> override) → B6.7 release/print → chart read-back (C-6). Parent
> order status rolls up from items (`LabOrder::syncFromItems`).
>
> **Restricted class:** enforced — `B6.R` view is the class
> permission; `RestrictedLab` masks names/codes/values on every lab
> surface incl. the consult chart and tube labels; audit reasons use
> `[restricted test]` (S-12). **S-9's AND clause** is enforced via
> `RestrictedLab::careFor` — the relationship is: ordering or
> treating clinician, an open encounter for the visit, a pending
> order for the user's section (a lab work cap while the line is in
> the pipeline), a pipeline actor on the record, or a record-wide
> (is_system) role. **S-10** break-glass: `POST
> /laboratory/break-glass` — mandatory reason → audited
> `BREAK-GLASS` + `security_alerts` row, 15-minute single-record
> read-only grant; writes always refuse.
>
> **Ops pages:** B6.8 critical-alert acknowledge queue (rollup: one
> open alert per item+analyte — a re-fire on a later version bumps
> `occurrences` and re-points the snapshot; an acknowledged alert
> stays closed so each episode needs its own note, C-4), B6.9 QC
> records, B6.10 analyzer log, B6.11 referrals, B6.12 reagent stock
> ledger (I-1/I-2/I-3/I-5).
>
> **B6.10 ingest:** `POST /api/lab/analyzer-messages` — the V-13
> machine path, authenticated per message by an A-10
> `integration_keys` bearer token (SHA-256-hashed, scope-pinned,
> revocable/rotatable via `php artisan lab:analyzer-key`), throttled
> 120/min, validated; the analyzer identity comes from the key, not
> the payload. Failures raise `integration_auth_failed` alerts +
> generic 401 with a correlation id. **Not built:** frame→result
> mapping (per-instrument dialects — `markMapped`/`markError` await
> it) and outbound order frames.
>
> **Integrity hardening:** `lab_result_values` are soft-deleted so a
> draft rewrite can never destroy a raised alert (D-7/C-4); draft
> rewrites audit the replaced values (U-1); unique index on
> `(lab_order_item_id, version)` plus `lockForUpdate` guards on every
> status transition (V-9).
>
> **Radiology module status (Dec 2026).** Full pipeline live: B5.8
> requisition (per-line `side` + stamped `contrast_flag`/
> `pregnancy_flag` safety markers) → B7.1 worklist lanes
> (unscheduled/booked/awaiting_report/awaiting_approval; modality and
> slot-date filters are a *view* choice, not an access rule) → B7.2
> book/drop/perform (C-9 radiographer stamp; walk-in performs stamp an
> implicit slot) → B7.3 dictate draft → submit → second-signature
> approval (Z-4 SoD; `B7.3S` is the assignable self-approval override)
> → C-5 amendments (new version, mandatory reason, prior version
> frozen — print shows both AMENDED/SUPERSEDED banners) → B7.4
> attachments (strict extension allow-list jpg/png/webp/dcm/pdf,
> 20 MB cap, private `local` disk, downloads only through the scoped
> route, detach soft-deletes the row) → B7.5 print → chart read-back.
> `approved_at` is the single visibility gate — the consult chart and
> B7.5 print only ever render approved versions. Parent order rolls
> `ordered → in_progress → completed` via `ImagingOrder::syncFromItems`
> (items lock before the order everywhere, V-9; unique
> `(imaging_order_item_id, version)` backstops the amend chain).
> A7.4 report templates feed the dictation desk (modality-bound or
> generic boilerplate, copied into the draft — no FK back, so
> template edits can't rewrite signed history).
>
> **Not built (documented):** S-9 modality scoping for radiology
> (user↔modality assignment — phase-2, same shape as the lab's
> outside care-relationship deferral); the PACS/DICOM *link* half of
> B7.4 (file attachments only); room/resource booking (the slot is a
> timestamp on the item); a formal contrast pre-checklist (spec
> question). Platform fix landed with this module: blank
> `display_order` on any shared-master save now coalesces to the
> column default — previously an explicit NULL violated the NOT NULL
> column (surfaced first on A7.4).
>
> **Pharmacy module status (Dec 2026).** Full dispensing pipeline
> live: B8.1 queue (branch-signed Rxs, allergy/pregnancy/controlled
> flags) → B8.2 desk (per-line partial issue against remaining
> quantities, FEFO auto-picks, manual batch overrides requiring a
> reason, live substitution with reason — invoiced at the dispensed
> drug's price, audited old→new) → B8.3 counter sale (optional
> registered patient or free-text buyer) → B8.5 returns (A8.23
> `restock` reasons re-shelf into pick batches, others write off) →
> B8.6 stock view (derived balances, batch cards, quarantine toggles,
> cost columns gated B8.6.edit per I-8) + reasoned receipts/issues/
> adjustments (A8.22 masters; `requires_approval` reasons need a
> different approver — Z-4) → B8.7 expiry alerts (expired/≤30d/≤90d
> with reasoned write-offs) → B8.8 counselling notes per line →
> I-10 append-only controlled register with running `balance_after`
> and CSV export. Stock is ledger-only (I-1): `pharmacy_stock_movements`
> rows are the truth, batch balances derive by SUM; outward moves
> reject expired/quarantined batches (I-2) and can't oversell unless
> `stores.allow_negative` (I-3). Dispensing posts movements + invoice
> lines in ONE transaction (I-4) — `invoices`/`invoice_items`/
> `payments` are the B9 seed. `pharmacy.dispense_flow` picks the
> house flow (`dispense_first` default posts an unpaid invoice;
> `pay_first` requires a covering payment in the same call) — either
> way a per-dispense payment can attach. Controlled drugs force a
> verified second signature: a different active company user whose
> password must check (Z-4 — the denied audit is recorded outside
> the transaction so it survives rollback). A8.24 prices are
> effective-dated and land `pending` until a *different* user
> approves (M-6/Z-4); unresolved prices post 0.00 flagged
> `price_unresolved`, never blocking the med. Voiding a dispensation
> counter-moves stock to its pick batches, rolls Rx lines back and
> cancels the invoice — refused once payments exist (refund instead).
>
> **Not built (documented):** I-9 user↔store assignment (one
> pharmacy store per branch resolves server-side — phase-2, same
> family as S-9); B10 procurement (suppliers master exists);
> B9.3 payment collection UI (invoices post but settle nowhere yet);
> inter-store transfers (B10.7).

### 3.3 Default Scope by Role (starting point, stored as data, adjustable by the administrator)

| Role | Facility | Department / section | Patient data | Notable limits |
|---|---|---|---|---|
| Administrator | Assigned facilities | All | No clinical detail by default | Manages users and masters; cannot approve own changes; MFA required |
| Registration clerk | Own facility | Registration | Demographics, visits, queue only | No clinical notes, results or diagnoses |
| Triage / OPD nurse | Own facility | Own clinics | Vitals, triage, nursing notes, patients in the active queue | No billing detail, no other clinics' notes |
| Doctor | Own facility | Own clinics | Patients in own clinics or under active care; prior history within the facility | Restricted classes need extra permission; cross-facility history needs permission |
| Lab technologist | Own facility | Own lab sections | Orders and samples for their sections; patient identity limited to what is needed | No consultation notes; no prices unless granted |
| Lab supervisor | Own facility | All lab sections | As above plus validation and QC | Cannot validate own entered results if separation applies |
| Radiographer / radiologist | Own facility | Own modalities | Orders and reports for their modalities | |
| Pharmacist | Own facility | Own pharmacy stores | Prescriptions and dispensing; allergies and relevant diagnoses | No full clinical notes |
| Pharmacy assistant | Own facility | Own pharmacy stores | Dispensing queue only | Cannot override safety alerts |
| Cashier | Own facility | Own counter | Invoices and payments of the open shift | No clinical data beyond charge descriptions |
| Cashier supervisor | Own facility | Own counters | Shift closing, voids, refunds within limit | |
| Store keeper | Own facility | Own stores | Stock only, no patient data | |
| Finance / accountant | Assigned facilities | Finance | Financial data, claims, ledgers; no clinical detail | |
| Records / HIM officer | Own facility | Records | Demographics, merges, document filing | Merge actions audited and reversible |
| Manager | Assigned facilities | Reports | Aggregated data and dashboards; patient-level only with permission | |
| Auditor / security officer | Assigned facilities | Audit | Read-only audit, access and security logs | Cannot change any business data |
| Surveillance officer | Own facility | Notifiable diseases | Notifiable cases only | |

### 3.4 Sensitive and Restricted Records

- **S-8** Restricted classes are: HIV and sexually transmitted infection data, mental health, substance use, sexual and reproductive health, gender-based violence and safeguarding, minors' protection cases, genetic data, VIP patients, and staff or relatives of staff who are patients. The Diagnosis, Lab Test, Procedure, Clinical Template and Document Type masters carry a restricted flag that drives this.
- **S-9** Restricted data is hidden or masked unless the user has the specific permission for that class AND a care relationship. A masked value shows only that restricted data exists.
- **S-10** Break-glass: a user without the permission may open a restricted record for a genuine emergency by entering a reason. Access is time limited, fully audited, and an alert goes to the security officer and the patient's primary clinician. Break-glass never allows edits to finalised records.
- **S-11** Staff-as-patient and VIP records use the same restricted treatment, and their access is reviewed regularly through the audit reports (B14.12).
- **S-12** Results and diagnoses of restricted classes never appear in SMS, email, print previews, queue screens, shared dashboards, search suggestions or logs.

### 3.5 Search, Lists, Reports and Exports

- **S-13** Patient search returns only patients inside the user's facility scope, minimal fields (name, age, sex, MRN, last visit), rate limited, with every search audited. No wildcard or bulk enumeration. Minimum search input length enforced.
- **S-14** Autocomplete and dropdowns that return people or patients obey the same scope as search.
- **S-15** Reports and dashboards apply the same row scope as screens. A manager's aggregate report is computed from rows the manager is allowed to see, or from approved aggregate views. Small-count cells below the configured threshold are suppressed in anything shared outside the hospital.
- **S-16** Exports (Excel, CSV, PDF, API, DHIS2) need the export permission, apply scope, are limited in size, are audited with the filters used, and carry a visible watermark or footer with user and time when they include patient-level data.
- **S-17** Attachments and documents are served through an authorised download endpoint that checks scope on every request. Direct file URLs are forbidden.
- **S-18** Notifications and messages go only to the intended recipient, contain the minimum content (no diagnoses or results), and obey opt-out.

### 3.6 Testing Scope

- **S-19** Every endpoint has automated negative tests for: no login, wrong role, wrong facility, wrong department, wrong store or counter, wrong record owner, restricted record without permission, expired account, inactive facility, changed ID, and attempts to widen scope with query parameters.
- **S-20** A shared scope test suite runs against all modules in CI. A new page is not complete until it is covered by it.

## 4. Authentication and Sessions (A)

- **A-1** Every endpoint requires authentication except the documented public ones (login, password reset request, health check). Public endpoints are rate limited.
- **A-2** Passwords are hashed with Argon2id (or bcrypt with a strong cost where Argon2id is unavailable). Never reversible encryption, never logged, never returned.
- **A-3** The password policy from A1.6 is enforced on the server: length, complexity, history, expiry, rejection of common and breached passwords.
- **A-4** Lockout after the configured failed attempts, with automatic unlock timing and administrator unlock. Lockout and responses MUST NOT reveal whether a username exists. Login errors are generic.
- **A-5** MFA (TOTP) is required for administrators, finance approvers, pharmacy controlled-drug approvers and any role flagged by the administrator. It is available to every user.
- **A-6** Sessions have an idle timeout and an absolute timeout, secure HttpOnly SameSite cookies (or equivalent token storage that is not readable by scripts), rotation on login and privilege change, and immediate revocation on logout, password change, role change, deactivation or lockout.
- **A-7** Concurrent session limits per role. New login can be configured to end older sessions.
- **A-8** First login and reset accounts MUST change the password before doing anything else.
- **A-9** Password reset and one-time codes are single use, short lived, rate limited and never sent with patient information.
- **A-10** Service accounts and integration keys are separate from human users, least privilege, rotated, and never shared.
- **A-11** Every login, logout, failure, lockout and MFA event is written to the Login and Session log (A1.5).
- **A-12** A user MUST NOT change their own role, facility access, permissions or active status.

## 5. Authorisation and Separation of Duties (Z)

- **Z-1** Authorisation is checked on the server for every action, at the permission level in the matrix (view, create, edit, deactivate or void, approve, print, export) plus limit values.
- **Z-2** Hidden buttons or disabled fields in the UI are a convenience only. The API MUST refuse the same action.
- **Z-3** Permissions are data, edited through the Roles and Permissions pages. Code checks permission names, never role names.
- **Z-4** Separation of duties, enforced in code:
  - The person who requests cannot approve: discounts, waivers, refunds, voids, stock adjustments, write-offs, price changes, journal entries, supplier payments.
  - The person who enters a lab result cannot validate it where double validation is configured.
  - The person who counts stock cannot approve the stock take adjustment.
  - The person who creates a user cannot be the only approver of that user's permissions.
  - A user cannot approve anything where they are the beneficiary.
- **Z-5** Approval limits come from permission limit values. Anything above the limit routes to a higher approver. Limits cannot be exceeded by repeating smaller actions (aggregate limits per day and per patient).
- **Z-6** Privilege changes (role, permission, facility, status) are audited, alert the security officer, and take effect on the next request.
- **Z-7** Mass assignment protection: APIs accept only explicitly allowed fields. Fields such as role, facility, status, created_by, totals, balances, and prices are never taken blindly from the client.

## 6. Application and Input Security (V)

- **V-1** Validate every input on the server using allow-lists: type, length, range, format, allowed values and cross-field rules from the specification. Client-side validation is only a convenience.
- **V-2** Use parameterised queries or the ORM only. No SQL, shell, template or path built from user input.
- **V-3** Encode all output for its context. Rich text fields use a strict sanitiser with an allow-list.
- **V-4** CSRF protection on state-changing requests, strict CORS (explicit origins), and request size limits.
- **V-5** Security headers on every response: Content-Security-Policy, Strict-Transport-Security, X-Content-Type-Options, frame protection, Referrer-Policy, Permissions-Policy. Introduce them without breaking locked pages and report conflicts.
- **V-6** Rate limiting and throttling on login, password reset, OTP, search, exports and any unauthenticated or costly endpoint. Add progressive delays and alerts for abuse.
- **V-7** File uploads: allow-listed types, size limits, content sniffing (not extension only), random storage names, malware scan, storage outside the web root, never executed, access checked on every download (S-17).
- **V-8** Idempotency keys on payment, receipt, refund, deposit, stock posting, claim submission and any endpoint that moves money or stock. A repeated request returns the original result.
- **V-9** Use database transactions and row locking or optimistic concurrency for any operation that changes money, stock, queue position, numbering or status. Two simultaneous requests MUST NOT double post, oversell stock or skip a status.
- **V-10** Errors returned to clients are generic and carry a correlation ID. Stack traces, SQL and internal paths are never exposed.
- **V-11** No sensitive data in URLs, query strings, page titles, local storage or analytics. Patient identifiers in URLs use opaque IDs.
- **V-12** Server-side request forgery, open redirects, unsafe deserialisation and XML external entities are blocked. Outbound calls go only to allow-listed hosts.
- **V-13** Integration endpoints (analyzers, PACS, SMS, payment, DHIS2) authenticate every message, validate and sanitise it, log it, and cannot write outside their defined mapping.

## 7. Data Protection and Privacy (P)

- **P-1** TLS for all traffic, including internal services and the database connection. Certificates are managed and monitored.
- **P-2** Encrypt backups. Encrypt the database disk. Use field-level encryption for the most sensitive fields (national ID, phone, restricted results, bank account numbers) with keys held outside the database and rotated.
- **P-3** No secrets in code, repository, images or logs. Use environment variables or a secrets manager. Secret scanning runs in CI and blocks the merge.
- **P-4** Patient data MUST NOT appear in application logs, error messages, exception trackers, URLs or analytics. Logs carry IDs and correlation data only.
- **P-5** Mask sensitive values in the UI when the user lacks permission (for example last four digits of an ID). Masking is applied on the server, not only in the browser.
- **P-6** Minimum necessary: each page, API response and print shows only the fields the role needs. Never return full records when a summary is enough.
- **P-7** Retention and disposal rules are configurable per record type. Disposal is a controlled, audited process. Test and training environments use synthetic data only; production data is never copied to development.
- **P-8** Patient requests (access, correction, restriction) are supported through controlled, audited processes. Corrections follow D-7 (amend, never overwrite).
- **P-9** Database roles are least privilege. The application account cannot alter schema and cannot update or delete audit tables. Administrative database access is separate, logged and time limited.
- **P-10** Data leaving the system (exports, integrations, backups) is minimised, encrypted in transit and at rest, and logged.

## 8. Audit (U)

- **U-1** An append-only audit trail records who, what, when, from where (IP and device), facility, module, record type and ID, old and new values, and the reason where required.

> **Where "required" applies (Dec 2026 standard).** A reason is
> **mandatory** when the transition voids an issued artefact with
> downstream effects — referral letters, medical certificates,
> booked follow-ups, and any financial reversal (F-1) — because the
> record must explain itself to a reader who no longer has context.
> A reason is **optional but recorded** on routine clinical
> corrections (diagnosis withdrawal, prescription/order cancels)
> where the correction itself is normal workflow; the field stays
> free-text so the audit still captures one when given. UI labels
> must say which applies — never "(optional)" on a required field.
- **U-2** Audit covers: create, update, void, reverse, approve, reject, print, export, login events, permission and role changes, configuration changes, and every READ of a patient record, search, document view and break-glass access.
- **U-3** Audit records cannot be edited or deleted by any application user or application database account. Protect integrity with hash chaining or write-once storage and alert on tampering or gaps.
- **U-4** Audit entries are written in the same transaction as the change, or through a guaranteed delivery mechanism. A change that cannot be audited MUST fail.
- **U-5** Alerts for suspicious behaviour: after-hours access, unusual volume of record views, repeated failed logins, access to restricted or VIP records, privilege changes, large exports, repeated voids or refunds, discount outliers.
- **U-6** Audit viewing is itself scoped and audited. Only the auditor and security officer roles can query it.

## 9. Clinical Safety (C)

- **C-1** Patient identification: every action that identifies a patient (collection, dispensing, procedure, result release) shows name, age, sex and MRN, and sample or medicine labels carry at least two identifiers.
- **C-2** Allergy, drug interaction, contraindication, duplicate therapy, pregnancy and dose-range checks run on prescribing and again on dispensing. Major alerts are a hard stop unless an override with a reason is permitted for that alert type. Overrides are audited and reported.
- **C-3** Units, strengths and quantities are explicit everywhere. Free-text doses are not accepted where a structured dose exists.
- **C-4** Laboratory results are flagged automatically against the reference range for the patient's age and sex. The range used is stored with the result (D-8). Critical values trigger the alert workflow (B6.8) and cannot be silently dismissed.
- **C-5** Finalised clinical notes, results and reports are immutable. Changes are addenda or amended versions that preserve the original and show who changed what and why. Amended results are visibly marked and the clinician is notified.
- **C-6** Results are released to clinicians and patients only after required validation. Preliminary results are clearly labelled.
- **C-7** Notifiable diagnoses trigger the surveillance workflow automatically.
- **C-8** Controlled drugs need a register entry and, where configured, a second signature at dispensing.
- **C-9** Orders, prescriptions and results always show the ordering and performing clinician, with registration number where applicable.
- **C-10** Vital signs and measurements outside plausible ranges are rejected as likely errors; abnormal but plausible values are flagged.
- **C-11** Orders for restricted tests require consent flags where configured (for example HIV testing).

## 10. Financial Integrity (F)

- **F-1** Financial data is a ledger. Posted invoices, receipts, refunds and journals are never edited or deleted. Correction uses credit note, reversal or void, each with reason and approval.
- **F-2** Prices resolve on the server from price list, patient category, payer and date (A9.3 to A9.5). Prices from the client are ignored. The applied price is copied onto the invoice line (D-8).
- **F-3** Charges that originate from clinical orders cannot be removed by the cashier. They change only when the order is cancelled, which reverses the charge.
- **F-4** Manual charges, discounts, waivers, overrides and write-offs need permission, a reason, and approval above the limit (Z-5).
- **F-5** Payment, refund, deposit and claim endpoints are idempotent and concurrency safe (V-8, V-9). Overpayments, negative amounts, zero-amount receipts and refunds above the amount paid are rejected.
- **F-6** Every payment belongs to an open cashier shift at a counter. Closing a shift requires counted cash, variance reason where not zero, and supervisor approval. Closed shifts are read-only.
- **F-7** Fiscal periods can be closed and locked. Nothing can be posted into a locked period.
- **F-8** Multi-currency amounts store the currency, the rate used and the base value. Rates are history-kept.
- **F-9** Receipts, invoices and credit notes use gap-aware sequences, and every printed duplicate is marked as a copy and counted.
- **F-10** Debtor, sponsor and insurer balances are always derived from the ledger, never typed.

## 11. Inventory and Pharmacy (I)

- **I-1** Stock is a movement ledger. Balances are calculated from movements and never edited directly.
- **I-2** Items with expiry are tracked by batch. Issuing and dispensing follow first-expiry-first-out by default. Expired, quarantined and recalled batches cannot be issued.
- **I-3** Negative stock is off unless explicitly allowed for a store.
- **I-4** Dispensing posts the stock movement and the charge in one transaction (V-9).
- **I-5** Every adjustment, write-off, destruction and return carries a master reason, and approval where configured (Z-4).
- **I-6** Transfers are two-step (sent, then received) and discrepancies are recorded.
- **I-7** Goods received are matched to purchase orders and supplier invoices (three-way match). Free receipts need permission.
- **I-8** Cost price, valuation and supplier terms are visible only with the finance or store permission.
- **I-9** Stock users act only on their assigned stores (3.2).
- **I-10** Controlled drugs keep a separate register with balance reconciliation.

## 12. Master Data (M)

- **M-1** Masters follow the common fields in the specification and are deactivated, not deleted, once used.
- **M-2** Masters that change over time (prices, tariffs, reference ranges, exchange rates, formularies, contracts) are effective-dated and history-kept. New values apply from their effective date only.
- **M-3** Codes are unique and stable. Changing a code that is used in integrations or national reports needs approval.
- **M-4** Large masters (ICD, locations, drugs, tests, price lists) support validated bulk import with a row-by-row preview, error file and a rollback window. Imports are audited and respect scope and permissions.
- **M-5** Master pages are permission controlled separately for view, create, edit, deactivate, import and export. Editing clinical and financial masters needs the owning role, not just the administrator.
- **M-6** Changes to safety-critical masters (drug interactions, contraindications, reference ranges, critical values, prices, tax) need a second-person approval and are audited with old and new values.

## 13. API and Code Conventions (K)

- **K-1** Every endpoint documents: purpose, required permission, scope applied, input schema, output schema, errors, idempotency behaviour.
- **K-2** Consistent response and error format. List endpoints are paginated with a maximum page size and stable sorting.
- **K-3** Lists never return more fields than the screen needs (P-6).
- **K-4** Business rules live in the service layer, not in controllers or the UI, so they apply to every caller (UI, API, jobs, imports).
- **K-5** Background jobs are idempotent, retry safely, run under a service identity with explicit scope, and log without patient data.
- **K-6** Code is typed, documented and free of dead code and unreported placeholders. No commented-out secrets, test accounts or debug switches in any committed file.
- **K-7** Feature flags and configuration never disable a security control in production.

## 14. Testing and CI (T)

- **T-1** Every page ships with: unit tests for business rules, API tests including negative cases, and the scope suite (S-19, S-20).
- **T-2** Security tests per phase: authorisation bypass and IDOR, injection, XSS, CSRF, brute force, upload abuse, mass assignment, and race conditions on money and stock.
- **T-3** Concurrency tests for number sequences, tokens, stock issue, payments and status changes.
- **T-4** End-to-end test of the patient journey as it becomes available: register, check in, triage, consult, order, result, dispense, bill, pay.
- **T-5** Minimum 80 percent coverage on business logic, with meaningful assertions.
- **T-6** CI on every pull request: lint, type check, tests, static analysis, dependency vulnerability scan, secret scan, container scan, migration check, locked-work snapshot tests (L-8). A failing security check blocks the merge. No skipped or disabled tests without written approval.
- **T-7** Test and demo data is synthetic. Test accounts exist for each role and are removed or disabled in production.

## 15. Operations (O)

- **O-1** Separate development, staging and production, with separate secrets and data. Production debug is off.
- **O-2** Containers run as non-root with minimal images, pinned dependencies, and no admin or database ports exposed publicly.
- **O-3** Automated encrypted backups with a documented, regularly tested restore. A backup that has not been restored in a test is not trusted.
- **O-4** Monitoring and alerting for errors, failed logins, unusual access, integration failures, disk, backup failures and certificate expiry.
- **O-5** A documented downtime procedure and a documented incident response plan, including patient-data breach handling.
- **O-6** Time is synchronised on all servers. Audit and clinical timestamps depend on it.

## 16. Definition of Done for Any Page or Slice

A page, API or report is NOT done until every line below is true. Copy this checklist into the pull request.

- [ ] Specification page ID(s) and rule IDs cited in the description.
- [ ] Fields, types, required and conditional rules, status lists and business rules match the specification exactly.
- [ ] Locked work untouched (L-1 to L-8), conventions matched.
- [ ] Permission names defined, seeded and checked on the server for each action (Z-1).
- [ ] Scope applied through the central layer on every read and write (S-1 to S-7), including search, export, print and attachments.
- [ ] Restricted data rules applied where relevant (S-8 to S-12).
- [ ] Separation of duties and approval limits enforced where relevant (Z-4, Z-5).
- [ ] Input validated server-side; mass assignment blocked (V-1, Z-7).
- [ ] Money, stock and sequence operations are transactional, idempotent and concurrency tested (V-8, V-9, D-10).
- [ ] Audit entries written for create, change, void, approve, print, export and read (U-2).
- [ ] No patient data in logs, URLs or errors (P-4, V-10, V-11).
- [ ] Records are amended or reversed, never overwritten or deleted (D-7, C-5, F-1).
- [ ] Unit, API, negative, scope and security tests added and passing; coverage met (T-1 to T-5).
- [ ] CI security checks pass, including locked-work snapshots (T-6).
- [ ] Documentation updated: endpoint contract, permissions, scope, seed data, test accounts.

## 17. Stop and Ask

STOP and ask the owner before continuing when any of these happen:

- A rule here conflicts with the specification, the plan, the existing stack or locked work.
- A requirement would need a new dependency, a schema change outside the plan, or a change to the login page or dashboard.
- A scope, permission or separation-of-duties question is unclear (who should see this?).
- You find a security weakness in existing code. Report it; do not fix it silently.
- You are tempted to skip a test, widen a permission, hard-code a value or copy production data to finish faster.

When asking, give a short numbered list of questions, state the assumption you would make, and wait.
