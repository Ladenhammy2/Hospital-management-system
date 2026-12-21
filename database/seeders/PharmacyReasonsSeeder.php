<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\StockAdjustmentReason;
use App\Models\StockReturnReason;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** Pharmacy reason masters (A8.22 + A8.23) — the I-5 vocabulary for
 *  every non-clinical stock movement and every patient return.
 *
 *  A8.22 `requires_approval` marks the fraud/disposal surface: any
 *  reason that can destroy stock, create unexplained stock, or paper
 *  over an error demands a second approver (Z-4) at post time.
 *  Routine operational moves (ward issues, returns to supplier,
 *  documented donations) post single-signature.
 *
 *  A8.23 `restock` is the re-shelf gate (B8.5): only reasons flagged
 *  true return the units to their pick batch; everything else writes
 *  them off — cold-chain and opened packs can never re-shelf.
 *
 *  Idempotent on (company_id, code) — safe to re-run. */
class PharmacyReasonsSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);
        TenantContext::set($company->id, null);

        // ── A8.22 — stock adjustment reasons ─────────────────────
        // Grouped by intent; `requires_approval` = a different active
        // user must stamp the movement before it posts.
        $adjustment = [
            // Stock-take variances — unexplained deltas are the #1
            // shrinkage/fraud channel → always approved.
            ['code' => 'COUNT-SHORT', 'name' => 'Stock take shortage', 'requires_approval' => true,
                'description' => 'Physical count found less stock than the ledger — unexplained shrinkage. Posts stock OUT.'],
            ['code' => 'COUNT-GAIN', 'name' => 'Stock take surplus', 'requires_approval' => true,
                'description' => 'Physical count found more stock than the ledger — unexplained gain. Posts stock IN.'],

            // Quality & disposal — every write-off path needs a second
            // signature; this is where stock leaves without a patient.
            ['code' => 'EXPIRED', 'name' => 'Expired stock write-off', 'requires_approval' => true,
                'description' => 'Batch passed its expiry date — destroyed per policy. Posts stock OUT.'],
            ['code' => 'DAMAGED', 'name' => 'Damaged / broken stock', 'requires_approval' => true,
                'description' => 'Crushed, torn, leaking or otherwise physically damaged stock. Posts stock OUT.'],
            ['code' => 'CONTAMINATED', 'name' => 'Contaminated / spilled stock', 'requires_approval' => true,
                'description' => 'Stock exposed to contamination — spillage, moisture, pests, chemical contact. Posts stock OUT.'],
            ['code' => 'COLD-CHAIN', 'name' => 'Cold chain breach', 'requires_approval' => true,
                'description' => 'Fridge/freezer temperature excursion — stock integrity can no longer be assured. Posts stock OUT.'],
            ['code' => 'RECALL', 'name' => 'Manufacturer / supplier recall', 'requires_approval' => true,
                'description' => 'Batch recalled by the manufacturer or regulator — quarantined then destroyed or returned. Posts stock OUT.'],
            ['code' => 'DISPOSED', 'name' => 'Destroyed / disposed', 'requires_approval' => true,
                'description' => 'Formal destruction per disposal policy — required path for controlled-drug disposal. Posts stock OUT.'],

            // Loss.
            ['code' => 'THEFT', 'name' => 'Theft / pilferage', 'requires_approval' => true,
                'description' => 'Confirmed or suspected theft — unexplained disappearance of stock. Posts stock OUT.'],
            ['code' => 'LOST', 'name' => 'Lost / misplaced', 'requires_approval' => true,
                'description' => 'Stock cannot be located and is not attributable to a known cause. Posts stock OUT.'],

            // Internal consumption — routine operational issues.
            ['code' => 'WARD-ISSUE', 'name' => 'Issue to ward / department', 'requires_approval' => false,
                'description' => 'Stock moved to a ward, theatre or department as shelf stock (not a patient dispense). Posts stock OUT.'],
            ['code' => 'CLINIC-USE', 'name' => 'Clinic / procedure-room use', 'requires_approval' => false,
                'description' => 'Internal clinical consumption — e.g. dressing trolley, resus kit, staff treatment. Posts stock OUT.'],
            ['code' => 'TRANSFER-OUT', 'name' => 'Transfer to another store / branch', 'requires_approval' => false,
                'description' => 'Stock sent to another store or branch (pending B10.7 two-step transfers). Posts stock OUT.'],

            // Returns to supplier — documented outbound, credit note.
            ['code' => 'RTS-EXPIRED', 'name' => 'Returned to supplier — expired', 'requires_approval' => false,
                'description' => 'Expired stock sent back to the supplier for credit. Posts stock OUT.'],
            ['code' => 'RTS-FAULTY', 'name' => 'Returned to supplier — faulty / rejected', 'requires_approval' => false,
                'description' => 'Faulty, damaged-on-arrival or incorrectly supplied goods sent back. Posts stock OUT.'],
            ['code' => 'RTS-EXCESS', 'name' => 'Returned to supplier — excess stock', 'requires_approval' => false,
                'description' => 'Over-supplied or surplus stock returned under supplier agreement. Posts stock OUT.'],

            // Inbound gains — creating stock is equally auditable.
            ['code' => 'UNRECORDED-RCPT', 'name' => 'Unrecorded receipt', 'requires_approval' => true,
                'description' => 'Goods physically arrived but no receipt was posted — correction creates stock. Posts stock IN.'],
            ['code' => 'DONATION-IN', 'name' => 'Donated stock received', 'requires_approval' => true,
                'description' => 'Stock received as a donation — source documented in the movement note. Posts stock IN.'],
            ['code' => 'BONUS-GOODS', 'name' => 'Supplier bonus / FOC goods', 'requires_approval' => false,
                'description' => 'Free-of-charge goods received with a purchase order. Posts stock IN.'],
            ['code' => 'TRANSFER-IN', 'name' => 'Transfer from another store / branch', 'requires_approval' => false,
                'description' => 'Stock received from another store or branch. Posts stock IN.'],
            ['code' => 'FOUND-STOCK', 'name' => 'Found stock', 'requires_approval' => true,
                'description' => 'Stock discovered that was never recorded — e.g. emergency cupboard, misplaced carton. Posts stock IN.'],

            // Corrections — the catch-all, and the classic cover for
            // fraud. Always approved.
            ['code' => 'DATA-ENTRY', 'name' => 'Data-entry error correction', 'requires_approval' => true,
                'description' => 'Fixing a wrong quantity, batch or drug posted earlier — direction set per movement.'],
            ['code' => 'BATCH-CORR', 'name' => 'Batch / expiry correction', 'requires_approval' => true,
                'description' => 'Stock moved between batches after a wrong batch_no or expiry was recorded on receipt.'],
        ];

        $order = 1;
        foreach ($adjustment as $row) {
            StockAdjustmentReason::firstOrCreate(
                ['company_id' => $company->id, 'code' => $row['code']],
                [
                    'name' => $row['name'],
                    'description' => $row['description'],
                    'requires_approval' => $row['requires_approval'],
                    'display_order' => $order++,
                    'active' => true,
                ]
            );
        }

        // ── A8.23 — patient return reasons ───────────────────────
        // `restock` = the ONLY path back to the shelf (B8.5). The
        // principle: stock may re-shelf ONLY when identity, seal and
        // custody are all verifiable — anything opened, out of a
        // verified cold chain, or not dispensed here writes off.
        $returns = [
            // ── Re-shelfable — sealed, in-date, unbroken custody ──
            ['code' => 'SEALED', 'name' => 'Unused — sealed & in date', 'restock' => true,
                'description' => 'Unopened original pack, seal intact, comfortably in date — re-shelves into the pick batch.'],
            ['code' => 'WRONG-DRUG', 'name' => 'Wrong drug dispensed (sealed)', 'restock' => true,
                'description' => 'Dispensing error — wrong drug issued, caught at the window or by the patient. Unopened, re-shelves.'],
            ['code' => 'WRONG-DOSE', 'name' => 'Wrong strength / dose dispensed (sealed)', 'restock' => true,
                'description' => 'Dispensing error — right drug, wrong strength or form. Unopened, re-shelves.'],
            ['code' => 'DOSE-CHANGE', 'name' => 'Prescriber changed regimen (sealed)', 'restock' => true,
                'description' => 'Dose or drug changed after issue — returned pack sealed and in date, re-shelves.'],
            ['code' => 'THERAPY-STOP', 'name' => 'Therapy discontinued (sealed)', 'restock' => true,
                'description' => 'Prescriber stopped the medication — sealed remainder returned, re-shelves.'],
            ['code' => 'DUPLICATE', 'name' => 'Duplicate supply — patient had stock', 'restock' => true,
                'description' => 'Patient already held the same drug at home — sealed pack re-shelves.'],
            ['code' => 'DECLINED-WINDOW', 'name' => 'Declined at the window', 'restock' => true,
                'description' => 'Patient refused at handover — never left the counter, custody unbroken. Re-shelves.'],
            ['code' => 'SPONSOR-DENIED', 'name' => 'Sponsor / insurer declined (sealed)', 'restock' => true,
                'description' => 'Payer rejected the charge after issue — sealed pack returned, re-shelves.'],
            ['code' => 'DECEASED-SEALED', 'name' => 'Patient deceased (sealed)', 'restock' => true,
                'description' => 'Unused sealed stock returned by family — in date, re-shelves.'],
            ['code' => 'ADMISSION-SEALED', 'name' => 'Patient admitted — home meds held (sealed)', 'restock' => true,
                'description' => 'Sealed outpatient meds handed back on admission for pharmacy custody, re-shelves.'],

            // ── Write-off — integrity unverifiable or unsafe ─────
            ['code' => 'OPENED', 'name' => 'Opened / part-used pack', 'restock' => false,
                'description' => 'Seal broken or pack partially used — count and integrity unverifiable, writes off.'],
            ['code' => 'COLD-CHAIN-RTN', 'name' => 'Cold-chain item returned', 'restock' => false,
                'description' => 'Storage conditions since leaving the store cannot be verified — writes off regardless of seal.'],
            ['code' => 'ADR', 'name' => 'Adverse drug reaction', 'restock' => false,
                'description' => 'Therapy stopped for an ADR — remaining stock writes off; the ADR itself reports clinically.'],
            ['code' => 'DAMAGED-RTN', 'name' => 'Damaged on return', 'restock' => false,
                'description' => 'Pack returned crushed, wet, chewed or otherwise damaged — writes off.'],
            ['code' => 'CONTAMINATED-RTN', 'name' => 'Soiled / contaminated on return', 'restock' => false,
                'description' => 'Dropped in water, exposed to chemicals or visibly soiled — writes off.'],
            ['code' => 'LABEL-DAMAGED', 'name' => 'Label defaced / unreadable', 'restock' => false,
                'description' => 'Identity or batch cannot be verified from the label — writes off.'],
            ['code' => 'EXPIRED-RTN', 'name' => 'Expired on return', 'restock' => false,
                'description' => 'Patient returned stock that has since expired — writes off.'],
            ['code' => 'RECALLED-RTN', 'name' => 'Recalled product returned', 'restock' => false,
                'description' => 'Batch under manufacturer recall — writes off and follows the recall/disposal path, never the shelf.'],
            ['code' => 'TAMPERED', 'name' => 'Suspected tampering / counterfeit', 'restock' => false,
                'description' => 'Seal or pack shows tamper evidence, or authenticity is in doubt — quarantine then write off.'],
            ['code' => 'FOREIGN-STOCK', 'name' => 'Not dispensed by this pharmacy', 'restock' => false,
                'description' => 'Stock from an unknown or external source — never re-shelves here.'],
        ];

        $order = 1;
        foreach ($returns as $row) {
            StockReturnReason::firstOrCreate(
                ['company_id' => $company->id, 'code' => $row['code']],
                [
                    'name' => $row['name'],
                    'description' => $row['description'],
                    'restock' => $row['restock'],
                    'display_order' => $order++,
                    'active' => true,
                ]
            );
        }
    }
}
