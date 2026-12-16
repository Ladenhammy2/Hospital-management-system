<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\Visit;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** B3.5 — the per-patient visit ledger: every encounter this facility
 *  has had with a patient, newest first. Read-only by design (D-7);
 *  opening a patient's ledger is itself an audited PHI read (U-2).
 *
 *  Everything is facility-scoped — the patient lookup uses the global
 *  branch scope (S-5) so a cross-branch MRN simply doesn't resolve,
 *  and the visits shown are this branch's encounters for that patient. */
class VisitHistoryController extends Controller
{
    public function index(Request $request): Response
    {
        $patient = null;
        $visits = [];
        $stats = null;

        if ($request->filled('patient')) {
            $patient = Patient::query()
                ->whereNull('merged_into_id')
                ->findOrFail((int) $request->query('patient'));

            $rows = Visit::query()
                ->where('patient_id', $patient->id)
                ->with([
                    'appointment:id,appointment_number',
                    'doctorProfile:id,name',
                    'queueTokens:id,visit_id,service_point,token_number,status',
                ])
                ->orderByDesc('arrived_at')
                ->get();

            $visits = $rows->map(fn (Visit $v) => [
                'id' => $v->id,
                'visit_number' => $v->visit_number,
                'arrived_at' => $v->arrived_at?->toIso8601String(),
                'visit_type' => $v->visit_type,
                'status' => $v->status,
                'doctor' => $v->doctorProfile?->name,
                'appointment_number' => $v->appointment?->appointment_number,
                'journey' => $v->queueTokens->sortBy('id')->values()
                    ->map(fn ($t) => ['label' => $t->label(), 'status' => $t->status])->all(),
                'duration' => $this->duration($v),
                'detail' => $v->cancellation_reason
                    ?? $v->triage_notes
                    ?? $v->check_in_notes,
            ])->all();

            $stats = [
                'total' => $rows->count(),
                'completed' => $rows->where('status', 'completed')->count(),
                'cancelled' => $rows->where('status', 'cancelled')->count(),
            ];

            AuditLogger::record('view', $patient, module: 'visits', pageKey: 'B3.5',
                reason: "Visit history opened for {$patient->mrn}");

            $patient = [
                'id' => $patient->id,
                'mrn' => $patient->mrn,
                'name' => $patient->fullName(),
                'age' => $patient->ageLabel(),
                'sex' => $patient->gender?->name,
                'phone' => $patient->phone,
            ];
        }

        return Inertia::render('Visits/History', [
            'patient' => $patient,
            'visits' => $visits,
            'stats' => $stats,
        ]);
    }

    /** Patient picker feed — facility-scoped, minimal fields; separate
     *  from B3.1's feed so history readers don't need check-in rights. */
    public function patientSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        $rows = strlen($q) >= 2
            ? Patient::query()->whereNull('merged_into_id')
                ->where(fn ($w) => $w
                    ->where('mrn', 'like', "%{$q}%")
                    ->orWhere('first_name', 'like', "%{$q}%")
                    ->orWhere('last_name', 'like', "%{$q}%")
                    ->orWhere('phone', 'like', "%{$q}%"))
                ->orderByDesc('registered_at')
                ->limit(10)
                ->get(['id', 'mrn', 'first_name', 'middle_name', 'last_name', 'dob', 'phone'])
                ->map(fn (Patient $p) => [
                    'id' => $p->id,
                    'mrn' => $p->mrn,
                    'name' => $p->fullName(),
                    'date_of_birth' => $p->dob?->toDateString(),
                    'phone' => $p->phone,
                ])
            : collect();

        AuditLogger::record('view', null, module: 'visits', pageKey: 'B3.5',
            reason: 'History patient search: '.mb_substr($q, 0, 60));

        return response()->json(['rows' => $rows]);
    }

    /** "47 min" / "1h 23m" — only meaningful once the visit closed. */
    private function duration(Visit $v): ?string
    {
        $end = $v->completed_at ?? $v->cancelled_at;
        if (! $end || ! $v->arrived_at) {
            return null;
        }

        $mins = $v->arrived_at->diffInMinutes($end);
        if ($mins < 60) {
            return "{$mins} min";
        }

        return intdiv($mins, 60).'h '.str_pad((string) ($mins % 60), 2, '0', STR_PAD_LEFT).'m';
    }
}
