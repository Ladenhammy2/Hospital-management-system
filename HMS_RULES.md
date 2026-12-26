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
- **D-10** Number sequences (MRN, visit, receipt, invoice, lab number, token, GRN, PO) are generated atomically in the database, never reused, never client-generated, and are unique per rule in the Number Sequence master. Master `code` fields follow the same rule: a blank Code on any shared-master form (or CSV row) mints `<PREFIX><NNNN>` from the master's own `MC-<table>` sequence inside the save transaction — prefix defaults to the model's initials (`Drug`→`DRU`, `DosageForm`→`DF`, overridable via `codePrefix()`), pad 4; typed codes still validate unique and a blank code on edit keeps the existing value.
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
> login), **Sensitivity class** (B6.R restricted-lab mask + S-10
> break-glass), **Section/modality** (`imaging_modality_user` gates
> radiology desk verbs; `lab_section_user` gates lab bench verbs —
> collect/receive/enter/verify/amend — both armed on first
> assignment, is_system exempt, reads unscoped), **Store/counter**
> (`store_user` — I-9 strict on pharmacy dispense + indent issue),
> **Department/clinic** (I-9 dept×store 404 on indents; and the
> `data_scope` ceiling on the B5.1 consultation lane, below), and
> **Care relationship** *for restricted lab data only*
> (`RestrictedLab::careFor` — the general clinical-read dimension
> remains unenforced). **Role data scope is enforced on the
> consultation lane**: `own` shows only visits routed to the
> user's doctor profile, `department` adds the unassigned pool +
> visits routed to doctors in the user's `departmentAccess`
> (via `doctor_profile.staff.department_id`), `facility`/`all`
> leave the lane unclamped — the row check sits on `start()` too,
> so a crafted POST on a hidden token refuses + audits.
> Still **unenforced by design**: `data_scope` on other surfaces
> (per-surface rollout — a slice adopting it wires the ceiling
> explicitly), `all` as a cross-facility reader (queues are
> per-branch; multi-facility views stay phase-2), the general
> care-relationship read outside restricted lab (needs a care-team
> model — a naive gate would break coverage workflows), Counter
> beyond stores, and Payer beyond the B9 page capabilities that
> already gate it. Everywhere else the effective floor remains
> **own-branch + page capability**, which fails closed.
>
> **Laboratory module status (Dec 2026).** Full pipeline live:
> B5.7 order (with C-11 consent flags — `consent_required` on the
> test master, `consent_obtained`/`consent_note` per line, enforced
> at ordering) → B6.1–B6.3 sample lifecycle → B6.5 entry → B6.6
> validation (SoD; `B6.6S` is the assignable self-validation
> override) → B6.7 release/print → chart read-back (C-6). Parent
> order status rolls up from items (`LabOrder::syncFromItems`).
>
> **Pay-before-collect gate (B5.7↔B9).** Ordering a requisition
> raises THE lab bill in the same transaction — `source_type='lab_order'`
> invoice, one `lab_order_item` line per test at the catalogue
> `lab_tests.price` snapshot (D-8; unresolved → 0.00 flagged, never
> blocking; a zero-total bill self-settles). Restricted tests bill
> under the S-9 mask (`Restricted test`) — the invoice is a shared
> screen. Drawing is gated on it: `assertLabBillSettled` requires a
> patient-papered bill fully paid — sponsor-papered settles by
> claim, missing/cancelled bills never block. An unbilled (legacy)
> order gets its bill raised lazily at the first draw attempt —
> outside the collect transaction so the payable invoice survives
> the refusal. The worklist shows `AWAITING PAYMENT` and swaps the
> Collect button for a pay-first chip while the gate holds. F-3:
> cancelling the order voids an untouched bill (paid/claimed ride
> to B9.7/B9.4); cancelling one line posts a
> `lab_order_item_credit` reversal at the billed price.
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
> revocable/rotatable via `php artisan lab:analyzer-key` or the
> B16.3 registry page), throttled
> 120/min, validated; the analyzer identity comes from the key, not
> the payload. Failures raise `integration_auth_failed` alerts +
> generic 401 with a correlation id.
>
> **B6.10 frame→result mapping — built.** Inbound frames parse by
> dialect (HL7v2-style OBR/OBX; flat CSV "accession,code,value"),
> the accession resolves to `lab_samples` → covered order items, and
> matching observations enter through `LabResultService::enter` — so
> C-4 flags, critical alerts, S-9, and the preliminary → verify chain
> all apply (a machine result is a draft until a human signs). Analyte
> codes resolve on `lab_test_parameters.analyzer_code` then `code`.
> The write actor is a locked service-account provisioned per key
> ("Lab Analyzer" role: B6.5 enter + B6.R view). Failures stamp
> `error` + reason (audited); `POST
> /laboratory/analyzer-messages/{m}/reprocess` (B6.10.edit) re-runs
> the pipeline; `POST /laboratory/orders/{o}/analyzer-dispatch`
> (B6.10.edit) emits the outbound ORM order frame (`sent`).
>
> **B16.3 integration-key registry — built**
> (`/settings/integration-keys`, `IntegrationKeyController`): the
> admin surface over the same `integration_keys` the middleware
> trusts — list (scope/hint/facility/last-used/state), mint
> (scope ∈ `lab_analyzer|pacs|payment` + branch pin + optional
> expiry), rotate (revoke + successor, same pin), revoke (writes
> `revoked_at` — the row stays as audit trail, never deleted).
> Mint/rotate re-render with the `minted` prop — the plaintext
> appears exactly once in the reveal dialog, never in a flash or a
> stored prop on later renders; only the hash persists. §3.2
> phase-2: `own`/`department` `data_scope`s see and manage only
> their own branch's keys; `facility`/`all` see the whole company
> register and mint for any branch — row verbs re-check the ceiling
> explicitly (a crafted id refuses + denied-audits), and the
> `lab:analyzer-key` command stays as the CLI equivalent. Remaining
> B16 items (import/export, backup/restore, system logs, dashboard
> config) are unbuilt.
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
> (to_perform/booked/awaiting_report/awaiting_approval; modality and
> slot-date filters are a *view* choice, not an access rule) → B7.2
> book/drop/perform (C-9 radiographer stamp; consult requests arrive
> pre-booked by the visit's appointment and perform straight off the
> order — an unbooked perform stamps an implicit slot; the desk's
> walk-in entry lives on a separate page) → B7.3 dictate draft →
> submit → second-signature
> approval (Z-4 SoD; `B7.3S` is the assignable self-approval override)
> → C-5 amendments (new version, mandatory reason, prior version
> frozen — print shows both AMENDED/SUPERSEDED banners) → B7.4
> attachments (strict extension allow-list jpg/png/webp/dcm/pdf,
> 20 MB cap, private `local` disk, downloads only through the scoped
> route, detach soft-deletes the row — B7.4.view holders also read
> the approved version's attachments back on the consult chart, and
> a `pacs_url` on the item deep-links the node's own viewer) → B7.5
> print → chart read-back. B7.6 walk-in requests: the desk raises a
> billed requisition for a patient with no appointment — a shell
> `walk_in` visit + doctor-less encounter is created
> `in_consultation`, carries the order's lineage, then transitions
> `completed` in the same transaction (open_key releases, the
> encounter force-closes — no queue tokens, no registration/consult
> auto-charges; the imaging bill IS the charge). The buyer is either
> a registered patient (search, open-visit guard via `open_key`) or
> an anonymous walk-in — `buyer_*` fields ride the order like the
> counter sale's `dispensations.buyer_*`: the shell visit's
> `patient_id` is null (no file is fabricated), the bill posts with
> `invoices.patient_id` null, and the cashier list + worklist cell
> resolve `buyer_name` instead of a patient. Desk-originated
> orders are identified by the doctor-less encounter; a pending one
> voids through B7.6 with its untouched bill.
> `approved_at` is the single visibility gate — the consult chart and
> B7.5 print only ever render approved versions. Parent order rolls
> `ordered → in_progress → completed` via `ImagingOrder::syncFromItems`
> (items lock before the order everywhere, V-9; unique
> `(imaging_order_item_id, version)` backstops the amend chain).
> A7.4 report templates feed the dictation desk (modality-bound or
> generic boilerplate, copied into the draft — no FK back, so
> template edits can't rewrite signed history).
>
> **Pay-before-imaging gate (B5.8↔B9).** Ordering a requisition
> raises THE imaging bill in the same transaction —
> `source_type='imaging_order'` invoice, one `imaging_order_item`
> line per study at the catalogue `imaging_tests.price` snapshot
> (D-8; unresolved → 0.00 flagged, never blocking; a zero-total
> bill self-settles; the line description carries the side).
> The desk is gated on it: `assertImagingBillSettled` runs inside
> `schedule` AND `perform` (unbooked performs skip the booking
> lane) —
> patient-papered bills must be fully paid; sponsor-papered
> settles by claim, missing/cancelled bills never block. An
> unbilled (legacy) order gets its bill raised lazily at the
> first desk action — outside the transaction so the payable
> invoice survives the refusal. The worklist shows
> `AWAITING PAYMENT` and swaps Book/Perform for a pay-first
> chip while the gate holds. F-3: cancelling the order voids an
> untouched bill (paid/claimed ride to B9.7/B9.4); cancelling
> one study posts an `imaging_order_item_credit` reversal at
> the billed price.
>
> **Phase-2 built.** S-9 modality scoping (`imaging_modality_user`,
> assigned on the A1.1 user form — company-scoped `exists`): dormant
> until the first assignment lands, then desk verbs
> (schedule/unschedule/perform/checklist) act only on the actor's
> modalities — denied-audited outside the tx like RestrictedLab;
> `is_system` roles and dictation/approval stay unscoped (a
> radiologist reads across modalities). Room booking: `imaging_rooms`
> master (A7.6, modality-bound or shared, `forBranch` facilities
> pivot); `schedule` optionally takes a room — wrong-modality refused
> and overlapping slots (half-open `duration_minutes` windows on the
> same room) refused; `unschedule` frees it. Contrast pre-checklist:
> `imaging_contrast_checklists` (allergy/renal/consent gates + notes,
> `completed_by/at` stamped when all three pass) — `perform` hard-
> refuses a `uses_contrast` study until complete; the row is
> refresheable while ordered/scheduled. PACS link: `pacs_study_uid`/
> `pacs_url`/`pacs_linked_at` on the item — manual link via the
> B7.4.edit verb or pushed by a `pacs`-scope integration key to
> `POST /api/imaging/pacs-links` (V-13; tenant-pinned resolution,
> foreign items 404); relinking audits old values. Platform fix kept
> from phase-1: blank `display_order` on shared-master saves coalesces
> to the column default.
>
> **A7 — fully resolved.** A7.5 `contrast_agents` is the vocabulary the
> contrast pipeline was missing: a class-typed registry (iodinated /
> gadolinium / barium / other, `forBranch` facilities) feeding three
> consumers — `imaging_tests.contrast_agent_id` as a study's default
> pick; `imaging_contrast_checklists.contrast_agent_id` + `dose` as
> the administered record (prefilled from the study's default on
> save); and the order-time allergy matcher, which now binds
> registered agent names + class tokens on top of the generic
> 'contrast'/'iodin' strings ('other' never tokenizes — it would
> false-positive). Deleting an agent a study cites or a checklist
> recorded is refused (D-7). A7.1–A7.6 all live.
>
> **Pay-before-procedure gate (B5.9↔B9).** Ordering a procedure
> requisition raises THE procedure bill in the same transaction —
> `source_type='procedure_order'` invoice, one
> `procedure_order_item` line per procedure at the catalogue
> `procedures.price` snapshot (D-8; unresolved → 0.00 flagged,
> never blocking; a zero-total bill self-settles; the line
> description carries the site). The procedure room's pipeline
> (scheduled → in_progress → done) is gated on it:
> `assertProcedureBillSettled` requires a patient-papered bill
> fully paid — sponsor-papered settles by claim, missing/cancelled
> bills never block. An unbilled (legacy) order gets its bill
> raised lazily at the first room action — outside the room
> transaction so the payable invoice survives the refusal. The
> consult chart shows `unpaid — cashier first` while the gate
> holds. F-3: cancelling the order voids an untouched bill
> (paid/claimed ride to B9.7/B9.4); cancelling one procedure posts
> a `procedure_order_item_credit` reversal at the billed price.
>
> **Procedure room worklist (B4.6).** The fulfilment desk at
> `/procedure-room` drives `ordered → scheduled → in_progress →
> done` on `procedure_order_items`: `schedule` books a slot
> (optional procedure/treatment `room_id` — half-open
> `[scheduled_for, +procedures.duration_minutes)` overlaps on the
> same room refuse; rescheduling re-books), `unschedule` frees back
> to `ordered` (the room never cancels — doctor-side cancel only
> while all items are `ordered`), `start` moves a booked line in
> or stamps an implicit slot for an unbooked one, `complete`
> stamps `performed_by/at` + the outcome note the consult chart
> reads back (C-9). The bill gate holds at BOTH schedule and
> start; a `consent_required` line refuses `start` without
> `consent_obtained` (recordable at schedule — carries forward —
> or at start). Parent `procedure_orders` roll up via
> `syncFromItems` (any started → `in_progress`; all live items
> done → `completed`). Verbs run under `lockForUpdate` inside
> transactions, audited old→new under module `procedures`
> (V-9/I-4/U-1), bindings re-verified post-tenant-context (S-7).
>
> **Walk-in procedure request (B4.7).** `/procedure-room/walk-in`
> books a procedure requisition for someone who came straight to the
> desk — no appointment, no consult. One transaction spins a shell
> `walk_in` visit (`in_consultation`, `open_key` held) + a doctor-less
> `outpatient` encounter, posts the order via `ProcedureOrderService`
> (the bill writes inside the same tx — the procedure bill IS the
> walk-in's charge; no registration/consult lines), then transitions
> the visit `completed` releasing `open_key`. Anonymous buyers are
> allowed: `procedure_orders.buyer_*` carry the captured identity
> (name/age/gender — no patients row fabricated), and the cashier
> feed resolves the invoice's patient cell from `buyer_name`. Items
> land in the B4.6 to-schedule lane under the identical pay-first
> gate; the room verbs apply unchanged. `isDeskRequest` (doctor-less
> encounter on a `walk_in` visit) is the cancel re-verify — the desk
> void flips `requireOpenEncounter` off (a closed shell is consult-side
> finality, not the desk's), voids the untouched bill (F-3), and
> refuses consult-originated orders 404 (S-7).
>
> **Structured operative record (B4.8) + printing (B4.9).** A done
> procedure line takes a versioned clinical document instead of the
> single `perform_note` — the imaging-report pipeline ported to the
> room: `procedure_records` (`procedure_order_item_id`, `doc_type`
> `op_note`/`anaesthesia`, `version` + `amends_id` +
> `amendment_reason`, `status` draft/final/amended, technique/
> findings/outcome/complications/notes, `reported_by/at`,
> `approved_by/at`, `rejected_reason`, soft deletes; unique
> (item, doc_type, version)). `enter` creates the draft or lets the
> author rewrite it; `finalize` (author only, `outcome` required)
> flips draft → final and the item `done` → `documented`; `approve`
> signs (Z-4 — never the dictator, unless the role holds `B4.8S`),
> `reject` bounces a final version to draft with a mandatory reason
> and the item back to `done`; `amend` preserves the approved version
> as `amended` and opens a fresh draft v+1 (C-5). The item reaches
> `approved` only when EVERY required document is approved — op note
> always, plus the anaesthesia chart when `anesthesia` ∈ {regional,
> sedation, general} (`requiredDocTypes`; the documents-complete
> gate). Item statuses extend `done → documented → approved`;
> `syncFromItems` rolls the parent `completed` on {done, documented,
> approved}; the worklist gains the Awaiting sign-off lane (documented
> lines → Review & sign) and done rows carry Write op note / Print.
> The consult chart serializes `records` only when `isApproved()` —
> `documented` shows pipeline position, never body (C-6 analogue).
> Print is B4.9-gated, approved-only (else 404), carries the C-1
> patient block (or walk-in buyer), consent line, full C-9 stamps and
> C-5 amended/superseded banners. Lock order item → record inside
> `DB::transaction`; audited old→new module `procedures` (V-9/U-1);
> bindings re-verified post-tenant (S-7). The same key prints the
> **procedure sheet** (`items/{item}/sheet`) — the performed line's
> operational document (order + scheduling + performance + consent and
> archived scans + materials used + the document pipeline's position —
> state only, never record body) for every line in the done set,
> including ones that never take a record; pre-done statuses 404.
>
> **Procedure consumables (B4.10).** Completing a procedure deducts
> the materials it used from stock. Consumables are `drugs` rows
> flagged `is_consumable` — batches, expiry, FEFO, reorder and indents
> ride the existing pharmacy machinery (a separate catalogue was
> rejected: it would duplicate the whole stock stack), and they're
> excluded from the B5.6 prescription search (not prescribable) while
> staying sellable at the counter and visible in B8.6. A per-procedure
> kit map (`procedure_consumables` — drug, `default_qty`, `unit_label`,
> `required`, soft deletes; edited under B4.10 on `/procedure-room/
> kits`, one row per (procedure, drug)) prefills the complete dialog's
> materials block; ad-hoc consumable lines can be added. `complete`
> takes `materials[]` and posts the usage inside the same tx — the
> item flips `done` only with its ledger legs (V-9); empty materials
> means "no consumables used" and never blocks. Usage posts as
> `usage` legs tagged `source_type = ProcedureOrderItem` (I-1) against
> the room's attached store (`rooms.store_id`, company-scoped) else
> the branch's `procedure`-type store (A2.8 gained the type option);
> the poster must be a member of that store (I-9). FEFO draws first;
> a manual `batch_id` override requires `pick_reason` (I-2, same
> contract as the dispense desk; the batch feed endpoint re-verifies
> item+drug tenant). Shortfall policy — care can't be un-done: on an
> `allow_negative` store the uncovered remainder rides the newest
> issuable batch (the negative balance IS the replenish signal, I-3);
> otherwise what FEFO covered posts and the rest flags `stock_short`
> on the `procedure_order_item_usages` row (no batches at all → short
> row, no leg). Corrections post via `POST
> /procedure-room/items/{item}/materials` while the item is `done` —
> an increase draws another `usage` leg, a decrease posts `return_in`
> back onto the last-used batch capped at the quantity actually
> posted (a stock_short line can't return stock it never drew;
> D-7: append, never edit); materials freeze once the item reaches
> `documented` — the submitted record seals the list. The worklist row
> reads back `used:` lines + a stock-short badge; the record desk
> carries an editable Materials panel (read-only from `documented`).
> Kit lines carry `billable` (default on): billable consumables
> invoice with the procedure at order time — the package — at the
> drug's resolved price × `default_qty` (patient-category scoped like
> the meds bill, D-8 snapshot, unpriced at 0 flagged
> `price_unresolved`); the lines key `procedure_order_item_consumable`
> + the item id + `drug_id` so `creditProcedureItem` reverses the
> whole package on withdraw (F-3). Non-billable lines are absorbed
> supplies — stock still deducts at complete, they never invoice.
> The bill then tracks actuals: at `complete` and on every
> record-desk materials correction, `reconcileProcedureConsumables`
> posts SIGNED consumable lines so net billed per drug equals
> `qty_used` — the increase debits at the billed snapshot (D-8) or
> the drug's resolved price for a newly-used line (ad-hoc usage
> bills too — used is used), a decrease credits at billed price;
> on a paid invoice a debit re-opens a balance (part_paid), a credit
> leaves the refundable remainder B9.7 settles.
> All verbs audited old→new under module `procedures`, pageKey B4.10
> (U-1/U-2); denied caps audited; bindings re-verified post-tenant
> (S-7).
>
> **Consent document attachment (B4.11).** Consent stays a clinical
> attestation — flag + note (who/when, room-side C-11); the scanned
> signed form is supporting evidence, attached as
> `procedure_consent_documents` (item FK, `path`/`original_name`/
> `mime`/`size_bytes`, `uploaded_by`, soft deletes — the binary stays
> on the private disk as retained evidence, D-7). Uploads pass a
> strict allow-list (jpg/jpeg/png/webp/pdf, ≤10 MB, ≤10/batch — a bad
> file aborts the whole batch before anything writes) into
> `consents/{item}/` on the local private disk; opens stream inline
> through a routed, audited endpoint — never a public path. Verbs:
> attach = B4.11.create, open = B4.11.view, detach = B4.11.edit (all
> audited old→new, module `procedures`); every binding re-verified
> post-tenant (S-7). Attachment points: the worklist's schedule/start
> consent block (posts independently of the dialog submit — the flag
> rides the verb) and the record desk's Consent documents section
> (list + open + detach). Read-back: the consent badge carries a
> +N📎 count on worklist rows and the consult chart; the printed
> record notes "N scanned form(s) archived". Attachments never gate
> the pipeline — the flag is what `start` checks.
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
> and CSV export — every controlled movement (dispense, receipt,
> issue, adjustment, write-off, returns, voids) registers via the
> `postLocked` hook, reconciling one-for-one with the ledger. Stock is
> ledger-only (I-1): `pharmacy_stock_movements`
> rows are the truth, batch balances derive by SUM; outward moves
> reject expired/quarantined batches (I-2) and can't oversell unless
> `stores.allow_negative` (I-3).
>
> **Pay-before-dispense gate (B8.2↔B9).** Signing a prescription
> raises THE meds bill — `source_type='prescription'` invoice, one
> `prescription_item` line per item at the approved effective drug
> price (+ patient category; unresolved → 0.00 flagged, never
> blocking). Dispensing is gated on it:
> `assertRxBillSettled` requires a patient-papered bill fully paid —
> sponsor-papered settles by claim, missing/cancelled bills never
> block. An unbilled (legacy) Rx gets its bill raised lazily at the
> first dispense attempt — outside the dispense transaction so the
> payable invoice survives the refusal. A paid bill is what the
> patient owns: dispensing moves stock only and posts NO second
> invoice; a dispense cancel rolls the Rx line back and leaves the
> bill standing (remainder still theirs). Substitutions bill the
> DELTA on the Rx invoice — debit the substitute at dispense price,
> credit the replaced prescribed quantity at the original billed
> price (reversed if the dispense voids); a positive delta rides as
> residual balance and re-gates the next dispense. B8.5 returns
> credit the Rx bill at the charged price. Cancelling a signed Rx
> voids an untouched bill; paid/claimed bills ride to B9.7 refunds.
> B8.3 COUNTER SALES are TWO-PHASE — bill → collect → hand over.
> Posting the sale creates a `pending` dispensation + priced items +
> an UNPAID invoice; NO stock moves yet. The cashier settles the
> bill at B9.3 /payments (a 0.00 invoice self-settles at bill time
> so it can't clog the desk), THEN the pharmacist hands the goods
> over from the queue's "awaiting payment" panel — FEFO picks +
> movements + the I-10 register post only at that moment, and the
> sale flips to `completed`. An unpaid bill hard-blocks the handover
> (`payment` error); a missing/cancelled bill refuses outright.
> Controlled drugs force a
> verified second signature AT THE HANDOVER — the signature verifies
> the physical handover, not the bill: a different active company user whose
> password must check (Z-4 — the denied audit is recorded outside
> the transaction so it survives rollback). A pending sale can be
> cancelled (pickless items no-op; a paid bill still demands a refund
> first); returns refuse while pending — nothing was handed over.
> A8.24 prices are
> effective-dated and land `pending` until a *different* user
> approves (M-6/Z-4; `A8.24S` is the assignable self-approval
> override, same pattern as B6.6S/B7.3S); unresolved prices post
> 0.00 flagged
> `price_unresolved`, never blocking the med. Margin pricing:
> `drugs.margin_percent` (per product, I-8 gated beside cost) and
> `patient_categories.margin_percent` (per payer tier) feed the
> A8.24 form's suggestion — `cost × (1 + margin)` with the
> precedence category → product → `finance.default_margin_percent`
> (Settings); the suggestion only pre-fills, the row still lands
> `pending` for the same Z-4 approval (margin never bypasses M-6).
> Voiding a dispensation
> counter-moves stock to its pick batches, rolls Rx lines back and
> cancels the invoice — refused once payments exist (refund instead).
>
> **B9.3 — payment collection, built.** The cashier worklist
> (`/payments`, B9.3.view) lists open invoices raised anywhere in the
> branch; the detail page carries the C-1 patient identity strip,
> charge lines incl. negative return-credits, payment history and the
> collect card (B9.3.create → `recordPayment`: locked invoice row
> (V-9), overpay/zero/cancelled/unknown-method rejected (F-5),
> `client_ref` idempotency key replays to the ORIGINAL payment
> (V-8), `mobile|card|bank` demand an external `reference`).
> Receipts mint `RCP-*`, print via a counted view — reprints render
> COPY (F-9). Reversal (B9.3.void) is a status change with mandatory
> reason (F-1/U-2), never a delete, and Z-4 blocks the collector from
> reversing their own receipt — the denied attempt audits OUTSIDE
> the rolled-back transaction. **V-13 gateway channel:** the invoice
> can also raise an outbound `payment_requests` row
> (B9.3.create → `PaymentGateway::initiate`, one open request per
> invoice, `PRQ-*` ref) — provider config rides Setting
> `payment.gateway` (A9.22, `/settings/payment-gateway`: `log` /
> `generic_http`, write-only key, `method` ∈ mobile/card/bank).
> Settlement never lands here: the provider calls
> `POST /api/payments/callback` authenticated by a `payment`-scope
> integration key (V-13 — the key pins tenant; the payload only names
> OUR `provider_ref`), and a `paid` answer settles through
> `ChargeService::recordGatewayPayment` — the SAME locked-invoice /
> overpay / sponsor-paper / enabled-method invariants as the till,
> `client_ref` = `provider_ref` so a replayed callback returns the
> ORIGINAL payment. Machine settlement carries `cashier_shift_id`
> null + the locked `payment-gateway.*` service actor (F-6 binds
> humans); a callback on an already-settled or cancelled bill closes
> the request `failed` with the reason — money stays with the
> provider, refund is manual.
>
> **Administrator default access (A1.1/I-9/S-9), built.** The
> is_system Administrator holds every assignable target automatically:
> `AdminAccess::grantAll` runs in A1.1 store/update and the seeder,
> and model `created` hooks (`AdminAccess::attachAdmins` on Branch/
> Department/Store/ImagingModality) attach all company admins the
> moment new data needs membership — real `branch_user`/
> `department_user`/`store_user`/`imaging_modality_user` rows, audited
> on the target; the strict membership checks still run unchanged
> (materialised grants, NOT a bypass). `hasPermission` and
> `permissionSlugs` short-circuit for admins so newly added page keys
> never lock them out; `permissionLimit` stays null = unlimited.
> Demotion keeps the granted rows (editable once no longer admin);
> while the role is held, re-grants keep membership complete even if
> the user form unticks rows.
>
> **A1.8–A1.12 — administration pages, built.** A1.9 number sequences
> (`/settings/number-sequences`) configures live F-9 counters —
> forward-only `next_number`, read-only type; A1.12 branches
> (`/branches`) — company-scoped CRUD with the single-`is_main`
> invariant (atomic, first branch auto-main, last active branch and
> home-branch-of-users/open-encounter/open-shift references refuse
> deactivate; destroy only while unreferenced, else D-7 deactivate);
> A1.11 hospital profile (`/settings/hospital-profile`) — own-company
> letterhead fields + S-17 private-disk logo served via authorised
> stream (`tenant.company.logo_url` rides the shared prop — also
> feeds the sidebar's company badge/wordmark, and heads every
> printable document: `PrintLetterhead` renders it even without a
> configured template, and the hand-rolled headers — certificate,
> prescription, procedure record/sheet, radiology report, referral
> letter, lab report, sample label, ID card — print it above the
> company name); A1.10
> print templates (`/settings/print-templates`) — fixed doc-type
> catalogue, upsert-only, renders through `PrintLetterhead`/
> `PrintFootnote` on receipt/refund/OP-invoice/claim/PO/payslip/
> expense-voucher/supplier-return (absent row → built-in layout);
> A1.8 notification templates (`/settings/notification-templates`) —
> fixed key catalogue, `{{merge_field}}` render with unknown tokens
> stripped; wired into `queueRemindersFor` (rendered `body` on
> `appointment_reminders`) and `PurchaseOrderMail` (subject + intro),
> both falling back to built-in wording. A1.4 user groups deferred —
> no consumer until B15.
>
> **A9.9/A9.10/A9.16 — billing reason masters, built.** Three thin
> shared-master pages (`/masters/discount-types`, `/masters/waiver-reasons`,
> `/masters/refund-reasons`). The B9.1 discount dialog draws its reason
> list by kind — discount from A9.9, waiver from A9.10 — and the B9.7
> refund dialog draws from A9.16; an empty master list falls back to
> free text, and chosen names still snapshot onto `invoice_discounts.
> reason`/`refunds.reason` (D-8). `isInUse` (a cited reason refuses
> delete) matches on that stored name per kind. `requires_approval` on
> waiver reasons is forward config only — every discount/waiver already
> rides Z-4 two-person approval, so the flag documents policy and must
> never become a bypass.
>
> **A9.3/A9.2/A9.11 — three more billing masters, built.** Price lists
> (`/masters/price-lists`) surface the long-dormant `price_lists`
> table — `isInUse` counts both `patient_categories` and `sponsors`
> default-price-list links (tariff *lines* per list remain a later
> expansion; live pricing still resolves via `service_item_prices`/
> `drug_prices` by patient category). Service categories
> (`/masters/service-categories`) add `service_items.
> service_category_id` — the item form picks it from `categoryOptions`,
> category names ride index/export/audit labels, and a category
> holding items refuses delete. Cashier counters
> (`/masters/cashier-counters`) name the tills: the B9.8 shift-open
> dialog selects from `counterOptions` (empty master → free text),
> the choice snapshots onto `cashier_shifts.counter` (D-8), and a
> cited counter refuses delete.
>
> **A9.6 payment-method settings, built.** `/settings/payment-methods`
> configures the fixed `Payment::METHODS` vocabulary per company —
> display label, enabled, requires-reference — stored as Setting key
> `billing.payment_methods` (absent = built-in defaults; unknown keys
> dropped). It is an enum-settings surface, not a master: no arbitrary
> methods, and the last enabled method can't be switched off. All
> till/refund/deposit write paths re-validate against
> `enabledMethods()`; option lists come from `methodOptions()`
> ({value,label}) so the Payment/Deposit dialogs, refunds and deposit
> collection all render the company labels.
>
> **A9.17/19/20 coverage extension, built.** The insurer/corporate
> "masters" are the existing `sponsors` table (sponsor_type covers
> insurer/employer/government/charity — no duplicate pages). Added
> `sponsors.copay_pct` (plan default) and `patient_sponsors.copay_pct`
> (member override; `copayPct()` = override → sponsor → null) plus
> `patient_sponsors.covers_categories` — a JSON whitelist of
> service_category ids the plan pays for (`coversCategory()`, NULL =
> everything). Both fields ride the B1.8 link form and the billing/
> claim coverage props. Data capture + display only — the invoice-split
> consumer (co-pay at split time) is future work.
>
> **A9.5 consultation fee schedules, built.** `consultation_fee_
> schedules` prices a doctor's consult for (clinic, visit_type,
> patient_category) — every dim NULL-able wildcard, most-specific
> active row wins (`ConsultationFeeSchedule::resolve`), ties break on
> display_order. `AppointmentService::book` resolves as 'appointment'
> and `walkIn` as 'walk_in'; no match falls back to
> `doctor_profiles.consultation_fee` — the resolved amount still
> snapshots onto the appointment at book time (F-2). Same four dims
> per doctor are unique (duplicates are ambiguous at resolution).
> Emergency walk-ins check in via `VisitService` with no appointment —
> they keep billing through the consult `billing_trigger` item, not
> this schedule.
>
> **A9.18 insurance plans, built.** `insurance_plans` is the product
> layer under a sponsor — (sponsor_id, name) keyed since plan names
> repeat across insurers; plan defaults cascade where the member link
> is silent: `copayPct()` = member → plan → sponsor, `coverageLimit()`
> = member → plan, `coversCategory()` = member whitelist → plan
> whitelist → all. B1.8's link form picks the plan filtered by sponsor
> (server re-verifies the pairing); a linked plan refuses delete (D-7).
> A9.17/A9.19 remain covered by `sponsors` itself — no duplicate
> insurer/corporate pages.
>
> **A9.21 packages, built.** `packages` + `package_items` define a
> bundle (`/masters/packages`); `price` set = flat bundle price, NULL =
> worth = the sum of components' resolved tariffs. Charge-time
> expansion in `ChargeService::postPackageLines` posts ONE priced
> header line (source `package`) plus a zero-price detail row per
> component (source `package_item`, real `service_item_id` + qty) —
> all stamped `invoice_items.package_id`, all inside the post
> transaction. B9.1's add-line dialog and manual-invoice lines offer a
> package pick (mutually exclusive with service/free-text). Guards: a
> charged package refuses delete; a service item bundled in a package
> counts as in use; unresolved component tariffs flag the header's
> `price_unresolved` only when the package has no flat price.
>
> **A9.7 currencies + A9.8 tax — dormant by design, NOT built.** The
> system is single-currency (`general.currency` setting feeds every
> formatter); an FX engine would touch every monetary column — a
> feature block, not a master. Tax likewise has no columns anywhere
> (nothing on service_items/invoice_items/invoices); a settings row
> would be inert config. Do not build either until a real consumer
> lands — a tax computation feature or a multi-currency spec.
>
> **A8 drug-masters batch, built.** Six catalogue masters
> (`item_categories`, `item_subcategories` w/ `item_category_id`
> parent, `generic_names`, `drug_classes`, `manufacturers`,
> `storage_conditions`) hang six nullable FK columns on `drugs` —
> selects on the A8.3 form, company-scoped exists rules, in-use
> delete guards (a drug FK or owned sub-category = refuse). Sig
> templates (A8.10) + durations (A8.11) are Rx-composer presets on
> `prescriptionVocab` — picking one fills the free-text `sig` /
> integer `duration_days`; the line still snapshots strings (no FK).
> A8.17 is `drugs.is_formulary` tri-state — NULL unassessed, true
> EML, false soft-warns in the drug picker + composer (not a block).
> A8.12 shares `units_of_measure` (A6.6) as the vocabulary: drugs
> carry `base_uom_id` (stock-keeping unit) and `/masters/uom-conversions`
> maps pack units via `drug_uom_conversions` (1 box = 30 tabs); stock
> math resolves through `Drug::toBaseQty` — a missing base or factor
> returns null so callers refuse the unit rather than mis-convert.
> `PrescriptionItem::DOSE_UNITS`/`QUANTITY_UNITS` stay fixed enums —
> clinical vocabulary, not free CRUD (A5.3-style).
>
> **A8.15 + A8.16 — the C-2 safety scans, built.** `drug_interactions`
> pairs generic × generic (canonical order, both halves key off A8.4
> so every brand inherits); `drug_contraindications` maps generic ×
> condition (name substring and/or ICD-code prefix, ≥1 required).
> `PrescriptionService::safetyScan` stamps `interaction_flag`/`note`
> + `contraindication_flag`/`note` at addItem and RE-SCANS at sign —
> co-items and conditions can change between the two. Same-Rx pairs
> flag only the NEWER line (id order: the earlier line stayed clean
> when it was added); running meds from the patient's other signed
> prescriptions also count (course = signed_at + duration_days, 30d
> default). moderate/major demand a reasoned override; minor leaves
> the note advisory-only. A drug with no `generic_name_id` is
> unscannable — link generics on A8.3 to activate the checks.
>
> **A8.20 + A8.21 — stock-ops slices, built.** `store_drug_levels`
> carries per-store min/max — the store row overrides the drug's
> global `reorder_level` for the LOW badge; a max flags OVER. Edited
> per-drug from the B8.6 stock page ("levels" action), audited under
> A8.20. `stock_bins` are named put-away shelves per store
> (`/masters/stock-bins`, A8.21); `pharmacy_batches.bin_id` sets at
> receipt and a re-receipt with a different bin moves it. A bin
> holding batches refuses delete (D-7).
>
> **A8 residual — noted.** A8.18 `drugs.controlled` is already live
> (B8.6 register + witness flow); A8.25 tax codes + A8.26 asset
> register are dormant for the same reason as A9.7/A9.8 — no tax
> columns exist and no asset-management consumer spec exists.
>
> **A10 — fully resolved.** A10.7 `vendor_categories` is a standard
> master (`/masters/vendor-categories`) feeding
> `suppliers.vendor_category_id` on the A8.14 form. A10.2 queue-point
> config (`/settings/queue-points`) reconfigures the IMPLEMENTED
> lanes — `VisitService::SERVICE_FLOW`'s keys, NOT the 7-name
> `SERVICE_POINTS` vocabulary (lab/pharmacy/billing lanes arrive with
> their flow) — via Setting `queue.service_points` {label, enabled,
> prefix}; reception is structural (entry tokens always mint there),
> a lane with live tokens today refuses disable, a disabled lane
> leaves the desk + board and refuses `issueToken`. A10.3
> `service_points` are physical desks per branch × lane
> (`/masters/service-points`); calls stamp `queue_tokens.counter_id`
> (validated lane+facility+active). A10.4 SMS gateway
> (`/settings/sms-gateway`) carries provider/sender/key/endpoint in
> Setting `sms.gateway`; `SmsGateway::dispatchDue` flips due
> `appointment_reminders` pending → sent/failed (3 attempts) /
> skipped (no phone) — `log` provider writes to laravel.log (dev),
> `generic_http` POSTs {to,from,body} + Bearer key;
> `reminders:dispatch` runs every 15 min (scheduler) + a manual
> "send due now" on the page. A disabled gateway DEFERS rows — never
> marks sent. Residual: A10.1 document types is the
> `PatientDocument::TYPES` enum — same A5.3-shaped code vocabulary,
> NOT a master; A10.5 complaint categories precede a feedback intake
> feature; A10.6 is covered by `config/reports.php` groups;
> A10.8/A10.9 dormant with the asset/maintenance modules.
>
> **A6 — fully resolved.** A6.3 test panels: `lab_tests.is_panel` +
> `lab_test_components` (`/masters/lab-panels`) — ordering a panel
> expands its components onto `lab_order_items` stamped
> `panel_test_id`; `billLabOrder` follows A9.21 — a priced panel is
> ONE `lab_panel` bundle line + zero-price component detail, a
> price-free panel bills each component at its own list (= the sum).
> Panels can't nest, components dedupe against direct picks and other
> panels (the order's unique key), and a panel with no components is
> refused at order time. A6.10 `lab_analyzers` is the instrument
> registry (`/masters/lab-analyzers`, branch-owned, linked
> `integration_key_id`) — frames resolve to it by key then name;
> QC records carry `analyzer_id` (free-text `instrument_name` stays
> the fallback). A6.11 `analyzer_test_mappings` (analyzer × parameter
> → analyte code, edited in the analyzer's dialog) wins the inbound
> resolution over the parameter's global `analyzer_code`. A6.15
> `lab_interpretation_templates` (`/masters/lab-interpretation-templates`,
> section-scoped or generic) copies boilerplate into
> `lab_results.notes` at result entry — a snapshot, never a FK. A6.18
> `external_labs` (`/masters/external-labs`) feeds the B6.11 send-out:
> picking one links `lab_referrals.external_lab_id` and snapshots the
> name into `referred_to` (free-text stays as the one-off fallback).
> A6.17 needs no master — `lab_reference_ranges.critical_low/high`
> ARE the definitions (LabResultService::flag → `lab_critical_alerts`
> → C-4 acknowledge). Residual: A6.12/13/14 culture media, organisms
> and antibiotics are dormant — no microbiology result shape exists
> yet (`lab_result_values` are parameter-keyed); they land with a
> culture result type, same call as A10.5.
>
> **A5 matrix residue — noted, NOT masters.** Three A5 keys describe
> code-level enumerations, not lookup tables: A5.1/A5.2 visit &
> appointment "types" are `Visit::TYPES` (a behaviour-driving enum —
> `emergency` changes queue priority and flow, it isn't a label), and
> A5.3 appointment statuses are the `STATUSES`/`TRANSITIONS` D-9 state
> machine. Do not build CRUD over them — minting values the engine
> doesn't implement would weaken D-9 and violate D-12's fixed-status
> carve-out. If display names/filter visibility is ever wanted, that
> is a small read-only surface, not a master. The real A5 gaps are
> elsewhere: A5.4 chief complaints and A5.12 history categories are
> free-text today; A5.15 outcome types has no `discharge_outcome`
> capture field on visits yet; A5.11 order sets is a preset layer over
> existing order engines; A5.18 consent templates precede the uploaded
> signed document; A5.16 death causes waits for a mortality module.
>
> **I-9 — user↔store assignment, built and STRICT.** The `store_user`
>  pivot is the ACL: `Store::pharmacyForUser` resolves the actor's
>  assigned pharmacy store in their branch (assigned ∩ branch ∩
>  pharmacy ∩ active — no fallback). Every write path re-verifies
>  membership in `PharmacyStockService::assertStoreAccess` — entry
>  points (receive/move/setQuarantined) check before the transaction
>  so the `denied` audit survives, and `postLocked` re-checks the
>  invariant for direct callers; dispensing resolves the actor's
>  store so dispense/returns/void legs are covered too. Assignment
>  is an A1.1 user-edit field with company-scoped `exists` validation
>  and the Z-6 old→new audit diff; an unassigned user gets 403 with
>  a store configured, 409 with none.
>
> **B10.1–B10.4 — procurement engine, data + service layers built.**
> Documents: `PRQ → PO → GRN → SINV` (gap-aware F-9 numbers, explicit
> status machines D-9, `created_by` stamped explicitly so Z-4 works
> without an HTTP auth context). `ProcurementService` enforces:
> requisition approve/reject with Z-4 (approver ≠ requester, unless
> the role holds the `B10.1S` self-approval override). A manual
> requisition names its intended supplier (required on the form;
> nullable for system drafts like B10.12 reorder alerts) — a PO
> converting it must go to that supplier. Documents EDIT only at
> their open end (unapproved requisitions — draft/submitted — and
> POs — draft/pending_approval; unpaid supplier invoices — a posted
> payment locks them, reverse it first) and CANCEL instead
> of delete (requisition draft/submitted; PO pre-receipt; unpaid
> invoice) with a mandatory reason — rewritten line sets soft-delete
> so the prior version stays auditable, and an edited invoice re-runs
> the I-7 match clearing any prior variance sign-off;
> PO submit → approve with **Z-4 + Z-5** — the approver's
> `role_permissions.limit_value` on B10.2 must cover the derived
> total (F-10; negative lines rejected since they'd slip under the
> limit; `B10.2S` self-approval override — Z-5 limits still apply);
> `postGrn` locks the PO (V-9) then posts each line through
> `PharmacyStockService::receive` — ledger/FEFO batches/I-10 register
> inherit, the movement links back on `grn_items`, strict over-receipt
> refusal (PO amendment is the path), reject qty needs a reason (I-5);
> `enterInvoice` runs the I-7 three-way match (qty vs GRN-received,
> price vs PO) landing `matched`/`variance` with a `match_detail`
> breakdown; variance sign-off is a second user (Z-4, `B10.4S`
> override). All Z-4/Z-5/I-9
> checks run before the transaction so `denied` audits survive.
> HTTP: `ProcurementController` + 21 routes under
> `/procurement/{requisitions,orders,invoices}` gated per-verb by
> `permission:B10.*,*` — tenant scopes 404 foreign documents (S-19);
> the UI lives in `Pages/Procurement/` (requisition + order forms
> with line editors, order detail with lifecycle actions + GRN
> history, the GRN receive grid, and the supplier-invoice worklist
> with a per-line match-detail dialog). Sidebar group under
> Inventory/Procurement gated by B10.1/.2/.4 view.
>
> **B10.4 supplier payments — the cash-out leg — is built:**
> `supplier_payments` (`SPAY` sequence, `client_ref` replay key)
> + `supplier_invoices.paid_total`; `payInvoice` only accepts
> `matched` invoices, rejects overpay/zero/negative and
> reference-required methods without a ref; `paid` rolls when
> covered. `reverseSupplierPayment` is a second-user action with
> a mandatory reason (Z-4 check outside the transaction so the
> denial audits), rolls `paid` back to `matched`, and is
> audited with old/new `paid_total`. Invoice show page carries
> the payment history, a pay card (Z-4 hidden for own invoice)
> and a reverse dialog; index shows paid/due columns. Routes:
> `GET .../invoices/{si}`, `POST .../pay` (B10.4 create),
> `POST .../supplier-payments/{sp}/reverse` (B10.4 void).
> Provenance (I-7): the stock ledger resolves each movement's
> `source_type`/`source_id` — GRN receipts show their `GRN-*`
> number deep-linked to the PO page, dispense legs label their
> dispensation; batch `supplier_id`/`unit_cost` carry GRN cost
> provenance (A8.24 cost stays separate from selling prices).
>
> **B10.7 inter-store transfers — the custody handoff — is built:**
> `stock_transfers` (`TRN` sequence) + per-drug `items` +
> per-source-batch `legs` (batch_no/expiry/unit_cost ride along
> so the destination receives the same batch identity — I-2
> verified at find-or-create). `StockTransferService` lifecycle:
> draft (I-9 source access) → dispatch (FEFO `transfer_out` legs,
> all-or-nothing) → receive (destination-assigned user ≠
> dispatcher — Z-4, `B10.7S` override; full dispatched qty posts
> `transfer_in`, then shortages write off at destination with a
> mandatory A8.22 reason + Z-4 approver when the reason flags it —
> nothing hangs "in transit" unaccounted) → `received` |
> `part_received`. Cancel is draft-only with a mandatory reason.
> Controlled drugs register transfer legs on BOTH sides via the
> existing postLocked hook (I-10). `StockTransferController` +
> 7 `/transfers` routes per-verb (view/create/approve/void);
> worklist scoped to the actor's stores, `show` 404s when the
> actor belongs to neither side (strict I-9). Pages in
> `Pages/Transfers/`, sidebar under Procurement.
>
> **B10.8 department indents — the internal pull — is built:**
> `department_indents` (`IND` sequence) + per-drug items.
> `IndentService` splits access by side (strict I-9): dept
> members (`department_user`) raise/submit/cancel/close; store
> members (`store_user`) approve/reject/issue. Approve/reject are
> Z-4 acts vs the requester (`B10.8S` override); `issueItems`
> FEFO-picks the store and posts `issue` movements provenanced
> `source_type='indent_item'` — partials roll `part_issued`,
> full cover rolls `issued`, and `close` lets the dept accept
> a shortfall with a mandatory reason. Controlled drugs
> register the issue legs via postLocked (I-10); the stock
> ledger's source column deep-links GRN/TRN/IND documents.
> `IndentController` + 10 `/indents` routes per-verb
> (create=raise/submit, approve=approve/reject, edit=issue/close,
> void=cancel); `show` 404s when the actor belongs to neither
> side. Pages in `Pages/Indents/`.
>
> **B10.12 reorder alerts — the derived worklist — is built:**
> `ReorderAlertService::alertsFor` computes per-assigned-store
> (I-9) rows for active drugs where issuable balance ≤
> `drugs.reorder_level` — nothing persists, so a receipt drops
> the row off the list naturally (severity `critical` at zero,
> `low` otherwise; suggested qty = level×2 − issuable). Each
> row cross-references in-flight procurement (open PRQ lines +
> PO lines with remaining qty) so a buyer can't double-order;
> `draftRequisition` mints ONE B10.1 draft PRQ at suggested
> qty, skipping still-covered/healthy picks with the skip
> reasons audited under B10.12. `GET /alerts/reorder` needs
> B10.12.view; `POST …/requisition` needs B10.1.create (it IS
> a requisition). Page `Pages/Inventory/ReorderAlerts.jsx`,
> sidebar under Procurement.
>
> **PO print/email — is built:** `GET /procurement/orders/{po}/print`
> (B10.2.view) renders `Pages/Procurement/OrderPrint.jsx` and counts
> every render in `purchase_orders.printed_count` — reprints carry a
> COPY watermark (F-9). `POST /procurement/orders/{po}/email`
> (B10.2.edit) sends `PurchaseOrderMail` (the app's first Mailable,
> blade `emails/purchase-order`) to `suppliers.email` or an explicit
> `to` override; only post-approval statuses mail
> (`PurchaseOrder::EMAILABLE` — draft/pending are not official
> documents, cancelled/closed are dead), and each send stamps
> `emailed_to`/`emailed_at` + writes an `email` audit (U-2). Both
> endpoints re-verify the PO under tenant scope after binding (S-7).
> `MAIL_MAILER=log` in dev — wire SMTP env vars to actually send.
>
> **B9.7 refunds — the credit-balance payout — is built:**
> `refunds` table (`RFD` sequence — `REF` belongs to referral
> letters; posted|reversed, reason at issue AND reversal,
> refunded_by/at + reversed_by/at stamps,
> client_ref for V-8, printed_count for the F-9 voucher).
> `ChargeService::issueRefund` pays out `paid_total − total`
> (the credit returns leave behind), capped at that balance —
> a settled invoice with no credit is unwound via receipt
> reversal (B9.3), not refund. `reverseRefund` restores the
> credit with Z-4 second-user (denied audited outside the tx).
> Both legs roll `paid_total`/status under the invoice lock
> (V-9); a cancelled invoice keeps its status but still tracks
> held money. `POST /payments/invoices/{inv}/refund`
> (B9.7.create) lands on the voucher `GET /refunds/{r}/receipt`
> (B9.7.view, COPY reprints); `POST /refunds/{r}/reverse` needs
> B9.7.void. Payments/Show gained the refund card + history.
>
> **B9.8 cashier shifts — F-6 is now STRICT:** `cashier_shifts`
> (`SHF` sequence, `open → closed → approved`); `payments` and
> `refunds` carry `cashier_shift_id`. `ChargeService::recordPayment`
> / `issueRefund` reject when the actor holds no open shift — B9.3
> collection is the only money-in point. `closeShift`
> (cashier-only, denied-audited for others) snapshots derived
> expected cash (float + posted cash legs − posted cash refunds)
> vs declared count — a non-zero variance needs a reason —
> then `approveShift` needs a supervisor (Z-4; `B9.8S` override
> stamps the audit). Closed shifts are read-only: reversing a
> bound receipt/voucher is rejected once the till closes.
> `Shifts/Index` + `Shifts/Show` pages; Payments/Show warns and
> disables collect/refund without an open shift.
>
> **B9 closeout — the billing domain is now complete.**
>
> **A9.1 service catalogue + A9.4 tariffs (the foundation):**
> `service_items` rides the shared master (code/name/description/
> display_order/active + `service_item_branch` facilities pivot +
> `isInUse`); `billing_trigger` is unique-per-company — the ONE item
> armed to auto-bill on `registration` or `consult`. `service_item_
> prices` are effective-dated, land `pending`, and only resolve after
> a DIFFERENT user approves (M-6/Z-4 — denied-audited; `A9.4S` is the
> self-approval override); approving supersedes older approved rows
> in the SAME scope only — a category tariff never kills the generic
> fallback. `ServiceItemPrice::resolve` picks category-then-generic,
> latest `effective_from <= today`.
>
> **B9.1 — bill/invoice creation.** `POST /billing/invoices` builds a
> manual bill on a registered patient (tenant-scoped picker): lines
> are catalogue picks (price resolved server-side via the patient's
> category tariff — F-2, client prices discarded; unpriced services
> still post, flagged `price_unresolved`) or free-text + explicit
> price; the F-4 reason is mandatory. `POST …/lines` appends to
> unpaid/part_paid bills; `POST …/cancel` voids an untouched bill —
> refused once money moved (F-1: reverse receipts first).
> `Billing/Invoices|InvoiceCreate|InvoiceShow` pages; the invoice
> document carries lines, receipts, discounts, claim, deposits, payer.
> The register sits under Billing → Receipts; Billing → OP Invoices is
> the patient-centric roll-up: pick a patient and every live
> (non-cancelled) bill folds into one consolidated OP invoice grouped
> by source — visit → lab → imaging → prescription → dispensation →
> manual — each line keeping its source `INV-` number + status for
> drill-back, with per-section subtotals and billed/paid/balance
> totals (`/billing/op-invoice/{patient}`, B9.1.view).
>
> **B9.2 — registration & consultation billing.** One armed item per
> trigger auto-bills: `postAutoCharge` fires inside check-in
> ('registration' + 'consult_checkin' — both in `openVisit`) and
> `startConsultation` ('consult') on the visit's own invoice
> (`visit_id`, `source_type='visit'`); the `billing_tag` dedupes
> re-fired events; unarmed = silent no-op — the flow never blocks on a
> missing catalogue row. 'registration' = a flat check-in charge
> (tariff-priced, doctor-blind); 'consult_checkin' = the consult fee
> collected at check-in for pay-before-doctor clinics.
>
> **Per-doctor consult fee (price precedence):** for 'consult' and
> 'consult_checkin' the doctor's own `consultation_fee` wins over the
> armed item's tariff — the appointment's snapshotted fee when the
> visit's appointment was with that doctor (D-8 — the booked price
> survives later profile edits), else the doctor's live profile fee
> (covering doctor or walk-in). A null fee falls back to the
> category-then-generic tariff; no fee + no tariff posts 0.00
> `price_unresolved`. The line's description names the doctor; the
> audit stamps `price_source` = doctor_fee|tariff|unresolved.
>
> **Pay-before-triage gate (two-stage queue):** the queue now runs
> reception → triage → consultation. Check-in mints a `reception`
> token (Q- prefix) — but ONLY when the consult fee is settled:
> `openVisit` skips `issueToken` while `consultFeeOutstanding` is
> true, so an unpaid patient has no token at all and appears on no
> surface. Every settlement path calls `releaseConsultGate` —
> `recordPayment` + `applyDeposit` (invoice settled), `assignPayer`
> (sponsor-papered = not the patient's debt), `approveDiscount` (a
> waiver dropping the balance to zero) — which mints the reception
> token: the patient then appears on the **queue desk** to be called.
> The B3.2 desk is announce-only (`calling_only`): it offers call /
> no-answer / recall and refuses start/done — the call IS the
> hand-off, minting the visit's `triage` token so the patient joins
> the triage lane (no-answer pulls a still-waiting hand-off back;
> recall re-announces). A lane `start` on a real point also closes
> the desk's still-open announcement (→ done). Zero-amount lines,
> unarmed catalogues and doctor-less visits never hold anyone. The
> gate is entry-only — a reversed receipt doesn't pull a queued
> patient back out.
>
> All the day's-queue surfaces — check-in desk (B3.1), queue desk
> (B3.2), triage lane (B3.4), doctor worklist (B5.1), the lab
> worklist's rejects lane (B6.1) — default to today and take a
> shared `from`/`to` range (inverted ranges swap); registers and
> closed lanes — B3.6 referrals, B6.5 recently-released, B6.6
> verified, B6.7 released, B6.8 acknowledged, B6.9 QC log, B6.10
> analyzer log, B6.11 referral history, B6.12 movement ledger —
> take the same range optionally, unset meaning latest-first. The
> same optional range rides the finance/supply registers — B8.1
> recent dispensations, B8.6 movement ledger, B9.4 claims, B9.8
> shifts (opened_at), B9.11 deposits (received_at), B10.1
> requisitions, B10.2 orders, B10.4 supplier invoices (the document's
> invoice_date), B10.7 transfers, B10.8 indents — each bounded by the
> date the page actually displays. The range never touches a live
> lane (backlogs, open queues, current stock) — hiding pending work
> by date is not a filter, it's a trap.
>
> **B9.5 — credit/sponsor billing.** `assignPayer` re-papers an
> UNTOUCHED bill to the patient's in-force `patient_sponsors` coverage
> (or back); locked once `paid_total > 0` or a claim exists. A
> sponsor-billed invoice refuses `recordPayment` outright — the till
> never takes its money; it claims instead. Coverage hides the bill
> even before papering (B9.12): the cashier worklist + stats filter
> `tillVisible` — `payer='patient'` AND (no CURRENT `patient_sponsors`
> link OR `collect_at_till`). A covered patient's bills never display
> at the cashier; the only way in is billing releasing the bill —
> `assignPayer→patient` sets `collect_at_till` (the invoice page's
> "Release to till" button on covered bills; sponsor-papering clears
> it) — and `recordPayment` refuses unreleased covered bills with the
> same semantics as `isSponsorBilled`. Lapsed coverage lets the bill
> back through — the scope checks coverage live, not a snapshot.
>
> **B9.6 — discount & waiver approval (F-4).** `invoice_discounts`
> (kind discount|waiver × mode percent|amount, mandatory reason)
> land `pending`; a DIFFERENT user approves — Z-4 with NO override
> (the money-leak the rule exists for; denied-audited outside tx).
> Approval posts a negative `invoice_items` row (total drops via a
> ledger leg, never an edit — F-1/F-10), percent resolving against
> the open total at approval, clamped to it. Rejection needs a note.
>
> **B9.4 — claim preparation.** `insurance_claims` (`CLM-*`, draft →
> submitted) are prepared only on sponsor-billed invoices, one per
> invoice (unique); the claim page lists them. B11 owns tracking,
> remittance and resubmission from `submitted`.
>
> **B9.11 — deposits & advances.** `patient_deposits` (`DEP-*`,
> posted → exhausted|reversed) hold money on account — collection
> binds the collector's open shift (F-6), `client_ref` replays
> (F-5), and `remaining()` DERIVES from `deposit_applications` legs
> (F-10 — no typed balance). `applyDeposit` mints a real `deposit`-
> method RCP receipt bound to the APPLIER's shift and rolls the
> invoice like any collection. `reverseDeposit` is a second-user
> status change on untouched money (Z-4, denied-audited); applied
> money unwinds via the receipt reversal — and a deposit bound to a
> closed shift is read-only. 'deposit' is a mint-only method — the
> till's `METHODS` never accepts it over the counter.
>
> **B9.9 daily collection + B9.10 debtors.** Both reports derive from
> the ledger (F-10): daily collection reconciles one cashier-day —
> receipts by method/cashier/shift, refunds netted out, deposits
> held; debtors ages open balances by raised date (0-30/31-60/61-90/
> 90+) with patient-vs-sponsor splits. Both audit their views; CSV
> rides `…-export` routes under the page's export cap.
>
> **B11 closeout — the insurance-claim lifecycle is complete.**
> `ClaimService` owns everything after B9.4's `submitted`; every
> transition funnels through `postClaimEvent` — the append-only
> `insurance_claim_events` feed is the B11.3 trail and stamps
> `last_event_at`. A claim covers a SET of invoices
> (`invoices.insurance_claim_id` — B9.12 Later Billing groups one
> coverage per paper); `amount` snapshots at send (D-8),
> `amountPaid()`/`liveTotal()` derive from legs and live bills
> (F-10). Status machine: `draft → submitted → queried →
> resubmitted → part_paid → paid | rejected | cancelled`.
>
> **B11.1 — pre-authorization.** `insurance_preauths` (`PAU-*`,
> draft → submitted → approved|rejected|expired|exhausted) anchor to
> a coverage link; `recordVerdict` is the approve-cap act — approval
> needs a positive granted amount (partials allowed), rejection the
> insurer's reason. `sponsors.requires_preauth` ARMS the gate:
> `assertPreauthFor` hard-refuses `submitClaim`/`resubmitClaim`/
> `answerQuery` without a covering pre-auth (approved, in-window,
> `remainingApproved` headroom ≥ amount — the claim excludes itself
> from its own reservation), denied-audited OUTSIDE the tx; unarmed
> = advisory chips on InvoiceShow + LaterBillingGroup.
>
> **B11.2/3 — lifecycle & tracking.** `queryClaim` pauses live paper
> (the note IS the insurer's question, F-4); `answerQuery` returns it
> `resubmitted` (attempt++, amount re-derives, pre-auth re-gates).
> `cancelClaim` frees the bill set — Z-4: the sender can't kill their
> own sent paper (`resubmitted_by ?? submitted_by`), denied-audited;
> refuses once money landed (F-1 — reverse remittances first). The
> tracking page `Billing/ClaimShow` carries the bill set, remittance
> legs, pre-auth, paper card and the event timeline; `ClaimPrint` is
> the insurer paper.
>
> **B11.4 — remittance engine.** `insurance_remittances` (`RMT-*`,
> posted|reversed) are finance-desk money — NO cashier shift binds
> (D1, supplier_payments precedent) and they mint no `RCP-*` receipts;
> own method vocabulary (cash|bank|cheque|mobile, instrument ref
> mandatory for non-cash) — deliberately not `Payment::METHODS`.
> `insurance_remittance_allocations` legs (deposit_applications shape)
> stamp `paid_total` and roll invoice status; explicit legs are
> honored, default fills oldest-bill-first, legs MUST sum to the
> remittance — sponsor paper leaves no unapplied remainder;
> over-remittance refused; `client_ref` replays per claim (V-8).
> `syncClaimStatus` derives part_paid/paid (paid INCLUDED — a
> reversal draining legs re-opens the paper). `reverseRemittance` is
> Z-4 second-user with NO override (the leak case); legs unwind,
> statuses re-roll, claim re-opens.
>
> **B11.5 — rejection & resubmission.** `rejectClaim` records an
> insurer FACT (edit cap, no Z-4): mandatory reason + their ref;
> part-paid rejection keeps its money legs — the paper dies, the
> money doesn't. `resubmitClaim` sends rejected|queried paper back
> out on the SAME claim number (attempt++), re-derives amount from
> live bills, re-runs the armed pre-auth gate — a window may have
> lapsed while rejected. Correction is cancel → re-prepare (B9.4),
> never a new `CLM-*`.
>
> **Caps:** pre-auth create/submit B11.1.create, verdict B11.1.approve;
> query/answer B11.2.edit, cancel B11.2.void; tracking/print B11.3.view;
> remit B11.4.create, reverse B11.4.void; reject B11.5.edit, resubmit
> B11.5.create. Register verbs stay B9.4; `ClaimShow` gates B11.3.view.
>
> **Built:** B10.10 stock take — `stock_takes` + `stock_take_items`,
> `STK-*` sequence; snapshot expected balances at creation, count →
> submit stamps per-line variance, approve posts `adjustment`
> movements through `postLocked` (I-1/I-5/I-7/I-10 inherit).
> Z-4: counter ≠ approver, denied-audited; `B10.10S` self-approval
> override. Found stock posts into a find-or-create batch (I-2).
>
> **Built:** B10.11 returns to supplier — `supplier_returns` +
> `supplier_return_items` + `supplier_credit_applications`, `RTS-*`
> sequence; post-receipt exits (distinct from GRN `qty_rejected` dock
> refusals). Lines are batch-pinned: GRN-anchored (cap = received −
> returned) or ad-hoc store batch; each carries a mandatory A8.22
> adjustment reason (I-5). Dispatch is the custody act — Z-4 creator
> ≠ dispatcher, `B10.11S` override, I-9 membership re-checked,
> denied-audited outside the tx — posting `supplier_return` outward
> legs through `postLocked` (I-1/I-7/I-10 inherit); expired and
> quarantined batches are returnable BY DESIGN (the issuable
> exception, alongside `expiry_writeoff`). Dispatch snapshots
> `credit_total` = Σ qty×cost (D-8); settlement is leg-derived
> (F-10): `applyCredit` posts application legs onto matched
> supplier invoices (same supplier, ≤ open credit and ≤ balance —
> reduces `balanceDue`, `paid` rolls on money+credit), `recordRefund`
> stamps the remaining claim, `writeOffCredit` is Z-4 vs the
> dispatcher. The I-7 three-way match is never rewritten — a return
> settles money, not receipt history. Draft cancels with a reason;
> dispatched is permanent (F-1 — goods coming back are a new GRN).
> Caps: create B10.11.create, dispatch B10.11.approve, cancel
> B10.11.void, credit/write-off B10.11.edit.
>
> **Built:** B10.13 consumption reports — a derived read-only rollup
> over the ledger (I-1, no writes). Exits split into CONSUMPTION
> (dispense / issue / usage — goods used as intended) vs LOSSES
> (expiry_writeoff / return_writeoff / supplier_return / NEGATIVE
> adjustment legs) so shrinkage never inflates usage; `transfer_out`
> is memo only (goods stay in-org — counting would double-count the
> destination). Value = leg qty × the BATCH's receipt cost (D-8),
> drug `cost_price` fallback for batch-less legs. Window ≤ 366 days;
> store filter rides assigned stores (I-9), foreign ids refused
> (S-7). Detail drill resolves source provenance (`GRN-*`/`TRN-*`/
> `IND-*`/`STK-*`/`RTS-*`, dispensation, procedure item). Caps:
> B10.13.view page, B10.13.export CSV; view/export audited like B9.9.
>
> **Built:** B5.15 vaccination records — A5.13 `vaccines` catalogue
> (MasterController row: `code`, `name`, `doses_in_schedule`,
> `min_interval_days`, `target_group`, `route`, `site`; facilities
> pivot; KEPI-style set seeded by migration) + `vaccinations` dose
> records per patient (`dose_no` auto-suggested as next slot, beyond-
> schedule doses flag `catch_up`, `next_due_at` snapshots
> administered + interval — D-8; `visit_id` nullable so external
> doses record unlinked with the vaccinator named). Corrections are
> void + re-record — posted doses are immutable (D-7). The card page
> `/patients/{patient}/vaccinations` grids catalogue × dose cells,
> surfaces overdue `next_due_at`s as a due list; doses stream into
> the patient timeline as `vaccination` events. Caps: card B5.15.view,
> record B5.15.create, void B5.15.void; catalogue rides A5.13 keys.
>
> **Built:** B5.14 flowsheets — `patient_flowsheets` frames
> (`growth` | `anc` | `chronic`, one ACTIVE per patient+kind enforced
> under a row lock — D-9; `meta` JSON holds the kind's anchors: ANC
> keeps lmp/edd — edd derived lmp+280d when omitted — +gravida/para,
> chronic may link a visit diagnosis re-verified through encounter).
> Readings join via `vital_readings.flowsheet_id` — the frame stores
> no measurements (I-1 rides free); capture stays a live-visit act
> through `VitalsService::record` (in_triage/in_consultation only —
> the B4.1 contract is unchanged, the flowsheet param is verified
> same-patient + active, S-7). The kind→vital-type-code map lives in
> `FlowsheetService::KINDS`; new observation types (fundal height,
> FHR, MUAC, head circumference, blood glucose, HbA1c) seeded into
> the A5.9 catalogue. ANC derives gestation weeks + the WHO 8-contact
> schedule with coverage flags (reading inside ±2wk window = covered).
> Closing is terminal with a mandatory reason (F-4); readings keep.
> Pages `/patients/{patient}/flowsheets` (index + open) and
> `…/{flowsheet}` (types × sessions grid, out-of-range flags free
> from the type master, trend chart on numeric series ≥2 points).
> Mounts: patient show tiles + consult links (B5.14.view). Caps:
> B5.14.view pages, B5.14.create open+record, B5.14.edit close.
>
> **Built:** B12 Finance & General Ledger module — complete double-entry
> accounting suite:
> - **A9 Masters:** A9.12 Bank Accounts (`bank_accounts`), A9.13 Chart of
>   Accounts (`gl_accounts` — 5 account types with normal sides, system accounts
>   code-locked per M-3), A9.14 Fiscal Years & Periods (`fiscal_periods` — locked
>   periods refuse posting per F-7), A9.15 Expense Categories (`expense_categories`).
> - **GL Core Engine (`GlService`):** Atomic `JE-*` sequences (F-9), balance
>   invariant (`Σ Dr == Σ Cr`, V-9), posted vouchers immutable (F-1), corrections
>   via `reverse()` mirror debits and credits with mutually linked reversal IDs.
>   `GlService::postFor()` event engine auto-posts double-entry legs for operational
>   receipts, deposits, claims, remittances, supplier invoices, supplier payments,
>   supplier returns, stock write-offs, and expenses.
> - **B12.1 Journal Entries:** `/finance/journals` register, `/finance/journals/new`
>   balanced multi-line voucher entry with draft/post lifecycle, show view with
>   reversal ancestry, Z-4 separation (creator cannot reverse own voucher without
>   override), streamed CSV export.
> - **B12.2 Receivables & Payables Aging:** `/finance/ar-ap` derived aging schedules
>   (F-10) for patient bills, insurer claims, and supplier invoices aged into
>   Current / 31–60 / 61–90 / >90 days brackets, open deposit & supplier credit memos,
>   net working capital, streamed CSV export.
> - **B12.3 Supplier Payments:** `/finance/supplier-payments` Accounts Payable
>   worklist and disbursement register, bank account integration, second-user
>   reversal (Z-4), streamed CSV export.
> - **B12.4 Expense Entry:** `/finance/expenses` petty cash and operational overheads,
>   auto-posts GL journal (DR Expense / CR Cash|Bank|AP), printable voucher with F-9
>   duplicate COPY tracking, void reverses GL journal with Z-4 separation, streamed CSV.
> - **B12.5 Trial Balance & Statements:** `/finance/statements` Trial Balance
>   (`Σ Dr == Σ Cr`), Income Statement (`Revenue − Expenses = Net Income`),
>   Balance Sheet (`Assets == Liabilities + Equity + Net Income`), Statement of
>   Cash Flows (Operating, Investing, Financing reconciles with opening and closing
>   Cash & Bank), Cost Center & Departmental Performance (P&L analyzed per cost center
>   reconciles with Net Operating Income), and interactive Account Ledger drilldown
>   with running balance, streamed CSV export.
>
> **Built:** B13 Human Resources module — the Roster → Leave → Attendance →
> Payroll chain, where each stage consumes the previous stage's verified state:
> - **B13.3 Duty Roster** (`duty_rosters` + `duty_roster_shifts`, shift rows
>   scoped through the parent roster): one live roster per facility +
>   department + month (row-locked, K-4), paint-brush scheduling matrix at
>   `/hr/roster/{id}` with A3.8 holiday/weekend shading, cross-roster
>   double-booking refused, approved leave **refuses** cells while pending
>   leave warns (re-checked at publish), publish → reopen (reason +
>   refused once attendance references any shift) → archive → discard
>   (draft only, D-7). Shift definitions pinned once rostered.
> - **B13.2 Leave Management** (`leave_requests` + `leave_balances`):
>   `days_count` derived server-side (V-9), overlap refused across types,
>   entitlement caps from F-10 derived balances (entitled + carried +
>   manual adjustment − approved − pending), gender/consecutive-day/document
>   rules from the type master, `DocumentUploadService` private-disk
>   attachments (S-17, hidden path), Z-4 — a staff-linked user cannot
>   approve/reject own leave, approvals re-lock + re-check balance,
>   `requires_approval=false` types auto-approve. Pages `/hr/leaves`
>   (requests + balances tabs, adjust dialog, authorised document stream).
> - **B13.1 Attendance** (`attendance_records`, unique staff+date): clock
>   punches resolve the published-roster shift + approved leave; overnight
>   out-punches pair with yesterday's open record; `late`/`overtime`/
>   `worked` minutes derived vs the shift definition (half-day < half
>   shift); supervisor bulk sheet + close-day stamps `absent`/`on_leave`
>   for unpunched rostered staff (idempotent); corrections need a mandatory
>   reason (U-2); `verify()` is the month-end freeze — verified rows refuse
>   punches and edits and are the **only** rows payroll reads. Pages
>   `/hr/attendance` (daily sheet + staff × day register).
> - **B13.4 Payroll** (`staff_salary_profiles`, `payroll_runs`, `payslips`):
>   `PayrollService` computes slips from active profiles + verified
>   attendance — base (hourly staff: rate × verified minutes), fixed
>   allowances, overtime ×1.5 hourly-equivalent, unpaid-absence proration
>   (base ÷ 26), statutory from `config/payroll.php` (NSSF 6% capped,
>   SHIF 2.75% floor, Housing Levy 1.5%, progressive PAYE bands − relief).
>   Lifecycle draft → calculated → approved → paid | cancelled; one live
>   run per facility + month (K-4); **Z-4** preparer ≠ approver; approval
>   posts the accrual voucher `DR 5400 gross−absences / CR 2300 statutory /
>   CR 2400 net+other deductions` and settlement posts `DR 2400 / CR bank
>   GL` through GlService (F-7 period guard inside); `PAY-*`/`PSLIP-*`
>   sequences (F-9); runs + slips **sealed** on approval (F-1 — model-level
>   too, only payment columns mutable); payslip print counts copies with
>   COPY watermark (F-9); bank export CSV decrypts account numbers
>   server-side only (P-6); salary profile bank/PIN/NSSF/SHIF fields are
>   `encrypted` at rest (P-2), `$hidden` + masked-last-4 in every response
>   (P-5); self-service `/hr/my-payslips` + payslip view/print for the
>   staff-linked employee only (P-1 — denied views audit). Pages
>   `/hr/payroll` register + `/hr/payroll/{run}` review.
>
> **Built:** B14 Reporting hub + conventions — `GET /reports` is a
> permission-free catalog (`ReportsController`) driven by
> `config/reports.php`, filtered server-side by
> `User::hasPermission({key}, 'view')`; entries carry
> `available => false` "coming soon" tiles until their report ships, so
> the hub ships first and B14.x pages land under it. Every report follows
> the same contract: `GET /reports/{slug}` (view audited, U-1) +
> `GET /reports/{slug}-export` under `{key}.export`, `from`/`to` windows
> resolved by `App\Support\ReportRange` (month-to-date default, ≤366
> days), CSV streamed via the `App\Http\Controllers\Concerns\StreamsCsv`
> trait, and the page's filter bar is the shared `ReportToolbar`
> component (`resources/js/src/components/reports/`). The sidebar
> `Reports` entry shows when the actor holds any catalogued `*.view` cap.
> - **B14.1 Daily OPD statistics** (`/reports/daily-opd`,
>   `DailyOpdReportService`): attendances = non-cancelled visits in the
>   window; "new" is the MoH convention — the patient's first-ever
>   non-cancelled visit at this facility (`MIN(id)` subquery), all later
>   ones revisit; splits by day, visit type, status, referral source,
>   doctor, and the age×sex MoH grid; consultation wait from
>   `queue_tokens.called_at − arrived_at` (avg/median/max).
> - **B14.3 Demographic reports** (`/reports/demographics`,
>   `DemographicsReportService`): two lenses — registrations inside the
>   window (per-day + age×sex + category/referral/location) and the
>   registered-base census at the window end (`registered_at ≤ to`,
>   `merged_into_id` excluded — merged records are duplicates, not
>   people). Ages resolve via `Patient::ageYears()` (dob → estimated
>   years → estimated months ⇒ under 1 → "Not recorded") bucketed by
>   `App\Support\AgeBands` over `config/clinic.php`
>   `report_age_bands` (MoH bands, env-retunable); sex buckets map the
>   HL7 `genders.standard_code` (M/F → male/female, rest → other).
> - **B14.2 Morbidity report** (`/reports/morbidity`,
>   `MorbidityReportService`): a case is one encounter × ICD code
>   (deduped — attendances, not distinct people), `type ∈
>   {primary, provisional}` and `status = active` only (differential are
>   hypotheses, withdrawn are not morbidity — D-7); window by
>   `visits.arrived_at`; the MoH grid is code × age-band with M/F/O
>   columns; free-text `other_diagnosis` rows never enter the ICD matrix
>   — they surface in a separate register as a coding-quality signal.
> - **B14.9 Notifiable disease surveillance** (`/reports/notifiable-diseases`,
>   `NotifiableReportService`): reads the C-7 `notifiable` stamp on
>   `diagnoses` (same type/status rules as B14.2); weekly ISO buckets in
>   PHP (`format('o-\WW')` + Monday label — sqlite/mysql portable) cut
>   by sex and under-5 status, plus the statutory case line list
>   (patient, age, sex, doctor, visit) and a by-disease rollup.
> - **B14.4 Doctor performance** (`/reports/doctor-performance`,
>   `DoctorPerformanceReportService`): the consultation unit is an
>   `encounters` row with `started_at` in-window, attributed to the
>   encounter's `doctor_profile_id` — the doctor who consulted, not the
>   visit's triage assignment. Per-doctor matrix: consults split
>   OPD/IPD/EM, unique patients, B14.1-style new/revisit, avg consult
>   minutes (`ended_at − started_at`, open encounters counted as
>   `unsigned` not averaged), wait via consultation `queue_tokens` on
>   the visit's assigned doctor, appointment book (kept % =
>   completed ÷ (completed + no-show)), counted diagnoses + ICD-coded %
>   + notifiable count, and lab/imaging/procedure/prescription ordering
>   through `encounter_id`. Optional `doctor_profile_id` drill filter.
>   Revenue is out of scope — billing lines do not attribute to a
>   doctor yet (F-10).
> - **B14.5 Revenue consolidation** (`/reports/revenue`,
>   `RevenueReportService` on `BillingReportController`): the accrual
>   lens B9.9 (cash) and B9.10/B12.2 (aging) don't give — billed =
>   `invoice_items` on non-cancelled invoices raised in-window
>   (`invoices.created_at`); `invoice_discount` contra lines are
>   already negative so raw sums are net; gross = charge lines only,
>   net = gross − discounts. Service lines bucket `source_type`
>   families (lab/imaging/procedure/dispensation+prescription/manual);
>   payer is invoice-level `payer` + `patient_sponsors` → sponsor mix;
>   collections = posted payments `received_at` in-window (B9.9's
>   lens at summary level); outstanding = the window invoices' own
>   remaining balance (full aging stays in B9.10/B12.2).
> - **B14.6 Lab workload & TAT** (`/reports/lab-workload`,
>   `LabWorkloadReportService`): volume = `lab_order_items` on
>   non-cancelled `lab_orders` with `ordered_at` in-window (datetime
>   bounds). TAT rides the pipeline: ordered → first covering
>   `lab_samples.collected_at` → `received_at` → v1 `lab_results.
>   entered_at` → `validated_at` (amendments never move TAT, D-7);
>   staged avg/median/p90 in PHP (sqlite-safe). SLA = `lab_tests.
>   turnaround_hours` → % on-target is the headline KPI. Sections:
>   funnel by item status, TAT by stage, by section/test (top 15)/
>   priority, backlog aging (unverified items NOW — the only
>   current-state, non-window section), rejected samples by
>   `rejection_reasons`, `lab_referrals` send-outs, items by day.
> - **B14.8 Expiry & near-expiry** (`/reports/expiry`,
>   `ExpiryReportService` on `ConsumptionReportController`): forward-
>   looking — `pharmacy_batches` with `expires_at` between today and
>   the horizon (default today + 90d; `from`/`to` mean the EXPIRY
>   window, not history). On-hand qty is ledger-derived from
>   `pharmacy_stock_movements` (I-1). Bucket × store matrix
>   (expired/≤30/31–60/61–90/>horizon). I-9: the store filter and the
>   base query are limited to the actor's `assignedStores()`. I-8:
>   `unit_cost`, computed value and `supplier` columns — in BOTH the
>   page and the CSV — are gated on `B8.6.edit` (`canCost` prop);
>   `B14.8.export` alone does not unlock cost data. Write-offs stay
>   on the operational B8.7 page — the report links to it.
> - **B14.10 MoH / DHIS2 export** (`/reports/dhis2`,
>   `Dhis2ExportService`): the monthly aggregate dataValueSet —
>   `month` (Y-m) drives it, not a from/to range; the in-progress
>   month is flagged `partial`, future months rejected. Morbidity
>   cells come from `MorbidityReportService::cases()` (single case
>   definition) disaggregated to ICD × age-band × sex; OPD attendance
>   indicators (total/new/revisit/M/F/U, B14.1's first-visit rule)
>   ride the `default` combo. Everything exports under DHIS2
>   `idScheme=CODE` — element/combo/orgUnit codes map through
>   `config/dhis2.php` (`icd_map`/`combos.map`/`indicators`), orgUnit
>   resolves config → `locations.moh_code` → `branch.code`. Zeros
>   suppressed unless `dhis2.emit_zeros` (absent ≠ reported-zero);
>   free-text diagnoses can't map — reconcile via B14.2. Formats:
>   canonical DHIS2 CSV (storedby/lastupdated carry the S-16
>   provenance — aggregate-only, no watermark) and the
>   `/api/dataValueSets` JSON. **V-13 live push, built:**
>   `Dhis2PushService` POSTs that payload to the configured instance
>   (`{endpoint}/api/dataValueSets`, `ApiToken` header — DHIS2 PAT
>   auth; Setting `dhis2.outbound` {enabled, endpoint_url,
>   api_token} is write-only, configured on the same page under
>   B14.10.export). Every attempt — sent or failed — lands in
>   `dhis2_pushes` with the endpoint's import summary echoed
>   (imported/ignored/conflict counts), period-stamped and audited;
>   a `status:ERROR` summary or a transport failure records `failed`
>   with the reason.
> - **B14.11 Management dashboard** (`/statistics`,
>   `ManagementDashboardService`): the oversight layer — KPI tiles
>   and trends are CONSUMED from the owning services (B14.1 OPD,
>   B14.2 cases, B14.5 revenue, B14.6 lab, B14.8 expiry — never
>   re-derived, so a tile and its report can't disagree); direct
>   queries only for signals with no owning report (notifiable
>   count, encounters open >24 h, receivables total, doctor/
>   diagnosis/service-line leaderboards). Every tile and alert links
>   through to its report. The expiry alert keeps its forward
>   window (today → +90d) regardless of the page range. View-only —
>   no export; the reports own that cap.
> - **B14.12 Audit consolidation** (`/reports/audit`,
>   `AuditReportService` on `AuditReportsController`): the
>   aggregated reporting layer over append-only `audit_entries` —
>   action pivot, module×action matrix, per-user activity, record
>   hotspots, by-day. The DENIED-ATTEMPT register (RBAC rule 6) and
>   EXPORT register (S-16) are the security signals, each capped at
>   200 rows. Tenant scoping is EXPLICIT — AuditEntry has no
>   BelongsToCompany/Branch traits; the report filters company_id +
>   branch_id from TenantContext itself. Viewing/exporting the
>   audit surface is audited under B14.12. Raw browsing +
>   hash-chain verify stay on A1.7 (/audit-trail) — linked from
>   the page; the report does not re-run verifyChain.
> - **B14.7 Stock valuation** (`/reports/stock-valuation`,
>   `StockValuationReportService` on `ConsumptionReportController`): a
>   point-in-time SNAPSHOT, not a window — `as_of` (default today,
>   future rejected) bounds the signed ledger so on-hand = SUM(qty)
>   where created_at <= as_of; historical valuations reconstruct
>   exactly (I-1). Cost basis is each batch's receipt `unit_cost`
>   (weighted avg per drug×store); sale value resolves the GENERIC
>   approved `DrugPrice` effective on as_of (category rows are billing,
>   not valuation). I-8 masks avg_cost/cost_value/sale/margin (page +
>   CSV); I-9 scopes to assigned stores. Lines flag below_reorder,
>   expiring ≤90d, dead stock (no movement 90d), controlled; the
>   anomaly panel surfaces negative batches (batch-level, even when
>   the line total stays positive) and unpriced batches.
> All 12 B14 tiles are live — the hub also indexes the pre-existing
> reports (B6.7, B9.9, B9.10, B10.13, B12.2, B12.3, B12.5, A1.5, A1.7).
>
> **Report-author pitfalls (learned building B14):**
> - Joined/overlaid date columns hydrate as raw strings — wrap in
>   `Carbon::parse()` before date math or comparisons.
> - Date-cast columns stored as full timestamps break
>   `whereDate`/bounds — query datetime bounds, not date casts.
> - Carbon 3 `diffInMinutes`/`diffInHours`/`diffInDays` are SIGNED —
>   future-dated rows go negative and silently miss every age bucket.
> - Factories may self-seed `company_id`/`branch_id` — pass tenant FKs
>   explicitly in report seeds or rows vanish behind the tenant scope.
> - `config('key.dotted_value')` misparses keys containing dots (ICD
>   codes!) — fetch the array then index it.
> - `Carbon::createFromFormat` THROWS on bad input — it never returns
>   null; catch `InvalidFormatException`/`CarbonException`.
> - Store-filtered reports use `App\Services\Concerns\ResolvesReportStores`
>   for I-9/S-7 scoping (assigned-active store list + refused foreign
>   ids) — don't re-implement `storesFor`/`resolveStore` per service.
>
> **Test-environment pitfalls (learned building A1.8–A1.12):**
> - After `forceFill` on an `actingAs` user (role grants, company
>   assignment), `->refresh()` before asserting permission behaviour —
>   the lazily-cached `primaryRole` relation survives the write and the
>   next request sees stale roles (phantom 403s).
> - The test DB pre-seeds company `HQ` — never `Company::first()` for a
>   tenant row; attach to `$user->company_id`.
> - `UploadedFile::fake()->create()` reports the CLAIMED mime — real-MIME
>   sniffing (DocumentUploadService) needs a real temp file.
> - Tenant traits auto-fill company/branch from TenantContext only inside
>   a request — service paths also reachable from CLI/jobs must stamp
>   tenant keys from the parent row (see queueRemindersFor).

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
- **A-5** MFA (TOTP) is required for administrators, finance approvers, pharmacy controlled-drug approvers and any role flagged by the administrator. It is available to every user. A local-testing master switch `MFA_ENABLED` (env → `security.mfa_enabled`, default `true`) turns the whole layer off — no forced enrolment, no challenge — without touching roles or enrolled secrets; never ship it `false` beyond a dev machine.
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
- **K-8** Pages use the shared component library (`resources/js/src/`) exclusively. Raw `<input>`, `<select>` and `<textarea>` elements and hardcoded ad-hoc form styling are forbidden; every form control is `Input`, `Textarea`, `SearchableSelect` or a shared wrapper, every date/range/month field is `DatePicker`/`DateRangePicker`/`MonthPicker` (never `type="date"`/`month`/`datetime-local`), every report filter bar is `ReportToolbar`, every list view is `DataTable`, every shell is `AppLayout`, and all money and dates render through `formatters.js`/`MoneyDisplay` with the tenant defaults (currency, precision, timezone, date format). New UI needs land in the shared library first, then in pages.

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
- [ ] Shared components only — no raw `<input>`/`<select>`/`<textarea>` or hand-rolled lists. Use `Input`/`Textarea`/`SearchableSelect`, `DataTable` for every list, `FormField`, `Dialog`, `Button`, and `formatters.js`/`MoneyDisplay` for all money and dates.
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
