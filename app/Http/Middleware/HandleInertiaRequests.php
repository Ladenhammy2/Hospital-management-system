<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => fn () => $request->user() ? [
                    ...$request->user()->toArray(),
                    'roles' => $request->user()->roleSlugs(),
                    'permissions' => $request->user()->permissionSlugs(),
                ] : null,
            ],
            'tenant' => [
                'company' => TenantContext::company(),
                'branch' => TenantContext::branch(),
            ],
            // Regional defaults: A1.6 settings rows override config/clinic.php.
            'settings' => fn () => [
                'currency' => Setting::get('general.currency', config('clinic.currency')),
                'currency_symbol' => Setting::get('general.currency_symbol', config('clinic.currency_symbol')),
                'decimal_precision' => (int) Setting::get('general.currency_decimals', config('clinic.decimal_precision')),
                'timezone' => Setting::get('general.timezone', config('clinic.timezone')),
                'date_format' => Setting::get('general.date_format', config('clinic.date_format')),
                'datetime_format' => Setting::get('general.datetime_format', config('clinic.datetime_format')),
                'time_format' => Setting::get('general.time_format', config('clinic.time_format')),
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
            ],
        ];
    }
}
