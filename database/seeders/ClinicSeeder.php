<?php

namespace Database\Seeders;

use App\Models\Clinic;
use App\Models\Company;
use App\Models\Department;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** A2.2 — clinics / sub-departments: the bookable units appointments
 *  resolve to, hanging under the A2.1 departments. is_bookable=false
 *  marks service lanes that group work but never take bookings (ED
 *  bays, the plaster room). Idempotent (firstOrCreate on
 *  company+code); a clinic whose parent department wasn't seeded is
 *  skipped rather than failing the run. */
class ClinicSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);

        TenantContext::set($company->id, null);

        $deptIds = Department::pluck('id', 'code');

        $tree = [
            // ED lanes — service points, never appointment targets.
            'em' => [
                ['code' => 'em-triage', 'name' => 'Triage / Resuscitation', 'bookable' => false],
                ['code' => 'em-obs', 'name' => 'Observation & Short-Stay Unit', 'bookable' => false],
                ['code' => 'em-minor', 'name' => 'Minor Injuries Unit', 'bookable' => false],
            ],
            'opd' => [
                ['code' => 'opd-general', 'name' => 'General Medical Clinic'],
                ['code' => 'opd-review', 'name' => 'Review / Follow-up Clinic'],
                ['code' => 'opd-executive', 'name' => 'Private / Executive Clinic'],
            ],
            'int-med' => [
                ['code' => 'im-ncd', 'name' => 'NCD (Non-Communicable Diseases) Clinic'],
                ['code' => 'im-htn', 'name' => 'Hypertension Clinic'],
                ['code' => 'im-sickle', 'name' => 'Sickle Cell Disease Clinic'],
                ['code' => 'im-elderly', 'name' => 'Elderly Care / Geriatric Clinic'],
            ],
            'gen-surg' => [
                ['code' => 'gs-sopd', 'name' => 'Surgical Outpatient Clinic (SOPD)'],
                ['code' => 'gs-preop', 'name' => 'Pre-operative Assessment Clinic'],
                ['code' => 'gs-breast', 'name' => 'Breast Clinic'],
                ['code' => 'gs-colorectal', 'name' => 'Colorectal / Anorectal Clinic'],
                ['code' => 'gs-hernia', 'name' => 'Hernia & Abdominal Wall Clinic'],
            ],
            'paed' => [
                ['code' => 'paed-opd', 'name' => 'Paediatric Outpatient Clinic'],
                ['code' => 'paed-cardio', 'name' => 'Paediatric Cardiology Clinic'],
                ['code' => 'paed-onco', 'name' => 'Paediatric Oncology & Haematology Clinic'],
                ['code' => 'paed-asthma', 'name' => 'Paediatric Asthma & Allergy Clinic'],
                ['code' => 'paed-dev', 'name' => 'Child Development & Behaviour Clinic'],
                ['code' => 'paed-neo-fu', 'name' => 'Neonatal Follow-up Clinic'],
                ['code' => 'paed-adolescent', 'name' => 'Adolescent Clinic'],
            ],
            'obgyn' => [
                ['code' => 'gynae', 'name' => 'Gynaecology Clinic'],
                ['code' => 'colposcopy', 'name' => 'Colposcopy & Cervical Screening Clinic'],
                ['code' => 'fertility', 'name' => 'Infertility / Fertility Clinic'],
                ['code' => 'menopause', 'name' => 'Menopause Clinic'],
                ['code' => 'urogynae', 'name' => 'Urogynaecology Clinic'],
            ],
            // The RCH programme — maternal + child clinics.
            'mch' => [
                ['code' => 'mch-anc', 'name' => 'Antenatal Clinic (ANC)'],
                ['code' => 'mch-pnc', 'name' => 'Postnatal Clinic (PNC)'],
                ['code' => 'mch-hrp', 'name' => 'High-Risk Pregnancy Clinic'],
                ['code' => 'mch-fp', 'name' => 'Family Planning Clinic'],
                ['code' => 'mch-u5', 'name' => 'Under-Five / Well-Baby Clinic'],
                ['code' => 'mch-epi', 'name' => 'Immunization Clinic (EPI)'],
                ['code' => 'mch-nutrition', 'name' => 'Growth Monitoring & Nutrition Clinic'],
                ['code' => 'mch-pmtct', 'name' => 'PMTCT Clinic'],
            ],
            'ctc' => [
                ['code' => 'ctc-clinic', 'name' => 'CTC — HIV Care & Treatment Clinic'],
                ['code' => 'ctc-vct', 'name' => 'VCT — HIV Testing & Counselling'],
                ['code' => 'ctc-prep', 'name' => 'PrEP Clinic'],
                ['code' => 'ctc-dsd', 'name' => 'Differentiated Service Delivery (stable clients)'],
            ],
            'tb-chest' => [
                ['code' => 'tb-dots', 'name' => 'TB / DOTS Clinic'],
                ['code' => 'tb-drtb', 'name' => 'DR-TB Clinic'],
            ],
            'ortho' => [
                ['code' => 'ortho-clinic', 'name' => 'Orthopaedic Clinic'],
                ['code' => 'ortho-fracture', 'name' => 'Fracture / Trauma Clinic'],
                ['code' => 'ortho-spine', 'name' => 'Spine Clinic'],
                ['code' => 'ortho-sports', 'name' => 'Sports Injury Clinic'],
                ['code' => 'ortho-plaster', 'name' => 'Plaster Room', 'bookable' => false],
            ],
            'cardio' => [
                ['code' => 'cardio-clinic', 'name' => 'Cardiac Clinic'],
                ['code' => 'cardio-hf', 'name' => 'Heart Failure Clinic'],
                ['code' => 'cardio-device', 'name' => 'Pacemaker / Device Clinic'],
            ],
            'neuro' => [
                ['code' => 'neuro-clinic', 'name' => 'Neurology Clinic'],
                ['code' => 'neuro-epilepsy', 'name' => 'Epilepsy Clinic'],
                ['code' => 'neuro-stroke', 'name' => 'Stroke Clinic'],
                ['code' => 'neuro-headache', 'name' => 'Headache & Pain Clinic'],
                ['code' => 'neuro-movement', 'name' => "Movement Disorders (Parkinson's) Clinic"],
            ],
            'nephro' => [
                ['code' => 'nephro-clinic', 'name' => 'Renal / CKD Clinic'],
                ['code' => 'nephro-transplant', 'name' => 'Transplant & Pre-dialysis Clinic'],
            ],
            'resp' => [
                ['code' => 'resp-asthma', 'name' => 'Asthma Clinic'],
                ['code' => 'resp-copd', 'name' => 'COPD Clinic'],
                ['code' => 'resp-sleep', 'name' => 'Sleep Apnoea Clinic'],
            ],
            'gastro' => [
                ['code' => 'gastro-clinic', 'name' => 'GI & Liver Clinic'],
                ['code' => 'gastro-hepatitis', 'name' => 'Viral Hepatitis Clinic'],
                ['code' => 'gastro-ibd', 'name' => 'IBD Clinic'],
            ],
            'endo' => [
                ['code' => 'endo-diabetes', 'name' => 'Diabetes Clinic'],
                ['code' => 'endo-thyroid', 'name' => 'Thyroid Clinic'],
                ['code' => 'endo-obesity', 'name' => 'Obesity & Metabolic Clinic'],
            ],
            'rheum' => [
                ['code' => 'rheum-clinic', 'name' => 'Rheumatology Clinic'],
                ['code' => 'rheum-ctd', 'name' => 'Connective Tissue Disease Clinic'],
            ],
            'uro' => [
                ['code' => 'uro-clinic', 'name' => 'Urology Clinic'],
                ['code' => 'uro-mens', 'name' => "Men's Health / Andrology Clinic"],
                ['code' => 'uro-prostate', 'name' => 'Prostate Clinic'],
            ],
            'ent' => [
                ['code' => 'ent-clinic', 'name' => 'ENT Clinic'],
                ['code' => 'ent-audio', 'name' => 'Audiology & Hearing Clinic'],
                ['code' => 'ent-vertigo', 'name' => 'Vertigo & Balance Clinic'],
            ],
            'oph' => [
                ['code' => 'oph-clinic', 'name' => 'Eye Clinic'],
                ['code' => 'oph-refraction', 'name' => 'Refraction Clinic'],
                ['code' => 'oph-glaucoma', 'name' => 'Glaucoma Clinic'],
                ['code' => 'oph-cataract', 'name' => 'Cataract Assessment Clinic'],
                ['code' => 'oph-dr-screen', 'name' => 'Diabetic Eye Screening'],
            ],
            'dent' => [
                ['code' => 'dent-clinic', 'name' => 'Dental Clinic'],
                ['code' => 'dent-ortho', 'name' => 'Orthodontics Clinic'],
                ['code' => 'dent-oral-surg', 'name' => 'Oral Surgery / Extraction Clinic'],
                ['code' => 'dent-paed', 'name' => 'Paediatric Dentistry Clinic'],
            ],
            'derm' => [
                ['code' => 'derm-clinic', 'name' => 'Skin / Dermatology Clinic'],
                ['code' => 'derm-sti', 'name' => 'STI / Genitourinary Clinic'],
            ],
            'psych' => [
                ['code' => 'psych-clinic', 'name' => 'Mental Health / Psychiatric Clinic'],
                ['code' => 'psych-camhs', 'name' => 'Child & Adolescent Mental Health'],
                ['code' => 'psych-addiction', 'name' => 'Addiction & Substance Use Clinic'],
                ['code' => 'psych-counselling', 'name' => 'Counselling / Clinical Psychology'],
            ],
            'onco' => [
                ['code' => 'onco-clinic', 'name' => 'Oncology Review Clinic'],
                ['code' => 'onco-chemo', 'name' => 'Chemotherapy Day Care'],
            ],
            'infectious' => [
                ['code' => 'infect-fever', 'name' => 'Fever / Tropical Diseases Clinic'],
            ],
            'physio' => [
                ['code' => 'physio-clinic', 'name' => 'Physiotherapy Clinic'],
                ['code' => 'physio-ot', 'name' => 'Occupational Therapy Clinic'],
                ['code' => 'physio-speech', 'name' => 'Speech & Language Therapy'],
            ],
            'palliative' => [
                ['code' => 'palliative-clinic', 'name' => 'Palliative Care Clinic'],
                ['code' => 'palliative-pain', 'name' => 'Pain & Symptom Clinic'],
            ],
            'wound-care' => [
                ['code' => 'wound-clinic', 'name' => 'Wound / Dressing Clinic'],
                ['code' => 'wound-stoma', 'name' => 'Stoma Care Clinic'],
                ['code' => 'wound-diabetic-foot', 'name' => 'Diabetic Foot & Ulcer Clinic'],
            ],
            'dialysis' => [
                ['code' => 'dialysis-hd', 'name' => 'Haemodialysis Sessions'],
                ['code' => 'dialysis-assess', 'name' => 'Dialysis Assessment Clinic'],
            ],
            'burns' => [
                ['code' => 'burns-review', 'name' => 'Burns Review Clinic'],
            ],
            'occ-health' => [
                ['code' => 'occ-staff', 'name' => 'Staff Clinic'],
                ['code' => 'occ-screening', 'name' => 'Pre-employment & Executive Medicals'],
            ],
            'community' => [
                ['code' => 'community-clinic', 'name' => 'Community Health Clinic'],
                ['code' => 'community-outreach', 'name' => 'Outreach Programme'],
            ],
            'home-care' => [
                ['code' => 'home-care-visit', 'name' => 'Home-Based Care Visits'],
            ],
        ];

        foreach ($tree as $deptCode => $clinics) {
            $departmentId = $deptIds[$deptCode] ?? null;
            if (! $departmentId) {
                continue; // parent not seeded — skip its clinics.
            }

            foreach ($clinics as $subOrder => $clinic) {
                Clinic::firstOrCreate(
                    ['company_id' => $company->id, 'code' => $clinic['code']],
                    [
                        'name' => $clinic['name'],
                        'department_id' => $departmentId,
                        'is_bookable' => $clinic['bookable'] ?? true,
                        'display_order' => $subOrder + 1,
                    ]
                );
            }
        }
    }
}
