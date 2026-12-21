<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Specialty;
use App\Support\TenantContext;
use Illuminate\Database\Seeder;

/** A3.3 — the specialty tree doctors are booked and referred by:
 *  41 top-level specialties with their common sub-specialties.
 *  Idempotent (firstOrCreate on company+code); a reseed adds
 *  missing rows but never renames what an admin edited. */
class SpecialtySeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::firstOrCreate(['code' => 'HQ'], ['name' => 'Main Clinic', 'is_active' => true]);

        TenantContext::set($company->id, null);

        $tree = [
            ['code' => 'fam-med', 'name' => 'General Practice / Family Medicine', 'subs' => [
                ['code' => 'primary-care', 'name' => 'Primary Care'],
                ['code' => 'community-health', 'name' => 'Community Health'],
            ]],
            ['code' => 'int-med', 'name' => 'Internal Medicine', 'subs' => [
                ['code' => 'endocrinology', 'name' => 'Endocrinology & Metabolism'],
                ['code' => 'gastroenterology', 'name' => 'Gastroenterology'],
                ['code' => 'hepatology', 'name' => 'Hepatology'],
                ['code' => 'nephrology', 'name' => 'Nephrology'],
                ['code' => 'pulmonology', 'name' => 'Pulmonology (Respiratory Medicine)'],
                ['code' => 'rheumatology', 'name' => 'Rheumatology'],
                ['code' => 'haematology', 'name' => 'Haematology'],
                ['code' => 'infectious-tropical', 'name' => 'Infectious Diseases & Tropical Medicine'],
                ['code' => 'geriatrics', 'name' => 'Geriatric Medicine'],
                ['code' => 'allergy-immunology', 'name' => 'Allergy & Clinical Immunology'],
                ['code' => 'acute-med', 'name' => 'Acute Internal Medicine'],
                ['code' => 'thrombosis-haemostasis', 'name' => 'Thrombosis & Haemostasis Medicine'],
            ]],
            ['code' => 'neuro', 'name' => 'Neurology', 'subs' => [
                ['code' => 'stroke-med', 'name' => 'Stroke Medicine'],
                ['code' => 'epileptology', 'name' => 'Epileptology'],
                ['code' => 'movement-disorders', 'name' => 'Movement Disorders'],
                ['code' => 'clin-neurophysiology', 'name' => 'Clinical Neurophysiology'],
                ['code' => 'neuromuscular', 'name' => 'Neuromuscular Medicine'],
                ['code' => 'headache-med', 'name' => 'Headache Medicine'],
                ['code' => 'cognitive-neuro', 'name' => 'Cognitive & Behavioural Neurology'],
                ['code' => 'neuro-critical', 'name' => 'Neuro-critical Care'],
            ]],
            ['code' => 'derm', 'name' => 'Dermatology & Venereology', 'subs' => [
                ['code' => 'dermatopathology', 'name' => 'Dermatopathology'],
                ['code' => 'cosmetic-derm', 'name' => 'Cosmetic Dermatology'],
                ['code' => 'paed-derm', 'name' => 'Paediatric Dermatology'],
                ['code' => 'venereology', 'name' => 'Venereology (STI)'],
            ]],
            ['code' => 'psych', 'name' => 'Psychiatry & Mental Health', 'subs' => [
                ['code' => 'child-psych', 'name' => 'Child & Adolescent Psychiatry'],
                ['code' => 'addiction-psych', 'name' => 'Addiction Psychiatry'],
                ['code' => 'forensic-psych', 'name' => 'Forensic Psychiatry'],
                ['code' => 'geriatric-psych', 'name' => 'Geriatric Psychiatry'],
                ['code' => 'psychotherapy', 'name' => 'Psychotherapy'],
                ['code' => 'liaison-psych', 'name' => 'Liaison Psychiatry'],
                ['code' => 'perinatal-psych', 'name' => 'Perinatal Psychiatry'],
                ['code' => 'neuropsychiatry', 'name' => 'Neuropsychiatry'],
            ]],
            ['code' => 'paed', 'name' => 'Paediatrics & Child Health', 'subs' => [
                ['code' => 'neonatology', 'name' => 'Neonatology'],
                ['code' => 'paed-neurology', 'name' => 'Paediatric Neurology'],
                ['code' => 'paed-endocrinology', 'name' => 'Paediatric Endocrinology'],
                ['code' => 'paed-infectious', 'name' => 'Paediatric Infectious Diseases'],
                ['code' => 'adolescent-med', 'name' => 'Adolescent Medicine'],
                ['code' => 'paed-respiratory', 'name' => 'Paediatric Respiratory Medicine'],
                ['code' => 'paed-gastro', 'name' => 'Paediatric Gastroenterology'],
                ['code' => 'paed-nephro', 'name' => 'Paediatric Nephrology'],
                ['code' => 'paed-rheum', 'name' => 'Paediatric Rheumatology'],
                ['code' => 'dev-behav-paed', 'name' => 'Developmental & Behavioural Paediatrics'],
            ]],
            ['code' => 'cardio', 'name' => 'Cardiology', 'subs' => [
                ['code' => 'interventional-cardio', 'name' => 'Interventional Cardiology'],
                ['code' => 'echocardiography', 'name' => 'Echocardiography'],
                ['code' => 'paediatric-cardiology', 'name' => 'Paediatric Cardiology'],
                ['code' => 'electrophysiology', 'name' => 'Electrophysiology'],
                ['code' => 'heart-failure', 'name' => 'Heart Failure & Transplant Cardiology'],
                ['code' => 'preventive-cardio', 'name' => 'Preventive Cardiology'],
                ['code' => 'cardio-onco', 'name' => 'Cardio-oncology'],
            ]],
            ['code' => 'onco', 'name' => 'Oncology', 'subs' => [
                ['code' => 'medical-oncology', 'name' => 'Medical Oncology'],
                ['code' => 'radiation-oncology', 'name' => 'Radiation Oncology (Radiotherapy)'],
                ['code' => 'surgical-oncology', 'name' => 'Surgical Oncology'],
                ['code' => 'paediatric-oncology', 'name' => 'Paediatric Oncology'],
                ['code' => 'palliative-onco', 'name' => 'Palliative & Supportive Care'],
                ['code' => 'haem-oncology', 'name' => 'Haematologic Oncology'],
                ['code' => 'neuro-oncology', 'name' => 'Neuro-oncology'],
            ]],
            ['code' => 'gen-surg', 'name' => 'General Surgery', 'subs' => [
                ['code' => 'colorectal', 'name' => 'Colorectal Surgery'],
                ['code' => 'hepatobiliary', 'name' => 'Hepatobiliary & Pancreatic Surgery'],
                ['code' => 'breast-surg', 'name' => 'Breast Surgery'],
                ['code' => 'endocrine-surg', 'name' => 'Endocrine Surgery'],
                ['code' => 'trauma-surg', 'name' => 'Trauma & Emergency Surgery'],
                ['code' => 'laparoscopic', 'name' => 'Minimal Access (Laparoscopic) Surgery'],
                ['code' => 'upper-gi', 'name' => 'Upper GI Surgery'],
                ['code' => 'transplant-surg', 'name' => 'Transplant Surgery'],
                ['code' => 'hernia', 'name' => 'Hernia & Abdominal Wall Surgery'],
                ['code' => 'acute-care-surg', 'name' => 'Acute Care Surgery'],
                ['code' => 'surg-critical', 'name' => 'Surgical Critical Care'],
            ]],
            ['code' => 'ortho', 'name' => 'Orthopaedic Surgery', 'subs' => [
                ['code' => 'ortho-trauma', 'name' => 'Trauma & Fracture Care'],
                ['code' => 'joint-replacement', 'name' => 'Joint Replacement (Arthroplasty)'],
                ['code' => 'ortho-spine', 'name' => 'Spine Surgery'],
                ['code' => 'paed-ortho', 'name' => 'Paediatric Orthopaedics'],
                ['code' => 'ortho-sports', 'name' => 'Sports Medicine / Arthroscopy'],
                ['code' => 'ortho-hand', 'name' => 'Hand Surgery'],
                ['code' => 'foot-ankle', 'name' => 'Foot & Ankle Surgery'],
                ['code' => 'shoulder-elbow', 'name' => 'Shoulder & Elbow Surgery'],
                ['code' => 'limb-recon', 'name' => 'Limb Reconstruction & Deformity Correction'],
                ['code' => 'ortho-onco', 'name' => 'Orthopaedic Oncology'],
            ]],
            ['code' => 'neuro-surg', 'name' => 'Neurosurgery', 'subs' => [
                ['code' => 'ns-spine', 'name' => 'Spinal Neurosurgery'],
                ['code' => 'paed-neurosurg', 'name' => 'Paediatric Neurosurgery'],
                ['code' => 'functional-neurosurg', 'name' => 'Functional Neurosurgery'],
                ['code' => 'skull-base', 'name' => 'Skull Base Surgery'],
                ['code' => 'pituitary', 'name' => 'Pituitary Surgery'],
                ['code' => 'epilepsy-surg', 'name' => 'Epilepsy Surgery'],
                ['code' => 'endovascular-neurosurg', 'name' => 'Endovascular Neurosurgery'],
            ]],
            ['code' => 'ct-surg', 'name' => 'Cardiothoracic Surgery', 'subs' => [
                ['code' => 'cardiac-surg', 'name' => 'Cardiac Surgery'],
                ['code' => 'thoracic-surg', 'name' => 'Thoracic Surgery'],
                ['code' => 'congenital-cardiac', 'name' => 'Congenital Cardiac Surgery'],
                ['code' => 'lung-transplant', 'name' => 'Lung Transplant'],
                ['code' => 'aortic-surg', 'name' => 'Aortic Surgery'],
            ]],
            ['code' => 'plast', 'name' => 'Plastic & Reconstructive Surgery', 'subs' => [
                ['code' => 'burns-surg', 'name' => 'Burns Surgery'],
                ['code' => 'aesthetic-surg', 'name' => 'Aesthetic Surgery'],
                ['code' => 'craniofacial', 'name' => 'Craniofacial Surgery'],
                ['code' => 'plast-hand', 'name' => 'Hand & Microsurgery'],
                ['code' => 'breast-recon', 'name' => 'Breast Reconstruction'],
                ['code' => 'microvascular', 'name' => 'Microvascular Reconstruction'],
                ['code' => 'gender-affirming', 'name' => 'Gender Affirming Surgery'],
            ]],
            ['code' => 'uro', 'name' => 'Urology', 'subs' => [
                ['code' => 'endourology', 'name' => 'Endourology'],
                ['code' => 'uro-oncology', 'name' => 'Uro-oncology'],
                ['code' => 'andrology', 'name' => 'Andrology'],
                ['code' => 'paed-urology', 'name' => 'Paediatric Urology'],
                ['code' => 'renal-transplant', 'name' => 'Renal Transplant'],
                ['code' => 'female-uro', 'name' => 'Female Urology'],
                ['code' => 'neurourology', 'name' => 'Neurourology & Urodynamics'],
                ['code' => 'recon-uro', 'name' => 'Reconstructive Urology'],
            ]],
            ['code' => 'paed-surg', 'name' => 'Paediatric Surgery', 'subs' => [
                ['code' => 'neonatal-surg', 'name' => 'Neonatal Surgery'],
                ['code' => 'congenital-anomalies', 'name' => 'Congenital Anomalies Surgery'],
                ['code' => 'paed-trauma-surg', 'name' => 'Paediatric Trauma Surgery'],
            ]],
            ['code' => 'vasc', 'name' => 'Vascular Surgery', 'subs' => [
                ['code' => 'endovascular', 'name' => 'Endovascular Surgery'],
                ['code' => 'dialysis-access', 'name' => 'Dialysis Access Surgery'],
                ['code' => 'venous-lymphatic', 'name' => 'Venous & Lymphatic Surgery'],
                ['code' => 'carotid', 'name' => 'Carotid Surgery'],
            ]],
            ['code' => 'obgyn', 'name' => 'Obstetrics & Gynaecology', 'subs' => [
                ['code' => 'mfm', 'name' => 'Maternal–Fetal Medicine'],
                ['code' => 'gynae-onco', 'name' => 'Gynaecologic Oncology'],
                ['code' => 'repro-endo', 'name' => 'Reproductive Endocrinology & Infertility'],
                ['code' => 'urogynaecology', 'name' => 'Urogynaecology'],
                ['code' => 'family-planning', 'name' => 'Family Planning'],
                ['code' => 'mis-gynae', 'name' => 'Minimal Invasive Gynae Surgery'],
                ['code' => 'colposcopy', 'name' => 'Colposcopy & Cervical Pathology'],
                ['code' => 'menopause', 'name' => 'Menopause & Midlife Health'],
                ['code' => 'obstetric-med', 'name' => 'Obstetric Medicine'],
            ]],
            ['code' => 'ent', 'name' => 'ENT / Otorhinolaryngology', 'subs' => [
                ['code' => 'otology', 'name' => 'Otology'],
                ['code' => 'rhinology', 'name' => 'Rhinology'],
                ['code' => 'laryngology', 'name' => 'Laryngology'],
                ['code' => 'head-neck-surg', 'name' => 'Head & Neck Surgery'],
                ['code' => 'paed-ent', 'name' => 'Paediatric ENT'],
                ['code' => 'audio-vestibular', 'name' => 'Audio-Vestibular Medicine'],
                ['code' => 'facial-plast', 'name' => 'Facial Plastic Surgery'],
            ]],
            ['code' => 'oph', 'name' => 'Ophthalmology', 'subs' => [
                ['code' => 'cataract-refractive', 'name' => 'Cataract & Refractive Surgery'],
                ['code' => 'glaucoma', 'name' => 'Glaucoma'],
                ['code' => 'vitreoretinal', 'name' => 'Vitreoretinal Surgery'],
                ['code' => 'cornea', 'name' => 'Cornea & External Disease'],
                ['code' => 'paed-oph', 'name' => 'Paediatric Ophthalmology & Strabismus'],
                ['code' => 'oculoplastics', 'name' => 'Oculoplastics'],
                ['code' => 'uveitis', 'name' => 'Uveitis & Medical Retina'],
                ['code' => 'neuro-oph', 'name' => 'Neuro-ophthalmology'],
                ['code' => 'ocular-oncology', 'name' => 'Ocular Oncology'],
            ]],
            ['code' => 'dent', 'name' => 'Dentistry / Oral Health', 'subs' => [
                ['code' => 'omfs', 'name' => 'Oral & Maxillofacial Surgery'],
                ['code' => 'orthodontics', 'name' => 'Orthodontics'],
                ['code' => 'periodontology', 'name' => 'Periodontology'],
                ['code' => 'prosthodontics', 'name' => 'Prosthodontics'],
                ['code' => 'endodontics', 'name' => 'Endodontics'],
                ['code' => 'paed-dent', 'name' => 'Paediatric Dentistry'],
                ['code' => 'oral-medicine', 'name' => 'Oral Medicine'],
                ['code' => 'oral-path', 'name' => 'Oral & Maxillofacial Pathology'],
                ['code' => 'implantology', 'name' => 'Implantology'],
                ['code' => 'special-care-dent', 'name' => 'Special Care Dentistry'],
            ]],
            ['code' => 'anaes', 'name' => 'Anaesthesia & Critical Care', 'subs' => [
                ['code' => 'icu', 'name' => 'Intensive Care Medicine'],
                ['code' => 'pain-med', 'name' => 'Pain Medicine'],
                ['code' => 'cardiac-anaes', 'name' => 'Cardiac Anaesthesia'],
                ['code' => 'paed-anaes', 'name' => 'Paediatric Anaesthesia'],
                ['code' => 'obstetric-anaes', 'name' => 'Obstetric Anaesthesia'],
                ['code' => 'perioperative-med', 'name' => 'Perioperative Medicine'],
                ['code' => 'regional-anaes', 'name' => 'Regional Anaesthesia'],
                ['code' => 'neuro-anaes', 'name' => 'Neuro-anaesthesia'],
            ]],
            ['code' => 'rad', 'name' => 'Radiology & Diagnostic Imaging', 'subs' => [
                ['code' => 'interventional-rad', 'name' => 'Interventional Radiology'],
                ['code' => 'neuroradiology', 'name' => 'Neuroradiology'],
                ['code' => 'msk-rad', 'name' => 'Musculoskeletal Radiology'],
                ['code' => 'breast-imaging', 'name' => 'Breast Imaging'],
                ['code' => 'paed-rad', 'name' => 'Paediatric Radiology'],
                ['code' => 'nuclear-med', 'name' => 'Nuclear Medicine'],
                ['code' => 'cardiovascular-imaging', 'name' => 'Cardiovascular Imaging'],
                ['code' => 'oncologic-imaging', 'name' => 'Oncologic Imaging'],
                ['code' => 'emergency-rad', 'name' => 'Emergency Radiology'],
                ['code' => 'women-imaging', 'name' => "Women's Imaging"],
            ]],
            ['code' => 'path', 'name' => 'Pathology / Laboratory Medicine', 'subs' => [
                ['code' => 'histopathology', 'name' => 'Histopathology & Cytopathology'],
                ['code' => 'haem-transfusion', 'name' => 'Haematology & Blood Transfusion'],
                ['code' => 'clin-chemistry', 'name' => 'Clinical Chemistry'],
                ['code' => 'med-microbiology', 'name' => 'Medical Microbiology'],
                ['code' => 'immuno-serology', 'name' => 'Immunology & Serology'],
                ['code' => 'forensic-path', 'name' => 'Forensic Pathology'],
                ['code' => 'molecular-path', 'name' => 'Molecular Pathology'],
                ['code' => 'virology', 'name' => 'Virology'],
                ['code' => 'parasitology', 'name' => 'Parasitology'],
                ['code' => 'mycology', 'name' => 'Mycology'],
                ['code' => 'cytogenetics', 'name' => 'Cytogenetics'],
            ]],
            ['code' => 'em', 'name' => 'Emergency Medicine', 'subs' => [
                ['code' => 'pre-hospital', 'name' => 'Pre-hospital Care'],
                ['code' => 'em-critical-care', 'name' => 'Critical Care'],
                ['code' => 'toxicology', 'name' => 'Toxicology'],
                ['code' => 'paed-em', 'name' => 'Paediatric Emergency Medicine'],
                ['code' => 'disaster-med', 'name' => 'Disaster Medicine'],
                ['code' => 'retrieval-med', 'name' => 'Retrieval & Transport Medicine'],
            ]],
            ['code' => 'pmr', 'name' => 'Physical Medicine & Rehabilitation', 'subs' => [
                ['code' => 'physiotherapy', 'name' => 'Physiotherapy'],
                ['code' => 'occupational-therapy', 'name' => 'Occupational Therapy'],
                ['code' => 'speech-language', 'name' => 'Speech & Language Therapy'],
                ['code' => 'sports-rehab', 'name' => 'Sports Rehabilitation'],
                ['code' => 'spinal-injury', 'name' => 'Spinal Cord Injury Medicine'],
                ['code' => 'brain-injury', 'name' => 'Brain Injury Rehabilitation'],
                ['code' => 'cardiac-rehab', 'name' => 'Cardiac Rehabilitation'],
                ['code' => 'paed-rehab', 'name' => 'Paediatric Rehabilitation'],
            ]],
            ['code' => 'pub-health', 'name' => 'Public Health / Community Medicine', 'subs' => [
                ['code' => 'epidemiology', 'name' => 'Epidemiology'],
                ['code' => 'occ-med', 'name' => 'Occupational Medicine'],
                ['code' => 'health-mgmt', 'name' => 'Health Services Management'],
                ['code' => 'travel-tropical', 'name' => 'Travel & Tropical Medicine'],
                ['code' => 'env-health', 'name' => 'Environmental Health'],
                ['code' => 'health-promotion', 'name' => 'Health Promotion'],
                ['code' => 'global-health', 'name' => 'Global Health'],
            ]],
            ['code' => 'sports', 'name' => 'Sports Medicine', 'subs' => [
                ['code' => 'exercise-med', 'name' => 'Exercise Medicine'],
                ['code' => 'sports-injury', 'name' => 'Sports Injury Management'],
                ['code' => 'msk-med', 'name' => 'Musculoskeletal Medicine'],
            ]],
            ['code' => 'palliative', 'name' => 'Palliative Medicine', 'subs' => [
                ['code' => 'hospice', 'name' => 'Hospice Care'],
                ['code' => 'pain-symptom', 'name' => 'Pain & Symptom Control'],
                ['code' => 'paed-palliative', 'name' => 'Paediatric Palliative Care'],
                ['code' => 'bereavement', 'name' => 'Bereavement Support'],
            ]],
            ['code' => 'genetics', 'name' => 'Clinical Genetics', 'subs' => [
                ['code' => 'genetic-counselling', 'name' => 'Genetic Counselling'],
                ['code' => 'genomic-med', 'name' => 'Genomic Medicine'],
                ['code' => 'cancer-genetics', 'name' => 'Cancer Genetics'],
                ['code' => 'prenatal-genetics', 'name' => 'Prenatal Genetics'],
            ]],
            ['code' => 'repro', 'name' => 'Reproductive Medicine / Fertility', 'subs' => [
                ['code' => 'ivf', 'name' => 'IVF / Assisted Reproduction'],
                ['code' => 'fertility-preservation', 'name' => 'Fertility Preservation'],
                ['code' => 'recurrent-loss', 'name' => 'Recurrent Pregnancy Loss Clinic'],
            ]],
            ['code' => 'bariatric', 'name' => 'Bariatric & Metabolic Surgery', 'subs' => [
                ['code' => 'bariatric-surg', 'name' => 'Bariatric Surgery'],
                ['code' => 'metabolic-surg', 'name' => 'Metabolic Surgery'],
                ['code' => 'revisional-bariatric', 'name' => 'Revisional Bariatric Surgery'],
            ]],
            ['code' => 'forensic', 'name' => 'Forensic Medicine', 'subs' => [
                ['code' => 'clin-forensic', 'name' => 'Clinical Forensic Medicine'],
                ['code' => 'forensic-tox', 'name' => 'Forensic Toxicology'],
                ['code' => 'med-jurisprudence', 'name' => 'Medical Jurisprudence'],
            ]],
            ['code' => 'gum', 'name' => 'Genitourinary & Sexual Health Medicine', 'subs' => [
                ['code' => 'hiv-med', 'name' => 'HIV Medicine'],
                ['code' => 'sexual-health', 'name' => 'Sexual Health Services'],
            ]],
            ['code' => 'sleep', 'name' => 'Sleep Medicine', 'subs' => [
                ['code' => 'sleep-breathing', 'name' => 'Sleep-disordered Breathing'],
                ['code' => 'behavioural-sleep', 'name' => 'Behavioural Sleep Medicine'],
                ['code' => 'narcolepsy', 'name' => 'Narcolepsy & Hypersomnias'],
            ]],
            ['code' => 'aero', 'name' => 'Aerospace & Aviation Medicine', 'subs' => [
                ['code' => 'aircrew-standards', 'name' => 'Aircrew Medical Standards'],
                ['code' => 'aviation-physiology', 'name' => 'Aviation Physiology'],
            ]],
            ['code' => 'hyperbaric', 'name' => 'Hyperbaric & Wound Medicine', 'subs' => [
                ['code' => 'hbot', 'name' => 'Hyperbaric Oxygen Therapy'],
                ['code' => 'complex-wound', 'name' => 'Complex Wound Care'],
                ['code' => 'diving-med', 'name' => 'Diving & Underwater Medicine'],
            ]],
            ['code' => 'podiatry', 'name' => 'Podiatry & Foot Health', 'subs' => [
                ['code' => 'diabetic-foot', 'name' => 'Diabetic Foot Care'],
                ['code' => 'podiatric-surg', 'name' => 'Podiatric Surgery'],
                ['code' => 'biomechanics', 'name' => 'Biomechanics & Orthotics'],
            ]],
            ['code' => 'nutrition', 'name' => 'Nutrition & Dietetics', 'subs' => [
                ['code' => 'clin-nutrition', 'name' => 'Clinical Nutrition'],
                ['code' => 'enteral-parenteral', 'name' => 'Enteral & Parenteral Nutrition'],
                ['code' => 'weight-mgmt', 'name' => 'Weight Management'],
            ]],
            ['code' => 'midwifery', 'name' => 'Midwifery', 'subs' => [
                ['code' => 'antenatal', 'name' => 'Antenatal Care'],
                ['code' => 'postnatal', 'name' => 'Postnatal Care'],
                ['code' => 'lactation', 'name' => 'Lactation Consultancy'],
            ]],
            ['code' => 'optometry', 'name' => 'Optometry & Vision Sciences', 'subs' => [
                ['code' => 'contact-lens', 'name' => 'Contact Lens Practice'],
                ['code' => 'low-vision', 'name' => 'Low Vision Rehabilitation'],
            ]],
            ['code' => 'clin-psych', 'name' => 'Clinical Psychology & Counselling', 'subs' => [
                ['code' => 'clinical-psych', 'name' => 'Clinical Psychology'],
                ['code' => 'counselling-psych', 'name' => 'Counselling Psychology'],
                ['code' => 'behavioural-therapy', 'name' => 'Behavioural Therapy'],
            ]],
        ];

        $order = 1;
        foreach ($tree as $spec) {
            $parent = Specialty::firstOrCreate(
                ['company_id' => $company->id, 'code' => $spec['code']],
                ['name' => $spec['name'], 'level' => 'specialty', 'display_order' => $order++]
            );

            foreach ($spec['subs'] as $subOrder => $sub) {
                Specialty::firstOrCreate(
                    ['company_id' => $company->id, 'code' => $sub['code']],
                    [
                        'name' => $sub['name'],
                        'level' => 'sub_specialty',
                        'parent_id' => $parent->id,
                        'display_order' => $subOrder + 1,
                    ]
                );
            }
        }
    }
}
