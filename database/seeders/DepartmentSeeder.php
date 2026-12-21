<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Department;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** A2.1 — the hospital's department master: clinical service lines,
 *  diagnostic units, support services and administration. Wards are a
 *  separate master (A2.3); clinics/sub-departments hang under these
 *  (A2.2). Idempotent (firstOrCreate on company+code) — a reseed only
 *  adds missing rows. */
class DepartmentSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);

        TenantContext::set($company->id, null);

        $departments = [
            // Clinical service lines.
            ['code' => 'em', 'name' => 'Emergency / Accident & Emergency', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'opd', 'name' => 'General Outpatient (OPD)', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'int-med', 'name' => 'Internal Medicine', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'gen-surg', 'name' => 'General Surgery', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'paed', 'name' => 'Paediatrics & Child Health', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'obgyn', 'name' => 'Obstetrics & Gynaecology', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'ortho', 'name' => 'Orthopaedics & Trauma', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'cardio', 'name' => 'Cardiology', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'neuro', 'name' => 'Neurology', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'nephro', 'name' => 'Nephrology / Renal Unit', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'resp', 'name' => 'Respiratory / Pulmonology', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'gastro', 'name' => 'Gastroenterology', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'endo', 'name' => 'Endocrinology & Diabetes', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'rheum', 'name' => 'Rheumatology', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'uro', 'name' => 'Urology', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'ent', 'name' => 'ENT / Otorhinolaryngology', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'oph', 'name' => 'Ophthalmology / Eye Unit', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'dent', 'name' => 'Dental / Oral Health', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'derm', 'name' => 'Dermatology', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'psych', 'name' => 'Psychiatry / Mental Health', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'onco', 'name' => 'Oncology & Chemotherapy Day Unit', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'infectious', 'name' => 'Infectious Diseases / Isolation Unit', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'burns', 'name' => 'Burns Unit', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'anaes', 'name' => 'Anaesthesia & Perioperative Medicine', 'type' => 'clinical', 'opd' => false, 'ipd' => true],
            ['code' => 'theatre', 'name' => 'Operating Theatres / Surgical Services', 'type' => 'clinical', 'opd' => false, 'ipd' => true],
            ['code' => 'day-surg', 'name' => 'Day Surgery Unit', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'icu', 'name' => 'Intensive Care Unit (ICU/HDU)', 'type' => 'clinical', 'opd' => false, 'ipd' => true],
            ['code' => 'ccu', 'name' => 'Coronary Care Unit (CCU)', 'type' => 'clinical', 'opd' => false, 'ipd' => true],
            ['code' => 'nicu', 'name' => 'Neonatal Unit (NICU/SCBU)', 'type' => 'clinical', 'opd' => false, 'ipd' => true],
            ['code' => 'maternity', 'name' => 'Maternity / Labour & Delivery', 'type' => 'clinical', 'opd' => false, 'ipd' => true],
            ['code' => 'mch', 'name' => 'Mother & Child Health Clinic (MCH)', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'ctc', 'name' => 'Care & Treatment Centre (HIV/CTC)', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'tb-chest', 'name' => 'TB & Chest Clinic', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'dialysis', 'name' => 'Dialysis Unit', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'physio', 'name' => 'Physiotherapy & Rehabilitation', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'palliative', 'name' => 'Palliative & Hospice Care', 'type' => 'clinical', 'opd' => true, 'ipd' => true],
            ['code' => 'wound-care', 'name' => 'Wound Care / Dressing Unit', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'occ-health', 'name' => 'Staff & Occupational Health Clinic', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'community', 'name' => 'Community Health & Outreach', 'type' => 'clinical', 'opd' => true, 'ipd' => false],
            ['code' => 'home-care', 'name' => 'Home-Based Care', 'type' => 'clinical', 'opd' => true, 'ipd' => false],

            // Diagnostic units.
            ['code' => 'lab', 'name' => 'Laboratory Services / Pathology', 'type' => 'diagnostic', 'opd' => true, 'ipd' => true],
            ['code' => 'rad', 'name' => 'Radiology & Medical Imaging', 'type' => 'diagnostic', 'opd' => true, 'ipd' => true],
            ['code' => 'blood-bank', 'name' => 'Blood Bank & Transfusion Services', 'type' => 'diagnostic', 'opd' => true, 'ipd' => true],
            ['code' => 'endoscopy', 'name' => 'Endoscopy Suite', 'type' => 'diagnostic', 'opd' => true, 'ipd' => true],
            ['code' => 'cardiac-diag', 'name' => 'Cardiac Diagnostics (ECG/Echo)', 'type' => 'diagnostic', 'opd' => true, 'ipd' => true],
            ['code' => 'neurophys', 'name' => 'Neurophysiology (EEG/EMG)', 'type' => 'diagnostic', 'opd' => true, 'ipd' => false],

            // Support services.
            ['code' => 'pharm', 'name' => 'Pharmacy Services', 'type' => 'support', 'opd' => true, 'ipd' => true],
            ['code' => 'cssd', 'name' => 'Central Sterile Supply (CSSD)', 'type' => 'support', 'opd' => false, 'ipd' => true],
            ['code' => 'biomed', 'name' => 'Biomedical Engineering', 'type' => 'support', 'opd' => true, 'ipd' => true],
            ['code' => 'med-physics', 'name' => 'Medical Physics', 'type' => 'support', 'opd' => false, 'ipd' => false],
            ['code' => 'med-stores', 'name' => 'Medical Stores / Supplies', 'type' => 'support', 'opd' => false, 'ipd' => false],
            ['code' => 'med-rec', 'name' => 'Medical Records / Health Information', 'type' => 'support', 'opd' => true, 'ipd' => true],
            ['code' => 'mortuary', 'name' => 'Mortuary', 'type' => 'support', 'opd' => false, 'ipd' => false],
            ['code' => 'ipc', 'name' => 'Infection Prevention & Control', 'type' => 'support', 'opd' => true, 'ipd' => true],
            ['code' => 'prosthetics', 'name' => 'Prosthetics & Orthotics Workshop', 'type' => 'support', 'opd' => true, 'ipd' => false],
            ['code' => 'optical', 'name' => 'Optical Services / Refraction Unit', 'type' => 'support', 'opd' => true, 'ipd' => false],
            ['code' => 'dental-lab', 'name' => 'Dental Laboratory', 'type' => 'support', 'opd' => false, 'ipd' => false],
            ['code' => 'environmental', 'name' => 'Environmental Health & Waste Management', 'type' => 'support', 'opd' => false, 'ipd' => false],
            ['code' => 'case-mgmt', 'name' => 'Case Management & Utilization Review', 'type' => 'support', 'opd' => false, 'ipd' => false],
            ['code' => 'laundry', 'name' => 'Laundry & Linen Services', 'type' => 'support', 'opd' => false, 'ipd' => true],
            ['code' => 'kitchen', 'name' => 'Kitchen & Catering', 'type' => 'support', 'opd' => false, 'ipd' => true],
            ['code' => 'housekeeping', 'name' => 'Housekeeping / Environmental Services', 'type' => 'support', 'opd' => false, 'ipd' => true],
            ['code' => 'estates', 'name' => 'Estates & Maintenance', 'type' => 'support', 'opd' => false, 'ipd' => true],
            ['code' => 'security', 'name' => 'Security Services', 'type' => 'support', 'opd' => true, 'ipd' => true],
            ['code' => 'transport', 'name' => 'Ambulance & Transport', 'type' => 'support', 'opd' => true, 'ipd' => true],
            ['code' => 'social-work', 'name' => 'Medical Social Work & Welfare', 'type' => 'support', 'opd' => true, 'ipd' => true],
            ['code' => 'chaplaincy', 'name' => 'Chaplaincy / Spiritual Care', 'type' => 'support', 'opd' => false, 'ipd' => true],

            // Administration.
            ['code' => 'admin', 'name' => 'Executive Administration / Hospital Management', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'hr', 'name' => 'Human Resources', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'finance', 'name' => 'Finance & Accounts', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'billing', 'name' => 'Billing & Revenue Cycle', 'type' => 'administrative', 'opd' => true, 'ipd' => true],
            ['code' => 'insurance', 'name' => 'Insurance & Claims Desk', 'type' => 'administrative', 'opd' => true, 'ipd' => false],
            ['code' => 'admissions', 'name' => 'Admissions & Discharge Office', 'type' => 'administrative', 'opd' => true, 'ipd' => false],
            ['code' => 'referrals', 'name' => 'Referral Coordination Office', 'type' => 'administrative', 'opd' => true, 'ipd' => false],
            ['code' => 'ict', 'name' => 'ICT / Information Technology', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'procurement', 'name' => 'Procurement & Contracts', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'front-office', 'name' => 'Front Office / Reception & Customer Care', 'type' => 'administrative', 'opd' => true, 'ipd' => false],
            ['code' => 'audit', 'name' => 'Internal Audit & Compliance', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'quality', 'name' => 'Quality Improvement & Patient Safety', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'legal', 'name' => 'Legal Services', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'planning', 'name' => 'Planning & Performance Monitoring', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'research', 'name' => 'Research & Ethics Office', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'training', 'name' => 'Training & Continuing Medical Education', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'library', 'name' => 'Medical Library & Archives', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
            ['code' => 'pr', 'name' => 'Marketing & Public Relations', 'type' => 'administrative', 'opd' => false, 'ipd' => false],
        ];

        foreach ($departments as $i => $d) {
            Department::firstOrCreate(
                ['company_id' => $company->id, 'code' => $d['code']],
                [
                    'name' => $d['name'],
                    'department_type' => $d['type'],
                    'serves_opd' => $d['opd'],
                    'serves_ipd' => $d['ipd'],
                    'display_order' => $i + 1,
                ]
            );
        }
    }
}
