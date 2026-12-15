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
});

require __DIR__.'/auth.php';
