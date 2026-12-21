<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\ProfessionalCouncil;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** A3.10 — professional councils / registration bodies doctor
 *  profiles cite for their registration number. Home regulators
 *  first (Tanzania), then regional African bodies, then the major
 *  international councils foreign-trained staff may hold. Idempotent
 *  (firstOrCreate on company+code) — a reseed only adds missing rows. */
class ProfessionalCouncilSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);

        TenantContext::set($company->id, null);

        $councils = [
            // Tanzania — home regulators.
            ['code' => 'mct', 'name' => 'Medical Council of Tanganyika (MCT)', 'profession' => 'medical'],
            ['code' => 'tnmc', 'name' => 'Tanzania Nursing and Midwifery Council', 'profession' => 'nursing'],
            ['code' => 'pc-tz', 'name' => 'Pharmacy Council of Tanzania', 'profession' => 'pharmacy'],
            ['code' => 'mlpb', 'name' => 'Medical Laboratory Practitioners Board', 'profession' => 'allied_health'],
            ['code' => 'ehprc', 'name' => 'Environmental Health Practitioners Registration Council', 'profession' => 'allied_health'],
            ['code' => 'tahpc', 'name' => 'Traditional & Alternative Health Practice Council', 'profession' => 'other'],

            // East & Southern Africa.
            ['code' => 'kmpdc', 'name' => 'Kenya Medical Practitioners and Dentists Council', 'profession' => 'medical'],
            ['code' => 'nck', 'name' => 'Nursing Council of Kenya', 'profession' => 'nursing'],
            ['code' => 'ppb', 'name' => 'Pharmacy and Poisons Board (Kenya)', 'profession' => 'pharmacy'],
            ['code' => 'kmlttb', 'name' => 'Kenya Medical Laboratory Technicians & Technologists Board', 'profession' => 'allied_health'],
            ['code' => 'umdpc', 'name' => 'Uganda Medical and Dental Practitioners Council', 'profession' => 'medical'],
            ['code' => 'unmc', 'name' => 'Uganda Nurses and Midwives Council', 'profession' => 'nursing'],
            ['code' => 'ahpc-ug', 'name' => 'Allied Health Professionals Council (Uganda)', 'profession' => 'allied_health'],
            ['code' => 'rmdc', 'name' => 'Rwanda Medical and Dental Council', 'profession' => 'medical'],
            ['code' => 'ncnm', 'name' => 'National Council of Nurses and Midwives (Rwanda)', 'profession' => 'nursing'],
            ['code' => 'hpcsa', 'name' => 'Health Professions Council of South Africa', 'profession' => 'medical'],
            ['code' => 'sanc', 'name' => 'South African Nursing Council', 'profession' => 'nursing'],
            ['code' => 'sapc', 'name' => 'South African Pharmacy Council', 'profession' => 'pharmacy'],
            ['code' => 'ahpcsa', 'name' => 'Allied Health Professions Council of South Africa', 'profession' => 'allied_health'],
            ['code' => 'sadtc', 'name' => 'South African Dental Technicians Council', 'profession' => 'dental'],
            ['code' => 'hpcz', 'name' => 'Health Professions Council of Zambia', 'profession' => 'medical'],
            ['code' => 'gnc-zm', 'name' => 'General Nursing Council of Zambia', 'profession' => 'nursing'],
            ['code' => 'zamra', 'name' => 'Zambia Medicines Regulatory Authority', 'profession' => 'pharmacy'],
            ['code' => 'mcm', 'name' => 'Medical Council of Malawi', 'profession' => 'medical'],
            ['code' => 'nmcm', 'name' => 'Nurses and Midwives Council of Malawi', 'profession' => 'nursing'],
            ['code' => 'pmra', 'name' => 'Pharmacy and Medicines Regulatory Authority (Malawi)', 'profession' => 'pharmacy'],
            ['code' => 'bhpc', 'name' => 'Botswana Health Professions Council', 'profession' => 'medical'],
            ['code' => 'hpcna', 'name' => 'Health Professions Councils of Namibia', 'profession' => 'medical'],
            ['code' => 'mdpcz', 'name' => 'Medical and Dental Practitioners Council of Zimbabwe', 'profession' => 'medical'],
            ['code' => 'hpa-zw', 'name' => 'Health Professions Authority (Zimbabwe)', 'profession' => 'other'],

            // West & North Africa.
            ['code' => 'mdcn', 'name' => 'Medical and Dental Council of Nigeria', 'profession' => 'medical'],
            ['code' => 'nmcn', 'name' => 'Nursing and Midwifery Council of Nigeria', 'profession' => 'nursing'],
            ['code' => 'pcn', 'name' => 'Pharmacy Council of Nigeria', 'profession' => 'pharmacy'],
            ['code' => 'mlscn', 'name' => 'Medical Laboratory Science Council of Nigeria', 'profession' => 'allied_health'],
            ['code' => 'rrbn', 'name' => 'Radiographers Registration Board of Nigeria', 'profession' => 'allied_health'],
            ['code' => 'odorbn', 'name' => 'Optometrists & Dispensing Opticians Registration Board (Nigeria)', 'profession' => 'allied_health'],
            ['code' => 'chprbn', 'name' => 'Community Health Practitioners Registration Board (Nigeria)', 'profession' => 'allied_health'],
            ['code' => 'ehorecon', 'name' => 'Environmental Health Officers Registration Council (Nigeria)', 'profession' => 'allied_health'],
            ['code' => 'mdc-gh', 'name' => 'Medical and Dental Council (Ghana)', 'profession' => 'medical'],
            ['code' => 'nmc-gh', 'name' => 'Nursing and Midwifery Council (Ghana)', 'profession' => 'nursing'],
            ['code' => 'pc-gh', 'name' => 'Pharmacy Council (Ghana)', 'profession' => 'pharmacy'],
            ['code' => 'ahpc-gh', 'name' => 'Allied Health Professions Council (Ghana)', 'profession' => 'allied_health'],
            ['code' => 'ems', 'name' => 'Egyptian Medical Syndicate', 'profession' => 'medical'],

            // UK & Ireland.
            ['code' => 'gmc', 'name' => 'General Medical Council (UK)', 'profession' => 'medical'],
            ['code' => 'nmc-uk', 'name' => 'Nursing and Midwifery Council (UK)', 'profession' => 'nursing'],
            ['code' => 'gphc', 'name' => 'General Pharmaceutical Council (UK)', 'profession' => 'pharmacy'],
            ['code' => 'gdc', 'name' => 'General Dental Council (UK)', 'profession' => 'dental'],
            ['code' => 'goc', 'name' => 'General Optical Council (UK)', 'profession' => 'allied_health'],
            ['code' => 'hcpc', 'name' => 'Health and Care Professions Council (UK)', 'profession' => 'allied_health'],
            ['code' => 'gosc', 'name' => 'General Osteopathic Council (UK)', 'profession' => 'other'],
            ['code' => 'gcc', 'name' => 'General Chiropractic Council (UK)', 'profession' => 'other'],
            ['code' => 'imc-ie', 'name' => 'Medical Council of Ireland', 'profession' => 'medical'],
            ['code' => 'nmbi', 'name' => 'Nursing and Midwifery Board of Ireland', 'profession' => 'nursing'],
            ['code' => 'psi', 'name' => 'Pharmaceutical Society of Ireland', 'profession' => 'pharmacy'],
            ['code' => 'dci-ie', 'name' => 'Dental Council of Ireland', 'profession' => 'dental'],
            ['code' => 'coru', 'name' => 'CORU - Health & Social Care Regulator (Ireland)', 'profession' => 'allied_health'],

            // North America.
            ['code' => 'fsmb', 'name' => 'Federation of State Medical Boards (USA)', 'profession' => 'medical'],
            ['code' => 'ecfm', 'name' => 'Educational Commission for Foreign Medical Graduates (USA)', 'profession' => 'medical'],
            ['code' => 'ncsbn', 'name' => 'National Council of State Boards of Nursing (USA)', 'profession' => 'nursing'],
            ['code' => 'nabp', 'name' => 'National Association of Boards of Pharmacy (USA)', 'profession' => 'pharmacy'],
            ['code' => 'ada', 'name' => 'American Dental Association', 'profession' => 'dental'],
            ['code' => 'mcc', 'name' => 'Medical Council of Canada', 'profession' => 'medical'],
            ['code' => 'cno', 'name' => 'College of Nurses of Ontario (Canada)', 'profession' => 'nursing'],
            ['code' => 'cpso', 'name' => 'College of Physicians & Surgeons of Ontario (Canada)', 'profession' => 'medical'],

            // Australia & New Zealand.
            ['code' => 'ahpra', 'name' => 'Australian Health Practitioner Regulation Agency', 'profession' => 'other'],
            ['code' => 'mba', 'name' => 'Medical Board of Australia', 'profession' => 'medical'],
            ['code' => 'nmba', 'name' => 'Nursing and Midwifery Board of Australia', 'profession' => 'nursing'],
            ['code' => 'pb-aus', 'name' => 'Pharmacy Board of Australia', 'profession' => 'pharmacy'],
            ['code' => 'dba', 'name' => 'Dental Board of Australia', 'profession' => 'dental'],
            ['code' => 'mcnz', 'name' => 'Medical Council of New Zealand', 'profession' => 'medical'],
            ['code' => 'ncnz', 'name' => 'Nursing Council of New Zealand', 'profession' => 'nursing'],
            ['code' => 'pcnz', 'name' => 'Pharmacy Council of New Zealand', 'profession' => 'pharmacy'],

            // Middle East & Asia.
            ['code' => 'scfhs', 'name' => 'Saudi Commission for Health Specialties', 'profession' => 'medical'],
            ['code' => 'dha', 'name' => 'Dubai Health Authority', 'profession' => 'medical'],
            ['code' => 'doh-ad', 'name' => 'Department of Health — Abu Dhabi', 'profession' => 'medical'],
            ['code' => 'qchp', 'name' => 'Qatar Council for Healthcare Practitioners', 'profession' => 'medical'],
            ['code' => 'nmc-in', 'name' => 'National Medical Commission (India)', 'profession' => 'medical'],
            ['code' => 'inc', 'name' => 'Indian Nursing Council', 'profession' => 'nursing'],
            ['code' => 'pci', 'name' => 'Pharmacy Council of India', 'profession' => 'pharmacy'],
            ['code' => 'dci', 'name' => 'Dental Council of India', 'profession' => 'dental'],
            ['code' => 'ncahp', 'name' => 'National Commission for Allied & Healthcare Professions (India)', 'profession' => 'allied_health'],
            ['code' => 'pmdc', 'name' => 'Pakistan Medical & Dental Council', 'profession' => 'medical'],
            ['code' => 'pnc', 'name' => 'Pakistan Nursing Council', 'profession' => 'nursing'],
            ['code' => 'pcp', 'name' => 'Pharmacy Council of Pakistan', 'profession' => 'pharmacy'],
            ['code' => 'bmdc', 'name' => 'Bangladesh Medical & Dental Council', 'profession' => 'medical'],
            ['code' => 'slmc', 'name' => 'Sri Lanka Medical Council', 'profession' => 'medical'],
            ['code' => 'smc-sg', 'name' => 'Singapore Medical Council', 'profession' => 'medical'],
            ['code' => 'snb', 'name' => 'Singapore Nursing Board', 'profession' => 'nursing'],
            ['code' => 'spc', 'name' => 'Singapore Pharmacy Council', 'profession' => 'pharmacy'],
            ['code' => 'mmc-my', 'name' => 'Malaysian Medical Council', 'profession' => 'medical'],
            ['code' => 'nbm', 'name' => 'Nursing Board Malaysia', 'profession' => 'nursing'],
            ['code' => 'pbm', 'name' => 'Pharmacy Board Malaysia', 'profession' => 'pharmacy'],
            ['code' => 'prc-ph', 'name' => 'Professional Regulation Commission (Philippines)', 'profession' => 'other'],
            ['code' => 'mchk', 'name' => 'Medical Council of Hong Kong', 'profession' => 'medical'],

            // Europe (non-UK).
            ['code' => 'cnom', 'name' => 'Ordre National des Médecins (France)', 'profession' => 'medical'],
            ['code' => 'bak', 'name' => 'Bundesärztekammer — German Medical Association', 'profession' => 'medical'],
            ['code' => 'cgcom', 'name' => 'Consejo General de Colegios de Médicos (Spain)', 'profession' => 'medical'],
            ['code' => 'fnomceo', 'name' => 'FNOMCeO — Italian Medical Council', 'profession' => 'medical'],
            ['code' => 'big', 'name' => 'BIG Register (Netherlands)', 'profession' => 'other'],
            ['code' => 'ompt', 'name' => 'Ordem dos Médicos (Portugal)', 'profession' => 'medical'],
            ['code' => 'oe', 'name' => 'Ordem dos Enfermeiros — Portuguese Nursing Order', 'profession' => 'nursing'],
        ];

        foreach ($councils as $i => $c) {
            ProfessionalCouncil::firstOrCreate(
                ['company_id' => $company->id, 'code' => $c['code']],
                $c + ['display_order' => $i + 1]
            );
        }
    }
}
