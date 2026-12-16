<?php

namespace App\Http\Controllers;

use App\Models\Patient;
use App\Models\PatientContact;
use App\Models\RelationshipType;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** B1.5 — next-of-kin / guardian / guarantor contacts. The primary
 *  contact writes through to patients.nok_* so the patient row stays
 *  the single source for the primary NOK captured at registration.
 *  Records resolve through the tenant scopes inside the method (S-5). */
class PatientContactController extends Controller
{
    protected function findPatient(mixed $id): Patient
    {
        return Patient::query()->findOrFail($id);
    }

    /** Contact must belong to THIS patient — IDOR guard. */
    protected function findContact(Patient $patient, mixed $contactId): PatientContact
    {
        return $patient->contacts()->findOrFail($contactId);
    }

    /** Contacts page — list read audited (U-2). */
    public function index($id): Response
    {
        $patient = $this->findPatient($id);

        AuditLogger::record('view', $patient, module: 'patients', pageKey: 'B1.5',
            reason: 'Contacts viewed');

        $contacts = $patient->contacts()->with('relationshipType:id,name')
            ->orderByDesc('is_primary')->orderBy('name')->get()
            ->map(fn (PatientContact $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'relationship' => $c->relationshipType?->name,
                'relationship_type_id' => $c->relationship_type_id,
                'phone' => $c->phone,
                'alt_phone' => $c->alt_phone,
                'email' => $c->email,
                'address' => $c->address,
                'is_primary' => $c->is_primary,
                'is_guardian' => $c->is_guardian,
                'is_guarantor' => $c->is_guarantor,
                'flags' => $c->flags(),
                'created_at' => $c->created_at?->toIso8601String(),
            ]);

        return Inertia::render('Patients/Contacts', [
            'patient' => [
                'id' => $patient->id,
                'mrn' => $patient->mrn,
                'name' => $patient->fullName(),
                'nok' => $patient->nok_name ? [
                    'name' => $patient->nok_name,
                    'relationship' => $patient->nokRelationship?->name,
                    'phone' => $patient->nok_phone,
                ] : null,
            ],
            'contacts' => $contacts,
            'relationshipTypes' => RelationshipType::query()->where('active', true)
                ->forBranch(request()->user()->branch_id)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    protected function rules(): array
    {
        $relExists = Rule::exists('relationship_types', 'id');
        if ($cid = TenantContext::companyId()) {
            $relExists->where('company_id', $cid);
        }

        return [
            'name' => ['required', 'string', 'max:150'],
            // A primary NOK must carry a relationship — patients.
            // nok_relationship_id is NOT NULL (set at registration).
            'relationship_type_id' => ['nullable', 'integer', $relExists,
                'required_if_accepted:is_primary'],
            'phone' => ['required', 'string', 'max:40'],
            'alt_phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'],
            'address' => ['nullable', 'string', 'max:190'],
            'is_primary' => ['boolean'],
            'is_guardian' => ['boolean'],
            'is_guarantor' => ['boolean'],
        ];
    }

    protected function checkEditable(Patient $patient): void
    {
        abort_if($patient->merged_into_id, 409, 'Merged records are read-only.');
    }

    /** Clear other primaries + write the new primary through to the
     *  patient row's inline nok_* fields — inside the caller's tx. */
    protected function promotePrimary(Patient $patient, PatientContact $contact): void
    {
        $patient->contacts()->whereKeyNot($contact->id)->update(['is_primary' => false]);
        $patient->update([
            'nok_name' => $contact->name,
            'nok_relationship_id' => $contact->relationship_type_id ?? $patient->nok_relationship_id,
            'nok_phone' => $contact->phone,
        ]);
    }

    public function store(Request $request, $id): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $this->checkEditable($patient);
        $data = $request->validate($this->rules());

        $contact = DB::transaction(function () use ($patient, $data) {
            $contact = $patient->contacts()->create([
                'name' => trim($data['name']),
                'relationship_type_id' => $data['relationship_type_id'] ?? null,
                'phone' => trim($data['phone']),
                'alt_phone' => isset($data['alt_phone']) ? trim($data['alt_phone']) : null,
                'email' => isset($data['email']) ? trim($data['email']) : null,
                'address' => isset($data['address']) ? trim($data['address']) : null,
                'is_primary' => (bool) ($data['is_primary'] ?? false),
                'is_guardian' => (bool) ($data['is_guardian'] ?? false),
                'is_guarantor' => (bool) ($data['is_guarantor'] ?? false),
            ]);

            if ($contact->is_primary) {
                $this->promotePrimary($patient, $contact);
            }

            return $contact;
        });

        AuditLogger::record('create', $contact,
            new: $contact->only(['name', 'phone']) + ['flags' => $contact->flags(), 'patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.5');

        return back()->with('success', "Contact “{$contact->name}” added.");
    }

    public function update(Request $request, $id, $contact): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $this->checkEditable($patient);
        $contact = $this->findContact($patient, $contact);

        $data = $request->validate($this->rules());
        $old = $contact->only(['name', 'phone', 'is_primary', 'is_guardian', 'is_guarantor']);

        DB::transaction(function () use ($patient, $contact, $data) {
            $contact->update([
                'name' => trim($data['name']),
                'relationship_type_id' => $data['relationship_type_id'] ?? null,
                'phone' => trim($data['phone']),
                'alt_phone' => isset($data['alt_phone']) ? trim($data['alt_phone']) : null,
                'email' => isset($data['email']) ? trim($data['email']) : null,
                'address' => isset($data['address']) ? trim($data['address']) : null,
                'is_primary' => (bool) ($data['is_primary'] ?? false),
                'is_guardian' => (bool) ($data['is_guardian'] ?? false),
                'is_guarantor' => (bool) ($data['is_guarantor'] ?? false),
            ]);

            if ($contact->is_primary) {
                $this->promotePrimary($patient, $contact);
            }
        });

        AuditLogger::record('update', $contact,
            old: $old,
            new: $contact->only(['name', 'phone', 'is_primary', 'is_guardian', 'is_guarantor']) + ['patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.5');

        return back()->with('success', "Contact “{$contact->name}” updated.");
    }

    /** One-click primary promotion — clears other primaries and writes
     *  through to patients.nok_*. */
    public function setPrimary($id, $contact): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $this->checkEditable($patient);
        $contact = $this->findContact($patient, $contact);

        if (! $contact->is_primary) {
            DB::transaction(function () use ($patient, $contact) {
                $contact->update(['is_primary' => true]);
                $this->promotePrimary($patient, $contact);
            });

            AuditLogger::record('update', $contact,
                old: ['is_primary' => false], new: ['is_primary' => true, 'patient' => $patient->mrn],
                module: 'patients', pageKey: 'B1.5', reason: 'Promoted to primary NOK');
        }

        return back()->with('success', "“{$contact->name}” is now the primary next of kin.");
    }

    public function destroy($id, $contact): RedirectResponse
    {
        $patient = $this->findPatient($id);
        $this->checkEditable($patient);
        $contact = $this->findContact($patient, $contact);

        $contact->delete();

        AuditLogger::record('delete', $contact,
            old: $contact->only(['name', 'phone']) + ['flags' => $contact->flags(), 'patient' => $patient->mrn],
            module: 'patients', pageKey: 'B1.5');

        return back()->with('success', "Contact “{$contact->name}” removed.");
    }
}
