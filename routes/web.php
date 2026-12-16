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

    // A2.1 — departments master, same shared CRUD shape.
    // A4.3–A4.16 — same shared CRUD shape, each gated by its own page key.
    foreach ([
        'departments' => [\App\Http\Controllers\DepartmentController::class, 'A2.1'],
        'clinics' => [\App\Http\Controllers\ClinicController::class, 'A2.2'],
        'wards' => [\App\Http\Controllers\WardController::class, 'A2.3'],
        'rooms' => [\App\Http\Controllers\RoomController::class, 'A2.4'],
        'beds' => [\App\Http\Controllers\BedController::class, 'A2.5'],
        'bed-categories' => [\App\Http\Controllers\BedCategoryController::class, 'A2.6'],
        'cost-centers' => [\App\Http\Controllers\CostCenterController::class, 'A2.7'],
        'stores' => [\App\Http\Controllers\StoreController::class, 'A2.8'],
        'marital-status' => [\App\Http\Controllers\MaritalStatusController::class, 'A4.3'],
        'blood-groups' => [\App\Http\Controllers\BloodGroupController::class, 'A4.4'],
        'religion' => [\App\Http\Controllers\ReligionController::class, 'A4.5'],
        'occupations' => [\App\Http\Controllers\OccupationController::class, 'A4.6'],
        'education-levels' => [\App\Http\Controllers\EducationLevelController::class, 'A4.7'],
        'nationalities' => [\App\Http\Controllers\NationalityController::class, 'A4.8'],
        'ethnic-groups' => [\App\Http\Controllers\EthnicGroupController::class, 'A4.9'],
        'languages' => [\App\Http\Controllers\LanguageController::class, 'A4.10'],
        'locations' => [\App\Http\Controllers\LocationController::class, 'A4.11'],
        'relationship-types' => [\App\Http\Controllers\RelationshipTypeController::class, 'A4.12'],
        'id-types' => [\App\Http\Controllers\IdTypeController::class, 'A4.13'],
        'patient-categories' => [\App\Http\Controllers\PatientCategoryController::class, 'A4.14'],
        'referral-sources' => [\App\Http\Controllers\ReferralSourceController::class, 'A4.15'],
        'referring-facilities' => [\App\Http\Controllers\ReferrerController::class, 'A4.16'],
        // A5.9 — vital sign types; clinical masters live under the same shape.
        'vital-sign-types' => [\App\Http\Controllers\VitalSignTypeController::class, 'A5.9'],
        // B1.8 — sponsor registry rides the shared master shape.
        'sponsors' => [\App\Http\Controllers\SponsorController::class, 'B1.8'],
    ] as $slug => [$controller, $key]) {
        Route::get("/masters/{$slug}", [$controller, 'index'])->middleware("permission:{$key},view")->name("masters.{$slug}");
        Route::post("/masters/{$slug}", [$controller, 'store'])->middleware("permission:{$key},create")->name("masters.{$slug}.store");
        Route::put("/masters/{$slug}/{master}", [$controller, 'update'])->middleware("permission:{$key},edit")->name("masters.{$slug}.update");
        Route::patch("/masters/{$slug}/{master}/status", [$controller, 'status'])->middleware("permission:{$key},edit")->name("masters.{$slug}.status");
        Route::patch("/masters/{$slug}/{master}/restore", [$controller, 'restore'])->middleware("permission:{$key},void")->name("masters.{$slug}.restore");
        Route::delete("/masters/{$slug}/{master}", [$controller, 'destroy'])->middleware("permission:{$key},void")->name("masters.{$slug}.destroy");
        Route::get("/masters/{$slug}-export", [$controller, 'export'])->middleware("permission:{$key},export")->name("masters.{$slug}.export");
        Route::post("/masters/{$slug}-import", [$controller, 'import'])->middleware("permission:{$key},create")->name("masters.{$slug}.import");
    }

    // A4.11 — children lookup feeding cascading pickers (patient address too).
    Route::get('/masters/locations-options', [\App\Http\Controllers\LocationController::class, 'options'])
        ->middleware('permission:A4.11,view')->name('masters.locations.options');

    // A3.9 — qualification types master under HRM (shared MasterController shape).
    Route::get('/hr/qualification-types', [\App\Http\Controllers\QualificationTypeController::class, 'index'])->middleware('permission:A3.9,view')->name('hr.qualification-types');
    Route::post('/hr/qualification-types', [\App\Http\Controllers\QualificationTypeController::class, 'store'])->middleware('permission:A3.9,create')->name('hr.qualification-types.store');
    Route::put('/hr/qualification-types/{master}', [\App\Http\Controllers\QualificationTypeController::class, 'update'])->middleware('permission:A3.9,edit')->name('hr.qualification-types.update');
    Route::patch('/hr/qualification-types/{master}/status', [\App\Http\Controllers\QualificationTypeController::class, 'status'])->middleware('permission:A3.9,edit')->name('hr.qualification-types.status');
    Route::patch('/hr/qualification-types/{master}/restore', [\App\Http\Controllers\QualificationTypeController::class, 'restore'])->middleware('permission:A3.9,void')->name('hr.qualification-types.restore');
    Route::delete('/hr/qualification-types/{master}', [\App\Http\Controllers\QualificationTypeController::class, 'destroy'])->middleware('permission:A3.9,void')->name('hr.qualification-types.destroy');
    Route::get('/hr/qualification-types-export', [\App\Http\Controllers\QualificationTypeController::class, 'export'])->middleware('permission:A3.9,export')->name('hr.qualification-types.export');
    Route::post('/hr/qualification-types-import', [\App\Http\Controllers\QualificationTypeController::class, 'import'])->middleware('permission:A3.9,create')->name('hr.qualification-types.import');

    // A3.5 — doctor schedules under Doctors (shared MasterController shape).
    Route::get('/doctors/schedules', [\App\Http\Controllers\DoctorScheduleController::class, 'index'])->middleware('permission:A3.5,view')->name('doctors.schedules');
    Route::post('/doctors/schedules', [\App\Http\Controllers\DoctorScheduleController::class, 'store'])->middleware('permission:A3.5,create')->name('doctors.schedules.store');
    Route::put('/doctors/schedules/{master}', [\App\Http\Controllers\DoctorScheduleController::class, 'update'])->middleware('permission:A3.5,edit')->name('doctors.schedules.update');
    Route::patch('/doctors/schedules/{master}/status', [\App\Http\Controllers\DoctorScheduleController::class, 'status'])->middleware('permission:A3.5,edit')->name('doctors.schedules.status');
    Route::patch('/doctors/schedules/{master}/restore', [\App\Http\Controllers\DoctorScheduleController::class, 'restore'])->middleware('permission:A3.5,void')->name('doctors.schedules.restore');
    Route::delete('/doctors/schedules/{master}', [\App\Http\Controllers\DoctorScheduleController::class, 'destroy'])->middleware('permission:A3.5,void')->name('doctors.schedules.destroy');
    Route::get('/doctors/schedules-export', [\App\Http\Controllers\DoctorScheduleController::class, 'export'])->middleware('permission:A3.5,export')->name('doctors.schedules.export');
    Route::post('/doctors/schedules-import', [\App\Http\Controllers\DoctorScheduleController::class, 'import'])->middleware('permission:A3.5,create')->name('doctors.schedules.import');

    // A3.3 — specialties tree under Doctors (shared MasterController shape).
    Route::get('/doctors/specialties', [\App\Http\Controllers\SpecialtyController::class, 'index'])->middleware('permission:A3.3,view')->name('doctors.specialties');
    Route::post('/doctors/specialties', [\App\Http\Controllers\SpecialtyController::class, 'store'])->middleware('permission:A3.3,create')->name('doctors.specialties.store');
    Route::put('/doctors/specialties/{master}', [\App\Http\Controllers\SpecialtyController::class, 'update'])->middleware('permission:A3.3,edit')->name('doctors.specialties.update');
    Route::patch('/doctors/specialties/{master}/status', [\App\Http\Controllers\SpecialtyController::class, 'status'])->middleware('permission:A3.3,edit')->name('doctors.specialties.status');
    Route::patch('/doctors/specialties/{master}/restore', [\App\Http\Controllers\SpecialtyController::class, 'restore'])->middleware('permission:A3.3,void')->name('doctors.specialties.restore');
    Route::delete('/doctors/specialties/{master}', [\App\Http\Controllers\SpecialtyController::class, 'destroy'])->middleware('permission:A3.3,void')->name('doctors.specialties.destroy');
    Route::get('/doctors/specialties-export', [\App\Http\Controllers\SpecialtyController::class, 'export'])->middleware('permission:A3.3,export')->name('doctors.specialties.export');
    Route::post('/doctors/specialties-import', [\App\Http\Controllers\SpecialtyController::class, 'import'])->middleware('permission:A3.3,create')->name('doctors.specialties.import');

    // A3.4 — doctor profiles under Doctors (shared MasterController shape).
    Route::get('/doctors/profiles', [\App\Http\Controllers\DoctorProfileController::class, 'index'])->middleware('permission:A3.4,view')->name('doctors.profiles');
    Route::post('/doctors/profiles', [\App\Http\Controllers\DoctorProfileController::class, 'store'])->middleware('permission:A3.4,create')->name('doctors.profiles.store');
    Route::put('/doctors/profiles/{master}', [\App\Http\Controllers\DoctorProfileController::class, 'update'])->middleware('permission:A3.4,edit')->name('doctors.profiles.update');
    Route::patch('/doctors/profiles/{master}/status', [\App\Http\Controllers\DoctorProfileController::class, 'status'])->middleware('permission:A3.4,edit')->name('doctors.profiles.status');
    Route::patch('/doctors/profiles/{master}/restore', [\App\Http\Controllers\DoctorProfileController::class, 'restore'])->middleware('permission:A3.4,void')->name('doctors.profiles.restore');
    Route::delete('/doctors/profiles/{master}', [\App\Http\Controllers\DoctorProfileController::class, 'destroy'])->middleware('permission:A3.4,void')->name('doctors.profiles.destroy');
    Route::get('/doctors/profiles-export', [\App\Http\Controllers\DoctorProfileController::class, 'export'])->middleware('permission:A3.4,export')->name('doctors.profiles.export');
    Route::post('/doctors/profiles-import', [\App\Http\Controllers\DoctorProfileController::class, 'import'])->middleware('permission:A3.4,create')->name('doctors.profiles.import');

    // A3.10 — professional councils under Doctors (shared MasterController shape).
    Route::get('/doctors/councils', [\App\Http\Controllers\ProfessionalCouncilController::class, 'index'])->middleware('permission:A3.10,view')->name('doctors.councils');
    Route::post('/doctors/councils', [\App\Http\Controllers\ProfessionalCouncilController::class, 'store'])->middleware('permission:A3.10,create')->name('doctors.councils.store');
    Route::put('/doctors/councils/{master}', [\App\Http\Controllers\ProfessionalCouncilController::class, 'update'])->middleware('permission:A3.10,edit')->name('doctors.councils.update');
    Route::patch('/doctors/councils/{master}/status', [\App\Http\Controllers\ProfessionalCouncilController::class, 'status'])->middleware('permission:A3.10,edit')->name('doctors.councils.status');
    Route::patch('/doctors/councils/{master}/restore', [\App\Http\Controllers\ProfessionalCouncilController::class, 'restore'])->middleware('permission:A3.10,void')->name('doctors.councils.restore');
    Route::delete('/doctors/councils/{master}', [\App\Http\Controllers\ProfessionalCouncilController::class, 'destroy'])->middleware('permission:A3.10,void')->name('doctors.councils.destroy');
    Route::get('/doctors/councils-export', [\App\Http\Controllers\ProfessionalCouncilController::class, 'export'])->middleware('permission:A3.10,export')->name('doctors.councils.export');
    Route::post('/doctors/councils-import', [\App\Http\Controllers\ProfessionalCouncilController::class, 'import'])->middleware('permission:A3.10,create')->name('doctors.councils.import');

    // A3.2 — designations master under HRM (shared MasterController shape).
    Route::get('/hr/designations', [\App\Http\Controllers\DesignationController::class, 'index'])->middleware('permission:A3.2,view')->name('hr.designations');
    Route::post('/hr/designations', [\App\Http\Controllers\DesignationController::class, 'store'])->middleware('permission:A3.2,create')->name('hr.designations.store');
    Route::put('/hr/designations/{master}', [\App\Http\Controllers\DesignationController::class, 'update'])->middleware('permission:A3.2,edit')->name('hr.designations.update');
    Route::patch('/hr/designations/{master}/status', [\App\Http\Controllers\DesignationController::class, 'status'])->middleware('permission:A3.2,edit')->name('hr.designations.status');
    Route::patch('/hr/designations/{master}/restore', [\App\Http\Controllers\DesignationController::class, 'restore'])->middleware('permission:A3.2,void')->name('hr.designations.restore');
    Route::delete('/hr/designations/{master}', [\App\Http\Controllers\DesignationController::class, 'destroy'])->middleware('permission:A3.2,void')->name('hr.designations.destroy');
    Route::get('/hr/designations-export', [\App\Http\Controllers\DesignationController::class, 'export'])->middleware('permission:A3.2,export')->name('hr.designations.export');
    Route::post('/hr/designations-import', [\App\Http\Controllers\DesignationController::class, 'import'])->middleware('permission:A3.2,create')->name('hr.designations.import');

    // A3.1 — staff/employee register under HRM (shared MasterController shape).
    Route::get('/hr/staff', [\App\Http\Controllers\StaffController::class, 'index'])->middleware('permission:A3.1,view')->name('hr.staff');
    Route::post('/hr/staff', [\App\Http\Controllers\StaffController::class, 'store'])->middleware('permission:A3.1,create')->name('hr.staff.store');
    Route::put('/hr/staff/{master}', [\App\Http\Controllers\StaffController::class, 'update'])->middleware('permission:A3.1,edit')->name('hr.staff.update');
    Route::patch('/hr/staff/{master}/status', [\App\Http\Controllers\StaffController::class, 'status'])->middleware('permission:A3.1,edit')->name('hr.staff.status');
    Route::patch('/hr/staff/{master}/restore', [\App\Http\Controllers\StaffController::class, 'restore'])->middleware('permission:A3.1,void')->name('hr.staff.restore');
    Route::delete('/hr/staff/{master}', [\App\Http\Controllers\StaffController::class, 'destroy'])->middleware('permission:A3.1,void')->name('hr.staff.destroy');
    Route::get('/hr/staff-export', [\App\Http\Controllers\StaffController::class, 'export'])->middleware('permission:A3.1,export')->name('hr.staff.export');
    Route::post('/hr/staff-import', [\App\Http\Controllers\StaffController::class, 'import'])->middleware('permission:A3.1,create')->name('hr.staff.import');

    // A3.6 — shift definitions master under HRM (shared MasterController shape).
    Route::get('/hr/shift-definitions', [\App\Http\Controllers\ShiftDefinitionController::class, 'index'])->middleware('permission:A3.6,view')->name('hr.shift-definitions');
    Route::post('/hr/shift-definitions', [\App\Http\Controllers\ShiftDefinitionController::class, 'store'])->middleware('permission:A3.6,create')->name('hr.shift-definitions.store');
    Route::put('/hr/shift-definitions/{master}', [\App\Http\Controllers\ShiftDefinitionController::class, 'update'])->middleware('permission:A3.6,edit')->name('hr.shift-definitions.update');
    Route::patch('/hr/shift-definitions/{master}/status', [\App\Http\Controllers\ShiftDefinitionController::class, 'status'])->middleware('permission:A3.6,edit')->name('hr.shift-definitions.status');
    Route::patch('/hr/shift-definitions/{master}/restore', [\App\Http\Controllers\ShiftDefinitionController::class, 'restore'])->middleware('permission:A3.6,void')->name('hr.shift-definitions.restore');
    Route::delete('/hr/shift-definitions/{master}', [\App\Http\Controllers\ShiftDefinitionController::class, 'destroy'])->middleware('permission:A3.6,void')->name('hr.shift-definitions.destroy');
    Route::get('/hr/shift-definitions-export', [\App\Http\Controllers\ShiftDefinitionController::class, 'export'])->middleware('permission:A3.6,export')->name('hr.shift-definitions.export');
    Route::post('/hr/shift-definitions-import', [\App\Http\Controllers\ShiftDefinitionController::class, 'import'])->middleware('permission:A3.6,create')->name('hr.shift-definitions.import');

    // A3.8 — holidays calendar master under HRM (shared MasterController shape).
    Route::get('/hr/holidays', [\App\Http\Controllers\HolidayController::class, 'index'])->middleware('permission:A3.8,view')->name('hr.holidays');
    Route::post('/hr/holidays', [\App\Http\Controllers\HolidayController::class, 'store'])->middleware('permission:A3.8,create')->name('hr.holidays.store');
    Route::put('/hr/holidays/{master}', [\App\Http\Controllers\HolidayController::class, 'update'])->middleware('permission:A3.8,edit')->name('hr.holidays.update');
    Route::patch('/hr/holidays/{master}/status', [\App\Http\Controllers\HolidayController::class, 'status'])->middleware('permission:A3.8,edit')->name('hr.holidays.status');
    Route::patch('/hr/holidays/{master}/restore', [\App\Http\Controllers\HolidayController::class, 'restore'])->middleware('permission:A3.8,void')->name('hr.holidays.restore');
    Route::delete('/hr/holidays/{master}', [\App\Http\Controllers\HolidayController::class, 'destroy'])->middleware('permission:A3.8,void')->name('hr.holidays.destroy');
    Route::get('/hr/holidays-export', [\App\Http\Controllers\HolidayController::class, 'export'])->middleware('permission:A3.8,export')->name('hr.holidays.export');
    Route::post('/hr/holidays-import', [\App\Http\Controllers\HolidayController::class, 'import'])->middleware('permission:A3.8,create')->name('hr.holidays.import');

    // A3.7 — leave types master under HRM (shared MasterController shape).
    Route::get('/hr/leave-types', [\App\Http\Controllers\LeaveTypeController::class, 'index'])->middleware('permission:A3.7,view')->name('hr.leave-types');
    Route::post('/hr/leave-types', [\App\Http\Controllers\LeaveTypeController::class, 'store'])->middleware('permission:A3.7,create')->name('hr.leave-types.store');
    Route::put('/hr/leave-types/{master}', [\App\Http\Controllers\LeaveTypeController::class, 'update'])->middleware('permission:A3.7,edit')->name('hr.leave-types.update');
    Route::patch('/hr/leave-types/{master}/status', [\App\Http\Controllers\LeaveTypeController::class, 'status'])->middleware('permission:A3.7,edit')->name('hr.leave-types.status');
    Route::patch('/hr/leave-types/{master}/restore', [\App\Http\Controllers\LeaveTypeController::class, 'restore'])->middleware('permission:A3.7,void')->name('hr.leave-types.restore');
    Route::delete('/hr/leave-types/{master}', [\App\Http\Controllers\LeaveTypeController::class, 'destroy'])->middleware('permission:A3.7,void')->name('hr.leave-types.destroy');
    Route::get('/hr/leave-types-export', [\App\Http\Controllers\LeaveTypeController::class, 'export'])->middleware('permission:A3.7,export')->name('hr.leave-types.export');
    Route::post('/hr/leave-types-import', [\App\Http\Controllers\LeaveTypeController::class, 'import'])->middleware('permission:A3.7,create')->name('hr.leave-types.import');

    // B1.1/B1.2 — patients (transactional, not a master).
    Route::get('/patients', [\App\Http\Controllers\PatientController::class, 'index'])
        ->middleware('permission:B1.2,view')->name('patients.index');
    Route::get('/patients/new', [\App\Http\Controllers\PatientController::class, 'create'])
        ->middleware('permission:B1.1,view')->name('patients.create');
    Route::post('/patients', [\App\Http\Controllers\PatientController::class, 'store'])
        ->middleware('permission:B1.1,create')->name('patients.store');
    // B1.7 — photo + documents: gated private-file serving, upload,
    // download and soft-delete.
    Route::get('/patients/{patient}/photo', [\App\Http\Controllers\PatientDocumentController::class, 'photo'])
        ->middleware('permission:B1.7,view')->name('patients.photo');
    Route::post('/patients/{patient}/photo', [\App\Http\Controllers\PatientDocumentController::class, 'updatePhoto'])
        ->middleware('permission:B1.7,edit')->name('patients.photo.update');
    Route::get('/patients/{patient}/documents', [\App\Http\Controllers\PatientDocumentController::class, 'index'])
        ->middleware('permission:B1.7,view')->name('patients.documents');
    Route::post('/patients/{patient}/documents', [\App\Http\Controllers\PatientDocumentController::class, 'store'])
        ->middleware('permission:B1.7,create')->name('patients.documents.store');
    Route::get('/patients/{patient}/documents/{doc}', [\App\Http\Controllers\PatientDocumentController::class, 'download'])
        ->middleware('permission:B1.7,view')->name('patients.documents.download');
    Route::delete('/patients/{patient}/documents/{doc}', [\App\Http\Controllers\PatientDocumentController::class, 'destroy'])
        ->middleware('permission:B1.7,void')->name('patients.documents.destroy');
    // B1.4 — duplicate detection & merge (literals before {patient}).
    Route::get('/patients/duplicates', [\App\Http\Controllers\PatientMergeController::class, 'index'])
        ->middleware('permission:B1.4,view')->name('patients.duplicates');
    Route::get('/patients/merge', [\App\Http\Controllers\PatientMergeController::class, 'create'])
        ->middleware('permission:B1.4,view')->name('patients.merge');
    Route::get('/patients/merge/search', [\App\Http\Controllers\PatientMergeController::class, 'search'])
        ->middleware('permission:B1.4,view')->name('patients.merge.search');
    Route::post('/patients/merge', [\App\Http\Controllers\PatientMergeController::class, 'merge'])
        ->middleware('permission:B1.4,edit')->name('patients.merge.store');
    // B1.5 — NOK / guardian / guarantor contacts.
    Route::get('/patients/{patient}/contacts', [\App\Http\Controllers\PatientContactController::class, 'index'])
        ->middleware('permission:B1.5,view')->name('patients.contacts');
    Route::post('/patients/{patient}/contacts', [\App\Http\Controllers\PatientContactController::class, 'store'])
        ->middleware('permission:B1.5,create')->name('patients.contacts.store');
    Route::put('/patients/{patient}/contacts/{contact}', [\App\Http\Controllers\PatientContactController::class, 'update'])
        ->middleware('permission:B1.5,edit')->name('patients.contacts.update');
    Route::patch('/patients/{patient}/contacts/{contact}/primary', [\App\Http\Controllers\PatientContactController::class, 'setPrimary'])
        ->middleware('permission:B1.5,edit')->name('patients.contacts.primary');
    Route::delete('/patients/{patient}/contacts/{contact}', [\App\Http\Controllers\PatientContactController::class, 'destroy'])
        ->middleware('permission:B1.5,void')->name('patients.contacts.destroy');
    // B1.6 — printable ID card with the MRN barcode.
    Route::get('/patients/{patient}/card', [\App\Http\Controllers\PatientCardController::class, 'show'])
        ->middleware('permission:B1.6,view')->name('patients.card');
    // B1.8 — sponsor/insurance coverage links on a patient.
    Route::get('/patients/{patient}/sponsors', [\App\Http\Controllers\PatientSponsorController::class, 'index'])
        ->middleware('permission:B1.8,view')->name('patients.sponsors');
    Route::post('/patients/{patient}/sponsors', [\App\Http\Controllers\PatientSponsorController::class, 'store'])
        ->middleware('permission:B1.8,create')->name('patients.sponsors.store');
    Route::put('/patients/{patient}/sponsors/{link}', [\App\Http\Controllers\PatientSponsorController::class, 'update'])
        ->middleware('permission:B1.8,edit')->name('patients.sponsors.update');
    Route::patch('/patients/{patient}/sponsors/{link}/primary', [\App\Http\Controllers\PatientSponsorController::class, 'setPrimary'])
        ->middleware('permission:B1.8,edit')->name('patients.sponsors.primary');
    Route::delete('/patients/{patient}/sponsors/{link}', [\App\Http\Controllers\PatientSponsorController::class, 'destroy'])
        ->middleware('permission:B1.8,void')->name('patients.sponsors.destroy');
    // B1.9 — category change history + approval flow.
    Route::get('/patients/{patient}/category', [\App\Http\Controllers\PatientCategoryChangeController::class, 'index'])
        ->middleware('permission:B1.9,view')->name('patients.category');
    Route::post('/patients/{patient}/category', [\App\Http\Controllers\PatientCategoryChangeController::class, 'store'])
        ->middleware('permission:B1.9,edit')->name('patients.category.store');
    Route::post('/patients/{patient}/category/{change}/approve', [\App\Http\Controllers\PatientCategoryChangeController::class, 'approve'])
        ->middleware('permission:B1.9,approve')->name('patients.category.approve');
    Route::post('/patients/{patient}/category/{change}/reject', [\App\Http\Controllers\PatientCategoryChangeController::class, 'reject'])
        ->middleware('permission:B1.9,approve')->name('patients.category.reject');
    // B1.3 — profile view, demographics edit, deactivate, delete/restore.
    Route::get('/patients/{patient}', [\App\Http\Controllers\PatientController::class, 'show'])
        ->middleware('permission:B1.3,view')->name('patients.show');
    Route::get('/patients/{patient}/edit', [\App\Http\Controllers\PatientController::class, 'edit'])
        ->middleware('permission:B1.3,edit')->name('patients.edit');
    Route::put('/patients/{patient}', [\App\Http\Controllers\PatientController::class, 'update'])
        ->middleware('permission:B1.3,edit')->name('patients.update');
    Route::patch('/patients/{patient}/status', [\App\Http\Controllers\PatientController::class, 'status'])
        ->middleware('permission:B1.3,edit')->name('patients.status');
    Route::patch('/patients/{patient}/restore', [\App\Http\Controllers\PatientController::class, 'restore'])
        ->middleware('permission:B1.3,void')->name('patients.restore');
    Route::delete('/patients/{patient}', [\App\Http\Controllers\PatientController::class, 'destroy'])
        ->middleware('permission:B1.3,void')->name('patients.destroy');

    // B2 — appointments & scheduling (literal sub-paths before {appointment}).
    // B2.3 — list + lifecycle actions.
    Route::get('/appointments', [\App\Http\Controllers\AppointmentController::class, 'index'])
        ->middleware('permission:B2.3,view')->name('appointments');
    Route::get('/appointments/slots', [\App\Http\Controllers\AppointmentController::class, 'slots'])
        ->middleware('permission:B2.3,view')->name('appointments.slots');
    Route::patch('/appointments/{appointment}/check-in', [\App\Http\Controllers\AppointmentController::class, 'checkIn'])
        ->middleware('permission:B2.3,edit')->name('appointments.check-in');
    Route::patch('/appointments/{appointment}/start-consult', [\App\Http\Controllers\AppointmentController::class, 'startConsult'])
        ->middleware('permission:B2.3,edit')->name('appointments.start-consult');
    Route::patch('/appointments/{appointment}/complete', [\App\Http\Controllers\AppointmentController::class, 'complete'])
        ->middleware('permission:B2.3,edit')->name('appointments.complete');
    Route::patch('/appointments/{appointment}/reschedule', [\App\Http\Controllers\AppointmentController::class, 'reschedule'])
        ->middleware('permission:B2.3,edit')->name('appointments.reschedule');
    Route::patch('/appointments/{appointment}/cancel', [\App\Http\Controllers\AppointmentController::class, 'cancel'])
        ->middleware('permission:B2.3,void')->name('appointments.cancel');
    Route::patch('/appointments/{appointment}/no-show', [\App\Http\Controllers\AppointmentController::class, 'noShow'])
        ->middleware('permission:B2.6,edit')->name('appointments.no-show');
    // B2.1 — booking + its scoped patient search.
    Route::get('/appointments/book', [\App\Http\Controllers\AppointmentBookingController::class, 'create'])
        ->middleware('permission:B2.1,view')->name('appointments.book');
    Route::get('/appointments/book/search', [\App\Http\Controllers\AppointmentBookingController::class, 'patientSearch'])
        ->middleware('permission:B2.1,view')->name('appointments.book.search');
    Route::post('/appointments/book', [\App\Http\Controllers\AppointmentBookingController::class, 'store'])
        ->middleware('permission:B2.1,create')->name('appointments.book.store');
    // B2.2 — doctor calendar / slots.
    Route::get('/appointments/calendar', [\App\Http\Controllers\DoctorCalendarController::class, 'index'])
        ->middleware('permission:B2.2,view')->name('appointments.calendar');
    Route::get('/appointments/calendar/events', [\App\Http\Controllers\DoctorCalendarController::class, 'events'])
        ->middleware('permission:B2.2,view')->name('appointments.calendar.events');
    // B2.4 — walk-in registration (own gated search route, same action).
    Route::get('/appointments/walk-in', [\App\Http\Controllers\WalkInController::class, 'create'])
        ->middleware('permission:B2.4,view')->name('appointments.walk-in');
    Route::get('/appointments/walk-in/search', [\App\Http\Controllers\AppointmentBookingController::class, 'patientSearch'])
        ->middleware('permission:B2.4,view')->name('appointments.walk-in.search');
    Route::post('/appointments/walk-in', [\App\Http\Controllers\WalkInController::class, 'store'])
        ->middleware('permission:B2.4,create')->name('appointments.walk-in.store');
    // B2.5 — SMS reminder queue.
    Route::get('/appointments/reminders', [\App\Http\Controllers\AppointmentReminderController::class, 'index'])
        ->middleware('permission:B2.5,view')->name('appointments.reminders');
    Route::post('/appointments/reminders/generate', [\App\Http\Controllers\AppointmentReminderController::class, 'generate'])
        ->middleware('permission:B2.5,create')->name('appointments.reminders.generate');
    // B2.6 — no-show tracking.
    Route::get('/appointments/no-shows', [\App\Http\Controllers\NoShowController::class, 'index'])
        ->middleware('permission:B2.6,view')->name('appointments.no-shows');

    // B3 — queue & visit management.
    // B3.1 — check-in desk: expected bookings + walk-in + today's arrivals.
    Route::get('/visits/check-in', [\App\Http\Controllers\VisitCheckInController::class, 'index'])
        ->middleware('permission:B3.1,view')->name('visits.check-in');
    Route::get('/visits/check-in/search', [\App\Http\Controllers\AppointmentBookingController::class, 'patientSearch'])
        ->middleware('permission:B3.1,view')->name('visits.check-in.search');
    Route::post('/visits/check-in/appointment/{appointment}', [\App\Http\Controllers\VisitCheckInController::class, 'fromAppointment'])
        ->middleware('permission:B3.1,create')->name('visits.check-in.appointment');
    Route::post('/visits/check-in/walk-in', [\App\Http\Controllers\VisitCheckInController::class, 'walkIn'])
        ->middleware('permission:B3.1,create')->name('visits.check-in.walk-in');
    Route::patch('/visits/{visit}/cancel', [\App\Http\Controllers\VisitCheckInController::class, 'cancel'])
        ->middleware('permission:B3.1,void')->name('visits.cancel');

    // B3.2 — Token / Queue Management (the queue desk)
    Route::get('/visits/queue', [\App\Http\Controllers\QueueController::class, 'index'])
        ->middleware('permission:B3.2,view')->name('visits.queue');
    Route::post('/visits/queue/call-next', [\App\Http\Controllers\QueueController::class, 'callNext'])
        ->middleware('permission:B3.2,edit')->name('visits.queue.call-next');
    Route::post('/visits/queue/tokens/{token}/call', [\App\Http\Controllers\QueueController::class, 'call'])
        ->middleware('permission:B3.2,edit')->name('visits.queue.call');
    Route::post('/visits/queue/tokens/{token}/start', [\App\Http\Controllers\QueueController::class, 'start'])
        ->middleware('permission:B3.2,edit')->name('visits.queue.start');
    Route::post('/visits/queue/tokens/{token}/no-answer', [\App\Http\Controllers\QueueController::class, 'noAnswer'])
        ->middleware('permission:B3.2,edit')->name('visits.queue.no-answer');
    Route::post('/visits/queue/tokens/{token}/recall', [\App\Http\Controllers\QueueController::class, 'recall'])
        ->middleware('permission:B3.2,edit')->name('visits.queue.recall');
    Route::post('/visits/queue/tokens/{token}/done', [\App\Http\Controllers\QueueController::class, 'done'])
        ->middleware('permission:B3.2,edit')->name('visits.queue.done');

    // B3.4 — Triage Queue (the nurse's lane — triage-point tokens only)
    Route::get('/visits/triage', [\App\Http\Controllers\TriageQueueController::class, 'index'])
        ->middleware('permission:B3.4,view')->name('visits.triage');
    Route::post('/visits/triage/call-next', [\App\Http\Controllers\TriageQueueController::class, 'callNext'])
        ->middleware('permission:B3.4,edit')->name('visits.triage.call-next');
    Route::post('/visits/triage/tokens/{token}/call', [\App\Http\Controllers\TriageQueueController::class, 'call'])
        ->middleware('permission:B3.4,edit')->name('visits.triage.call');
    Route::post('/visits/triage/tokens/{token}/start', [\App\Http\Controllers\TriageQueueController::class, 'start'])
        ->middleware('permission:B3.4,edit')->name('visits.triage.start');
    Route::post('/visits/triage/tokens/{token}/no-answer', [\App\Http\Controllers\TriageQueueController::class, 'noAnswer'])
        ->middleware('permission:B3.4,edit')->name('visits.triage.no-answer');
    Route::post('/visits/triage/tokens/{token}/recall', [\App\Http\Controllers\TriageQueueController::class, 'recall'])
        ->middleware('permission:B3.4,edit')->name('visits.triage.recall');
    Route::post('/visits/triage/tokens/{token}/back-to-waiting', [\App\Http\Controllers\TriageQueueController::class, 'backToWaiting'])
        ->middleware('permission:B3.4,edit')->name('visits.triage.back-to-waiting');
    Route::post('/visits/triage/tokens/{token}/send-to-doctor', [\App\Http\Controllers\TriageQueueController::class, 'sendToDoctor'])
        ->middleware('permission:B3.4,edit')->name('visits.triage.send-to-doctor');
    Route::patch('/visits/triage/tokens/{token}/left', [\App\Http\Controllers\TriageQueueController::class, 'left'])
        ->middleware('permission:B3.4,void')->name('visits.triage.left');

    // B3.3 — Queue Display Screen (waiting-room board; token numbers
    // only — the feed carries no patient data by design)
    Route::get('/visits/board', [\App\Http\Controllers\QueueBoardController::class, 'index'])
        ->middleware('permission:B3.3,view')->name('visits.board');
    Route::get('/visits/board/feed', [\App\Http\Controllers\QueueBoardController::class, 'feed'])
        ->middleware('permission:B3.3,view')->name('visits.board.feed');

    // B3.5 — Visit History (per-patient encounter ledger; read-only,
    // the ledger read itself is audited)
    Route::get('/visits/history', [\App\Http\Controllers\VisitHistoryController::class, 'index'])
        ->middleware('permission:B3.5,view')->name('visits.history');
    Route::get('/visits/history/search', [\App\Http\Controllers\VisitHistoryController::class, 'patientSearch'])
        ->middleware('permission:B3.5,view')->name('visits.history.search');

    // B3.6 — Referral In / Out (the tracking registry; the doctor's
    // letter document itself is B5.10)
    Route::get('/visits/referrals', [\App\Http\Controllers\ReferralController::class, 'index'])
        ->middleware('permission:B3.6,view')->name('visits.referrals');
    Route::get('/visits/referrals/search', [\App\Http\Controllers\ReferralController::class, 'patientSearch'])
        ->middleware('permission:B3.6,view')->name('visits.referrals.search');
    Route::get('/visits/referrals/open-visits', [\App\Http\Controllers\ReferralController::class, 'openVisits'])
        ->middleware('permission:B3.6,view')->name('visits.referrals.open-visits');
    Route::post('/visits/referrals', [\App\Http\Controllers\ReferralController::class, 'store'])
        ->middleware('permission:B3.6,create')->name('visits.referrals.store');
    Route::post('/visits/referrals/{referral}/send', [\App\Http\Controllers\ReferralController::class, 'send'])
        ->middleware('permission:B3.6,edit')->name('visits.referrals.send');
    Route::post('/visits/referrals/{referral}/accept', [\App\Http\Controllers\ReferralController::class, 'accept'])
        ->middleware('permission:B3.6,edit')->name('visits.referrals.accept');
    Route::post('/visits/referrals/{referral}/reject', [\App\Http\Controllers\ReferralController::class, 'reject'])
        ->middleware('permission:B3.6,edit')->name('visits.referrals.reject');
    Route::post('/visits/referrals/{referral}/complete', [\App\Http\Controllers\ReferralController::class, 'complete'])
        ->middleware('permission:B3.6,edit')->name('visits.referrals.complete');
    Route::patch('/visits/referrals/{referral}/cancel', [\App\Http\Controllers\ReferralController::class, 'cancel'])
        ->middleware('permission:B3.6,void')->name('visits.referrals.cancel');

    // B4.1 — Vitals Capture (catalog-driven readings on an in-triage
    // visit; reached from the triage lane's with-the-nurse card)
    Route::get('/visits/{visit}/vitals', [\App\Http\Controllers\VitalsController::class, 'show'])
        ->middleware('permission:B4.1,view')->name('visits.vitals');
    Route::post('/visits/{visit}/vitals', [\App\Http\Controllers\VitalsController::class, 'store'])
        ->middleware('permission:B4.1,create')->name('visits.vitals.store');
});

require __DIR__.'/auth.php';
