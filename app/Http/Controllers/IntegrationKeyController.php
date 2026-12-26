<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\IntegrationKey;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** B16.3 — the `integration_keys` registry: the A-10 machine
 *  credentials behind every V-13 endpoint (analyzer ingest, PACS
 *  links, payment callbacks). Mint/rotate return the plaintext ONCE
 *  via the `minted` prop — never a flash (toasts) and never a prop
 *  on plain renders; only the SHA-256 hash persists. Revoke writes
 *  `revoked_at` — the row stays as the audit trail (D-7).
 *
 *  §3.2 phase-2 scoping: Role.data_scope is the register ceiling —
 *  `own`/`department` see and manage only their own branch's keys;
 *  `facility`/`all` see the whole company register and may mint for
 *  any branch in it. Row verbs re-check the ceiling explicitly —
 *  a crafted id outside the ceiling refuses + writes a denied audit. */
class IntegrationKeyController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'B16.3',
            reason: 'Integration key registry viewed');

        return $this->renderPage($request);
    }

    public function store(Request $request): Response
    {
        $user = $request->user();
        $ceiling = $this->ceiling($user);
        $cid = $user->company_id;

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'scope' => ['required', Rule::in(IntegrationKey::SCOPES)],
            'branch_id' => ['required', 'integer',
                Rule::exists('branches', 'id')->where('company_id', $cid)],
            'expires_at' => ['nullable', 'date', 'after:today'],
        ]);

        // §3.2 — a branch-ceiling actor can only mint for their own
        // branch; company ceiling may pin any branch in the company.
        if ($ceiling === 'branch' && (int) $data['branch_id'] !== (int) $user->branch_id) {
            AuditLogger::record('denied', null,
                new: ['scope' => $user->dataScope(), 'branch_id' => $data['branch_id']],
                module: 'security', pageKey: 'B16.3',
                reason: "Data scope '{$user->dataScope()}' — {$user->name} can't mint a key for another branch (§3.2)");

            throw ValidationException::withMessages([
                'branch_id' => "Your data scope only permits keys for your own facility.",
            ]);
        }

        // Keys inherit company+branch from TenantContext — pin the
        // context to the requested branch for the mint, then restore.
        TenantContext::set($cid, (int) $data['branch_id']);
        [$key, $token] = IntegrationKey::mint($data['name'], $data['scope'],
            isset($data['expires_at']) ? new \DateTimeImmutable($data['expires_at']) : null);
        TenantContext::set($cid, $user->branch_id);

        AuditLogger::record('create', $key, new: [
            'name' => $key->name, 'scope' => $key->scope,
            'branch' => $key->branch_id, 'hint' => $key->token_hint,
            'expires_at' => $key->expires_at?->toDateString(),
        ], module: 'security', pageKey: 'B16.3',
            reason: "Integration key '{$key->name}' ({$key->scope}) minted");

        return $this->renderPage($request, ['minted' => [
            'name' => $key->name, 'scope' => $key->scope, 'token' => $token,
        ]]);
    }

    public function rotate(Request $request, int $key): Response
    {
        $user = $request->user();
        $old = $this->resolve($key, $user);
        $this->assertCeiling($old, $user);

        TenantContext::set($old->company_id, $old->branch_id);
        [$new, $token] = IntegrationKey::mint($old->name, $old->scope, $old->expires_at);
        $old->forceFill(['revoked_at' => now()])->saveQuietly();
        TenantContext::set($user->company_id, $user->branch_id);

        AuditLogger::record('update', $old, new: [
            'revoked' => true, 'successor' => $new->id,
        ], module: 'security', pageKey: 'B16.3',
            reason: "Integration key '{$old->name}' rotated → #{$new->id}");

        return $this->renderPage($request, ['minted' => [
            'name' => $new->name, 'scope' => $new->scope, 'token' => $token,
        ]]);
    }

    public function revoke(Request $request, int $key): \Illuminate\Http\RedirectResponse
    {
        $user = $request->user();
        $row = $this->resolve($key, $user);
        $this->assertCeiling($row, $user);

        $row->forceFill(['revoked_at' => now()])->saveQuietly();

        AuditLogger::record('update', $row, new: ['revoked' => true],
            module: 'security', pageKey: 'B16.3',
            reason: "Integration key '{$row->name}' revoked — its endpoint now gets 401");

        return back()->with('success', "Key '{$row->name}' revoked.");
    }

    // ---------------- internals ----------------

    /** The register view + options, all bounded by the ceiling. */
    protected function renderPage(Request $request, array $extra = []): Response
    {
        $user = $request->user();
        $ceiling = $this->ceiling($user);
        $cid = $user->company_id;

        $rows = IntegrationKey::withoutGlobalScopes()
            ->where('company_id', $cid)
            ->when($ceiling === 'branch', fn ($q) => $q->where('branch_id', $user->branch_id))
            ->with('branch:id,name,code')
            ->orderByDesc('id')->get()
            ->map(fn (IntegrationKey $k) => [
                'id' => $k->id, 'name' => $k->name, 'scope' => $k->scope,
                'hint' => $k->token_hint, 'branch' => $k->branch?->name,
                'branch_code' => $k->branch?->code,
                'last_used_at' => $k->last_used_at?->toDateTimeString(),
                'expires_at' => $k->expires_at?->toDateString(),
                'expired' => $k->expires_at !== null && $k->expires_at->isPast(),
                'revoked' => $k->revoked_at !== null,
                'active' => $k->isActive(),
            ])->all();

        return Inertia::render('Settings/IntegrationKeys', array_merge([
            'rows' => $rows,
            'scopeOptions' => collect(IntegrationKey::SCOPES)
                ->map(fn ($s) => ['value' => $s, 'label' => $s])->values()->all(),
            'branchOptions' => Branch::withoutGlobalScopes()
                ->where('company_id', $cid)->where('is_active', true)
                ->when($ceiling === 'branch', fn ($q) => $q->where('id', $user->branch_id))
                ->orderBy('name')->get(['branches.id', 'branches.name', 'branches.code'])
                ->map(fn ($b) => ['value' => $b->id, 'label' => "{$b->name} ({$b->code})"])->all(),
            'scopeCeiling' => $ceiling,
            'stats' => [
                'active' => collect($rows)->where('active', true)->count(),
                'idle' => collect($rows)->where('active', true)->whereNull('last_used_at')->count(),
                'dead' => collect($rows)->where('active', false)->count(),
            ],
            'minted' => null,
        ], $extra));
    }

    /** Resolve a key INSIDE the actor's company, ignoring the branch
     *  scope — the ceiling check below decides what happens next
     *  (and audits refusals; a bare global-scope 404 wouldn't). */
    protected function resolve(int $id, User $user): IntegrationKey
    {
        return IntegrationKey::withoutGlobalScopes()
            ->where('company_id', $user->company_id)
            ->findOrFail($id);
    }

    /** §3.2 — own/department data scopes cap the register at the
     *  actor's branch; facility/all see the company register. */
    protected function ceiling(User $user): string
    {
        return in_array($user->dataScope(), [Role::SCOPE_OWN, Role::SCOPE_DEPARTMENT], true)
            ? 'branch' : 'company';
    }

    protected function assertCeiling(IntegrationKey $key, User $user): void
    {
        if ($this->ceiling($user) === 'company'
            || (int) $key->branch_id === (int) $user->branch_id) {
            return;
        }

        AuditLogger::record('denied', $key,
            new: ['scope' => $user->dataScope(), 'key' => $key->name],
            module: 'security', pageKey: 'B16.3',
            reason: "Data scope '{$user->dataScope()}' — {$user->name} can't touch another branch's key (§3.2)");

        throw ValidationException::withMessages([
            'key' => 'That key belongs to another facility — outside your data scope.',
        ]);
    }
}
