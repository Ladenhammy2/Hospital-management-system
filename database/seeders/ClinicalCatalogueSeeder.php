<?php

namespace Database\Seeders;

use App\Models\AdministrationRoute;
use App\Models\Allergen;
use App\Models\BodyRegion;
use App\Models\CollectionMethod;
use App\Models\Company;
use App\Models\DiagnosisCode;
use App\Models\DosageForm;
use App\Models\Drug;
use App\Models\DrugPrice;
use App\Models\Frequency;
use App\Models\Gender;
use App\Models\ImagingModality;
use App\Models\ImagingTest;
use App\Models\LabReferenceRange;
use App\Models\LabSection;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Models\CertificateTemplate;
use App\Models\Procedure;
use App\Models\ReactionSeverity;
use App\Models\ReferralReason;
use App\Models\RejectionReason;
use App\Models\SpecimenContainer;
use App\Models\SpecimenType;
use App\Models\UnitOfMeasure;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** Starter clinical catalogues for B5.5: the A5.8 severity scale and
 *  a common-A5.7 allergen set so the pickers work on first login.
 *  Idempotent (firstOrCreate on company+code) and company-scoped —
 *  every tenant gets its own catalogue to extend. */
class ClinicalCatalogueSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);

        // company_id is guarded on masters — the trait fills it
        // from TenantContext, which also scopes the lookups below.
        TenantContext::set($company->id, null);

        $severities = [
            ['code' => 'mild', 'name' => 'Mild', 'description' => 'Minor discomfort — no intervention needed', 'display_order' => 1],
            ['code' => 'moderate', 'name' => 'Moderate', 'description' => 'Needs treatment — antihistamines / observation', 'display_order' => 2],
            ['code' => 'severe', 'name' => 'Severe', 'description' => 'Organ involvement — urgent treatment', 'display_order' => 3],
            ['code' => 'life-threatening', 'name' => 'Life-threatening', 'description' => 'Anaphylaxis risk — avoid absolutely', 'display_order' => 4],
        ];

        foreach ($severities as $s) {
            ReactionSeverity::firstOrCreate(
                ['company_id' => $company->id, 'code' => $s['code']],
                $s
            );
        }

        $allergens = [
            // Drugs — the C-2 check's class.
            ['code' => 'penicillin', 'name' => 'Penicillin', 'category' => 'drug'],
            ['code' => 'amoxicillin', 'name' => 'Amoxicillin', 'category' => 'drug'],
            ['code' => 'sulfa', 'name' => 'Sulphonamides (sulfa drugs)', 'category' => 'drug'],
            ['code' => 'nsaid', 'name' => 'NSAIDs (aspirin, ibuprofen)', 'category' => 'drug'],
            ['code' => 'aspirin', 'name' => 'Aspirin', 'category' => 'drug'],
            ['code' => 'codeine', 'name' => 'Codeine', 'category' => 'drug'],
            ['code' => 'cephalosporin', 'name' => 'Cephalosporins', 'category' => 'drug'],
            ['code' => 'contrast', 'name' => 'Iodinated contrast', 'category' => 'drug'],
            // Foods.
            ['code' => 'peanut', 'name' => 'Peanuts', 'category' => 'food'],
            ['code' => 'shellfish', 'name' => 'Shellfish', 'category' => 'food'],
            ['code' => 'egg', 'name' => 'Eggs', 'category' => 'food'],
            ['code' => 'milk', 'name' => 'Milk (lactose)', 'category' => 'food'],
            // Contact / environment.
            ['code' => 'latex', 'name' => 'Latex', 'category' => 'contact'],
            ['code' => 'dust', 'name' => 'Dust mites', 'category' => 'environment'],
            ['code' => 'pollen', 'name' => 'Pollen', 'category' => 'environment'],
        ];

        foreach ($allergens as $i => $a) {
            Allergen::firstOrCreate(
                ['company_id' => $company->id, 'code' => $a['code']],
                $a + ['display_order' => $i + 1]
            );
        }

        // A5.5 — ICD-10 starter set for B5.4: common OPD diagnoses +
        // the notifiable diseases the C-7 surveillance flag fires on.
        $icd = [
            // Notifiable — statutory reporting diseases.
            ['code' => 'A00.9', 'name' => 'Cholera, unspecified', 'notifiable' => true],
            ['code' => 'A01.00', 'name' => 'Typhoid fever', 'notifiable' => true],
            ['code' => 'A16.9', 'name' => 'Respiratory tuberculosis, unspecified', 'notifiable' => true],
            ['code' => 'A33', 'name' => 'Tetanus neonatorum', 'notifiable' => true],
            ['code' => 'A35', 'name' => 'Other tetanus', 'notifiable' => true],
            ['code' => 'A37.9', 'name' => 'Whooping cough, unspecified', 'notifiable' => true],
            ['code' => 'A39.0', 'name' => 'Meningococcal meningitis', 'notifiable' => true],
            ['code' => 'A80.9', 'name' => 'Acute poliomyelitis, unspecified', 'notifiable' => true],
            ['code' => 'A82.9', 'name' => 'Rabies, unspecified', 'notifiable' => true],
            ['code' => 'A90', 'name' => 'Dengue fever [classical dengue]', 'notifiable' => true],
            ['code' => 'A95.9', 'name' => 'Yellow fever, unspecified', 'notifiable' => true],
            ['code' => 'A98.4', 'name' => 'Ebola virus disease', 'notifiable' => true],
            ['code' => 'B04', 'name' => 'Monkeypox [mpox]', 'notifiable' => true],
            ['code' => 'B05.9', 'name' => 'Measles without complication', 'notifiable' => true],
            ['code' => 'B15.9', 'name' => 'Hepatitis A without hepatic coma', 'notifiable' => true],
            ['code' => 'B16.9', 'name' => 'Acute hepatitis B without delta-agent', 'notifiable' => true],
            ['code' => 'B24', 'name' => 'Human immunodeficiency virus [HIV] disease', 'notifiable' => true],
            ['code' => 'B54', 'name' => 'Unspecified malaria', 'notifiable' => true],
            ['code' => 'U07.1', 'name' => 'COVID-19, virus identified', 'notifiable' => true],
            // Common OPD.
            ['code' => 'J06.9', 'name' => 'Acute upper respiratory infection, unspecified'],
            ['code' => 'J02.9', 'name' => 'Acute pharyngitis, unspecified'],
            ['code' => 'J03.9', 'name' => 'Acute tonsillitis, unspecified'],
            ['code' => 'J18.9', 'name' => 'Pneumonia, unspecified'],
            ['code' => 'J20.9', 'name' => 'Acute bronchitis, unspecified'],
            ['code' => 'J45.9', 'name' => 'Asthma, unspecified'],
            ['code' => 'A09', 'name' => 'Infectious gastroenteritis and colitis, unspecified'],
            ['code' => 'K29.7', 'name' => 'Gastritis, unspecified'],
            ['code' => 'K35.80', 'name' => 'Unspecified acute appendicitis'],
            ['code' => 'N30.00', 'name' => 'Acute cystitis without hematuria'],
            ['code' => 'N39.0', 'name' => 'Urinary tract infection, site not specified'],
            ['code' => 'H66.9', 'name' => 'Otitis media, unspecified'],
            ['code' => 'H10.9', 'name' => 'Unspecified conjunctivitis'],
            ['code' => 'L50.9', 'name' => 'Urticaria, unspecified'],
            ['code' => 'L03.9', 'name' => 'Cellulitis, unspecified'],
            ['code' => 'D50.9', 'name' => 'Iron deficiency anemia, unspecified'],
            ['code' => 'D64.9', 'name' => 'Anemia, unspecified'],
            ['code' => 'E86.0', 'name' => 'Dehydration'],
            ['code' => 'E11.9', 'name' => 'Type 2 diabetes mellitus without complications'],
            ['code' => 'I10', 'name' => 'Essential (primary) hypertension'],
            ['code' => 'M79.1', 'name' => 'Myalgia'],
            ['code' => 'R10.4', 'name' => 'Other and unspecified abdominal pain'],
            ['code' => 'R50.9', 'name' => 'Fever, unspecified'],
            ['code' => 'R51', 'name' => 'Headache'],
            ['code' => 'B34.9', 'name' => 'Viral infection, unspecified'],
            ['code' => 'O09.9', 'name' => 'Supervision of high-risk pregnancy, unspecified'],
            ['code' => 'T14.9', 'name' => 'Injury, unspecified'],
        ];

        foreach ($icd as $i => $c) {
            DiagnosisCode::firstOrCreate(
                ['company_id' => $company->id, 'code' => $c['code']],
                $c + ['display_order' => $i + 1]
            );
        }

        // B5.6 vocabularies — the structured dose's selects (C-3).
        $forms = [
            ['code' => 'tab', 'name' => 'Tablet'],
            ['code' => 'cap', 'name' => 'Capsule'],
            ['code' => 'syr', 'name' => 'Syrup / suspension'],
            ['code' => 'inj', 'name' => 'Injection'],
            ['code' => 'cream', 'name' => 'Cream / ointment'],
            ['code' => 'drop', 'name' => 'Drops'],
            ['code' => 'inh', 'name' => 'Inhaler'],
            ['code' => 'supp', 'name' => 'Suppository'],
            ['code' => 'sach', 'name' => 'Powder / sachet'],
            ['code' => 'inf', 'name' => 'IV infusion'],
        ];
        foreach ($forms as $i => $f) {
            DosageForm::firstOrCreate(
                ['company_id' => $company->id, 'code' => $f['code']],
                $f + ['display_order' => $i + 1]
            );
        }

        $routes = [
            ['code' => 'PO', 'name' => 'Oral'],
            ['code' => 'IM', 'name' => 'Intramuscular'],
            ['code' => 'IV', 'name' => 'Intravenous'],
            ['code' => 'SC', 'name' => 'Subcutaneous'],
            ['code' => 'TOP', 'name' => 'Topical'],
            ['code' => 'SL', 'name' => 'Sublingual'],
            ['code' => 'PR', 'name' => 'Rectal'],
            ['code' => 'INH', 'name' => 'Inhaled'],
            ['code' => 'OPH', 'name' => 'Ophthalmic'],
            ['code' => 'OTIC', 'name' => 'Otic'],
        ];
        foreach ($routes as $i => $r) {
            AdministrationRoute::firstOrCreate(
                ['company_id' => $company->id, 'code' => $r['code']],
                $r + ['display_order' => $i + 1]
            );
        }

        $freqs = [
            ['code' => 'OD', 'name' => 'Once daily', 'times_per_day' => 1],
            ['code' => 'BD', 'name' => 'Twice daily', 'times_per_day' => 2],
            ['code' => 'TDS', 'name' => 'Three times daily', 'times_per_day' => 3],
            ['code' => 'QID', 'name' => 'Four times daily', 'times_per_day' => 4],
            ['code' => 'Q4H', 'name' => 'Every 4 hours', 'times_per_day' => 6],
            ['code' => 'NOCTE', 'name' => 'At night', 'times_per_day' => 1],
            ['code' => 'STAT', 'name' => 'Immediately (single dose)', 'times_per_day' => 1],
            ['code' => 'PRN', 'name' => 'When required', 'times_per_day' => null],
            ['code' => 'WEEKLY', 'name' => 'Once weekly', 'times_per_day' => null],
        ];
        foreach ($freqs as $i => $f) {
            Frequency::firstOrCreate(
                ['company_id' => $company->id, 'code' => $f['code']],
                $f + ['display_order' => $i + 1]
            );
        }

        // A8.3 — the formulary starter set. `allergens` wires the C-2
        // drug_allergen links; `preg` = pregnancy_caution, `ctl` = C-8.
        $formIds = DosageForm::pluck('id', 'code');
        $allergenIds = Allergen::pluck('id', 'code');

        $drugs = [
            // Antibiotics — the allergy-linked class.
            ['code' => 'amox-500', 'name' => 'Amoxicillin 500mg capsule', 'form' => 'cap', 'strength' => '500mg',
                'allergens' => ['penicillin', 'amoxicillin']],
            ['code' => 'amox-250s', 'name' => 'Amoxicillin 250mg/5ml suspension', 'form' => 'syr', 'strength' => '250mg/5ml',
                'allergens' => ['penicillin', 'amoxicillin']],
            ['code' => 'coamox-625', 'name' => 'Co-amoxiclav 625mg tablet', 'form' => 'tab', 'strength' => '625mg',
                'allergens' => ['penicillin']],
            ['code' => 'fluclox-500', 'name' => 'Flucloxacillin 500mg capsule', 'form' => 'cap', 'strength' => '500mg',
                'allergens' => ['penicillin']],
            ['code' => 'penv-250', 'name' => 'Penicillin V 250mg tablet', 'form' => 'tab', 'strength' => '250mg',
                'allergens' => ['penicillin']],
            ['code' => 'ceftriax-1g', 'name' => 'Ceftriaxone 1g injection', 'form' => 'inj', 'strength' => '1g',
                'allergens' => ['cephalosporin']],
            ['code' => 'cotrim-480', 'name' => 'Cotrimoxazole 480mg tablet', 'form' => 'tab', 'strength' => '480mg',
                'allergens' => ['sulfa'], 'preg' => true],
            ['code' => 'doxy-100', 'name' => 'Doxycycline 100mg capsule', 'form' => 'cap', 'strength' => '100mg',
                'preg' => true],
            ['code' => 'erythro-500', 'name' => 'Erythromycin 500mg tablet', 'form' => 'tab', 'strength' => '500mg'],
            ['code' => 'cipro-500', 'name' => 'Ciprofloxacin 500mg tablet', 'form' => 'tab', 'strength' => '500mg',
                'preg' => true],
            ['code' => 'metro-400', 'name' => 'Metronidazole 400mg tablet', 'form' => 'tab', 'strength' => '400mg',
                'preg' => true],
            // Analgesics / antipyretics.
            ['code' => 'para-500', 'name' => 'Paracetamol 500mg tablet', 'form' => 'tab', 'strength' => '500mg'],
            ['code' => 'para-syr', 'name' => 'Paracetamol 120mg/5ml syrup', 'form' => 'syr', 'strength' => '120mg/5ml'],
            ['code' => 'para-iv', 'name' => 'Paracetamol 1g IV infusion', 'form' => 'inf', 'strength' => '1g/100ml'],
            ['code' => 'ibu-400', 'name' => 'Ibuprofen 400mg tablet', 'form' => 'tab', 'strength' => '400mg',
                'allergens' => ['nsaid'], 'preg' => true],
            ['code' => 'diclo-75', 'name' => 'Diclofenac 75mg/3ml injection', 'form' => 'inj', 'strength' => '75mg/3ml',
                'allergens' => ['nsaid'], 'preg' => true],
            ['code' => 'asp-75', 'name' => 'Aspirin 75mg tablet', 'form' => 'tab', 'strength' => '75mg',
                'allergens' => ['aspirin', 'nsaid']],
            // Controlled — C-8.
            ['code' => 'morph-10', 'name' => 'Morphine 10mg/1ml injection', 'form' => 'inj', 'strength' => '10mg/ml',
                'ctl' => true],
            ['code' => 'peth-50', 'name' => 'Pethidine 50mg/1ml injection', 'form' => 'inj', 'strength' => '50mg/ml',
                'ctl' => true],
            ['code' => 'diaz-5', 'name' => 'Diazepam 5mg tablet', 'form' => 'tab', 'strength' => '5mg',
                'ctl' => true, 'preg' => true],
            ['code' => 'tram-50', 'name' => 'Tramadol 50mg capsule', 'form' => 'cap', 'strength' => '50mg',
                'ctl' => true],
            ['code' => 'codeine-30', 'name' => 'Codeine phosphate 30mg tablet', 'form' => 'tab', 'strength' => '30mg',
                'allergens' => ['codeine'], 'ctl' => true],
            // Respiratory.
            ['code' => 'salb-inh', 'name' => 'Salbutamol 100mcg inhaler', 'form' => 'inh', 'strength' => '100mcg/puff'],
            ['code' => 'salb-neb', 'name' => 'Salbutamol 5mg nebule', 'form' => 'sach', 'strength' => '5mg/2.5ml'],
            ['code' => 'pred-5', 'name' => 'Prednisolone 5mg tablet', 'form' => 'tab', 'strength' => '5mg'],
            ['code' => 'hydro-200', 'name' => 'Hydrocortisone 100mg injection', 'form' => 'inj', 'strength' => '100mg'],
            // Antimalarials.
            ['code' => 'alu-2080', 'name' => 'Artemether/lumefantrine 20/120mg tablet', 'form' => 'tab', 'strength' => '20/120mg'],
            ['code' => 'quinine-600', 'name' => 'Quinine 600mg IV infusion', 'form' => 'inf', 'strength' => '600mg/2ml',
                'preg' => true],
            // Chronic / other.
            ['code' => 'amlo-5', 'name' => 'Amlodipine 5mg tablet', 'form' => 'tab', 'strength' => '5mg'],
            ['code' => 'metf-500', 'name' => 'Metformin 500mg tablet', 'form' => 'tab', 'strength' => '500mg'],
            ['code' => 'omep-20', 'name' => 'Omeprazole 20mg capsule', 'form' => 'cap', 'strength' => '20mg'],
            ['code' => 'ceti-10', 'name' => 'Cetirizine 10mg tablet', 'form' => 'tab', 'strength' => '10mg'],
            ['code' => 'chlorphen-4', 'name' => 'Chlorpheniramine 4mg tablet', 'form' => 'tab', 'strength' => '4mg'],
            ['code' => 'ors', 'name' => 'Oral rehydration salts sachet', 'form' => 'sach', 'strength' => '20.5g'],
            ['code' => 'ferrous-200', 'name' => 'Ferrous sulphate 200mg tablet', 'form' => 'tab', 'strength' => '200mg'],
            ['code' => 'folic-5', 'name' => 'Folic acid 5mg tablet', 'form' => 'tab', 'strength' => '5mg'],
            ['code' => 'insulin-mix', 'name' => 'Biphasic insulin 30/70 injection', 'form' => 'inj', 'strength' => '100IU/ml'],
        ];

        foreach ($drugs as $i => $d) {
            $drug = Drug::firstOrCreate(
                ['company_id' => $company->id, 'code' => $d['code']],
                [
                    'name' => $d['name'],
                    'dosage_form_id' => $formIds[$d['form']] ?? null,
                    'strength' => $d['strength'] ?? null,
                    // Starter reference cost (I-8) — a whole number ending
                    // in 0 or 5, 20–60, so the seeded catalogue exercises
                    // the PO/GRN cost paths; real receipts overwrite it
                    // via syncCostPrice.
                    'cost_price' => 5 * fake()->numberBetween(4, 12),
                    'controlled' => $d['ctl'] ?? false,
                    'pregnancy_caution' => $d['preg'] ?? false,
                    'display_order' => $i + 1,
                ]
            );

            $linkIds = collect($d['allergens'] ?? [])
                ->map(fn ($code) => $allergenIds[$code] ?? null)
                ->filter()->all();
            if ($linkIds) {
                $drug->allergens()->syncWithoutDetaching($linkIds);
            }

            // A8.24 starter price — cost × (1 + margin), the drug's own
            // margin falling back to the company default setting.
            // Seeded baseline rows are system-authored and land approved;
            // M-6 governs user-posted prices, not the seed.
            if ($drug->cost_price !== null
                && ! DrugPrice::where('drug_id', $drug->id)->whereNull('patient_category_id')->exists()) {
                $margin = $drug->margin_percent !== null
                    ? (float) $drug->margin_percent
                    : (float) \App\Models\Setting::get('finance.default_margin_percent', 50);

                DrugPrice::forceCreate([
                    'company_id' => $company->id,
                    'drug_id' => $drug->id,
                    'patient_category_id' => null,
                    'price' => round((float) $drug->cost_price * (1 + $margin / 100), 2),
                    'effective_from' => now()->toDateString(),
                    'status' => 'approved',
                    'approved_at' => now(),
                ]);
            }
        }

        // A6.x — the lab order vocabulary + starter test catalogue B5.7
        // orders against. Section routes the order; specimen drives
        // collection; price seeds the invoice line (F-3).
        $sections = [
            ['code' => 'haem', 'name' => 'Hematology'],
            ['code' => 'biochem', 'name' => 'Biochemistry'],
            ['code' => 'micro', 'name' => 'Microbiology'],
            ['code' => 'sero', 'name' => 'Serology / Immunology'],
            ['code' => 'para', 'name' => 'Parasitology'],
            ['code' => 'uro', 'name' => 'Urinalysis'],
        ];
        foreach ($sections as $i => $s) {
            LabSection::firstOrCreate(
                ['company_id' => $company->id, 'code' => $s['code']],
                $s + ['display_order' => $i + 1]
            );
        }

        $specimens = [
            ['code' => 'edta', 'name' => 'Whole blood (EDTA)'],
            ['code' => 'serum', 'name' => 'Serum'],
            ['code' => 'plasma', 'name' => 'Plasma'],
            ['code' => 'urine', 'name' => 'Urine'],
            ['code' => 'stool', 'name' => 'Stool'],
            ['code' => 'sputum', 'name' => 'Sputum'],
            ['code' => 'throat', 'name' => 'Throat swab'],
            ['code' => 'pus', 'name' => 'Pus / wound swab'],
            ['code' => 'csf', 'name' => 'CSF'],
            ['code' => 'blood-cx', 'name' => 'Blood culture'],
            ['code' => 'urethral', 'name' => 'Urethral / vaginal swab'],
        ];
        foreach ($specimens as $i => $s) {
            SpecimenType::firstOrCreate(
                ['company_id' => $company->id, 'code' => $s['code']],
                $s + ['display_order' => $i + 1]
            );
        }

        $sectionIds = LabSection::pluck('id', 'code');
        $specimenIds = SpecimenType::pluck('id', 'code');

        $tests = [
            // Hematology.
            ['code' => 'fbc', 'name' => 'Full Blood Count (FBC)', 'sec' => 'haem', 'sp' => 'edta', 'tat' => 2, 'price' => 15000],
            ['code' => 'esr', 'name' => 'ESR (Erythrocyte Sedimentation Rate)', 'sec' => 'haem', 'sp' => 'edta', 'tat' => 2, 'price' => 8000],
            ['code' => 'bgxm', 'name' => 'Blood Group & Crossmatch', 'sec' => 'haem', 'sp' => 'edta', 'tat' => 4, 'price' => 25000],
            ['code' => 'ptinr', 'name' => 'PT / INR', 'sec' => 'haem', 'sp' => 'plasma', 'tat' => 4, 'price' => 20000],
            // Biochemistry.
            ['code' => 'rbg', 'name' => 'Random Blood Glucose', 'sec' => 'biochem', 'sp' => 'plasma', 'tat' => 1, 'price' => 5000],
            ['code' => 'fbg', 'name' => 'Fasting Blood Glucose', 'sec' => 'biochem', 'sp' => 'plasma', 'tat' => 1, 'price' => 5000, 'fast' => true],
            ['code' => 'hba1c', 'name' => 'HbA1c (glycated haemoglobin)', 'sec' => 'biochem', 'sp' => 'edta', 'tat' => 6, 'price' => 30000],
            ['code' => 'lft', 'name' => 'Liver Function Tests (LFT)', 'sec' => 'biochem', 'sp' => 'serum', 'tat' => 6, 'price' => 35000],
            ['code' => 'rft', 'name' => 'Renal Function Tests (RFT)', 'sec' => 'biochem', 'sp' => 'serum', 'tat' => 6, 'price' => 35000],
            ['code' => 'lipid', 'name' => 'Lipid Profile', 'sec' => 'biochem', 'sp' => 'serum', 'tat' => 6, 'price' => 30000, 'fast' => true],
            ['code' => 'lytes', 'name' => 'Serum Electrolytes', 'sec' => 'biochem', 'sp' => 'serum', 'tat' => 4, 'price' => 25000],
            ['code' => 'crp', 'name' => 'CRP (C-Reactive Protein)', 'sec' => 'biochem', 'sp' => 'serum', 'tat' => 4, 'price' => 20000],
            // Parasitology.
            ['code' => 'mr-dt', 'name' => 'Malaria Rapid Test (mRDT)', 'sec' => 'para', 'sp' => 'edta', 'tat' => 1, 'price' => 5000],
            ['code' => 'bs-mp', 'name' => 'Blood Smear for Malaria Parasites', 'sec' => 'para', 'sp' => 'edta', 'tat' => 2, 'price' => 8000],
            ['code' => 'stool-m', 'name' => 'Stool Microscopy (ova & parasites)', 'sec' => 'para', 'sp' => 'stool', 'tat' => 4, 'price' => 8000],
            // Microbiology.
            ['code' => 'urine-cs', 'name' => 'Urine Culture & Sensitivity', 'sec' => 'micro', 'sp' => 'urine', 'tat' => 48, 'price' => 25000],
            ['code' => 'blood-cx', 'name' => 'Blood Culture & Sensitivity', 'sec' => 'micro', 'sp' => 'blood-cx', 'tat' => 72, 'price' => 35000],
            ['code' => 'pus-cs', 'name' => 'Pus / Wound Swab C&S', 'sec' => 'micro', 'sp' => 'pus', 'tat' => 48, 'price' => 25000],
            ['code' => 'throat-cs', 'name' => 'Throat Swab C&S', 'sec' => 'micro', 'sp' => 'throat', 'tat' => 48, 'price' => 20000],
            ['code' => 'sputum-afb', 'name' => 'Sputum AFB (TB smear)', 'sec' => 'micro', 'sp' => 'sputum', 'tat' => 24, 'price' => 10000],
            ['code' => 'genexpert', 'name' => 'GeneXpert MTB/RIF', 'sec' => 'micro', 'sp' => 'sputum', 'tat' => 4, 'price' => 45000],
            ['code' => 'gram', 'name' => 'Gram Stain', 'sec' => 'micro', 'sp' => 'pus', 'tat' => 4, 'price' => 8000],
            // Serology.
            ['code' => 'hiv-rdt', 'name' => 'HIV Rapid Test', 'sec' => 'sero', 'sp' => 'edta', 'tat' => 1, 'price' => 10000],
            ['code' => 'hbsag', 'name' => 'HBsAg (Hepatitis B surface antigen)', 'sec' => 'sero', 'sp' => 'serum', 'tat' => 4, 'price' => 15000],
            ['code' => 'hcv-ab', 'name' => 'HCV Antibody', 'sec' => 'sero', 'sp' => 'serum', 'tat' => 4, 'price' => 15000],
            ['code' => 'widal', 'name' => 'Widal Test (typhoid)', 'sec' => 'sero', 'sp' => 'serum', 'tat' => 4, 'price' => 10000],
            ['code' => 'rpr', 'name' => 'RPR / VDRL (syphilis)', 'sec' => 'sero', 'sp' => 'serum', 'tat' => 4, 'price' => 12000],
            ['code' => 'hpylori', 'name' => 'H. pylori Antigen', 'sec' => 'sero', 'sp' => 'stool', 'tat' => 4, 'price' => 12000],
            // Urinalysis.
            ['code' => 'urine-dip', 'name' => 'Urine Dipstick (urinalysis)', 'sec' => 'uro', 'sp' => 'urine', 'tat' => 1, 'price' => 5000],
            ['code' => 'urine-micro', 'name' => 'Urine Microscopy', 'sec' => 'uro', 'sp' => 'urine', 'tat' => 2, 'price' => 8000],
            ['code' => 'hcg-urine', 'name' => 'Urine Pregnancy Test (hCG)', 'sec' => 'uro', 'sp' => 'urine', 'tat' => 1, 'price' => 5000],
        ];

        foreach ($tests as $i => $t) {
            LabTest::firstOrCreate(
                ['company_id' => $company->id, 'code' => $t['code']],
                [
                    'name' => $t['name'],
                    'lab_section_id' => $sectionIds[$t['sec']] ?? null,
                    'specimen_type_id' => $specimenIds[$t['sp']] ?? null,
                    'turnaround_hours' => $t['tat'],
                    'fasting_required' => $t['fast'] ?? false,
                    'price' => $t['price'] ?? null,
                    'display_order' => $i + 1,
                ]
            );
        }

        // S-8's restricted class — reseed may only raise the flag,
        // never clear it: HIV / syphilis / GeneXpert serology are
        // catalogue-correct restricted results.
        LabTest::where('company_id', $company->id)
            ->whereIn('code', ['hiv-rdt', 'rpr', 'genexpert'])
            ->where('restricted', false)
            ->update(['restricted' => true]);

        // B6 phase 0 — the result-side foundation the lab pipeline
        // records against: units, tubes, draw methods, the rejection
        // vocabulary, then the analyte dictionary + C-4 flagging
        // ranges B6.5 resolves.
        $units = [
            ['code' => 'g-dl', 'name' => 'g/dL'],
            ['code' => 'g-l', 'name' => 'g/L'],
            ['code' => 'mmol-l', 'name' => 'mmol/L'],
            ['code' => 'umol-l', 'name' => 'µmol/L'],
            ['code' => 'iu-l', 'name' => 'IU/L'],
            ['code' => 'u-l', 'name' => 'U/L'],
            ['code' => 'pct', 'name' => '%'],
            ['code' => 'x10-9-l', 'name' => 'x10^9/L'],
            ['code' => 'x10-12-l', 'name' => 'x10^12/L'],
            ['code' => 'fl', 'name' => 'fL'],
            ['code' => 'pg', 'name' => 'pg'],
            ['code' => 'mm-hr', 'name' => 'mm/hr'],
            ['code' => 'mg-l', 'name' => 'mg/L'],
            ['code' => 'mg-dl', 'name' => 'mg/dL'],
            ['code' => 'ng-ml', 'name' => 'ng/mL'],
            ['code' => 'cells-hpf', 'name' => 'cells/HPF'],
        ];
        foreach ($units as $i => $u) {
            UnitOfMeasure::firstOrCreate(
                ['company_id' => $company->id, 'code' => $u['code']],
                $u + ['display_order' => $i + 1]
            );
        }

        $containers = [
            ['code' => 'edta-tube', 'name' => 'EDTA tube', 'colour' => 'Lavender / purple top'],
            ['code' => 'esr-tube', 'name' => 'ESR citrate tube', 'colour' => 'Black top'],
            ['code' => 'serum-gel', 'name' => 'Serum gel tube (SST)', 'colour' => 'Gold top'],
            ['code' => 'plain-tube', 'name' => 'Plain tube (no additive)', 'colour' => 'Red top'],
            ['code' => 'fluoride', 'name' => 'Fluoride-oxalate tube', 'colour' => 'Grey top'],
            ['code' => 'citrate', 'name' => 'Sodium citrate tube', 'colour' => 'Blue top'],
            ['code' => 'heparin', 'name' => 'Lithium heparin tube', 'colour' => 'Green top'],
            ['code' => 'urine-cont', 'name' => 'Sterile urine container', 'colour' => 'White / screw cap'],
            ['code' => 'stool-cont', 'name' => 'Stool container', 'colour' => 'White / screw cap'],
            ['code' => 'sputum-cont', 'name' => 'Sputum container', 'colour' => 'White / screw cap'],
            ['code' => 'bc-bottle', 'name' => 'Blood culture bottle', 'colour' => 'Aerobic / anaerobic pair'],
            ['code' => 'swab-amies', 'name' => 'Swab in transport medium', 'colour' => 'Amies charcoal'],
        ];
        foreach ($containers as $i => $c) {
            SpecimenContainer::firstOrCreate(
                ['company_id' => $company->id, 'code' => $c['code']],
                $c + ['display_order' => $i + 1]
            );
        }

        // Additive backfill — the tube the collection slip prints
        // (B6.2); only fills tests that never had one set.
        $containerIds = SpecimenContainer::pluck('id', 'code');
        $testIds = LabTest::pluck('id', 'code');
        $defaultTubes = [
            'fbc' => 'edta-tube', 'esr' => 'esr-tube', 'bgxm' => 'edta-tube', 'ptinr' => 'citrate',
            'rbg' => 'fluoride', 'fbg' => 'fluoride', 'hba1c' => 'edta-tube',
            'lft' => 'serum-gel', 'rft' => 'serum-gel', 'lipid' => 'serum-gel',
            'lytes' => 'serum-gel', 'crp' => 'serum-gel',
            'mr-dt' => 'edta-tube', 'bs-mp' => 'edta-tube', 'stool-m' => 'stool-cont',
            'urine-cs' => 'urine-cont', 'blood-cx' => 'bc-bottle',
            'pus-cs' => 'swab-amies', 'throat-cs' => 'swab-amies',
            'sputum-afb' => 'sputum-cont', 'genexpert' => 'sputum-cont', 'gram' => 'swab-amies',
            'hiv-rdt' => 'edta-tube', 'hbsag' => 'serum-gel', 'hcv-ab' => 'serum-gel',
            'widal' => 'serum-gel', 'rpr' => 'serum-gel', 'hpylori' => 'stool-cont',
            'urine-dip' => 'urine-cont', 'urine-micro' => 'urine-cont', 'hcg-urine' => 'urine-cont',
        ];
        foreach ($defaultTubes as $tCode => $cCode) {
            LabTest::where('company_id', $company->id)->where('code', $tCode)
                ->whereNull('default_container_id')
                ->update(['default_container_id' => $containerIds[$cCode] ?? null]);
        }

        $methods = [
            ['code' => 'veni', 'name' => 'Venipuncture'],
            ['code' => 'finger', 'name' => 'Finger-prick (capillary)'],
            ['code' => 'heel', 'name' => 'Heel-prick'],
            ['code' => 'msu', 'name' => 'Midstream clean-catch urine'],
            ['code' => 'cath-urine', 'name' => 'Catheter urine'],
            ['code' => 'rand-urine', 'name' => 'Random urine'],
            ['code' => 'stool-pass', 'name' => 'Passed stool'],
            ['code' => 'sputum-exp', 'name' => 'Expectorated sputum'],
            ['code' => 'throat', 'name' => 'Throat swab'],
            ['code' => 'wound', 'name' => 'Wound swab'],
            ['code' => 'bc-draw', 'name' => 'Blood culture draw (aseptic)'],
            ['code' => 'lp', 'name' => 'Lumbar puncture'],
        ];
        foreach ($methods as $i => $m) {
            CollectionMethod::firstOrCreate(
                ['company_id' => $company->id, 'code' => $m['code']],
                $m + ['display_order' => $i + 1]
            );
        }

        $rejections = [
            ['code' => 'haemolysed', 'name' => 'Haemolysed'],
            ['code' => 'clotted', 'name' => 'Clotted (anticoagulant tube)'],
            ['code' => 'insufficient', 'name' => 'Insufficient volume'],
            ['code' => 'wrong-tube', 'name' => 'Wrong container / tube'],
            ['code' => 'unlabeled', 'name' => 'Unlabeled specimen'],
            ['code' => 'mislabeled', 'name' => 'Mislabeled — ID mismatch'],
            ['code' => 'leaking', 'name' => 'Leaking / broken container'],
            ['code' => 'old', 'name' => 'Too old — stability exceeded'],
            ['code' => 'lipemic', 'name' => 'Lipemic'],
            ['code' => 'contam', 'name' => 'Contaminated'],
            ['code' => 'no-form', 'name' => 'No request form / form mismatch'],
        ];
        foreach ($rejections as $i => $r) {
            RejectionReason::firstOrCreate(
                ['company_id' => $company->id, 'code' => $r['code']],
                $r + ['display_order' => $i + 1]
            );
        }

        // A6.4 — the analyte dictionary. `unit` is a units-of-measure
        // code; `type` numeric | text | select; `opts` the select's
        // semicolon choices.
        $unitIds = UnitOfMeasure::pluck('id', 'code');
        $params = [
            // FBC parameters — one shared analytes dictionary.
            ['code' => 'hb', 'name' => 'Haemoglobin', 'unit' => 'g-dl'],
            ['code' => 'rbc', 'name' => 'RBC count', 'unit' => 'x10-12-l'],
            ['code' => 'hct', 'name' => 'Haematocrit (PCV)', 'unit' => 'pct'],
            ['code' => 'mcv', 'name' => 'MCV', 'unit' => 'fl'],
            ['code' => 'mch', 'name' => 'MCH', 'unit' => 'pg'],
            ['code' => 'mchc', 'name' => 'MCHC', 'unit' => 'g-dl'],
            ['code' => 'plt', 'name' => 'Platelets', 'unit' => 'x10-9-l'],
            ['code' => 'wbc', 'name' => 'Total WBC', 'unit' => 'x10-9-l'],
            ['code' => 'neut', 'name' => 'Neutrophils', 'unit' => 'pct'],
            ['code' => 'lymph', 'name' => 'Lymphocytes', 'unit' => 'pct'],
            ['code' => 'mono', 'name' => 'Monocytes', 'unit' => 'pct'],
            ['code' => 'eos', 'name' => 'Eosinophils', 'unit' => 'pct'],
            ['code' => 'baso', 'name' => 'Basophils', 'unit' => 'pct'],
            ['code' => 'esr-v', 'name' => 'ESR', 'unit' => 'mm-hr'],
            ['code' => 'bg-result', 'name' => 'Blood group', 'type' => 'select',
                'opts' => 'A+;A-;B+;B-;AB+;AB-;O+;O-'],
            ['code' => 'xm-result', 'name' => 'Crossmatch', 'type' => 'select',
                'opts' => 'Compatible;Incompatible'],
            ['code' => 'inr', 'name' => 'INR'],
            // Biochemistry — glucose is shared FBG/RBG; its flagging
            // differs per test (see the ranges below).
            ['code' => 'glucose', 'name' => 'Glucose', 'unit' => 'mmol-l'],
            ['code' => 'hba1c-v', 'name' => 'HbA1c', 'unit' => 'pct'],
            ['code' => 'urea', 'name' => 'Urea', 'unit' => 'mmol-l'],
            ['code' => 'creat', 'name' => 'Creatinine', 'unit' => 'umol-l'],
            ['code' => 'sodium', 'name' => 'Sodium', 'unit' => 'mmol-l'],
            ['code' => 'potassium', 'name' => 'Potassium', 'unit' => 'mmol-l'],
            ['code' => 'chloride', 'name' => 'Chloride', 'unit' => 'mmol-l'],
            ['code' => 'alt', 'name' => 'ALT (SGPT)', 'unit' => 'u-l'],
            ['code' => 'ast', 'name' => 'AST (SGOT)', 'unit' => 'u-l'],
            ['code' => 'alp', 'name' => 'ALP', 'unit' => 'u-l'],
            ['code' => 'tbil', 'name' => 'Total bilirubin', 'unit' => 'umol-l'],
            ['code' => 'albumin', 'name' => 'Albumin', 'unit' => 'g-l'],
            ['code' => 'chol', 'name' => 'Total cholesterol', 'unit' => 'mmol-l'],
            ['code' => 'tg', 'name' => 'Triglycerides', 'unit' => 'mmol-l'],
            ['code' => 'hdl', 'name' => 'HDL cholesterol', 'unit' => 'mmol-l'],
            ['code' => 'ldl', 'name' => 'LDL cholesterol', 'unit' => 'mmol-l'],
            ['code' => 'crp-v', 'name' => 'CRP', 'unit' => 'mg-l'],
            // Qualitative results — selects, not numbers.
            ['code' => 'mrdt-result', 'name' => 'Malaria RDT result', 'type' => 'select',
                'opts' => 'Negative;Positive'],
            ['code' => 'mp-seen', 'name' => 'Malaria parasites', 'type' => 'select',
                'opts' => 'None seen;+;++;+++;++++'],
            ['code' => 'mp-species', 'name' => 'Plasmodium species', 'type' => 'select',
                'opts' => 'P. falciparum;P. vivax;P. ovale;P. malariae;Mixed'],
            ['code' => 'stool-ova', 'name' => 'Ova / parasites seen', 'type' => 'text'],
            ['code' => 'culture-result', 'name' => 'Culture', 'type' => 'select',
                'opts' => 'No growth;Growth — see sensitivity'],
            ['code' => 'culture-org', 'name' => 'Organism isolated', 'type' => 'text'],
            ['code' => 'afb-result', 'name' => 'AFB smear', 'type' => 'select',
                'opts' => 'No AFB seen;AFB +;AFB ++;AFB +++'],
            ['code' => 'gxpert-result', 'name' => 'GeneXpert result', 'type' => 'select',
                'opts' => 'MTB not detected;MTB detected — RIF sensitive;MTB detected — RIF resistant'],
            ['code' => 'gram-result', 'name' => 'Gram stain finding', 'type' => 'text'],
            ['code' => 'hiv-result', 'name' => 'HIV result', 'type' => 'select',
                'opts' => 'Non-reactive;Reactive'],
            ['code' => 'hbsag-result', 'name' => 'HBsAg result', 'type' => 'select',
                'opts' => 'Negative;Positive'],
            ['code' => 'hcv-result', 'name' => 'HCV antibody result', 'type' => 'select',
                'opts' => 'Negative;Positive'],
            ['code' => 'widal-o', 'name' => 'Widal O titre', 'type' => 'text'],
            ['code' => 'widal-h', 'name' => 'Widal H titre', 'type' => 'text'],
            ['code' => 'rpr-result', 'name' => 'RPR result', 'type' => 'select',
                'opts' => 'Non-reactive;Reactive'],
            ['code' => 'hpylori-result', 'name' => 'H. pylori antigen', 'type' => 'select',
                'opts' => 'Negative;Positive'],
            ['code' => 'dip-glucose', 'name' => 'Urine glucose (dipstick)', 'type' => 'select',
                'opts' => 'Negative;Trace;+;++;+++'],
            ['code' => 'dip-protein', 'name' => 'Urine protein (dipstick)', 'type' => 'select',
                'opts' => 'Negative;Trace;+;++;+++'],
            ['code' => 'dip-blood', 'name' => 'Urine blood (dipstick)', 'type' => 'select',
                'opts' => 'Negative;Trace;+;++;+++'],
            ['code' => 'dip-leuc', 'name' => 'Urine leucocytes (dipstick)', 'type' => 'select',
                'opts' => 'Negative;Trace;+;++;+++'],
            ['code' => 'dip-nitrite', 'name' => 'Urine nitrite (dipstick)', 'type' => 'select',
                'opts' => 'Negative;Positive'],
            ['code' => 'ur-pus', 'name' => 'Pus cells (microscopy)', 'unit' => 'cells-hpf'],
            ['code' => 'ur-rbc', 'name' => 'RBCs (microscopy)', 'unit' => 'cells-hpf'],
            ['code' => 'ur-casts', 'name' => 'Casts / other finding', 'type' => 'text'],
            ['code' => 'hcg-result', 'name' => 'Urine hCG', 'type' => 'select',
                'opts' => 'Negative;Positive'],
        ];
        foreach ($params as $i => $p) {
            LabTestParameter::firstOrCreate(
                ['company_id' => $company->id, 'code' => $p['code']],
                [
                    'name' => $p['name'],
                    'unit_of_measure_id' => isset($p['unit']) ? ($unitIds[$p['unit']] ?? null) : null,
                    'value_type' => $p['type'] ?? 'numeric',
                    'options' => $p['opts'] ?? null,
                    'display_order' => $i + 1,
                ]
            );
        }
        $paramIds = LabTestParameter::pluck('id', 'code');

        // Each test's result grid — the pivot's display_order is the
        // row order on the B6.5 entry form.
        $testParams = [
            'fbc' => ['hb', 'rbc', 'hct', 'mcv', 'mch', 'mchc', 'plt', 'wbc', 'neut', 'lymph', 'mono', 'eos', 'baso'],
            'esr' => ['esr-v'],
            'bgxm' => ['bg-result', 'xm-result'],
            'ptinr' => ['inr'],
            'rbg' => ['glucose'], 'fbg' => ['glucose'], 'hba1c' => ['hba1c-v'],
            'rft' => ['urea', 'creat', 'sodium', 'potassium'],
            'lytes' => ['sodium', 'potassium', 'chloride'],
            'lft' => ['alt', 'ast', 'alp', 'tbil', 'albumin'],
            'lipid' => ['chol', 'tg', 'hdl', 'ldl'],
            'crp' => ['crp-v'],
            'mr-dt' => ['mrdt-result'],
            'bs-mp' => ['mp-seen', 'mp-species'],
            'stool-m' => ['stool-ova'],
            'urine-cs' => ['culture-result', 'culture-org'],
            'blood-cx' => ['culture-result', 'culture-org'],
            'pus-cs' => ['culture-result', 'culture-org'],
            'throat-cs' => ['culture-result', 'culture-org'],
            'sputum-afb' => ['afb-result'],
            'genexpert' => ['gxpert-result'],
            'gram' => ['gram-result'],
            'hiv-rdt' => ['hiv-result'],
            'hbsag' => ['hbsag-result'],
            'hcv-ab' => ['hcv-result'],
            'widal' => ['widal-o', 'widal-h'],
            'rpr' => ['rpr-result'],
            'hpylori' => ['hpylori-result'],
            'urine-dip' => ['dip-glucose', 'dip-protein', 'dip-blood', 'dip-leuc', 'dip-nitrite'],
            'urine-micro' => ['ur-pus', 'ur-rbc', 'ur-casts'],
            'hcg-urine' => ['hcg-result'],
        ];
        $attach = [];
        foreach ($testParams as $testCode => $pCodes) {
            $tid = $testIds[$testCode] ?? null;
            if (! $tid) {
                continue;
            }
            foreach ($pCodes as $i => $pCode) {
                if (isset($paramIds[$pCode])) {
                    $attach[$pCode][$tid] = ['display_order' => $i + 1];
                }
            }
        }
        foreach ($attach as $pCode => $map) {
            LabTestParameter::find($paramIds[$pCode])?->labTests()->syncWithoutDetaching($map);
        }

        // A6.5 — C-4's flagging rules. `test` null = the parameter's
        // default wherever it appears; glucose shows the override —
        // fasting and random flag on different bands. sex null = any;
        // age bounds null = unbounded.
        $genderIds = Gender::pluck('id', 'code');
        $ranges = [
            // [code, param, test, sex, low, high, criticalLow, criticalHigh, text]
            ['hb-m', 'hb', 'fbc', 'M', 13.0, 17.0, 7.0, 20.0],
            ['hb-f', 'hb', 'fbc', 'F', 12.0, 15.5, 7.0, 20.0],
            ['rbc-m', 'rbc', 'fbc', 'M', 4.5, 5.9],
            ['rbc-f', 'rbc', 'fbc', 'F', 4.0, 5.2],
            ['hct-m', 'hct', 'fbc', 'M', 40, 50],
            ['hct-f', 'hct', 'fbc', 'F', 36, 46],
            ['mcv', 'mcv', null, null, 80, 96],
            ['mch', 'mch', null, null, 27, 33],
            ['mchc', 'mchc', null, null, 32, 36],
            ['plt', 'plt', null, null, 150, 450, 40, 1000],
            ['wbc', 'wbc', null, null, 4.0, 11.0, 2.0, 30.0],
            ['neut', 'neut', null, null, 40, 70],
            ['lymph', 'lymph', null, null, 20, 45],
            ['mono', 'mono', null, null, 2, 10],
            ['eos', 'eos', null, null, 1, 6],
            ['baso', 'baso', null, null, 0, 2],
            ['esr-m', 'esr-v', null, 'M', 0, 15],
            ['esr-f', 'esr-v', null, 'F', 0, 20],
            ['inr', 'inr', null, null, 0.8, 1.2],
            ['glu-fbg', 'glucose', 'fbg', null, 3.9, 5.5, 2.2, 20.0],
            ['glu-rbg', 'glucose', 'rbg', null, 3.9, 7.8, 2.2, 25.0],
            ['hba1c', 'hba1c-v', null, null, 4.0, 5.6],
            ['urea', 'urea', null, null, 2.5, 7.1],
            ['creat-m', 'creat', null, 'M', 62, 106],
            ['creat-f', 'creat', null, 'F', 44, 80],
            ['sodium', 'sodium', null, null, 135, 145, 120, 160],
            ['potassium', 'potassium', null, null, 3.5, 5.1, 2.5, 6.5],
            ['chloride', 'chloride', null, null, 98, 107],
            ['alt', 'alt', null, null, 0, 41],
            ['ast', 'ast', null, null, 0, 37],
            ['alp', 'alp', null, null, 40, 129],
            ['tbil', 'tbil', null, null, 3, 17],
            ['albumin', 'albumin', null, null, 35, 50],
            ['chol', 'chol', null, null, null, 5.2],
            ['tg', 'tg', null, null, null, 1.7],
            ['hdl', 'hdl', null, null, 1.0, null],
            ['ldl', 'ldl', null, null, null, 3.0],
            ['crp', 'crp-v', null, null, 0, 10],
        ];
        foreach ($ranges as $i => $r) {
            [$code, $paramCode, $testCode, $sex, $low, $high, $cLow, $cHigh, $text] = $r + [null, null, null, null, null, null, null, null, null];
            LabReferenceRange::firstOrCreate(
                ['company_id' => $company->id, 'code' => $code],
                [
                    'name' => $code,
                    'lab_test_parameter_id' => $paramIds[$paramCode] ?? null,
                    'lab_test_id' => $testCode ? ($testIds[$testCode] ?? null) : null,
                    'gender_id' => $sex ? ($genderIds[$sex] ?? null) : null,
                    'low' => $low,
                    'high' => $high,
                    'critical_low' => $cLow,
                    'critical_high' => $cHigh,
                    'text_range' => $text,
                    'display_order' => $i + 1,
                ]
            );
        }

        // A7.x — the imaging vocabulary + starter procedure catalogue
        // B5.8 orders against. `ionizing` on the modality drives the
        // pregnancy flag; `uses_contrast` on the study drives the
        // contrast-allergy flag; price seeds the invoice line (F-3).
        $modalities = [
            ['code' => 'xr', 'name' => 'X-ray (plain film)', 'ionizing' => true],
            ['code' => 'us', 'name' => 'Ultrasound'],
            ['code' => 'ct', 'name' => 'CT Scan', 'ionizing' => true],
            ['code' => 'mri', 'name' => 'MRI'],
            ['code' => 'mammo', 'name' => 'Mammography', 'ionizing' => true],
            ['code' => 'fluoro', 'name' => 'Fluoroscopy', 'ionizing' => true],
            ['code' => 'dexa', 'name' => 'DEXA (bone density)', 'ionizing' => true],
        ];
        foreach ($modalities as $i => $m) {
            ImagingModality::firstOrCreate(
                ['company_id' => $company->id, 'code' => $m['code']],
                $m + ['display_order' => $i + 1]
            );
        }

        $regions = [
            ['code' => 'chest', 'name' => 'Chest'],
            ['code' => 'abdomen', 'name' => 'Abdomen'],
            ['code' => 'pelvis', 'name' => 'Pelvis'],
            ['code' => 'head', 'name' => 'Head / Skull'],
            ['code' => 'spine-c', 'name' => 'Cervical spine'],
            ['code' => 'spine-t', 'name' => 'Thoracic spine'],
            ['code' => 'spine-l', 'name' => 'Lumbar spine'],
            ['code' => 'shoulder', 'name' => 'Shoulder'],
            ['code' => 'elbow', 'name' => 'Elbow'],
            ['code' => 'wrist', 'name' => 'Wrist / Hand'],
            ['code' => 'hip', 'name' => 'Hip'],
            ['code' => 'knee', 'name' => 'Knee'],
            ['code' => 'ankle', 'name' => 'Ankle / Foot'],
            ['code' => 'sinuses', 'name' => 'Sinuses'],
            ['code' => 'breast', 'name' => 'Breast'],
            ['code' => 'neck', 'name' => 'Neck / Soft tissue'],
        ];
        foreach ($regions as $i => $r) {
            BodyRegion::firstOrCreate(
                ['company_id' => $company->id, 'code' => $r['code']],
                $r + ['display_order' => $i + 1]
            );
        }

        $modalityIds = ImagingModality::pluck('id', 'code');
        $regionIds = BodyRegion::pluck('id', 'code');

        $studies = [
            // Plain film.
            ['code' => 'cxr-pa', 'name' => 'Chest X-ray PA', 'mod' => 'xr', 'reg' => 'chest', 'min' => 15, 'price' => 25000],
            ['code' => 'cxr-ap-lat', 'name' => 'Chest X-ray AP + Lateral', 'mod' => 'xr', 'reg' => 'chest', 'min' => 20, 'price' => 35000],
            ['code' => 'axr-erect', 'name' => 'Abdominal X-ray (erect + supine)', 'mod' => 'xr', 'reg' => 'abdomen', 'min' => 20, 'price' => 30000],
            ['code' => 'pelvis-xr', 'name' => 'Pelvis X-ray AP', 'mod' => 'xr', 'reg' => 'pelvis', 'min' => 15, 'price' => 25000],
            ['code' => 'kub', 'name' => 'KUB X-ray', 'mod' => 'xr', 'reg' => 'abdomen', 'min' => 15, 'price' => 25000],
            ['code' => 'skull-xr', 'name' => 'Skull X-ray (2 views)', 'mod' => 'xr', 'reg' => 'head', 'min' => 20, 'price' => 30000],
            ['code' => 'cspine-xr', 'name' => 'Cervical Spine X-ray', 'mod' => 'xr', 'reg' => 'spine-c', 'min' => 20, 'price' => 30000],
            ['code' => 'lspine-xr', 'name' => 'Lumbosacral Spine X-ray', 'mod' => 'xr', 'reg' => 'spine-l', 'min' => 20, 'price' => 30000],
            ['code' => 'knee-xr', 'name' => 'Knee X-ray (AP + lateral)', 'mod' => 'xr', 'reg' => 'knee', 'min' => 15, 'price' => 25000],
            ['code' => 'shoulder-xr', 'name' => 'Shoulder X-ray', 'mod' => 'xr', 'reg' => 'shoulder', 'min' => 15, 'price' => 25000],
            ['code' => 'ankle-xr', 'name' => 'Ankle X-ray', 'mod' => 'xr', 'reg' => 'ankle', 'min' => 15, 'price' => 25000],
            ['code' => 'sinus-xr', 'name' => 'Sinuses X-ray', 'mod' => 'xr', 'reg' => 'sinuses', 'min' => 15, 'price' => 20000],
            // Ultrasound.
            ['code' => 'us-abd', 'name' => 'Abdominal Ultrasound', 'mod' => 'us', 'reg' => 'abdomen', 'min' => 30, 'price' => 35000],
            ['code' => 'us-pelvis', 'name' => 'Pelvic Ultrasound', 'mod' => 'us', 'reg' => 'pelvis', 'min' => 30, 'price' => 35000],
            ['code' => 'us-obs', 'name' => 'Obstetric Ultrasound', 'mod' => 'us', 'reg' => 'pelvis', 'min' => 30, 'price' => 30000],
            ['code' => 'us-doppler', 'name' => 'Doppler Ultrasound (limb vessels)', 'mod' => 'us', 'reg' => null, 'min' => 45, 'price' => 60000],
            ['code' => 'us-breast', 'name' => 'Breast Ultrasound', 'mod' => 'us', 'reg' => 'breast', 'min' => 30, 'price' => 40000],
            ['code' => 'us-neck', 'name' => 'Neck / Thyroid Ultrasound', 'mod' => 'us', 'reg' => 'neck', 'min' => 30, 'price' => 40000],
            // CT — the contrast studies flag iodinated contrast.
            ['code' => 'ct-head', 'name' => 'CT Head (plain)', 'mod' => 'ct', 'reg' => 'head', 'min' => 20, 'price' => 150000],
            ['code' => 'ct-head-c', 'name' => 'CT Head with Contrast', 'mod' => 'ct', 'reg' => 'head', 'min' => 30, 'price' => 220000, 'contrast' => true],
            ['code' => 'ct-chest', 'name' => 'CT Chest', 'mod' => 'ct', 'reg' => 'chest', 'min' => 25, 'price' => 180000],
            ['code' => 'ct-abd-c', 'name' => 'CT Abdomen/Pelvis with Contrast', 'mod' => 'ct', 'reg' => 'abdomen', 'min' => 35, 'price' => 250000, 'contrast' => true],
            ['code' => 'ct-kub', 'name' => 'CT KUB (stones protocol)', 'mod' => 'ct', 'reg' => 'abdomen', 'min' => 20, 'price' => 160000],
            // MRI + mammo + fluoro.
            ['code' => 'mri-brain', 'name' => 'MRI Brain', 'mod' => 'mri', 'reg' => 'head', 'min' => 45, 'price' => 350000],
            ['code' => 'mri-brain-c', 'name' => 'MRI Brain with Contrast', 'mod' => 'mri', 'reg' => 'head', 'min' => 60, 'price' => 450000, 'contrast' => true],
            ['code' => 'mri-lspine', 'name' => 'MRI Lumbar Spine', 'mod' => 'mri', 'reg' => 'spine-l', 'min' => 45, 'price' => 350000],
            ['code' => 'mri-knee', 'name' => 'MRI Knee', 'mod' => 'mri', 'reg' => 'knee', 'min' => 40, 'price' => 320000],
            ['code' => 'mammo-bilat', 'name' => 'Mammography (bilateral)', 'mod' => 'mammo', 'reg' => 'breast', 'min' => 30, 'price' => 80000],
            ['code' => 'hsg', 'name' => 'Hysterosalpingography (HSG)', 'mod' => 'fluoro', 'reg' => 'pelvis', 'min' => 40, 'price' => 120000, 'contrast' => true],
            ['code' => 'ba-swallow', 'name' => 'Barium Swallow', 'mod' => 'fluoro', 'reg' => 'neck', 'min' => 30, 'price' => 90000],
        ];

        foreach ($studies as $i => $s) {
            ImagingTest::firstOrCreate(
                ['company_id' => $company->id, 'code' => $s['code']],
                [
                    'name' => $s['name'],
                    'imaging_modality_id' => $modalityIds[$s['mod']] ?? null,
                    'body_region_id' => $s['reg'] ? ($regionIds[$s['reg']] ?? null) : null,
                    'uses_contrast' => $s['contrast'] ?? false,
                    'duration_minutes' => $s['min'],
                    'price' => $s['price'] ?? null,
                    'display_order' => $i + 1,
                ]
            );
        }

        // A5.6 — the procedure catalogue B5.9 orders against. Consent
        // follows C-1's identification chain; theatre routes the case;
        // price seeds the invoice line (F-3).
        $procs = [
            ['code' => 'suture', 'name' => 'Wound Suturing', 'cat' => 'minor_surgical', 'min' => 30, 'price' => 20000, 'consent' => true],
            ['code' => 'debride', 'name' => 'Wound Debridement', 'cat' => 'minor_surgical', 'min' => 45, 'price' => 30000, 'consent' => true],
            ['code' => 'id-abscess', 'name' => 'Incision & Drainage (abscess)', 'cat' => 'minor_surgical', 'min' => 30, 'price' => 25000, 'consent' => true],
            ['code' => 'exc-biopsy', 'name' => 'Excision Biopsy', 'cat' => 'minor_surgical', 'min' => 45, 'price' => 60000, 'consent' => true, 'theatre' => true],
            ['code' => 'circum', 'name' => 'Circumcision', 'cat' => 'minor_surgical', 'min' => 45, 'price' => 80000, 'consent' => true, 'theatre' => true],
            ['code' => 'nail-avul', 'name' => 'Nail Avulsion', 'cat' => 'minor_surgical', 'min' => 20, 'price' => 15000, 'consent' => true],
            ['code' => 'dress-change', 'name' => 'Dressing Change', 'cat' => 'dressing', 'min' => 15, 'price' => 5000],
            ['code' => 'burn-dress', 'name' => 'Burn Dressing', 'cat' => 'dressing', 'min' => 30, 'price' => 12000],
            ['code' => 'pop-cast', 'name' => 'POP Cast Application', 'cat' => 'therapeutic', 'min' => 45, 'price' => 40000, 'consent' => true],
            ['code' => 'pop-remove', 'name' => 'POP Cast Removal', 'cat' => 'therapeutic', 'min' => 20, 'price' => 10000],
            ['code' => 'catheter', 'name' => 'Urinary Catheterization', 'cat' => 'therapeutic', 'min' => 15, 'price' => 8000],
            ['code' => 'ng-tube', 'name' => 'Nasogastric Tube Insertion', 'cat' => 'therapeutic', 'min' => 15, 'price' => 8000],
            ['code' => 'iv-cannula', 'name' => 'IV Cannulation & Fluids', 'cat' => 'therapeutic', 'min' => 15, 'price' => 5000],
            ['code' => 'nebulize', 'name' => 'Nebulization', 'cat' => 'therapeutic', 'min' => 20, 'price' => 5000],
            ['code' => 'ear-syringe', 'name' => 'Ear Syringing', 'cat' => 'therapeutic', 'min' => 15, 'price' => 8000],
            ['code' => 'fb-remove', 'name' => 'Foreign Body Removal', 'cat' => 'minor_surgical', 'min' => 20, 'price' => 20000, 'consent' => true],
            ['code' => 'ecg', 'name' => 'ECG (12-lead)', 'cat' => 'diagnostic', 'min' => 15, 'price' => 10000],
            ['code' => 'paracentesis', 'name' => 'Paracentesis', 'cat' => 'diagnostic', 'min' => 30, 'price' => 40000, 'consent' => true],
            ['code' => 'lumbar-p', 'name' => 'Lumbar Puncture', 'cat' => 'diagnostic', 'min' => 45, 'price' => 50000, 'consent' => true, 'theatre' => true],
            ['code' => 'manual-vac', 'name' => 'Manual Vacuum Aspiration (MVA)', 'cat' => 'obstetric', 'min' => 45, 'price' => 90000, 'consent' => true, 'theatre' => true],
        ];
        foreach ($procs as $i => $p) {
            Procedure::firstOrCreate(
                ['company_id' => $company->id, 'code' => $p['code']],
                [
                    'name' => $p['name'],
                    'category' => $p['cat'],
                    'theatre_required' => $p['theatre'] ?? false,
                    'consent_required' => $p['consent'] ?? false,
                    'duration_minutes' => $p['min'],
                    'price' => $p['price'] ?? null,
                    'display_order' => $i + 1,
                ]
            );
        }

        // A5.14 — the referral reason vocabulary B5.10 links on the
        // letter; free-text stays for detail.
        $reasons = [
            ['code' => 'specialist', 'name' => 'Specialist opinion'],
            ['code' => 'further-mgmt', 'name' => 'Further management'],
            ['code' => 'invest-unavail', 'name' => 'Investigation unavailable'],
            ['code' => 'surgical-eval', 'name' => 'Surgical evaluation'],
            ['code' => 'admission', 'name' => 'Admission / inpatient care'],
            ['code' => 'icu', 'name' => 'ICU / higher level of care'],
            ['code' => 'obstetric', 'name' => 'Obstetric care / delivery'],
            ['code' => 'dialysis', 'name' => 'Dialysis'],
            ['code' => 'oncology', 'name' => 'Oncology referral'],
            ['code' => 'second-opinion', 'name' => 'Second opinion (patient request)'],
            ['code' => 'rehab', 'name' => 'Rehabilitation / physiotherapy'],
            ['code' => 'insurance', 'name' => 'Insurance / panel requirement'],
        ];
        foreach ($reasons as $i => $r) {
            ReferralReason::firstOrCreate(
                ['company_id' => $company->id, 'code' => $r['code']],
                $r + ['display_order' => $i + 1]
            );
        }

        // A5.17 — certificate boilerplate B5.11 issues from. The
        // issued document copies title + body, so these stay editable.
        $certTemplates = [
            ['code' => 'sick-note', 'name' => 'Sick Leave Certificate', 'cert_type' => 'sick_leave', 'default_days' => 3,
                'body_template' => "This is to certify that the above-named patient was examined at this facility and is unfit for duty on medical grounds.\n\nHe/she is advised to rest for the period stated above."],
            ['code' => 'fitness-work', 'name' => 'Fitness to Work Certificate', 'cert_type' => 'fitness',
                'body_template' => "This is to certify that the above-named patient was examined at this facility and is found medically fit to resume normal duties."],
            ['code' => 'attendance', 'name' => 'Attendance Certificate', 'cert_type' => 'attendance',
                'body_template' => "This is to certify that the above-named patient attended this facility for medical consultation and treatment."],
            ['code' => 'bed-rest', 'name' => 'Bed Rest Certificate', 'cert_type' => 'sick_leave', 'default_days' => 7,
                'body_template' => "This is to certify that the above-named patient is under medical care and has been advised strict bed rest for the period stated above."],
            ['code' => 'excuse-duty', 'name' => 'Excuse Duty / Light Duties', 'cert_type' => 'sick_leave', 'default_days' => 14,
                'body_template' => "This is to certify that the above-named patient is under treatment and is advised light duties only, exempt from strenuous physical exertion, for the period stated above."],
            ['code' => 'pregnancy-confirm', 'name' => 'Pregnancy Confirmation', 'cert_type' => 'other',
                'body_template' => "This is to certify that the above-named patient was examined at this facility and pregnancy has been confirmed."],
        ];
        foreach ($certTemplates as $i => $t) {
            CertificateTemplate::firstOrCreate(
                ['company_id' => $company->id, 'code' => $t['code']],
                $t + ['display_order' => $i + 1]
            );
        }
    }
}
