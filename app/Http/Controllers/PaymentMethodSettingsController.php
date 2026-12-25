<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\Setting;
use App\Services\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** A9.6 — Payment-method settings. The method list is a fixed
 *  vocabulary (`Payment::METHODS`) — a new string would flow into every
 *  `Rule::in` without posting logic behind it, so this page only
 *  reconfigures: display label, enabled flag, requires-reference flag.
 *  Config lives in `settings` key `billing.payment_methods` per
 *  company; absent config = built-in defaults. The last enabled method
 *  cannot be switched off. */
class PaymentMethodSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        AuditLogger::record('view', null, module: 'security', pageKey: 'A9.6',
            reason: 'Payment-method settings viewed');

        $companyId = $request->user()->company_id;
        $config = Payment::methodConfig($companyId);

        $usage = Payment::query()->selectRaw('method, count(*) as n')->groupBy('method')->pluck('n', 'method');
        $refundUsage = Refund::query()->selectRaw('method, count(*) as n')->groupBy('method')->pluck('n', 'method');

        $rows = collect(Payment::METHODS)->map(fn (string $m) => [
            'method' => $m,
            'label' => $config[$m]['label'],
            'enabled' => $config[$m]['enabled'],
            'requires_reference' => $config[$m]['requires_reference'],
            'payments' => (int) ($usage[$m] ?? 0),
            'refunds' => (int) ($refundUsage[$m] ?? 0),
        ]);

        return Inertia::render('Settings/PaymentMethods', [
            'rows' => $rows,
            'enabledCount' => $rows->where('enabled', true)->count(),
        ]);
    }

    public function update(Request $request, string $method): RedirectResponse
    {
        abort_unless(in_array($method, Payment::METHODS, true), 404);

        $data = $request->validate([
            'label' => ['required', 'string', 'min:2', 'max:40'],
            'enabled' => ['boolean'],
            'requires_reference' => ['boolean'],
        ]);
        $data['enabled'] = (bool) ($data['enabled'] ?? false);
        $data['requires_reference'] = (bool) ($data['requires_reference'] ?? false);

        $companyId = $request->user()->company_id;
        $current = Payment::methodConfig($companyId);

        // Z-4-adjacent guard: money must always have somewhere to go —
        // the last enabled method can't be switched off.
        if (! $data['enabled']
            && count(array_filter($current, fn ($m) => $m['enabled'])) === 1) {
            return back()->withErrors([
                'enabled' => "“{$current[$method]['label']}” is the only enabled method — enable another before switching it off.",
            ]);
        }

        $old = $current[$method];
        $current[$method] = $data + $old;

        Setting::set('billing.payment_methods', $current, $companyId, 'json', 'billing');

        AuditLogger::record('update', null,
            old: [$method => $old],
            new: [$method => $current[$method]],
            module: 'security', pageKey: 'A9.6',
            reason: "Payment method {$method} reconfigured");

        return back()->with('success', "Method “{$current[$method]['label']}” updated.");
    }
}
