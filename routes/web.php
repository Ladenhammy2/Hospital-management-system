<?php

use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\UserController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    // Landing on the app always shows the login screen
    // (authenticated users are bounced to /dashboard by the guest middleware).
    return redirect()->route('login');
});

Route::get('/dashboard', function () {
    return Inertia::render('Dashboard');
})->middleware(['auth', 'verified', 'permission:app.dashboard,view'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // A1.1 — Users (deny-by-default: every action needs its capability).
    Route::get('/users', [UserController::class, 'index'])->middleware('permission:A1.1,view')->name('users.index');
    Route::get('/users/create', [UserController::class, 'create'])->middleware('permission:A1.1,create')->name('users.create');
    Route::post('/users', [UserController::class, 'store'])->middleware('permission:A1.1,create')->name('users.store');
    Route::get('/users/{user}', [UserController::class, 'show'])->middleware('permission:A1.1,view')->name('users.show');
    Route::get('/users/{user}/edit', [UserController::class, 'edit'])->middleware('permission:A1.1,edit')->name('users.edit');
    Route::put('/users/{user}', [UserController::class, 'update'])->middleware('permission:A1.1,edit')->name('users.update');
    Route::patch('/users/{user}/status', [UserController::class, 'updateStatus'])->middleware('permission:A1.1,edit')->name('users.status');
    Route::patch('/users/{user}/restore', [UserController::class, 'restore'])->middleware('permission:A1.1,void')->name('users.restore')->withTrashed();
    Route::delete('/users/{user}', [UserController::class, 'destroy'])->middleware('permission:A1.1,void')->name('users.destroy');

    // A1.2 — Roles (system-predefined roles are protected from deletion).
    Route::get('/roles', [RoleController::class, 'index'])->middleware('permission:A1.2,view')->name('roles.index');
    Route::get('/roles/create', [RoleController::class, 'create'])->middleware('permission:A1.2,create')->name('roles.create');
    Route::post('/roles', [RoleController::class, 'store'])->middleware('permission:A1.2,create')->name('roles.store');
    Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->middleware('permission:A1.2,edit')->name('roles.edit');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware('permission:A1.2,edit')->name('roles.update');
    Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->middleware('permission:A1.2,void')->name('roles.destroy');

    // A1.3 — Permission matrix (registry page keys only).
    Route::get('/roles/{role}/permissions', [RoleController::class, 'permissions'])->middleware('permission:A1.3,view')->name('roles.permissions');
    Route::put('/roles/{role}/permissions', [RoleController::class, 'updatePermissions'])->middleware('permission:A1.3,edit')->name('roles.permissions.update');

    // A1.6 — Password policy & system settings.
    Route::get('/settings', [\App\Http\Controllers\SettingsController::class, 'edit'])->middleware('permission:A1.6,view')->name('settings.edit');
    Route::put('/settings', [\App\Http\Controllers\SettingsController::class, 'update'])->middleware('permission:A1.6,edit')->name('settings.update');

    // A1.5 — Login audit / session log (read-only).
    Route::get('/login-audit', [\App\Http\Controllers\LoginAuditController::class, 'index'])->middleware('permission:A1.5,view')->name('login-audit.index');

    // A1.7 — Audit trail (read-only + integrity check).
    Route::get('/audit-trail', [\App\Http\Controllers\AuditTrailController::class, 'index'])->middleware('permission:A1.7,view')->name('audit-trail.index');
    Route::post('/audit-trail/verify', [\App\Http\Controllers\AuditTrailController::class, 'verify'])->middleware('permission:A1.7,view')->name('audit-trail.verify');

    // A4.x — demographic masters (shared MasterController CRUD shape).
    Route::get('/masters/genders', [\App\Http\Controllers\GenderController::class, 'index'])->middleware('permission:A4.1,view')->name('masters.genders');
    Route::post('/masters/genders', [\App\Http\Controllers\GenderController::class, 'store'])->middleware('permission:A4.1,create')->name('masters.genders.store');
    Route::put('/masters/genders/{master}', [\App\Http\Controllers\GenderController::class, 'update'])->middleware('permission:A4.1,edit')->name('masters.genders.update');
    Route::patch('/masters/genders/{master}/status', [\App\Http\Controllers\GenderController::class, 'status'])->middleware('permission:A4.1,edit')->name('masters.genders.status');
    Route::patch('/masters/genders/{master}/restore', [\App\Http\Controllers\GenderController::class, 'restore'])->middleware('permission:A4.1,void')->name('masters.genders.restore');
    Route::delete('/masters/genders/{master}', [\App\Http\Controllers\GenderController::class, 'destroy'])->middleware('permission:A4.1,void')->name('masters.genders.destroy');
    Route::get('/masters/genders-export', [\App\Http\Controllers\GenderController::class, 'export'])->middleware('permission:A4.1,export')->name('masters.genders.export');
    Route::post('/masters/genders-import', [\App\Http\Controllers\GenderController::class, 'import'])->middleware('permission:A4.1,create')->name('masters.genders.import');

    Route::get('/masters/titles', [\App\Http\Controllers\TitleController::class, 'index'])->middleware('permission:A4.2,view')->name('masters.titles');
    Route::post('/masters/titles', [\App\Http\Controllers\TitleController::class, 'store'])->middleware('permission:A4.2,create')->name('masters.titles.store');
    Route::put('/masters/titles/{master}', [\App\Http\Controllers\TitleController::class, 'update'])->middleware('permission:A4.2,edit')->name('masters.titles.update');
    Route::patch('/masters/titles/{master}/status', [\App\Http\Controllers\TitleController::class, 'status'])->middleware('permission:A4.2,edit')->name('masters.titles.status');
    Route::patch('/masters/titles/{master}/restore', [\App\Http\Controllers\TitleController::class, 'restore'])->middleware('permission:A4.2,void')->name('masters.titles.restore');
    Route::delete('/masters/titles/{master}', [\App\Http\Controllers\TitleController::class, 'destroy'])->middleware('permission:A4.2,void')->name('masters.titles.destroy');
    Route::get('/masters/titles-export', [\App\Http\Controllers\TitleController::class, 'export'])->middleware('permission:A4.2,export')->name('masters.titles.export');
    Route::post('/masters/titles-import', [\App\Http\Controllers\TitleController::class, 'import'])->middleware('permission:A4.2,create')->name('masters.titles.import');

    // A4 — Patient demographics masters (placeholders; each route keeps its own page key).
    foreach (\App\Http\Controllers\MasterPageController::MASTERS as $slug => $master) {
        Route::get("/masters/{$slug}", [\App\Http\Controllers\MasterPageController::class, 'show'])
            ->defaults('slug', $slug)
            ->middleware("permission:{$master['key']},view")
            ->name("masters.{$slug}");
    }
});

require __DIR__.'/auth.php';
