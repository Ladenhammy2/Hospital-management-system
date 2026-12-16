<?php

namespace App\Services;

use App\Models\IdType;
use App\Models\NumberSequence;
use App\Models\Patient;
use App\Models\Setting;
use App\Support\TenantContext;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * B1.1 — patient registration business rules (K-4): the configurable
 * minimum data set, the pre-save duplicate check, estimated-age DOB
 * derivation, atomic MRN allocation and photo upload all live here so
 * every caller (form, walk-in, import) gets identical behaviour.
 */
class PatientRegistrationService
{
    /** Spec default minimum data set — adjustable via
     *  setting `patients.required_fields` (configurable per spec). */
    public const DEFAULT_REQUIRED = [
        'first_name', 'last_name', 'gender_id', 'phone',
        'location_id', 'patient_category_id',
        'nok_name', 'nok_relationship_id', 'nok_phone',
    ];

    protected const PHONE_PATTERN = '/^\+?[0-9][0-9\s\-().]{5,20}$/';

    public static function requiredFields(?int $companyId = null): array
    {
        $fields = Setting::get('patients.required_fields', static::DEFAULT_REQUIRED, $companyId);

        if (is_string($fields)) {
            $fields = json_decode($fields, true) ?? [];
        }

        return is_array($fields) && $fields !== [] ? $fields : static::DEFAULT_REQUIRED;
    }

    /** 'required' or 'nullable' per the configured minimum data set. */
    protected function req(?int $companyId, string $field): string
    {
        return in_array($field, static::requiredFields($companyId), true)
            ? 'required' : 'nullable';
    }

    /** Server-side rules (V-1). Every link is exists-validated inside
     *  the actor's company so cross-tenant ids are rejected. */
    public function rules(?int $companyId): array
    {
        $exists = function (string $table) use ($companyId) {
            $rule = Rule::exists($table, 'id');
            if ($companyId) {
                $rule->where('company_id', $companyId);
            }

            return $rule;
        };
        $req = fn (string $f) => $this->req($companyId, $f);

        return [
            'title_id' => ['nullable', 'integer', $exists('titles')],
            'first_name' => [$req('first_name'), 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'last_name' => [$req('last_name'), 'string', 'max:60'],
            'gender_id' => [$req('gender_id'), 'integer', $exists('genders')],
            'dob' => ['nullable', 'date',
                'required_without_all:estimated_age_years,estimated_age_months',
                'before_or_equal:today', 'after_or_equal:'.today()->subYears(130)->toDateString()],
            'estimated_age_years' => ['nullable', 'integer', 'min:0', 'max:130'],
            'estimated_age_months' => ['nullable', 'integer', 'min:0', 'max:11'],
            'phone' => [$req('phone'), 'string', 'max:30', 'regex:'.static::PHONE_PATTERN],
            'alt_phone' => ['nullable', 'string', 'max:30', 'regex:'.static::PHONE_PATTERN],
            'email' => ['nullable', 'email', 'max:190'],
            'id_type_id' => ['nullable', 'integer', $exists('id_types'), 'required_with:id_number'],
            'id_number' => ['nullable', 'string', 'max:60', 'required_with:id_type_id'],
            'nationality_id' => ['nullable', 'integer', $exists('nationalities')],
            'ethnic_group_id' => ['nullable', 'integer', $exists('ethnic_groups')],
            'religion_id' => ['nullable', 'integer', $exists('religions')],
            'marital_status_id' => ['nullable', 'integer', $exists('marital_statuses')],
            'occupation_id' => ['nullable', 'integer', $exists('occupations')],
            'education_level_id' => ['nullable', 'integer', $exists('education_levels')],
            'language_id' => ['nullable', 'integer', $exists('languages')],
            'location_id' => [$req('location_id'), 'integer', $exists('locations')],
            'landmark' => ['nullable', 'string', 'max:190'],
            'blood_group_id' => ['nullable', 'integer', $exists('blood_groups')],
            'patient_category_id' => [$req('patient_category_id'), 'integer', $exists('patient_categories')],
            'referral_source_id' => ['nullable', 'integer', $exists('referral_sources')],
            'nok_name' => [$req('nok_name'), 'string', 'max:100'],
            'nok_relationship_id' => [$req('nok_relationship_id'), 'integer', $exists('relationship_types')],
            'nok_phone' => [$req('nok_phone'), 'string', 'max:30', 'regex:'.static::PHONE_PATTERN],
            'is_unidentified' => ['boolean'],
            'allow_duplicate' => ['boolean'],
            'photo' => ['nullable', 'file', 'max:5120'],
        ];
    }

    /** Duplicate candidates inside the company: same name+DOB, same
     *  primary phone, or the same unique ID number. Runs before save
     *  per spec; the caller decides whether to confirm or abandon. */
    public function findDuplicates(int $companyId, array $data, ?int $ignoreId = null): Collection
    {
        $query = Patient::withoutCompanyScope(fn () => Patient::query()
            ->where('company_id', $companyId)->whereNull('merged_into_id')
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->where(function ($q) use ($data) {
                $name = mb_strtolower($this->normaliseName(($data['first_name'] ?? '').' '.($data['last_name'] ?? '')));

                if (! empty($data['id_number']) && ! empty($data['id_type_id'])) {
                    $q->where('id_number', $data['id_number'])
                        ->where('id_type_id', $data['id_type_id']);
                }
                if (! empty($data['phone'])) {
                    $q->orWhere('phone', $data['phone']);
                }
                if (! empty($data['dob'])) {
                    $q->orWhere(fn ($s) => $s
                        ->whereRaw("LOWER(CONCAT(first_name, ' ', last_name)) = ?", [$name])
                        ->whereDate('dob', $data['dob']));
                }
            }));

        return $query->limit(5)->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'dob', 'phone']);
    }

    /**
     * Validate domain rules that need the database (ID pattern and
     * unique-ID block), run the duplicate check, then create the
     * patient atomically with its MRN in one transaction.
     *
     * @throws ValidationException
     */
    public function register(array $data, ?UploadedFile $photo = null): Patient
    {
        $companyId = TenantContext::companyId();
        $branchId = TenantContext::branchId();

        if (! $companyId || ! $branchId) {
            // S-1 deny by default — a patient is facility-owned (D-4).
            throw ValidationException::withMessages([
                'facility' => 'Your account has no facility assigned; a patient cannot be registered.',
            ]);
        }

        $this->checkIdConstraints($companyId, $data);

        // Resolve the DOB once — the duplicate check must see the
        // derived date when only an estimated age was supplied.
        [$dob, $dobEstimated] = $this->resolveDob($data);

        if (empty($data['allow_duplicate'])) {
            $duplicates = $this->findDuplicates($companyId, array_merge($data, ['dob' => $dob]));
            if ($duplicates->isNotEmpty()) {
                // One joined message — the page splits it into a list.
                throw ValidationException::withMessages([
                    'duplicates' => $duplicates->map(fn (Patient $p) =>
                        "Possible duplicate: {$p->mrn} — {$p->fullName()}".
                        ($p->dob ? ', '.$p->dob->toDateString() : '').
                        ($p->phone ? ", {$p->phone}" : '')
                    )->implode("\n"),
                ]);
            }
        }

        return DB::transaction(function () use ($data, $photo, $companyId, $branchId, $dob, $dobEstimated) {
            $mrn = NumberSequence::next($companyId, 'MRN');

            $photoPath = $photo ? DocumentUploadService::store($photo, 'patient-photos') : null;

            $patient = new Patient;
            $patient->branch_id = $branchId; // server-derived scope (S-2)
            $patient->forceFill([
                'mrn' => $mrn,
                'registered_at' => now(),
            ]);
            $patient->fill([
                'title_id' => $data['title_id'] ?? null,
                'first_name' => $this->normaliseName($data['first_name'] ?? ''),
                'middle_name' => isset($data['middle_name']) ? $this->normaliseName($data['middle_name']) : null,
                'last_name' => $this->normaliseName($data['last_name'] ?? ''),
                'gender_id' => $data['gender_id'],
                'dob' => $dob,
                'dob_estimated' => $dobEstimated,
                'estimated_age_years' => $dobEstimated ? ($data['estimated_age_years'] ?? null) : null,
                'estimated_age_months' => $dobEstimated ? ($data['estimated_age_months'] ?? null) : null,
                'phone' => trim($data['phone']),
                'alt_phone' => isset($data['alt_phone']) ? trim($data['alt_phone']) : null,
                'email' => $data['email'] ?? null,
                'id_type_id' => $data['id_type_id'] ?? null,
                'id_number' => isset($data['id_number']) ? trim($data['id_number']) : null,
                'nationality_id' => $data['nationality_id'] ?? null,
                'ethnic_group_id' => $data['ethnic_group_id'] ?? null,
                'religion_id' => $data['religion_id'] ?? null,
                'marital_status_id' => $data['marital_status_id'] ?? null,
                'occupation_id' => $data['occupation_id'] ?? null,
                'education_level_id' => $data['education_level_id'] ?? null,
                'language_id' => $data['language_id'] ?? null,
                'location_id' => $data['location_id'],
                'landmark' => isset($data['landmark']) ? trim($data['landmark']) : null,
                'blood_group_id' => $data['blood_group_id'] ?? null,
                'patient_category_id' => $data['patient_category_id'],
                'referral_source_id' => $data['referral_source_id'] ?? null,
                'nok_name' => $this->normaliseName($data['nok_name'] ?? ''),
                'nok_relationship_id' => $data['nok_relationship_id'],
                'nok_phone' => trim($data['nok_phone']),
                'is_unidentified' => ! empty($data['is_unidentified']),
                'photo_path' => $photoPath,
            ]);
            $patient->save();

            AuditLogger::record('create', $patient, new: $this->audited($patient),
                module: 'patients', pageKey: 'B1.1');

            return $patient;
        });
    }

    /**
     * Update a patient's demographics (B1.3, edit capability). Identity
     * fields — MRN, registered_at, branch, status, merge links — are
     * never touched here. The category is also read-only on this path:
     * changes route through B1.9's audited/approved flow (S-6). Same
     * duplicate/ID guards as registration.
     *
     * @throws ValidationException
     */
    public function update(Patient $patient, array $data, ?UploadedFile $photo = null): Patient
    {
        if ($patient->merged_into_id) {
            throw ValidationException::withMessages([
                'mrn' => 'This record was merged into another patient and can no longer be edited.',
            ]);
        }

        $this->checkIdConstraints($patient->company_id, $data, $patient->id);

        [$dob, $dobEstimated] = $this->resolveDob($data);

        if (empty($data['allow_duplicate'])) {
            $duplicates = $this->findDuplicates($patient->company_id, array_merge($data, ['dob' => $dob]), $patient->id);
            if ($duplicates->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'duplicates' => $duplicates->map(fn (Patient $p) =>
                        "Possible duplicate: {$p->mrn} — {$p->fullName()}".
                        ($p->dob ? ', '.$p->dob->toDateString() : '').
                        ($p->phone ? ", {$p->phone}" : '')
                    )->implode("\n"),
                ]);
            }
        }

        return DB::transaction(function () use ($patient, $data, $photo, $dob, $dobEstimated) {
            $old = $this->audited($patient);

            $oldPhoto = $patient->photo_path;
            if ($photo) {
                $patient->photo_path = DocumentUploadService::store($photo, 'patient-photos');
            }

            $patient->fill([
                'title_id' => $data['title_id'] ?? null,
                'first_name' => $this->normaliseName($data['first_name'] ?? ''),
                'middle_name' => isset($data['middle_name']) ? $this->normaliseName($data['middle_name']) : null,
                'last_name' => $this->normaliseName($data['last_name'] ?? ''),
                'gender_id' => $data['gender_id'],
                'dob' => $dob,
                'dob_estimated' => $dobEstimated,
                'estimated_age_years' => $dobEstimated ? ($data['estimated_age_years'] ?? null) : null,
                'estimated_age_months' => $dobEstimated ? ($data['estimated_age_months'] ?? null) : null,
                'phone' => trim($data['phone']),
                'alt_phone' => isset($data['alt_phone']) ? trim($data['alt_phone']) : null,
                'email' => $data['email'] ?? null,
                'id_type_id' => $data['id_type_id'] ?? null,
                'id_number' => isset($data['id_number']) ? trim($data['id_number']) : null,
                'nationality_id' => $data['nationality_id'] ?? null,
                'ethnic_group_id' => $data['ethnic_group_id'] ?? null,
                'religion_id' => $data['religion_id'] ?? null,
                'marital_status_id' => $data['marital_status_id'] ?? null,
                'occupation_id' => $data['occupation_id'] ?? null,
                'education_level_id' => $data['education_level_id'] ?? null,
                'language_id' => $data['language_id'] ?? null,
                'location_id' => $data['location_id'],
                'landmark' => isset($data['landmark']) ? trim($data['landmark']) : null,
                'blood_group_id' => $data['blood_group_id'] ?? null,
                // patient_category_id is NOT fillable here — B1.9 owns
                // category changes (audited, optionally approved).
                'referral_source_id' => $data['referral_source_id'] ?? null,
                'nok_name' => $this->normaliseName($data['nok_name'] ?? ''),
                'nok_relationship_id' => $data['nok_relationship_id'],
                'nok_phone' => trim($data['nok_phone']),
                'is_unidentified' => ! empty($data['is_unidentified']),
            ]);
            $patient->save();

            // The replaced photo is removed outside the transaction —
            // a rolled-back write would otherwise lose the old file's
            // reference AND the file.
            if ($oldPhoto && $oldPhoto !== $patient->photo_path) {
                \Illuminate\Support\Facades\Storage::disk('private')->delete($oldPhoto);
            }

            AuditLogger::record('update', $patient, old: $old, new: $this->audited($patient),
                module: 'patients', pageKey: 'B1.3');

            return $patient;
        });
    }

    /** Spec: ID number validated against the ID type's pattern, and a
     *  type flagged must_be_unique blocks a number already registered. */
    protected function checkIdConstraints(int $companyId, array $data, ?int $ignoreId = null): void
    {
        $errors = [];

        if (! empty($data['id_type_id']) && ! empty($data['id_number'])) {
            $type = IdType::withoutCompanyScope(fn () => IdType::query()
                ->where('company_id', $companyId)->find($data['id_type_id']));

            if ($type) {
                $number = trim($data['id_number']);
                $pattern = trim((string) $type->format_pattern);

                if ($pattern !== '' && @preg_match('/'.$pattern.'/', $number) !== 1) {
                    $errors['id_number'] = "The ID number does not match the {$type->name} format".
                        ($type->example ? " (e.g. {$type->example})" : '').'.';
                }

                if ($type->must_be_unique) {
                    $used = Patient::withoutCompanyScope(fn () => Patient::query()
                        ->where('company_id', $companyId)->whereNull('merged_into_id')
                        ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                        ->where('id_type_id', $type->id)->where('id_number', $number)
                        ->exists());
                    if ($used) {
                        $errors['id_number'] = "This {$type->name} number is already registered to another patient.";
                    }
                }
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Estimated age derives a DOB flagged estimated (D-6, spec). */
    protected function resolveDob(array $data): array
    {
        if (! empty($data['dob'])) {
            return [Carbon::parse($data['dob'])->toDateString(), false];
        }

        $years = (int) ($data['estimated_age_years'] ?? 0);
        $months = (int) ($data['estimated_age_months'] ?? 0);
        if ($years === 0 && $months === 0) {
            return [null, false];
        }

        return [today()->subYears($years)->subMonths($months)->toDateString(), true];
    }

    /** Trim + collapse inner spaces + case-normalise (spec). */
    protected function normaliseName(string $name): string
    {
        return mb_convert_case(trim((string) preg_replace('/\s+/', ' ', $name)), MB_CASE_TITLE, 'UTF-8');
    }

    protected function audited(Patient $p): array
    {
        return $p->only([
            'mrn', 'registered_at', 'is_unidentified', 'first_name', 'middle_name', 'last_name',
            'title_id', 'gender_id', 'dob', 'dob_estimated', 'estimated_age_years',
            'estimated_age_months', 'phone', 'alt_phone', 'email', 'id_type_id', 'id_number',
            'nationality_id', 'ethnic_group_id', 'religion_id', 'marital_status_id',
            'occupation_id', 'education_level_id', 'language_id', 'location_id', 'landmark',
            'blood_group_id', 'patient_category_id', 'referral_source_id',
            'nok_name', 'nok_relationship_id', 'nok_phone',
        ]) + [
            'gender' => $p->gender?->name,
            'category' => $p->category?->name,
            'location' => $p->location?->name,
            'photo' => $p->photo_path !== null,
        ];
    }
}
