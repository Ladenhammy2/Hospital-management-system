<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Diagnosis;
use App\Models\DoctorProfile;
use App\Models\Encounter;
use App\Models\ImagingOrder;
use App\Models\LabOrder;
use App\Models\Prescription;
use App\Models\ProcedureOrder;
use App\Models\QueueToken;
use App\Models\Visit;

/** B14.4 — Doctor performance: per-doctor consultation volume,
 *  duration, patient wait, appointment reliability, clinical activity,
 *  and ordering intensity. The consultation unit is an `encounters` row
 *  with `started_at` in-window; attribution is the encounter's
 *  `doctor_profile_id` (the doctor who actually consulted — covering
 *  differs from the visit's triage assignment). Orders and diagnoses
 *  hang off the encounter too; wait rides `queue_tokens` on the
 *  visit's assigned doctor, same basis as B14.1. Revenue is out of
 *  scope — billing lines don't attribute to a doctor yet (F-10). */
class DoctorPerformanceReportService
{
    /** Diagnoses that count — same rule as the B14.2 morbidity return:
     *  established (primary) or working (provisional), not withdrawn. */
    private const COUNTED_TYPES = ['primary', 'provisional'];

    public function report(string $from, string $to, ?int $doctorId = null): array
    {
        $encounters = Encounter::query()
            ->whereBetween('started_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($doctorId, fn ($q) => $q->where('doctor_profile_id', $doctorId))
            ->with([
                'visit:id,patient_id,doctor_profile_id,arrived_at',
                'doctorProfile:id,name,specialty_id',
                'doctorProfile.specialty:id,name',
            ])
            ->get(['id', 'visit_id', 'encounter_type', 'doctor_profile_id', 'started_at', 'ended_at']);

        $encounterIds = $encounters->pluck('id');
        $visitIds = $encounters->pluck('visit_id');

        // First-ever non-cancelled visit per patient — the B14.1 "new" rule.
        $firstVisitIds = $visitIds->isEmpty() ? collect()
            : Visit::query()->whereIn('patient_id', $encounters->pluck('visit.patient_id')->filter())
                ->where('status', '!=', 'cancelled')
                ->groupBy('patient_id')->pluck(\DB::raw('MIN(id)'), 'patient_id');

        // Patient wait — consultation queue tokens on the doctor's attributed visits.
        $waitByDoctor = QueueToken::query()
            ->join('visits', 'visits.id', '=', 'queue_tokens.visit_id')
            ->where('queue_tokens.service_point', 'consultation')
            ->whereNotNull('queue_tokens.called_at')
            ->whereBetween('visits.arrived_at', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($doctorId, fn ($q) => $q->where('visits.doctor_profile_id', $doctorId))
            ->get(['visits.doctor_profile_id', 'visits.arrived_at', 'queue_tokens.called_at'])
            ->groupBy('doctor_profile_id');

        // Appointment book — booked against doctor_profile_id directly.
        // The column is a date but Eloquent casts it to datetime —
        // sqlite stores 'Y-m-d 00:00:00', so a bare 'Y-m-d' upper bound
        // string-compares and drops the last day. Use datetime bounds.
        $appointments = Appointment::query()
            ->whereBetween('appointment_date', [$from.' 00:00:00', $to.' 23:59:59'])
            ->when($doctorId, fn ($q) => $q->where('doctor_profile_id', $doctorId))
            ->get(['doctor_profile_id', 'status'])
            ->groupBy('doctor_profile_id');

        // Clinical + ordering activity rides on the window's encounters.
        $diagnoses = $encounterIds->isEmpty() ? collect()
            : Diagnosis::whereIn('encounter_id', $encounterIds)
                ->where('status', 'active')->whereIn('type', self::COUNTED_TYPES)
                ->get(['id', 'encounter_id', 'diagnosis_code_id', 'notifiable'])
                ->groupBy('encounter_id');

        $ordersByEncounter = fn (string $model) => $encounterIds->isEmpty() ? collect()
            : $model::whereIn('encounter_id', $encounterIds)
                ->where('status', '!=', 'cancelled')
                ->get(['id', 'encounter_id'])->groupBy('encounter_id');

        $labs = $ordersByEncounter(LabOrder::class);
        $imaging = $ordersByEncounter(ImagingOrder::class);
        $procedures = $ordersByEncounter(ProcedureOrder::class);
        $rx = $encounterIds->isEmpty() ? collect()
            : Prescription::whereIn('encounter_id', $encounterIds)
                ->whereIn('status', ['signed', 'dispensed'])
                ->get(['id', 'encounter_id'])->groupBy('encounter_id');

        $encToDoctor = $encounters->pluck('doctor_profile_id', 'id');
        $rows = $encounters->groupBy('doctor_profile_id')->map(function ($group, $doctorIdKey) use (
            $firstVisitIds, $waitByDoctor, $appointments, $diagnoses, $labs, $imaging, $procedures, $rx, $encToDoctor
        ) {
            $profile = $group->first()->doctorProfile;
            $doctorKey = $doctorIdKey === '' ? null : (int) $doctorIdKey;
            $durations = $group->filter->ended_at
                ->map(fn ($e) => $e->started_at->diffInMinutes($e->ended_at))
                // Carbon 3 diffs are signed — an encounter can't end
                // before it starts; drop the impossible row.
                ->filter(fn ($m) => $m >= 0);
            $workedDays = $group->map(fn ($e) => $e->started_at->toDateString())->unique();
            $patients = $group->pluck('visit.patient_id')->filter()->unique();
            $new = $group->filter(fn ($e) => $e->visit && $firstVisitIds->get($e->visit->patient_id) === $e->visit_id)->count();

            $wait = $waitByDoctor->get($doctorKey, collect())
                // arrived_at rides the join — raw string, not a cast attribute.
                // Carbon 3 diffs are signed — clamp like B14.1's wait.
                ->map(fn ($t) => max(0, \Carbon\Carbon::parse($t->arrived_at)->diffInMinutes($t->called_at)));

            $book = $appointments->get($doctorKey, collect());
            $completed = $book->where('status', 'completed')->count();
            $noShow = $book->where('status', 'no_show')->count();
            $denominator = $completed + $noShow;

            $eIds = $group->pluck('id');
            $dx = $eIds->flatMap(fn ($id) => $diagnoses->get($id, collect()));
            $orderCount = fn ($orders) => $eIds->sum(fn ($id) => $orders->get($id, collect())->count());

            return [
                'doctor' => $profile?->name ?? 'Unassigned',
                'specialty' => $profile?->specialty?->name ?? '—',
                'consults' => $group->count(),
                'outpatient' => $group->where('encounter_type', 'outpatient')->count(),
                'inpatient' => $group->where('encounter_type', 'inpatient')->count(),
                'emergency' => $group->where('encounter_type', 'emergency')->count(),
                'patients' => $patients->count(),
                'new' => $new,
                'revisit' => $group->count() - $new,
                'avg_consult_min' => $durations->isEmpty() ? null : (int) round($durations->avg()),
                'unsigned' => $group->whereNull('ended_at')->count(),
                'avg_wait_min' => $wait->isEmpty() ? null : (int) round($wait->avg()),
                'consults_per_day' => $workedDays->isEmpty() ? 0 : round($group->count() / $workedDays->count(), 1),
                'appts_booked' => $book->count(),
                'appts_completed' => $completed,
                'appts_no_show' => $noShow,
                'appts_cancelled' => $book->where('status', 'cancelled')->count(),
                'appt_kept_pct' => $denominator ? (int) round($completed / $denominator * 100) : null,
                'dx_entered' => $dx->count(),
                'dx_coded_pct' => $dx->isEmpty() ? null
                    : (int) round($dx->filter->diagnosis_code_id->count() / $dx->count() * 100),
                'dx_notifiable' => $dx->where('notifiable', true)->count(),
                'lab_orders' => $orderCount($labs),
                'imaging_orders' => $orderCount($imaging),
                'procedure_orders' => $orderCount($procedures),
                'rx_signed' => $eIds->sum(fn ($id) => $rx->get($id, collect())->count()),
            ];
        })->sortByDesc('consults')->values();

        $byDay = $encounters
            ->groupBy(fn ($e) => $e->started_at->toDateString().'|'.($e->doctorProfile?->name ?? 'Unassigned'))
            ->map(fn ($g, $key) => [
                'date' => explode('|', $key)[0],
                'doctor' => explode('|', $key)[1],
                'consults' => $g->count(),
            ])->sortBy([['date', 'desc'], ['consults', 'desc']])->values()->all();

        $consultMinutes = $rows->pluck('avg_consult_min')->filter();
        $keptPcts = $rows->pluck('appt_kept_pct')->filter();

        return [
            'summary' => [
                'doctors' => $rows->count(),
                'consults' => $rows->sum('consults'),
                'avg_consult_min' => $consultMinutes->isEmpty() ? null : (int) round($consultMinutes->avg()),
                'kept_pct' => $keptPcts->isEmpty() ? null : (int) round($keptPcts->avg()),
                'busiest' => $rows->first() ? $rows->first()['doctor'].' · '.$rows->first()['consults'] : '—',
            ],
            'rows' => $rows->all(),
            'byDay' => $byDay,
            'doctors' => DoctorProfile::where('active', true)->orderBy('name')
                ->get(['id', 'name'])->map(fn ($d) => ['value' => (string) $d->id, 'label' => $d->name])->all(),
        ];
    }

    public function exportRows(array $r): array
    {
        $rows = [
            ['DOCTOR PERFORMANCE', 'doctor', 'specialty', 'consults', 'opd', 'ipd', 'em', 'patients', 'new', 'revisit',
                'avg_consult_min', 'unsigned', 'avg_wait_min', 'consults/day', 'appts', 'completed', 'no_show',
                'kept_%', 'dx', 'coded_%', 'notifiable', 'labs', 'imaging', 'procedures', 'rx_signed'],
        ];
        foreach ($r['rows'] as $d) {
            $rows[] = ['', $d['doctor'], $d['specialty'], $d['consults'], $d['outpatient'], $d['inpatient'],
                $d['emergency'], $d['patients'], $d['new'], $d['revisit'], $d['avg_consult_min'], $d['unsigned'],
                $d['avg_wait_min'], $d['consults_per_day'], $d['appts_booked'], $d['appts_completed'],
                $d['appts_no_show'], $d['appt_kept_pct'], $d['dx_entered'], $d['dx_coded_pct'], $d['dx_notifiable'],
                $d['lab_orders'], $d['imaging_orders'], $d['procedure_orders'], $d['rx_signed']];
        }
        $rows[] = [];
        $rows[] = ['PER-DAY ACTIVITY', 'date', 'doctor', 'consults'];
        foreach ($r['byDay'] as $d) {
            $rows[] = ['', $d['date'], $d['doctor'], $d['consults']];
        }

        return $rows;
    }
}
