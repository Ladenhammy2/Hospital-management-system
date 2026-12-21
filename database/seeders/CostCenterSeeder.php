<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\CostCenter;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** A2.7 — cost centers: the GL rollup buckets departments post to
 *  (department.cost_center_id links a dept to a leaf; the five group
 *  parents are reporting rollups only). gl_code is a starter 5xxx
 *  direct-cost series — remap to the facility's chart of accounts.
 *  Idempotent (firstOrCreate on company+code). */
class CostCenterSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);

        TenantContext::set($company->id, null);

        $tree = [
            'cc-clinical' => [
                'name' => 'Clinical Services',
                'children' => [
                    ['code' => 'cc-opd', 'name' => 'Outpatient Clinics', 'gl' => '5100'],
                    ['code' => 'cc-em', 'name' => 'Emergency & Casualty Services', 'gl' => '5110'],
                    ['code' => 'cc-ward', 'name' => 'Inpatient Wards (Medical/Surgical)', 'gl' => '5120'],
                    ['code' => 'cc-theatre', 'name' => 'Operating Theatres & Surgical Services', 'gl' => '5130'],
                    ['code' => 'cc-anaes', 'name' => 'Anaesthesia Services', 'gl' => '5135'],
                    ['code' => 'cc-icu', 'name' => 'ICU / HDU / CCU — Critical Care', 'gl' => '5140'],
                    ['code' => 'cc-nicu', 'name' => 'Neonatal Unit (NICU/SCBU)', 'gl' => '5145'],
                    ['code' => 'cc-maternity', 'name' => 'Maternity / Labour & Delivery', 'gl' => '5150'],
                    ['code' => 'cc-mch', 'name' => 'Mother & Child Health (RCH)', 'gl' => '5155'],
                    ['code' => 'cc-ctc', 'name' => 'HIV / CTC Programme', 'gl' => '5160'],
                    ['code' => 'cc-tb', 'name' => 'TB & Chest Programme', 'gl' => '5165'],
                    ['code' => 'cc-int-med', 'name' => 'Internal Medicine Clinics', 'gl' => '5170'],
                    ['code' => 'cc-cardio', 'name' => 'Cardiology', 'gl' => '5175'],
                    ['code' => 'cc-nephro', 'name' => 'Nephrology & Dialysis', 'gl' => '5180'],
                    ['code' => 'cc-onco', 'name' => 'Oncology & Chemotherapy', 'gl' => '5185'],
                    ['code' => 'cc-ortho', 'name' => 'Orthopaedics & Trauma', 'gl' => '5190'],
                    ['code' => 'cc-ent', 'name' => 'ENT Services', 'gl' => '5195'],
                    ['code' => 'cc-oph', 'name' => 'Eye Unit / Ophthalmology', 'gl' => '5200'],
                    ['code' => 'cc-dent', 'name' => 'Dental Services', 'gl' => '5205'],
                    ['code' => 'cc-derm', 'name' => 'Dermatology', 'gl' => '5210'],
                    ['code' => 'cc-psych', 'name' => 'Mental Health & Psychiatry', 'gl' => '5215'],
                    ['code' => 'cc-uro', 'name' => 'Urology', 'gl' => '5220'],
                    ['code' => 'cc-surg-spec', 'name' => 'Surgical Specialties (Neurosurg/CT/Plastics/Vasc)', 'gl' => '5225'],
                    ['code' => 'cc-physio', 'name' => 'Physiotherapy & Rehabilitation', 'gl' => '5230'],
                    ['code' => 'cc-palliative', 'name' => 'Palliative & Hospice Care', 'gl' => '5235'],
                    ['code' => 'cc-infectious', 'name' => 'Infectious Diseases / Isolation', 'gl' => '5240'],
                    ['code' => 'cc-occ-health', 'name' => 'Occupational Health & Staff Clinic', 'gl' => '5245'],
                    ['code' => 'cc-community', 'name' => 'Community Health & Home Care', 'gl' => '5250'],
                ],
            ],
            'cc-diagnostic' => [
                'name' => 'Diagnostic Services',
                'children' => [
                    ['code' => 'cc-lab', 'name' => 'Laboratory Services', 'gl' => '5300'],
                    ['code' => 'cc-rad', 'name' => 'Radiology & Medical Imaging', 'gl' => '5310'],
                    ['code' => 'cc-blood', 'name' => 'Blood Bank & Transfusion', 'gl' => '5320'],
                    ['code' => 'cc-endoscopy', 'name' => 'Endoscopy & Special Procedures', 'gl' => '5330'],
                    ['code' => 'cc-cardiac-diag', 'name' => 'Cardiac & Neuro Diagnostics (ECG/Echo/EEG)', 'gl' => '5340'],
                ],
            ],
            'cc-pharmacy' => [
                'name' => 'Pharmacy & Supplies',
                'children' => [
                    ['code' => 'cc-pharm-opd', 'name' => 'Pharmacy — OPD Dispensing', 'gl' => '5400'],
                    ['code' => 'cc-pharm-ipd', 'name' => 'Pharmacy — IPD / Ward Stock', 'gl' => '5410'],
                    ['code' => 'cc-med-stores', 'name' => 'Medical Stores / Central Supplies', 'gl' => '5420'],
                    ['code' => 'cc-optical', 'name' => 'Optical Dispensing / Spectacle Shop', 'gl' => '5430'],
                ],
            ],
            'cc-support' => [
                'name' => 'Support Services',
                'children' => [
                    ['code' => 'cc-cssd', 'name' => 'Central Sterile Supply (CSSD)', 'gl' => '5500'],
                    ['code' => 'cc-biomed', 'name' => 'Biomedical Engineering', 'gl' => '5510'],
                    ['code' => 'cc-med-rec', 'name' => 'Medical Records / Health Information', 'gl' => '5520'],
                    ['code' => 'cc-mortuary', 'name' => 'Mortuary Services', 'gl' => '5530'],
                    ['code' => 'cc-ipc', 'name' => 'Infection Prevention & Control', 'gl' => '5540'],
                    ['code' => 'cc-workshop', 'name' => 'Prosthetics / Dental Lab / Workshops', 'gl' => '5550'],
                    ['code' => 'cc-housekeeping', 'name' => 'Housekeeping & Environmental Services', 'gl' => '5560'],
                    ['code' => 'cc-laundry', 'name' => 'Laundry & Linen', 'gl' => '5570'],
                    ['code' => 'cc-kitchen', 'name' => 'Kitchen & Catering', 'gl' => '5580'],
                    ['code' => 'cc-estates', 'name' => 'Estates, Utilities & Maintenance', 'gl' => '5590'],
                    ['code' => 'cc-security', 'name' => 'Security Services', 'gl' => '5600'],
                    ['code' => 'cc-transport', 'name' => 'Ambulance & Transport', 'gl' => '5610'],
                    ['code' => 'cc-social', 'name' => 'Social Work & Patient Welfare', 'gl' => '5620'],
                    ['code' => 'cc-chaplain', 'name' => 'Chaplaincy / Spiritual Care', 'gl' => '5630'],
                ],
            ],
            'cc-admin' => [
                'name' => 'Administration & Overheads',
                'children' => [
                    ['code' => 'cc-admin-exec', 'name' => 'Executive Administration', 'gl' => '5700'],
                    ['code' => 'cc-hr', 'name' => 'Human Resources', 'gl' => '5710'],
                    ['code' => 'cc-training', 'name' => 'Training & CME / Library', 'gl' => '5720'],
                    ['code' => 'cc-finance', 'name' => 'Finance & Accounts', 'gl' => '5730'],
                    ['code' => 'cc-billing', 'name' => 'Billing & Revenue Cycle', 'gl' => '5740'],
                    ['code' => 'cc-insurance', 'name' => 'Insurance & Claims', 'gl' => '5750'],
                    ['code' => 'cc-ict', 'name' => 'ICT / Information Technology', 'gl' => '5760'],
                    ['code' => 'cc-procurement', 'name' => 'Procurement & Contracts', 'gl' => '5770'],
                    ['code' => 'cc-front', 'name' => 'Front Office / Reception & Admissions', 'gl' => '5780'],
                    ['code' => 'cc-audit', 'name' => 'Internal Audit & Compliance', 'gl' => '5790'],
                    ['code' => 'cc-quality', 'name' => 'Quality & Patient Safety', 'gl' => '5800'],
                    ['code' => 'cc-legal', 'name' => 'Legal Services', 'gl' => '5810'],
                    ['code' => 'cc-planning', 'name' => 'Planning & M&E', 'gl' => '5820'],
                    ['code' => 'cc-research', 'name' => 'Research & Ethics', 'gl' => '5830'],
                    ['code' => 'cc-pr', 'name' => 'Marketing & Public Relations', 'gl' => '5840'],
                    ['code' => 'cc-ancillary', 'name' => 'Ancillary Revenue (canteen sales, misc. income)', 'gl' => '5850'],
                ],
            ],
        ];

        $parentOrder = 1;
        foreach ($tree as $parentCode => $group) {
            $parent = CostCenter::firstOrCreate(
                ['company_id' => $company->id, 'code' => $parentCode],
                ['name' => $group['name'], 'display_order' => $parentOrder++]
            );

            foreach ($group['children'] as $subOrder => $c) {
                CostCenter::firstOrCreate(
                    ['company_id' => $company->id, 'code' => $c['code']],
                    [
                        'name' => $c['name'],
                        'gl_code' => $c['gl'],
                        'parent_id' => $parent->id,
                        'display_order' => $subOrder + 1,
                    ]
                );
            }
        }
    }
}
