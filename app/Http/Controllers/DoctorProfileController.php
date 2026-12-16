<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\DoctorProfile;
use App\Models\ProfessionalCouncil;
use App\Models\Room;
use App\Models\Specialty;
use App\Models\Staff;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/** A3.4 — Doctor profiles: the clinical layer on a staff record that
 *  appointments (B2.x) book against. Shared CRUD lives in
 *  MasterController. Served under /doctors. Like staff, names are NOT
 *  unique — the provider code is the identity. */
class DoctorProfileController extends MasterController
{
    protected function modelClass(): string
    {
        return DoctorProfile::class;
    }

    protected function component(): string
    {
        return 'DoctorProfiles';
    }

    protected function routeBase(): string
    {
        return 'doctors.profiles';
    }

    protected function pageKey(): string
    {
        return 'A3.4';
    }

    protected function extraKeys(): array
    {
        return [
            'staff_id', 'specialty_id', 'sub_specialty_id', 'council_id',
            'registration_number', 'consultation_fee', 'clinic_id', 'room_id',
            'can_order', 'can_prescribe', 'has_admitting_rights',
        ];
    }

    /** Profiles mirror people — names repeat; the provider code is the
     *  identity (same as staff). */
    protected function commonRules(?int $companyId, ?int $ignoreId = null): array
    {
        $rules = parent::commonRules($companyId, $ignoreId);
        $rules['name'] = ['required', 'string', 'max:150'];

        return $rules;
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $scope = fn (string $table) => Rule::exists($table, 'id')
            ->when($companyId, fn ($r) => $r->where('company_id', $companyId));
        $unique = fn (string $column) => Rule::unique('doctor_profiles', $column)
            ->when($companyId, fn ($r) => $r->where('company_id', $companyId))
            ->ignore($ignoreId);

        return [
            'staff_id' => ['required', 'integer', $scope('staff'),
                $unique('staff_id'),
                fn (string $attribute, $value, Closure $fail) => $this->checkClinical($value, $fail)],
            'specialty_id' => ['required', 'integer', $scope('specialties'),
                fn (string $attribute, $value, Closure $fail) => $this->checkSpecialtyLevel($value, $fail)],
            'sub_specialty_id' => ['nullable', 'integer', $scope('specialties'),
                fn (string $attribute, $value, Closure $fail) => $this->checkSubSpecialty($value, $fail)],
            'council_id' => ['nullable', 'integer', $scope('professional_councils')],
            'registration_number' => ['nullable', 'string', 'max:50', $unique('registration_number')],
            'consultation_fee' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'clinic_id' => ['nullable', 'integer', $scope('clinics')],
            'room_id' => ['nullable', 'integer', $scope('rooms'),
                fn (string $attribute, $value, Closure $fail) => $this->checkRoomClinic($value, $fail)],
            'can_order' => ['boolean'],
            'can_prescribe' => ['boolean'],
            'has_admitting_rights' => ['boolean'],
        ];
    }

    /** Only staff whose designation is clinical may carry a profile. */
    private function checkClinical($value, Closure $fail): void
    {
        $staff = Staff::find($value);
        if ($staff && ! $staff->isClinical()) {
            $fail('Only staff with a clinical designation may hold a doctor profile.');
        }
    }

    /** The primary specialty must be a top-level row — sub-specialties
     *  belong in sub_specialty_id. */
    private function checkSpecialtyLevel($value, Closure $fail): void
    {
        if (Specialty::find($value)?->level === 'sub_specialty') {
            $fail('The specialty must be a top-level specialty, not a sub-specialty.');
        }
    }

    /** A sub-specialty must be a child of the chosen specialty. */
    private function checkSubSpecialty($value, Closure $fail): void
    {
        $sub = Specialty::find($value);
        if (! $sub) {
            return;
        }
        if ($sub->level !== 'sub_specialty') {
            $fail('The sub-specialty must be a sub-specialty row.');

            return;
        }
        $parent = request('specialty_id');
        if ($parent && (int) $sub->parent_id !== (int) $parent) {
            $fail('The sub-specialty must belong to the chosen specialty.');
        }
    }

    /** A default room must sit inside the chosen default clinic. */
    private function checkRoomClinic($value, Closure $fail): void
    {
        $clinicId = request('clinic_id');
        if (! $value || ! $clinicId) {
            return;
        }
        if ((int) Room::find($value)?->clinic_id !== (int) $clinicId) {
            $fail('The room must belong to the chosen clinic.');
        }
    }

    protected function props(): array
    {
        return [
            'staffOptions' => Staff::query()->where('active', true)
                ->whereHas('designation', fn ($q) => $q->where('is_clinical', true))
                ->with('doctorProfile:id,staff_id')
                ->orderBy('name')->get(['id', 'name', 'code'])
                ->map(fn (Staff $s) => [
                    'id' => $s->id,
                    'name' => "{$s->name} ({$s->code})".($s->doctorProfile ? ' — has profile' : ''),
                ])->all(),
            'specialtyOptions' => Specialty::query()->where('active', true)
                ->level('specialty')->orderBy('name')->get(['id', 'name']),
            'subSpecialtyOptions' => Specialty::query()->where('active', true)
                ->level('sub_specialty')->orderBy('name')->get(['id', 'name', 'parent_id']),
            'councilOptions' => ProfessionalCouncil::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'clinicOptions' => Clinic::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'roomOptions' => Room::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'clinic_id']),
        ];
    }

    protected function indexRelations(): array
    {
        return [
            'facilities:id,name', 'staff:id,name,code', 'specialty:id,name',
            'subSpecialty:id,name', 'council:id,name', 'clinic:id,name',
        ];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'staff_name' => $model->staff?->name,
            'specialty_label' => $model->specialtyLabel(),
            'council_name' => $model->council?->name,
            'clinic_name' => $model->clinic?->name,
            'rights_label' => collect([
                $model->can_order ? 'Orders' : null,
                $model->can_prescribe ? 'Prescribes' : null,
                $model->has_admitting_rights ? 'Admits' : null,
            ])->filter()->implode(' · '),
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'staff' => $model->staff()->first()?->name,
            'specialty' => $model->specialty()->first()?->name,
            'sub_specialty' => $model->subSpecialty()->first()?->name,
            'council' => $model->council()->first()?->name,
            'clinic' => $model->clinic()->first()?->name,
            'room' => $model->room()->first()?->name,
        ];
    }

    protected function exportColumns(): array
    {
        return ['staff', 'specialty', 'sub_specialty', 'council', 'clinic', 'room'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'staff' => $model->staff?->name,
            'specialty' => $model->specialty?->name,
            'sub_specialty' => $model->subSpecialty?->name,
            'council' => $model->council?->name,
            'clinic' => $model->clinic?->name,
            'room' => $model->room?->name,
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $text = fn (string $key) => trim((string) ($row[$key] ?? '')) ?: null;
        $resolve = function (string $class, string $label, ?string $column = null) use ($row, $text, &$errors) {
            $name = $text(strtolower($label));
            if ($name === null) {
                return null;
            }
            $found = $class::query()->where($column ?? 'name', $name)->first();
            if (! $found) {
                $errors[] = "Unknown {$label} “{$name}”.";
            }

            return $found?->id;
        };

        $subName = $text('sub_specialty');
        $subId = null;
        if ($subName !== null) {
            $sub = Specialty::query()->where('name', $subName)
                ->level('sub_specialty')->first();
            if (! $sub) {
                $errors[] = "Unknown sub-specialty “{$subName}”.";
            } else {
                $subId = $sub->id;
            }
        }

        return [
            'staff_id' => $resolve(Staff::class, 'Staff', 'code'),
            'specialty_id' => $resolve(Specialty::class, 'Specialty'),
            'sub_specialty_id' => $subId,
            'council_id' => $resolve(ProfessionalCouncil::class, 'Council'),
            'registration_number' => $text('registration_number'),
            'consultation_fee' => $text('consultation_fee'),
            'clinic_id' => $resolve(Clinic::class, 'Clinic'),
            'room_id' => $resolve(Room::class, 'Room'),
            'can_order' => filter_var($row['can_order'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'can_prescribe' => filter_var($row['can_prescribe'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'has_admitting_rights' => filter_var($row['has_admitting_rights'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Doctor profile',
            'title' => 'Doctor Profiles',
            'description' => 'The clinical layer on a staff record — specialty, council registration, consultation fee, default clinic/room and ordering rights. Appointments book against these profiles.',
            'columns' => [
                ['key' => 'staff_name', 'header' => 'Staff'],
                ['key' => 'specialty_label', 'header' => 'Specialty'],
                ['key' => 'council_name', 'header' => 'Council'],
                ['key' => 'clinic_name', 'header' => 'Default clinic'],
                ['key' => 'consultation_fee', 'header' => 'Fee', 'type' => 'money'],
                ['key' => 'rights_label', 'header' => 'Rights'],
            ],
            'fields' => [
                ['name' => 'staff_id', 'label' => 'Staff member', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'staffOptions', 'span' => 'half',
                    'hint' => 'Clinical staff only — one profile each'],
                ['name' => 'specialty_id', 'label' => 'Specialty', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'specialtyOptions', 'span' => 'half'],
                ['name' => 'sub_specialty_id', 'label' => 'Sub-specialty', 'type' => 'select',
                    'optionsKey' => 'subSpecialtyOptions', 'dependsOn' => 'specialty_id',
                    'span' => 'half', 'hint' => 'Filtered by the specialty above'],
                ['name' => 'council_id', 'label' => 'Registration body', 'type' => 'select',
                    'optionsKey' => 'councilOptions', 'span' => 'half'],
                ['name' => 'registration_number', 'label' => 'Registration number', 'type' => 'text',
                    'span' => 'half', 'hint' => 'Council reg. no. — unique per company'],
                ['name' => 'consultation_fee', 'label' => 'Consultation fee', 'type' => 'number',
                    'span' => 'half', 'placeholder' => '0.00'],
                ['name' => 'clinic_id', 'label' => 'Default clinic', 'type' => 'select',
                    'optionsKey' => 'clinicOptions', 'span' => 'half'],
                ['name' => 'room_id', 'label' => 'Default room', 'type' => 'select',
                    'optionsKey' => 'roomOptions', 'dependsOn' => 'clinic_id', 'matchKey' => 'clinic_id',
                    'span' => 'half', 'hint' => 'Filtered by the clinic above'],
                ['name' => 'can_order', 'label' => 'Can order labs / imaging', 'type' => 'checkbox',
                    'span' => 'inline'],
                ['name' => 'can_prescribe', 'label' => 'Can prescribe', 'type' => 'checkbox',
                    'span' => 'inline'],
                ['name' => 'has_admitting_rights', 'label' => 'Admitting rights', 'type' => 'checkbox',
                    'span' => 'inline'],
            ],
            'importColumns' => 'code, name, staff, specialty, sub_specialty, council, registration_number, consultation_fee, clinic, room, can_order, can_prescribe, has_admitting_rights, description, display_order, active, facilities',
        ];
    }
}
