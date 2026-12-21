<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Designation;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** A3.2 — designations (job titles). `is_clinical` marks the
 *  provider-eligible grades — only those staff may hold a doctor
 *  profile or sit on a schedule. Company-scoped, idempotent
 *  (firstOrCreate on company+code). */
class DesignationSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);

        TenantContext::set($company->id, null);

        $groups = [
            'medical' => [
                ['code' => 'des-intern-doc', 'name' => 'Intern Doctor / House Officer', 'seniority' => 'entry', 'is_clinical' => true],
                ['code' => 'des-registrar', 'name' => 'Registrar / Resident Doctor', 'seniority' => 'junior', 'is_clinical' => true],
                ['code' => 'des-aco', 'name' => 'Assistant Clinical Officer', 'seniority' => 'junior', 'is_clinical' => true],
                ['code' => 'des-co', 'name' => 'Clinical Officer', 'seniority' => 'mid', 'is_clinical' => true],
                ['code' => 'des-amo', 'name' => 'Assistant Medical Officer (AMO)', 'seniority' => 'mid', 'is_clinical' => true],
                ['code' => 'des-anaes-officer', 'name' => 'Anaesthetic Officer', 'seniority' => 'mid', 'is_clinical' => true],
                ['code' => 'des-mo', 'name' => 'Medical Officer', 'seniority' => 'mid', 'is_clinical' => true],
                ['code' => 'des-smo', 'name' => 'Senior Medical Officer', 'seniority' => 'senior', 'is_clinical' => true],
                ['code' => 'des-dental-officer', 'name' => 'Dental Officer', 'seniority' => 'mid', 'is_clinical' => true],
                ['code' => 'des-dental-surgeon', 'name' => 'Dental Surgeon', 'seniority' => 'senior', 'is_clinical' => true],
                ['code' => 'des-specialist', 'name' => 'Specialist (Physician / Surgeon / O&G / Paediatrician)', 'seniority' => 'senior', 'is_clinical' => true],
                ['code' => 'des-radiologist', 'name' => 'Radiologist', 'seniority' => 'consultant', 'is_clinical' => true],
                ['code' => 'des-pathologist', 'name' => 'Pathologist', 'seniority' => 'consultant', 'is_clinical' => true],
                ['code' => 'des-consultant', 'name' => 'Consultant', 'seniority' => 'consultant', 'is_clinical' => true],
                ['code' => 'des-sr-consultant', 'name' => 'Senior Consultant', 'seniority' => 'consultant', 'is_clinical' => true],
                ['code' => 'des-chief-med', 'name' => 'Chief Medical Officer / Medical Director', 'seniority' => 'lead', 'is_clinical' => true],
            ],
            'nursing' => [
                ['code' => 'des-nurse-intern', 'name' => 'Nursing Intern', 'seniority' => 'entry'],
                ['code' => 'des-en', 'name' => 'Enrolled Nurse', 'seniority' => 'entry'],
                ['code' => 'des-nurse-assist', 'name' => 'Nurse Assistant', 'seniority' => 'entry'],
                ['code' => 'des-rn', 'name' => 'Registered Nurse', 'seniority' => 'junior'],
                ['code' => 'des-nmw', 'name' => 'Nurse Midwife', 'seniority' => 'mid'],
                ['code' => 'des-no', 'name' => 'Nursing Officer', 'seniority' => 'mid'],
                ['code' => 'des-phn', 'name' => 'Public Health Nurse', 'seniority' => 'mid'],
                ['code' => 'des-theatre-nurse', 'name' => 'Theatre Nurse', 'seniority' => 'mid'],
                ['code' => 'des-icu-nurse', 'name' => 'ICU / Critical Care Nurse', 'seniority' => 'mid'],
                ['code' => 'des-charge-nurse', 'name' => 'Charge Nurse / Ward In-charge', 'seniority' => 'senior'],
                ['code' => 'des-sno', 'name' => 'Senior Nursing Officer', 'seniority' => 'senior'],
                ['code' => 'des-matron', 'name' => 'Matron', 'seniority' => 'lead'],
            ],
            'allied_health' => [
                ['code' => 'des-pharm-assist', 'name' => 'Pharmaceutical Assistant', 'seniority' => 'entry'],
                ['code' => 'des-pharm-tech', 'name' => 'Pharmaceutical Technician', 'seniority' => 'junior'],
                ['code' => 'des-pharmacist', 'name' => 'Pharmacist', 'seniority' => 'mid'],
                ['code' => 'des-sr-pharmacist', 'name' => 'Senior Pharmacist', 'seniority' => 'senior'],
                ['code' => 'des-lab-assist', 'name' => 'Laboratory Assistant', 'seniority' => 'entry'],
                ['code' => 'des-phlebotomist', 'name' => 'Phlebotomist', 'seniority' => 'entry'],
                ['code' => 'des-lab-tech', 'name' => 'Medical Laboratory Technologist', 'seniority' => 'junior'],
                ['code' => 'des-lab-scientist', 'name' => 'Medical Laboratory Scientist', 'seniority' => 'mid'],
                ['code' => 'des-radiographer', 'name' => 'Radiographer', 'seniority' => 'junior'],
                ['code' => 'des-sonographer', 'name' => 'Sonographer', 'seniority' => 'mid'],
                ['code' => 'des-cssd-tech', 'name' => 'CSSD / Sterile Services Technician', 'seniority' => 'junior'],
                ['code' => 'des-physio', 'name' => 'Physiotherapist', 'seniority' => 'mid'],
                ['code' => 'des-ot', 'name' => 'Occupational Therapist', 'seniority' => 'mid'],
                ['code' => 'des-slt', 'name' => 'Speech & Language Therapist', 'seniority' => 'mid'],
                ['code' => 'des-ortho-tech', 'name' => 'Orthopaedic / Prosthetics Technician', 'seniority' => 'junior'],
                ['code' => 'des-nutritionist', 'name' => 'Nutritionist / Dietitian', 'seniority' => 'mid'],
                ['code' => 'des-optometrist', 'name' => 'Optometrist', 'seniority' => 'mid'],
                ['code' => 'des-dental-tech', 'name' => 'Dental Technician', 'seniority' => 'junior'],
                ['code' => 'des-dental-therapist', 'name' => 'Dental Therapist', 'seniority' => 'junior'],
                ['code' => 'des-psychologist', 'name' => 'Clinical Psychologist', 'seniority' => 'mid'],
                ['code' => 'des-counsellor', 'name' => 'Counsellor', 'seniority' => 'junior'],
                ['code' => 'des-social-worker', 'name' => 'Medical Social Worker', 'seniority' => 'junior'],
                ['code' => 'des-cho', 'name' => 'Community Health Officer / Worker', 'seniority' => 'entry'],
                ['code' => 'des-env-health', 'name' => 'Environmental Health Officer', 'seniority' => 'mid'],
                ['code' => 'des-hrec-tech', 'name' => 'Health Records Technician', 'seniority' => 'entry'],
                ['code' => 'des-hrec-officer', 'name' => 'Health Records Officer', 'seniority' => 'junior'],
                ['code' => 'des-biomed-tech', 'name' => 'Biomedical Technician', 'seniority' => 'junior'],
                ['code' => 'des-biomed-eng', 'name' => 'Biomedical Engineer', 'seniority' => 'mid'],
                ['code' => 'des-morgue-att', 'name' => 'Mortuary Attendant', 'seniority' => 'entry'],
            ],
            'administrative' => [
                ['code' => 'des-ceo', 'name' => 'Chief Executive / Hospital Director', 'seniority' => 'lead'],
                ['code' => 'des-admin', 'name' => 'Hospital Administrator', 'seniority' => 'lead'],
                ['code' => 'des-sec', 'name' => 'Secretary / Administrative Assistant', 'seniority' => 'junior'],
                ['code' => 'des-hr-officer', 'name' => 'Human Resources Officer', 'seniority' => 'mid'],
                ['code' => 'des-hr-manager', 'name' => 'Human Resources Manager', 'seniority' => 'senior'],
                ['code' => 'des-accounts-assist', 'name' => 'Accounts Assistant', 'seniority' => 'entry'],
                ['code' => 'des-accountant', 'name' => 'Accountant', 'seniority' => 'mid'],
                ['code' => 'des-sr-accountant', 'name' => 'Senior Accountant', 'seniority' => 'senior'],
                ['code' => 'des-cashier', 'name' => 'Cashier', 'seniority' => 'entry'],
                ['code' => 'des-billing-officer', 'name' => 'Billing / Revenue Officer', 'seniority' => 'junior'],
                ['code' => 'des-claims-officer', 'name' => 'Insurance & Claims Officer', 'seniority' => 'junior'],
                ['code' => 'des-procurement', 'name' => 'Procurement Officer', 'seniority' => 'mid'],
                ['code' => 'des-stores-officer', 'name' => 'Stores & Supplies Officer', 'seniority' => 'junior'],
                ['code' => 'des-receptionist', 'name' => 'Receptionist / Front Desk', 'seniority' => 'entry'],
                ['code' => 'des-customer-care', 'name' => 'Customer Care Officer', 'seniority' => 'junior'],
                ['code' => 'des-it-officer', 'name' => 'ICT Officer', 'seniority' => 'mid'],
                ['code' => 'des-it-manager', 'name' => 'ICT Manager', 'seniority' => 'senior'],
                ['code' => 'des-auditor', 'name' => 'Internal Auditor', 'seniority' => 'mid'],
                ['code' => 'des-quality-officer', 'name' => 'Quality Assurance Officer', 'seniority' => 'mid'],
                ['code' => 'des-planning-officer', 'name' => 'Planning & M&E Officer', 'seniority' => 'mid'],
                ['code' => 'des-legal', 'name' => 'Legal Officer', 'seniority' => 'mid'],
                ['code' => 'des-pr-officer', 'name' => 'Public Relations / Marketing Officer', 'seniority' => 'junior'],
            ],
            'support' => [
                ['code' => 'des-cleaner', 'name' => 'Cleaner / Housekeeper', 'seniority' => 'entry'],
                ['code' => 'des-housekeep-sup', 'name' => 'Housekeeping Supervisor', 'seniority' => 'mid'],
                ['code' => 'des-porter', 'name' => 'Porter', 'seniority' => 'entry'],
                ['code' => 'des-laundry', 'name' => 'Laundry Attendant', 'seniority' => 'entry'],
                ['code' => 'des-cook', 'name' => 'Cook / Catering Attendant', 'seniority' => 'entry'],
                ['code' => 'des-catering-sup', 'name' => 'Catering Supervisor', 'seniority' => 'mid'],
                ['code' => 'des-driver', 'name' => 'Driver / Ambulance Driver', 'seniority' => 'entry'],
                ['code' => 'des-security', 'name' => 'Security Guard', 'seniority' => 'entry'],
                ['code' => 'des-security-sup', 'name' => 'Security Supervisor', 'seniority' => 'mid'],
                ['code' => 'des-gardener', 'name' => 'Gardener / Groundskeeper', 'seniority' => 'entry'],
                ['code' => 'des-waste', 'name' => 'Waste Management Attendant', 'seniority' => 'entry'],
                ['code' => 'des-plumber', 'name' => 'Plumber', 'seniority' => 'entry'],
                ['code' => 'des-electrician', 'name' => 'Electrician', 'seniority' => 'junior'],
                ['code' => 'des-maint-tech', 'name' => 'Maintenance Technician', 'seniority' => 'junior'],
                ['code' => 'des-maint-sup', 'name' => 'Maintenance Supervisor', 'seniority' => 'mid'],
            ],
        ];

        $order = 1;
        foreach ($groups as $category => $rows) {
            foreach ($rows as $row) {
                Designation::firstOrCreate(
                    ['company_id' => $company->id, 'code' => $row['code']],
                    [
                        'name' => $row['name'],
                        'category' => $category,
                        'seniority' => $row['seniority'],
                        'is_clinical' => $row['is_clinical'] ?? false,
                        'display_order' => $order++,
                    ]
                );
            }
        }
    }
}
