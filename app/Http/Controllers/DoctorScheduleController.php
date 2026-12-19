<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\DoctorProfile;
use App\Models\DoctorSchedule;
use App\Models\Room;
use App\Models\ShiftDefinition;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** A3.5 — Doctor schedules: recurring weekly availability blocks that
 *  B2.x appointment booking computes from. Shared CRUD lives in
 *  MasterController. Served under /doctors. Names auto-derive
 *  ("Dr. X · Mon 08:00–14:00 @ Clinic") when left blank. */
class DoctorScheduleController extends MasterController
{
    protected function modelClass(): string
    {
        return DoctorSchedule::class;
    }

    protected function component(): string
    {
        return 'DoctorSchedules';
    }

    protected function routeBase(): string
    {
        return 'doctors.schedules';
    }

    protected function pageKey(): string
    {
        return 'A3.5';
    }

    protected function extraKeys(): array
    {
        return [
            'doctor_profile_id', 'day_of_week', 'shift_definition_id',
            'start_time', 'end_time', 'slot_length_minutes', 'clinic_id',
            'room_id', 'valid_from', 'valid_to', 'skip_holidays',
        ];
    }

    /** The display name derives from doctor+day+window — optional. */
    protected function commonRules(?int $companyId, ?int $ignoreId = null): array
    {
        $rules = parent::commonRules($companyId, $ignoreId);
        $rules['name'] = ['nullable', 'string', 'max:150'];

        return $rules;
    }

    /** `days` is a form-only field — store() expands it into one row
     *  per selected day; it is never a model column. */
    protected function exceptKeys(): array
    {
        return ['facility_ids', 'days'];
    }

    /** One schedule row per selected day — all-or-nothing inside one
     *  transaction. Every day clears the same overlap rule the single-
     *  day save enforces BEFORE anything writes; each row derives its
     *  own name ("Dr. X · Mon 08:00–14:00 @ Clinic") and code —
     *  a typed code on a multi-day create is suffixed "-D{day}". */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate($this->rules($request));
        $data['display_order'] ??= 0;
        $companyId = $request->user()->company_id;

        $days = collect($data['days'] ?? [$data['day_of_week']])
            ->filter(fn ($d) => $d !== null && $d !== '')
            ->map(fn ($d) => (int) $d)->unique()->sort()->values();
        $typed = trim((string) ($data['code'] ?? ''));

        $created = DB::transaction(function () use ($data, $days, $typed, $companyId) {
            foreach ($days as $day) {
                $this->assertNoOverlap($data, $day);
            }

            return $days->map(function ($day) use ($data, $days, $typed, $companyId) {
                $row = $data;
                $row['day_of_week'] = $day;
                $row['code'] = $typed === ''
                    ? $this->nextCode($companyId)
                    : ($days->count() > 1 ? mb_substr($typed, 0, 26).'-D'.$day : $typed);

                $model = $this->modelClass()::create(collect($row)->except($this->exceptKeys())->all());
                $model->facilities()->sync($row['facility_ids'] ?? []);
                $this->afterSave($model, $row);

                AuditLogger::record('create', $model, new: $this->audited($model),
                    module: $this->module, pageKey: $this->pageKey());

                return $model;
            });
        });

        return redirect()->route($this->routeBase())->with('success',
            $created->count() === 1
                ? "{$this->meta()['singular']} {$created->first()->name} created."
                : "{$created->count()} schedules created — one per day.");
    }

    protected function extraRules(?int $companyId, ?int $ignoreId = null): array
    {
        $scope = fn (string $table) => Rule::exists($table, 'id')
            ->when($companyId, fn ($r) => $r->where('company_id', $companyId));

        $creating = $ignoreId === null;

        return [
            'doctor_profile_id' => ['required', 'integer', $scope('doctor_profiles'),
                fn (string $attribute, $value, Closure $fail) => $this->checkOverlap($ignoreId, $fail)],
            // Create accepts `days[]` (one row per day) or a single
            // `day_of_week` (CSV import); update edits one row's day.
            'day_of_week' => $creating
                ? ['nullable', 'integer', 'between:0,6', 'required_without:days']
                : ['required', 'integer', 'between:0,6'],
            'days' => $creating
                ? ['nullable', 'array', 'required_without:day_of_week']
                : ['nullable', 'array'],
            'days.*' => ['integer', 'between:0,6'],
            'shift_definition_id' => ['nullable', 'integer', $scope('shift_definitions')],
            'start_time' => ['nullable', 'required_without:shift_definition_id', 'date_format:H:i'],
            'end_time' => ['nullable', 'required_without:shift_definition_id', 'date_format:H:i', 'different:start_time'],
            'slot_length_minutes' => ['required', 'integer', 'min:5', 'max:240'],
            'clinic_id' => ['required', 'integer', $scope('clinics')],
            'room_id' => ['nullable', 'integer', $scope('rooms'),
                fn (string $attribute, $value, Closure $fail) => $this->checkRoomClinic($value, $fail)],
            'valid_from' => ['nullable', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'skip_holidays' => ['boolean'],
        ];
    }

    /** A default room must sit inside the chosen clinic. */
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

    /** Same doctor + same day: refuse windows that intersect in time
     *  AND in their validity range — a doctor can't be in two places.
     *  Overnight windows resolve via endMinutes (+1440). */
    private function checkOverlap(?int $ignoreId, Closure $fail): void
    {
        $req = request();
        $day = $req->input('day_of_week');
        if ($day === null || $day === '') {
            return;
        }

        [$start, $end] = $this->resolveWindow($req->input('shift_definition_id'),
            $req->input('start_time'), $req->input('end_time'));
        if ($start === null || $end === null) {
            return; // other rules flag the missing window
        }

        $clash = $this->overlapClash($req->integer('doctor_profile_id'), $day,
            $start, $end, $req->input('valid_from'), $req->input('valid_to'), $ignoreId);

        if ($clash) {
            $fail("Overlaps {$clash->dayLabel()} {$clash->windowLabel()} — the doctor can't be in two places at once.");
        }
    }

    /** The shared clash query — used by the field rule (single-day
     *  save) and by store() once per selected day. */
    private function overlapClash(int $doctorId, $day, int $start, int $end, $from, $to, ?int $ignoreId): ?DoctorSchedule
    {
        return DoctorSchedule::query()
            ->where('doctor_profile_id', $doctorId)
            ->where('day_of_week', $day)
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->get()
            ->first(fn (DoctorSchedule $s) => $s->startMinutes() !== null
                && $s->endMinutes() !== null
                && $s->startMinutes() < $end && $start < $s->endMinutes()
                && (! $s->valid_from || ! $to || $s->valid_from->toDateString() <= $to)
                && (! $s->valid_to || ! $from || $s->valid_to->toDateString() >= $from));
    }

    /** Multi-day create — the same overlap rule the field closure runs,
     *  checked once per selected day BEFORE any row writes (the caller's
     *  transaction makes the whole batch all-or-nothing). */
    private function assertNoOverlap(array $data, int $day): void
    {
        [$start, $end] = $this->resolveWindow($data['shift_definition_id'] ?? null,
            $data['start_time'] ?? null, $data['end_time'] ?? null);
        if ($start === null || $end === null) {
            return;
        }

        $clash = $this->overlapClash((int) $data['doctor_profile_id'], $day, $start, $end,
            $data['valid_from'] ?? null, $data['valid_to'] ?? null, null);

        if ($clash) {
            throw ValidationException::withMessages([
                'days' => [DoctorSchedule::DAYS[$day]." overlaps {$clash->dayLabel()} {$clash->windowLabel()} — the doctor can't be in two places at once."],
            ]);
        }
    }

    /** [startMin, endMin] for the request's window — shift wins over
     *  explicit times; end <= start wraps past midnight. */
    private function resolveWindow($shiftId, ?string $start, ?string $end): array
    {
        if ($shiftId) {
            $shift = ShiftDefinition::find($shiftId);
            if (! $shift) {
                return [null, null];
            }
            $start = $shift->start_time;
            $end = $shift->end_time;
        }

        if (! $start || ! $end) {
            return [null, null];
        }

        $s = (int) substr((string) $start, 0, 2) * 60 + (int) substr((string) $start, 3, 2);
        $e = (int) substr((string) $end, 0, 2) * 60 + (int) substr((string) $end, 3, 2);

        return [$s, $e <= $s ? $e + 1440 : $e];
    }

    protected function props(): array
    {
        return [
            // Create-form day picker (Mon…Sun, ids match day_of_week).
            'dayOptions' => collect(DoctorSchedule::DAYS)
                ->map(fn (string $name, int $d) => ['id' => $d, 'name' => $name])
                ->sortBy(fn (array $o) => ($o['id'] + 6) % 7)->values()->all(),
            'doctorProfileOptions' => DoctorProfile::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'code'])
                ->map(fn (DoctorProfile $d) => [
                    'id' => $d->id, 'name' => "{$d->name} ({$d->code})",
                ])->all(),
            'shiftOptions' => ShiftDefinition::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'start_time', 'end_time'])
                ->map(fn (ShiftDefinition $s) => [
                    'id' => $s->id, 'name' => "{$s->name} · {$s->timeRange()}",
                ])->all(),
            'clinicOptions' => Clinic::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name']),
            'roomOptions' => Room::query()->where('active', true)
                ->orderBy('name')->get(['id', 'name', 'clinic_id']),
        ];
    }

    protected function indexRelations(): array
    {
        return ['facilities:id,name', 'doctorProfile:id,name,code', 'shift:id,name,start_time,end_time', 'clinic:id,name', 'room:id,name'];
    }

    protected function rowLabels(Model $model): array
    {
        return [
            'doctor_name' => $model->doctorProfile?->name,
            'day_label' => $model->dayLabel(),
            'window_label' => $model->windowLabel(),
            'slots_count' => $model->slotsCount(),
            'clinic_name' => $model->clinic?->name,
            'room_name' => $model->room?->name,
            'effective_label' => $model->effectiveLabel(),
        ];
    }

    protected function auditExtras(Model $model): array
    {
        return [
            'doctor' => $model->doctorProfile()->first()?->name,
            'shift' => $model->shift()->first()?->name,
            'clinic' => $model->clinic()->first()?->name,
            'room' => $model->room()->first()?->name,
        ];
    }

    protected function exportColumns(): array
    {
        return ['doctor', 'day', 'window', 'slot_length', 'clinic', 'room', 'valid_from', 'valid_to', 'skip_holidays'];
    }

    protected function exportExtras(Model $model): array
    {
        return [
            'doctor' => $model->doctorProfile?->name,
            'day' => $model->dayLabel(),
            'window' => $model->windowLabel(),
            'slot_length' => $model->slot_length_minutes,
            'clinic' => $model->clinic?->name,
            'room' => $model->room?->name,
            'valid_from' => $model->valid_from?->toDateString(),
            'valid_to' => $model->valid_to?->toDateString(),
            'skip_holidays' => $model->skip_holidays ? 'yes' : 'no',
        ];
    }

    protected function importExtras(array $row, array &$errors): array
    {
        $text = fn (string $key) => trim((string) ($row[$key] ?? '')) ?: null;
        $resolve = function (string $class, string $label, ?string $column = null) use ($text, &$errors) {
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

        $dayName = strtolower($text('day') ?? '');
        $day = array_search($dayName, array_map('strtolower', DoctorSchedule::DAYS), true);
        if ($dayName !== '' && $day === false) {
            $errors[] = "Unknown day “{$dayName}” (use Monday…Sunday).";
            $day = null;
        }

        $shiftName = $text('shift');
        $shiftId = null;
        if ($shiftName !== null) {
            $shift = ShiftDefinition::query()->where('name', $shiftName)->first();
            if (! $shift) {
                $errors[] = "Unknown shift “{$shiftName}”.";
            } else {
                $shiftId = $shift->id;
            }
        }

        return [
            'doctor_profile_id' => $resolve(DoctorProfile::class, 'Doctor', 'code'),
            'day_of_week' => $day === false ? null : $day,
            'shift_definition_id' => $shiftId,
            'start_time' => $text('start_time'),
            'end_time' => $text('end_time'),
            'slot_length_minutes' => $text('slot_length_minutes'),
            'clinic_id' => $resolve(Clinic::class, 'Clinic'),
            'room_id' => $resolve(Room::class, 'Room'),
            'valid_from' => $text('valid_from'),
            'valid_to' => $text('valid_to'),
            'skip_holidays' => filter_var($row['skip_holidays'] ?? true, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    protected function meta(): array
    {
        return [
            'singular' => 'Schedule',
            'nameOptional' => true,
            'title' => 'Doctor Schedules / Shifts',
            'description' => 'Recurring weekly availability blocks per doctor — day, shift or custom hours, clinic/room, booking slot length. Appointment availability computes from these.',
            'columns' => [
                ['key' => 'doctor_name', 'header' => 'Doctor'],
                ['key' => 'day_label', 'header' => 'Day', 'type' => 'level'],
                ['key' => 'window_label', 'header' => 'Window'],
                ['key' => 'slots_count', 'header' => 'Slots'],
                ['key' => 'clinic_name', 'header' => 'Clinic'],
                ['key' => 'effective_label', 'header' => 'Effective'],
            ],
            'fields' => [
                ['name' => 'doctor_profile_id', 'label' => 'Doctor', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'doctorProfileOptions', 'span' => 'half'],
                // Create: pick any number of days (or all seven) — one
                // row is created per day. Edit: a row still has ONE day.
                ['name' => 'days', 'label' => 'Days', 'type' => 'multiselect', 'required' => true,
                    'optionsKey' => 'dayOptions', 'selectAll' => 'Every day',
                    'span' => 'full', 'createOnly' => true,
                    'hint' => 'A separate schedule row is created for each day picked'],
                ['name' => 'day_of_week', 'label' => 'Day of week', 'type' => 'select', 'required' => true,
                    'editOnly' => true,
                    'options' => [
                        ['id' => '1', 'name' => 'Monday'], ['id' => '2', 'name' => 'Tuesday'],
                        ['id' => '3', 'name' => 'Wednesday'], ['id' => '4', 'name' => 'Thursday'],
                        ['id' => '5', 'name' => 'Friday'], ['id' => '6', 'name' => 'Saturday'],
                        ['id' => '0', 'name' => 'Sunday'],
                    ],
                    'span' => 'half'],
                ['name' => 'shift_definition_id', 'label' => 'Shift template', 'type' => 'select',
                    'optionsKey' => 'shiftOptions', 'span' => 'half',
                    'hint' => 'Pick a shift to fill the times — or set custom hours below'],
                ['name' => 'slot_length_minutes', 'label' => 'Slot length (min)', 'type' => 'number',
                    'required' => true, 'placeholder' => '30', 'span' => 'half',
                    'hint' => 'Booking granularity, 5–240'],
                ['name' => 'start_time', 'label' => 'Start time', 'type' => 'time', 'span' => 'half',
                    'hint' => 'Required when no shift is picked'],
                ['name' => 'end_time', 'label' => 'End time', 'type' => 'time', 'span' => 'half',
                    'hint' => 'Earlier than start = crosses midnight'],
                ['name' => 'clinic_id', 'label' => 'Clinic', 'type' => 'select', 'required' => true,
                    'optionsKey' => 'clinicOptions', 'span' => 'half'],
                ['name' => 'room_id', 'label' => 'Room', 'type' => 'select',
                    'optionsKey' => 'roomOptions', 'dependsOn' => 'clinic_id', 'matchKey' => 'clinic_id',
                    'span' => 'half', 'hint' => 'Optional — filtered by the clinic'],
                ['name' => 'valid_from', 'label' => 'Valid from', 'type' => 'date', 'span' => 'half',
                    'hint' => 'Leave empty for ongoing'],
                ['name' => 'valid_to', 'label' => 'Valid to', 'type' => 'date', 'span' => 'half'],
                ['name' => 'skip_holidays', 'label' => 'Skip company holidays', 'type' => 'checkbox',
                    'default' => true, 'span' => 'inline',
                    'hint' => 'A3.8 — block booking on holiday dates'],
            ],
            'importColumns' => 'code, doctor, day, shift, start_time, end_time, slot_length_minutes, clinic, room, valid_from, valid_to, skip_holidays, name, description, display_order, active, facilities',
        ];
    }
}
