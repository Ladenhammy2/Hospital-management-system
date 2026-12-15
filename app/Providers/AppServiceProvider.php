<?php

namespace App\Providers;

use App\Models\Setting;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        // A1.6 — the default password rule is driven by the settings
        // table (fallback: config/security.php).
        Password::defaults(function () {
            $rule = Password::min(
                (int) Setting::get('security.password_min_length', config('security.password_min_length', 8))
            );

            if (Setting::get('security.password_require_uppercase', config('security.password_require_uppercase'))) {
                $rule->mixedCase();
            }

            if (Setting::get('security.password_require_number', config('security.password_require_number'))) {
                $rule->numbers();
            }

            if (Setting::get('security.password_require_symbol', config('security.password_require_symbol'))) {
                $rule->symbols();
            }

            if (Setting::get('security.password_check_breached', config('security.password_check_breached'))) {
                $rule->uncompromised();
            }

            return $rule;
        });
    }
}
