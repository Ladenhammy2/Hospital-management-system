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

    // /help — sidebar link; placeholder until a real help module lands.
    Route::get('/help', fn () => \Inertia\Inertia::render('Placeholder', [
        'section' => 'Support',
        'title' => 'Help & Center',
        'description' => 'User guides, keyboard shortcuts and support contacts are being prepared. In the meantime, contact your system administrator.',
        'pageKey' => 'HELP',
    ]))->name('help');

    // A1.9 — Number sequence settings (configure existing rows only).
    Route::get('/settings/number-sequences', [\App\Http\Controllers\NumberSequenceSettingsController::class, 'index'])->middleware('permission:A1.9,view')->name('settings.number-sequences');
    Route::put('/settings/number-sequences/{sequence}', [\App\Http\Controllers\NumberSequenceSettingsController::class, 'update'])->middleware('permission:A1.9,edit')->name('settings.number-sequences.update');
    Route::get('/settings/number-sequences-export', [\App\Http\Controllers\NumberSequenceSettingsController::class, 'export'])->middleware('permission:A1.9,export')->name('settings.number-sequences.export');

    // A9.6 — payment-method settings: fixed vocabulary, per-method
    // label/enabled/requires-reference; no arbitrary methods (enum surface).
    Route::get('/settings/payment-methods', [\App\Http\Controllers\PaymentMethodSettingsController::class, 'index'])->middleware('permission:A9.6,view')->name('settings.payment-methods');
    Route::put('/settings/payment-methods/{method}', [\App\Http\Controllers\PaymentMethodSettingsController::class, 'update'])->middleware('permission:A9.6,edit')->name('settings.payment-methods.update');
    // A10.2 — queue/token lane config over the fixed SERVICE_POINTS list.
    Route::get('/settings/queue-points', [\App\Http\Controllers\QueuePointSettingsController::class, 'index'])->middleware('permission:A10.2,view')->name('settings.queue-points');
    Route::put('/settings/queue-points/{point}', [\App\Http\Controllers\QueuePointSettingsController::class, 'update'])->middleware('permission:A10.2,edit')->name('settings.queue-points.update');
    // A10.4 — SMS gateway settings + manual dispatch flush.
    Route::get('/settings/sms-gateway', [\App\Http\Controllers\GatewaySettingsController::class, 'index'])->middleware('permission:A10.4,view')->name('settings.sms-gateway');
    Route::put('/settings/sms-gateway', [\App\Http\Controllers\GatewaySettingsController::class, 'update'])->middleware('permission:A10.4,edit')->name('settings.sms-gateway.update');
    Route::post('/settings/sms-gateway/flush', [\App\Http\Controllers\GatewaySettingsController::class, 'flush'])->middleware('permission:A10.4,edit')->name('settings.sms-gateway.flush');

    // A9.22 — payment gateway (V-13 outbound): provider credentials +
    // the method callbacks settle as. The inbound callback route lives
    // in routes/api.php under the `payment`-scope integration key.
    Route::get('/settings/payment-gateway', [\App\Http\Controllers\PaymentGatewaySettingsController::class, 'index'])->middleware('permission:A9.22,view')->name('settings.payment-gateway');
    Route::put('/settings/payment-gateway', [\App\Http\Controllers\PaymentGatewaySettingsController::class, 'update'])->middleware('permission:A9.22,edit')->name('settings.payment-gateway.update');

    // B16.3 — integration keys (A-10 machine credentials): the registry
    // behind every V-13 endpoint. Mint/rotate re-render with the
    // `minted` prop — the plaintext token appears once, never in a
    // flash/toast; only its hash persists. §3.2: own/department data
    // scopes see and manage only their branch's keys.
    Route::get('/settings/integration-keys', [\App\Http\Controllers\IntegrationKeyController::class, 'index'])->middleware('permission:B16.3,view')->name('settings.integration-keys');
    Route::post('/settings/integration-keys', [\App\Http\Controllers\IntegrationKeyController::class, 'store'])->middleware('permission:B16.3,create')->name('settings.integration-keys.store');
    Route::post('/settings/integration-keys/{key}/rotate', [\App\Http\Controllers\IntegrationKeyController::class, 'rotate'])->middleware('permission:B16.3,edit')->name('settings.integration-keys.rotate');
    Route::post('/settings/integration-keys/{key}/revoke', [\App\Http\Controllers\IntegrationKeyController::class, 'revoke'])->middleware('permission:B16.3,void')->name('settings.integration-keys.revoke');

    // A9.5 — consultation fee schedules: doctor×clinic×visit_type×
    // category pricing resolved at booking (most-specific row wins).
    Route::get('/billing/fee-schedules', [\App\Http\Controllers\FeeScheduleController::class, 'index'])->middleware('permission:A9.5,view')->name('billing.fee-schedules');
    Route::post('/billing/fee-schedules', [\App\Http\Controllers\FeeScheduleController::class, 'store'])->middleware('permission:A9.5,create')->name('billing.fee-schedules.store');
    Route::put('/billing/fee-schedules/{feeSchedule}', [\App\Http\Controllers\FeeScheduleController::class, 'update'])->middleware('permission:A9.5,edit')->name('billing.fee-schedules.update');
    Route::patch('/billing/fee-schedules/{feeSchedule}/status', [\App\Http\Controllers\FeeScheduleController::class, 'status'])->middleware('permission:A9.5,edit')->name('billing.fee-schedules.status');
    Route::delete('/billing/fee-schedules/{feeSchedule}', [\App\Http\Controllers\FeeScheduleController::class, 'destroy'])->middleware('permission:A9.5,void')->name('billing.fee-schedules.destroy');

    // A9.18 — insurance plans: sponsor products a coverage link picks;
    // plan defaults cascade (copay → limit → category whitelist).
    Route::get('/masters/insurance-plans', [\App\Http\Controllers\InsurancePlanController::class, 'index'])->middleware('permission:A9.18,view')->name('masters.insurance-plans');
    Route::post('/masters/insurance-plans', [\App\Http\Controllers\InsurancePlanController::class, 'store'])->middleware('permission:A9.18,create')->name('masters.insurance-plans.store');
    Route::put('/masters/insurance-plans/{insurancePlan}', [\App\Http\Controllers\InsurancePlanController::class, 'update'])->middleware('permission:A9.18,edit')->name('masters.insurance-plans.update');
    Route::patch('/masters/insurance-plans/{insurancePlan}/status', [\App\Http\Controllers\InsurancePlanController::class, 'status'])->middleware('permission:A9.18,edit')->name('masters.insurance-plans.status');
    Route::delete('/masters/insurance-plans/{insurancePlan}', [\App\Http\Controllers\InsurancePlanController::class, 'destroy'])->middleware('permission:A9.18,void')->name('masters.insurance-plans.destroy');

    // A9.21 — packages: service bundles that expand at charge time
    // (priced header line + zero-price component rows).
    Route::get('/masters/packages', [\App\Http\Controllers\PackageController::class, 'index'])->middleware('permission:A9.21,view')->name('masters.packages');
    Route::post('/masters/packages', [\App\Http\Controllers\PackageController::class, 'store'])->middleware('permission:A9.21,create')->name('masters.packages.store');
    Route::put('/masters/packages/{package}', [\App\Http\Controllers\PackageController::class, 'update'])->middleware('permission:A9.21,edit')->name('masters.packages.update');
    Route::patch('/masters/packages/{package}/status', [\App\Http\Controllers\PackageController::class, 'status'])->middleware('permission:A9.21,edit')->name('masters.packages.status');
    Route::delete('/masters/packages/{package}', [\App\Http\Controllers\PackageController::class, 'destroy'])->middleware('permission:A9.21,void')->name('masters.packages.destroy');

    // A8.12 — drug UoM conversions: pack/outer unit → factor × the
    // drug's stock-keeping unit (units_of_measure stays on A6.6).
    Route::get('/masters/uom-conversions', [\App\Http\Controllers\DrugUomConversionController::class, 'index'])->middleware('permission:A8.12,view')->name('masters.uom-conversions');
    Route::post('/masters/uom-conversions', [\App\Http\Controllers\DrugUomConversionController::class, 'store'])->middleware('permission:A8.12,create')->name('masters.uom-conversions.store');
    Route::delete('/masters/uom-conversions/{conversion}', [\App\Http\Controllers\DrugUomConversionController::class, 'destroy'])->middleware('permission:A8.12,void')->name('masters.uom-conversions.destroy');

    // A8.15 — drug interaction pairs (generic × generic, C-2 sign gate).
    Route::get('/masters/drug-interactions', [\App\Http\Controllers\DrugInteractionController::class, 'index'])->middleware('permission:A8.15,view')->name('masters.drug-interactions');
    Route::post('/masters/drug-interactions', [\App\Http\Controllers\DrugInteractionController::class, 'store'])->middleware('permission:A8.15,create')->name('masters.drug-interactions.store');
    Route::put('/masters/drug-interactions/{interaction}', [\App\Http\Controllers\DrugInteractionController::class, 'update'])->middleware('permission:A8.15,edit')->name('masters.drug-interactions.update');
    Route::delete('/masters/drug-interactions/{interaction}', [\App\Http\Controllers\DrugInteractionController::class, 'destroy'])->middleware('permission:A8.15,void')->name('masters.drug-interactions.destroy');

    // A8.16 — generic × condition contraindication rules (C-2 sign gate).
    Route::get('/masters/drug-contraindications', [\App\Http\Controllers\DrugContraindicationController::class, 'index'])->middleware('permission:A8.16,view')->name('masters.drug-contraindications');
    Route::post('/masters/drug-contraindications', [\App\Http\Controllers\DrugContraindicationController::class, 'store'])->middleware('permission:A8.16,create')->name('masters.drug-contraindications.store');
    Route::delete('/masters/drug-contraindications/{contraindication}', [\App\Http\Controllers\DrugContraindicationController::class, 'destroy'])->middleware('permission:A8.16,void')->name('masters.drug-contraindications.destroy');

    // A8.21 — stock bins: shelf/put-away locations under a store.
    Route::get('/masters/stock-bins', [\App\Http\Controllers\StockBinController::class, 'index'])->middleware('permission:A8.21,view')->name('masters.stock-bins');
    Route::post('/masters/stock-bins', [\App\Http\Controllers\StockBinController::class, 'store'])->middleware('permission:A8.21,create')->name('masters.stock-bins.store');
    Route::put('/masters/stock-bins/{stockBin}', [\App\Http\Controllers\StockBinController::class, 'update'])->middleware('permission:A8.21,edit')->name('masters.stock-bins.update');
    Route::patch('/masters/stock-bins/{stockBin}/status', [\App\Http\Controllers\StockBinController::class, 'status'])->middleware('permission:A8.21,edit')->name('masters.stock-bins.status');
    Route::delete('/masters/stock-bins/{stockBin}', [\App\Http\Controllers\StockBinController::class, 'destroy'])->middleware('permission:A8.21,void')->name('masters.stock-bins.destroy');
    // A10.3 — service points: the physical desks a queue lane calls from.
    // A6.3 — test panels: lab_tests flagged is_panel + their component
    // map; ordering expands components into lab_order_items.
    Route::get('/masters/lab-panels', [\App\Http\Controllers\LabPanelController::class, 'index'])->middleware('permission:A6.3,view')->name('masters.lab-panels');
    Route::post('/masters/lab-panels', [\App\Http\Controllers\LabPanelController::class, 'store'])->middleware('permission:A6.3,create')->name('masters.lab-panels.store');
    Route::put('/masters/lab-panels/{labPanel}', [\App\Http\Controllers\LabPanelController::class, 'update'])->middleware('permission:A6.3,edit')->name('masters.lab-panels.update');
    Route::patch('/masters/lab-panels/{labPanel}/status', [\App\Http\Controllers\LabPanelController::class, 'status'])->middleware('permission:A6.3,edit')->name('masters.lab-panels.status');
    Route::delete('/masters/lab-panels/{labPanel}', [\App\Http\Controllers\LabPanelController::class, 'destroy'])->middleware('permission:A6.3,void')->name('masters.lab-panels.destroy');
    // A6.10 — the analyzer registry; A6.11 — per-analyzer analyte
    // mappings managed inside each row's dialog.
    Route::get('/masters/lab-analyzers', [\App\Http\Controllers\LabAnalyzerController::class, 'index'])->middleware('permission:A6.10,view')->name('masters.lab-analyzers');
    Route::post('/masters/lab-analyzers', [\App\Http\Controllers\LabAnalyzerController::class, 'store'])->middleware('permission:A6.10,create')->name('masters.lab-analyzers.store');
    Route::put('/masters/lab-analyzers/{labAnalyzer}', [\App\Http\Controllers\LabAnalyzerController::class, 'update'])->middleware('permission:A6.10,edit')->name('masters.lab-analyzers.update');
    Route::patch('/masters/lab-analyzers/{labAnalyzer}/status', [\App\Http\Controllers\LabAnalyzerController::class, 'status'])->middleware('permission:A6.10,edit')->name('masters.lab-analyzers.status');
    Route::delete('/masters/lab-analyzers/{labAnalyzer}', [\App\Http\Controllers\LabAnalyzerController::class, 'destroy'])->middleware('permission:A6.10,void')->name('masters.lab-analyzers.destroy');
    Route::get('/masters/lab-analyzers/{labAnalyzer}/mappings', [\App\Http\Controllers\LabAnalyzerController::class, 'mappings'])->middleware('permission:A6.11,view')->name('masters.lab-analyzers.mappings');
    Route::post('/masters/lab-analyzers/{labAnalyzer}/mappings', [\App\Http\Controllers\LabAnalyzerController::class, 'storeMapping'])->middleware('permission:A6.11,create')->name('masters.lab-analyzers.mappings.store');
    Route::delete('/masters/lab-analyzers/{labAnalyzer}/mappings/{mapping}', [\App\Http\Controllers\LabAnalyzerController::class, 'destroyMapping'])->middleware('permission:A6.11,void')->name('masters.lab-analyzers.mappings.destroy');
    Route::get('/masters/service-points', [\App\Http\Controllers\ServicePointController::class, 'index'])->middleware('permission:A10.3,view')->name('masters.service-points');
    Route::post('/masters/service-points', [\App\Http\Controllers\ServicePointController::class, 'store'])->middleware('permission:A10.3,create')->name('masters.service-points.store');
    Route::put('/masters/service-points/{servicePoint}', [\App\Http\Controllers\ServicePointController::class, 'update'])->middleware('permission:A10.3,edit')->name('masters.service-points.update');
    Route::patch('/masters/service-points/{servicePoint}/status', [\App\Http\Controllers\ServicePointController::class, 'status'])->middleware('permission:A10.3,edit')->name('masters.service-points.status');
    Route::delete('/masters/service-points/{servicePoint}', [\App\Http\Controllers\ServicePointController::class, 'destroy'])->middleware('permission:A10.3,void')->name('masters.service-points.destroy');

    // A1.11 — Hospital profile (own company only). The logo stream is
    // auth-only by design: every print user renders the letterhead.
    Route::get('/settings/hospital-profile', [\App\Http\Controllers\HospitalProfileController::class, 'edit'])->middleware('permission:A1.11,view')->name('settings.hospital-profile');
    Route::put('/settings/hospital-profile', [\App\Http\Controllers\HospitalProfileController::class, 'update'])->middleware('permission:A1.11,edit')->name('settings.hospital-profile.update');
    Route::get('/settings/hospital-profile/logo', [\App\Http\Controllers\HospitalProfileController::class, 'logo'])->name('settings.hospital-profile.logo');

    // A1.8 — Notification templates (message text per key).
    Route::get('/settings/notification-templates', [\App\Http\Controllers\NotificationTemplateController::class, 'index'])->middleware('permission:A1.8,view')->name('settings.notification-templates');
    Route::put('/settings/notification-templates/{key}', [\App\Http\Controllers\NotificationTemplateController::class, 'update'])->middleware('permission:A1.8,edit')->name('settings.notification-templates.update');
    Route::delete('/settings/notification-templates/{key}', [\App\Http\Controllers\NotificationTemplateController::class, 'destroy'])->middleware('permission:A1.8,void')->name('settings.notification-templates.destroy');
    Route::get('/settings/notification-templates-export', [\App\Http\Controllers\NotificationTemplateController::class, 'export'])->middleware('permission:A1.8,export')->name('settings.notification-templates.export');

    // A1.10 — Print templates (letterhead furniture per document type).
    Route::get('/settings/print-templates', [\App\Http\Controllers\PrintTemplateController::class, 'index'])->middleware('permission:A1.10,view')->name('settings.print-templates');
    Route::put('/settings/print-templates/{documentType}', [\App\Http\Controllers\PrintTemplateController::class, 'update'])->middleware('permission:A1.10,edit')->name('settings.print-templates.update');
    Route::delete('/settings/print-templates/{documentType}', [\App\Http\Controllers\PrintTemplateController::class, 'destroy'])->middleware('permission:A1.10,void')->name('settings.print-templates.destroy');
    Route::get('/settings/print-templates-export', [\App\Http\Controllers\PrintTemplateController::class, 'export'])->middleware('permission:A1.10,export')->name('settings.print-templates.export');

    // A1.12 — Branches / Facilities / Sites.
    Route::get('/branches', [\App\Http\Controllers\BranchController::class, 'index'])->middleware('permission:A1.12,view')->name('branches.index');
    Route::post('/branches', [\App\Http\Controllers\BranchController::class, 'store'])->middleware('permission:A1.12,create')->name('branches.store');
    Route::put('/branches/{branch}', [\App\Http\Controllers\BranchController::class, 'update'])->middleware('permission:A1.12,edit')->name('branches.update');
    Route::patch('/branches/{branch}/status', [\App\Http\Controllers\BranchController::class, 'status'])->middleware('permission:A1.12,edit')->name('branches.status');
    Route::patch('/branches/{branch}/restore', [\App\Http\Controllers\BranchController::class, 'restore'])->middleware('permission:A1.12,void')->name('branches.restore');
    Route::delete('/branches/{branch}', [\App\Http\Controllers\BranchController::class, 'destroy'])->middleware('permission:A1.12,void')->name('branches.destroy');
    Route::get('/branches-export', [\App\Http\Controllers\BranchController::class, 'export'])->middleware('permission:A1.12,export')->name('branches.export');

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
        // A5.13 — the vaccine catalogue the B5.15 card schedules from.
        'vaccines' => [\App\Http\Controllers\VaccineController::class, 'A5.13'],
        // A5.5 — ICD diagnosis catalogue; B5.4 records against it.
        'diagnosis-codes' => [\App\Http\Controllers\DiagnosisCodeController::class, 'A5.5'],
        // A5.7/A5.8 — the allergy catalogues the B5.5 list records against.
        'allergens' => [\App\Http\Controllers\AllergenController::class, 'A5.7'],
        'reaction-severities' => [\App\Http\Controllers\ReactionSeverityController::class, 'A5.8'],
        // A8.x — the prescribing vocabularies + the drug catalogue B5.6 uses.
        'drugs' => [\App\Http\Controllers\DrugController::class, 'A8.3'],
        'item-categories' => [\App\Http\Controllers\ItemCategoryController::class, 'A8.1'],
        'item-subcategories' => [\App\Http\Controllers\ItemSubcategoryController::class, 'A8.2'],
        'generic-names' => [\App\Http\Controllers\GenericNameController::class, 'A8.4'],
        'drug-classes' => [\App\Http\Controllers\DrugClassController::class, 'A8.5'],
        'manufacturers' => [\App\Http\Controllers\ManufacturerController::class, 'A8.13'],
        'storage-conditions' => [\App\Http\Controllers\StorageConditionController::class, 'A8.19'],
        // A8.10/A8.11 — the Rx-composer vocabularies (sig text presets +
        // course-length presets; picked values snapshot onto the line).
        'sig-templates' => [\App\Http\Controllers\SigTemplateController::class, 'A8.10'],
        'durations' => [\App\Http\Controllers\DurationController::class, 'A8.11'],
        'dosage-forms' => [\App\Http\Controllers\DosageFormController::class, 'A8.6'],
        'administration-routes' => [\App\Http\Controllers\AdministrationRouteController::class, 'A8.7'],
        'frequencies' => [\App\Http\Controllers\FrequencyController::class, 'A8.9'],
        // A8.14/A8.22/A8.23 — the pharmacy-support masters B8 stock ops reference.
        'suppliers' => [\App\Http\Controllers\SupplierController::class, 'A8.14'],
        'stock-adjustment-reasons' => [\App\Http\Controllers\StockAdjustmentReasonController::class, 'A8.22'],
        'stock-return-reasons' => [\App\Http\Controllers\StockReturnReasonController::class, 'A8.23'],
        // A9.9/A9.10/A9.16 — billing reason vocabularies: the discount
        // dialog draws kind=discount from A9.9 and kind=waiver from
        // A9.10; the B9.7 refund dialog draws from A9.16.
        'discount-types' => [\App\Http\Controllers\DiscountTypeController::class, 'A9.9'],
        'waiver-reasons' => [\App\Http\Controllers\WaiverReasonController::class, 'A9.10'],
        'refund-reasons' => [\App\Http\Controllers\RefundReasonController::class, 'A9.16'],
        // A9.2/A9.3/A9.11 — catalogue grouping, named tariffs, and the
        // tills the B9.8 shift-open dialog offers.
        'service-categories' => [\App\Http\Controllers\ServiceCategoryController::class, 'A9.2'],
        'price-lists' => [\App\Http\Controllers\PriceListController::class, 'A9.3'],
        'cashier-counters' => [\App\Http\Controllers\CashierCounterController::class, 'A9.11'],
        // A6.x — the lab catalogue B5.7 orders against + the result-side
        // masters the B6 pipeline records against.
        'lab-sections' => [\App\Http\Controllers\LabSectionController::class, 'A6.2'],
        'specimen-types' => [\App\Http\Controllers\SpecimenTypeController::class, 'A6.7'],
        'specimen-containers' => [\App\Http\Controllers\SpecimenContainerController::class, 'A6.8'],
        'collection-methods' => [\App\Http\Controllers\CollectionMethodController::class, 'A6.9'],
        'rejection-reasons' => [\App\Http\Controllers\RejectionReasonController::class, 'A6.16'],
        'units-of-measure' => [\App\Http\Controllers\UnitOfMeasureController::class, 'A6.6'],
        'lab-tests' => [\App\Http\Controllers\LabTestController::class, 'A6.1'],
        // A6.15 — section-scoped interpretation boilerplate feeding
        // lab_results.notes at result entry.
        'lab-interpretation-templates' => [\App\Http\Controllers\LabInterpretationTemplateController::class, 'A6.15'],
        // A6.18 — external/referral labs the B6.11 send-out targets.
        'external-labs' => [\App\Http\Controllers\ExternalLabController::class, 'A6.18'],
        'test-parameters' => [\App\Http\Controllers\LabTestParameterController::class, 'A6.4'],
        'reference-ranges' => [\App\Http\Controllers\LabReferenceRangeController::class, 'A6.5'],
        // A7.x — the imaging catalogue B5.8 orders against.
        'imaging-modalities' => [\App\Http\Controllers\ImagingModalityController::class, 'A7.1'],
        'body-regions' => [\App\Http\Controllers\BodyRegionController::class, 'A7.3'],
        'imaging-tests' => [\App\Http\Controllers\ImagingTestController::class, 'A7.2'],
        // A7.4 — dictation boilerplate feeding the B7.3 report desk.
        'imaging-report-templates' => [\App\Http\Controllers\ImagingReportTemplateController::class, 'A7.4'],
        // A7.5 — the contrast-agent vocabulary (class drives allergy
        // matching; studies carry a default pick; checklists record
        // agent + dose).
        'contrast-agents' => [\App\Http\Controllers\ContrastAgentController::class, 'A7.5'],
        // A7.6 — bookable procedure rooms (phase-2 slot booking).
        'imaging-rooms' => [\App\Http\Controllers\ImagingRoomController::class, 'A7.6'],
        // A5.6 — the procedure catalogue B5.9 orders against.
        'procedure-catalogue' => [\App\Http\Controllers\ProcedureCatalogueController::class, 'A5.6'],
        // A5.14 — the referral reason vocabulary B5.10 links.
        'referral-reasons' => [\App\Http\Controllers\ReferralReasonController::class, 'A5.14'],
        // A5.17 — certificate boilerplate B5.11 issues from.
        'certificate-templates' => [\App\Http\Controllers\CertificateTemplateController::class, 'A5.17'],
        // B1.8 — sponsor registry rides the shared master shape.
        'sponsors' => [\App\Http\Controllers\SponsorController::class, 'B1.8'],
        // A9.1 — the chargeable service catalogue (B9.1 bills against
        // it; a billing_trigger arms B9.2's auto-charge).
        'service-items' => [\App\Http\Controllers\ServiceItemController::class, 'A9.1'],
        // A9.12/A9.13/A9.14/A9.15 — Finance & General Ledger masters.
        'gl-accounts' => [\App\Http\Controllers\GlAccountController::class, 'A9.13'],
        'fiscal-periods' => [\App\Http\Controllers\FiscalPeriodController::class, 'A9.14'],
        'expense-categories' => [\App\Http\Controllers\ExpenseCategoryController::class, 'A9.15'],
        'bank-accounts' => [\App\Http\Controllers\BankAccountController::class, 'A9.12'],
        // A10.7 — supplier groupings (procurement filters, spend reports).
        'vendor-categories' => [\App\Http\Controllers\VendorCategoryController::class, 'A10.7'],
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

    // A8.3 — per-drug stock ledger, reached from the catalogue row
    // action. Same view permission as the catalogue itself.
    Route::get('/masters/drugs/{drug}/movements', [\App\Http\Controllers\DrugController::class, 'movements'])
        ->middleware('permission:A8.3,view')->name('masters.drugs.movements');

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

    // B5.13 — Patient Timeline / Longitudinal Record (read-only
    // clinical stream across every encounter; the read is audited).
    // Registered before /patients/{patient} — `timeline` is not an id.
    Route::get('/patients/timeline', [\App\Http\Controllers\PatientTimelineController::class, 'index'])
        ->middleware('permission:B5.13,view')->name('patients.timeline');
    Route::get('/patients/timeline/search', [\App\Http\Controllers\PatientTimelineController::class, 'patientSearch'])
        ->middleware('permission:B5.13,view')->name('patients.timeline.search');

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
    // B5.15 — vaccination records: the patient card. Records append;
    // corrections are void + re-record (D-7). Visit link optional —
    // external doses record unlinked with the vaccinator named.
    Route::get('/patients/{patient}/vaccinations', [\App\Http\Controllers\VaccinationController::class, 'index'])
        ->middleware('permission:B5.15,view')->name('patients.vaccinations');
    Route::post('/patients/{patient}/vaccinations', [\App\Http\Controllers\VaccinationController::class, 'store'])
        ->middleware('permission:B5.15,create')->name('patients.vaccinations.store');
    Route::post('/patients/{patient}/vaccinations/{vaccination}/void', [\App\Http\Controllers\VaccinationController::class, 'void'])
        ->middleware('permission:B5.15,void')->name('patients.vaccinations.void');

    // B5.14 — flowsheets: growth / ANC / chronic frames over vital
    // readings. One active per patient+kind; readings ride the B4.1
    // vitals contract (live visit required). Closing is terminal.
    Route::get('/patients/{patient}/flowsheets', [\App\Http\Controllers\FlowsheetController::class, 'index'])
        ->middleware('permission:B5.14,view')->name('patients.flowsheets.index');
    Route::post('/patients/{patient}/flowsheets', [\App\Http\Controllers\FlowsheetController::class, 'store'])
        ->middleware('permission:B5.14,create')->name('patients.flowsheets.store');
    Route::get('/patients/{patient}/flowsheets/{flowsheet}', [\App\Http\Controllers\FlowsheetController::class, 'show'])
        ->middleware('permission:B5.14,view')->name('patients.flowsheets.show');
    Route::post('/patients/{patient}/flowsheets/{flowsheet}/close', [\App\Http\Controllers\FlowsheetController::class, 'close'])
        ->middleware('permission:B5.14,edit')->name('patients.flowsheets.close');
    Route::post('/patients/{patient}/flowsheets/{flowsheet}/record', [\App\Http\Controllers\FlowsheetController::class, 'record'])
        ->middleware('permission:B5.14,create')->name('patients.flowsheets.record');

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
    // B4.2 — triage priority assessment (reorders the queue;
    // assessable while the visit sits in the triage zone)
    Route::post('/visits/triage/visits/{visit}/priority', [\App\Http\Controllers\TriageQueueController::class, 'assess'])
        ->middleware('permission:B4.2,edit')->name('visits.triage.assess');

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

    // B4.3 — Nursing Notes (append-only narrative on an open visit)
    Route::get('/visits/{visit}/notes', [\App\Http\Controllers\NursingNoteController::class, 'show'])
        ->middleware('permission:B4.3,view')->name('visits.notes');
    Route::post('/visits/{visit}/notes', [\App\Http\Controllers\NursingNoteController::class, 'store'])
        ->middleware('permission:B4.3,create')->name('visits.notes.store');

    // B4.4 — Injection / Dressing / Procedure Room Records
    Route::get('/visits/{visit}/procedures', [\App\Http\Controllers\NursingProcedureController::class, 'show'])
        ->middleware('permission:B4.4,view')->name('visits.procedures');
    Route::post('/visits/{visit}/procedures', [\App\Http\Controllers\NursingProcedureController::class, 'store'])
        ->middleware('permission:B4.4,create')->name('visits.procedures.store');

    // B4.5 — Nursing Task List (cross-visit board)
    Route::get('/visits/nursing-tasks', [\App\Http\Controllers\NursingTaskController::class, 'index'])
        ->middleware('permission:B4.5,view')->name('visits.nursing-tasks');
    Route::get('/visits/nursing-tasks/open-visits', [\App\Http\Controllers\NursingTaskController::class, 'openVisits'])
        ->middleware('permission:B4.5,view')->name('visits.nursing-tasks.open-visits');
    Route::post('/visits/nursing-tasks', [\App\Http\Controllers\NursingTaskController::class, 'store'])
        ->middleware('permission:B4.5,create')->name('visits.nursing-tasks.store');
    Route::post('/visits/nursing-tasks/{task}/complete', [\App\Http\Controllers\NursingTaskController::class, 'complete'])
        ->middleware('permission:B4.5,edit')->name('visits.nursing-tasks.complete');
    Route::post('/visits/nursing-tasks/{task}/skip', [\App\Http\Controllers\NursingTaskController::class, 'skip'])
        ->middleware('permission:B4.5,edit')->name('visits.nursing-tasks.skip');

    // B5.1 — Doctor Worklist (the consultation-point lane; one
    // Start runs call → in_service → in_consultation + opens the
    // encounter — D-2)
    Route::get('/consultations', [\App\Http\Controllers\ConsultationWorklistController::class, 'index'])
        ->middleware('permission:B5.1,view')->name('consultations');
    Route::post('/consultations/tokens/{token}/start', [\App\Http\Controllers\ConsultationWorklistController::class, 'start'])
        ->middleware('permission:B5.1,edit')->name('consultations.start');

    // B5.2 — Consultation chart (patient banner + the full B4
    // context rail; the workspace B5.3+ docks into)
    Route::get('/visits/{visit}/consult', [\App\Http\Controllers\ConsultationController::class, 'show'])
        ->middleware('permission:B5.2,view')->name('visits.consult');
    Route::post('/visits/{visit}/consult/finish', [\App\Http\Controllers\ConsultationController::class, 'finish'])
        ->middleware('permission:B5.2,edit')->name('visits.consult.finish');

    // B5.3 — SOAP clinical notes on the encounter. draft → final on
    // sign-off; final is immutable (C-5), corrections are addenda.
    Route::post('/visits/{visit}/consult/notes', [\App\Http\Controllers\ConsultationNoteController::class, 'store'])
        ->middleware('permission:B5.3,create')->name('visits.consult.notes.store');
    Route::put('/visits/{visit}/consult/notes/{note}', [\App\Http\Controllers\ConsultationNoteController::class, 'update'])
        ->middleware('permission:B5.3,edit')->name('visits.consult.notes.update');
    Route::post('/visits/{visit}/consult/notes/{note}/sign', [\App\Http\Controllers\ConsultationNoteController::class, 'sign'])
        ->middleware('permission:B5.3,edit')->name('visits.consult.notes.sign');
    Route::post('/visits/{visit}/consult/notes/{note}/addenda', [\App\Http\Controllers\ConsultationNoteController::class, 'addendum'])
        ->middleware('permission:B5.3,create')->name('visits.consult.notes.addenda.store');

    // B5.4 — Diagnosis Entry: ICD catalogue feed + the working list
    // (primary/provisional/differential; withdraw, never delete — D-7)
    Route::get('/diagnosis-codes/search', [\App\Http\Controllers\DiagnosisController::class, 'search'])
        ->middleware('permission:B5.4,view')->name('diagnosis-codes.search');
    Route::post('/visits/{visit}/consult/diagnoses', [\App\Http\Controllers\DiagnosisController::class, 'store'])
        ->middleware('permission:B5.4,create')->name('visits.consult.diagnoses.store');
    Route::put('/visits/{visit}/consult/diagnoses/{diagnosis}', [\App\Http\Controllers\DiagnosisController::class, 'update'])
        ->middleware('permission:B5.4,edit')->name('visits.consult.diagnoses.update');
    Route::post('/visits/{visit}/consult/diagnoses/{diagnosis}/withdraw', [\App\Http\Controllers\DiagnosisController::class, 'withdraw'])
        ->middleware('permission:B5.4,edit')->name('visits.consult.diagnoses.withdraw');

    // B5.6 — Prescription Entry: drug feed + structured-dose items +
    // sign (C-2 override gate) / cancel / the printable Rx.
    Route::get('/drugs/search', [\App\Http\Controllers\PrescriptionController::class, 'searchDrugs'])
        ->middleware('permission:B5.6,view')->name('drugs.search');
    Route::post('/visits/{visit}/consult/prescriptions/items', [\App\Http\Controllers\PrescriptionController::class, 'storeItem'])
        ->middleware('permission:B5.6,create')->name('visits.consult.prescriptions.items.store');
    Route::delete('/visits/{visit}/consult/prescriptions/items/{item}', [\App\Http\Controllers\PrescriptionController::class, 'removeItem'])
        ->middleware('permission:B5.6,edit')->name('visits.consult.prescriptions.items.remove');
    Route::post('/visits/{visit}/consult/prescriptions/{prescription}/sign', [\App\Http\Controllers\PrescriptionController::class, 'sign'])
        ->middleware('permission:B5.6,edit')->name('visits.consult.prescriptions.sign');
    Route::post('/visits/{visit}/consult/prescriptions/{prescription}/cancel', [\App\Http\Controllers\PrescriptionController::class, 'cancel'])
        ->middleware('permission:B5.6,edit')->name('visits.consult.prescriptions.cancel');
    Route::get('/prescriptions/{prescription}/print', [\App\Http\Controllers\PrescriptionController::class, 'print'])
        ->middleware('permission:B5.6,view')->name('prescriptions.print');

    // B5.7 — Lab Order Entry: test feed + requisition create / item
    // withdraw / order cancel. B6 owns the lab-side pipeline.
    Route::get('/lab-tests/search', [\App\Http\Controllers\LabOrderController::class, 'searchTests'])
        ->middleware('permission:B5.7,view')->name('lab-tests.search');
    Route::post('/visits/{visit}/consult/lab-orders', [\App\Http\Controllers\LabOrderController::class, 'store'])
        ->middleware('permission:B5.7,create')->name('visits.consult.lab-orders.store');
    Route::post('/visits/{visit}/consult/lab-orders/items/{item}/cancel', [\App\Http\Controllers\LabOrderController::class, 'cancelItem'])
        ->middleware('permission:B5.7,edit')->name('visits.consult.lab-orders.items.cancel');
    Route::post('/visits/{visit}/consult/lab-orders/{order}/cancel', [\App\Http\Controllers\LabOrderController::class, 'cancel'])
        ->middleware('permission:B5.7,edit')->name('visits.consult.lab-orders.cancel');

    // B5.8 — Imaging Order Entry: study feed + requisition create /
    // item withdraw / order cancel. B7 owns the radiology pipeline.
    Route::get('/imaging-tests/search', [\App\Http\Controllers\ImagingOrderController::class, 'searchTests'])
        ->middleware('permission:B5.8,view')->name('imaging-tests.search');
    Route::post('/visits/{visit}/consult/imaging-orders', [\App\Http\Controllers\ImagingOrderController::class, 'store'])
        ->middleware('permission:B5.8,create')->name('visits.consult.imaging-orders.store');
    Route::post('/visits/{visit}/consult/imaging-orders/items/{item}/cancel', [\App\Http\Controllers\ImagingOrderController::class, 'cancelItem'])
        ->middleware('permission:B5.8,edit')->name('visits.consult.imaging-orders.items.cancel');
    Route::post('/visits/{visit}/consult/imaging-orders/{order}/cancel', [\App\Http\Controllers\ImagingOrderController::class, 'cancel'])
        ->middleware('permission:B5.8,edit')->name('visits.consult.imaging-orders.cancel');

    // B5.9 — Procedure Order Entry: catalogue feed + requisition
    // create / item withdraw / order cancel. The procedure room owns
    // the fulfilment pipeline (scheduled → in_progress → done).
    Route::get('/procedures/search', [\App\Http\Controllers\ProcedureOrderController::class, 'searchProcedures'])
        ->middleware('permission:B5.9,view')->name('procedures.search');
    Route::post('/visits/{visit}/consult/procedure-orders', [\App\Http\Controllers\ProcedureOrderController::class, 'store'])
        ->middleware('permission:B5.9,create')->name('visits.consult.procedure-orders.store');
    Route::post('/visits/{visit}/consult/procedure-orders/items/{item}/cancel', [\App\Http\Controllers\ProcedureOrderController::class, 'cancelItem'])
        ->middleware('permission:B5.9,edit')->name('visits.consult.procedure-orders.items.cancel');
    Route::post('/visits/{visit}/consult/procedure-orders/{order}/cancel', [\App\Http\Controllers\ProcedureOrderController::class, 'cancel'])
        ->middleware('permission:B5.9,edit')->name('visits.consult.procedure-orders.cancel');

    // B4.6 — the procedure room's worklist + desk verbs: book/drop
    // slots → start → complete (pay-before-room B5.9↔B9 inside).
    Route::get('/procedure-room', [\App\Http\Controllers\ProcedureRoomController::class, 'index'])
        ->middleware('permission:B4.6,view')->name('procedure-room.worklist');
    Route::post('/procedure-room/items/{item}/schedule', [\App\Http\Controllers\ProcedureRoomController::class, 'schedule'])
        ->middleware('permission:B4.6,edit')->name('procedure-room.items.schedule');
    Route::post('/procedure-room/items/{item}/unschedule', [\App\Http\Controllers\ProcedureRoomController::class, 'unschedule'])
        ->middleware('permission:B4.6,edit')->name('procedure-room.items.unschedule');
    Route::post('/procedure-room/items/{item}/start', [\App\Http\Controllers\ProcedureRoomController::class, 'start'])
        ->middleware('permission:B4.6,edit')->name('procedure-room.items.start');
    Route::post('/procedure-room/items/{item}/complete', [\App\Http\Controllers\ProcedureRoomController::class, 'complete'])
        ->middleware('permission:B4.6,edit')->name('procedure-room.items.complete');

    // B4.7 — walk-in procedure requests: a straight-to-the-room
    // requisition on a shell visit (registered patient or captured
    // buyer); the bill posts inside and still gates the room.
    Route::get('/procedure-room/walk-in', [\App\Http\Controllers\ProcedureWalkInController::class, 'index'])
        ->middleware('permission:B4.7,view')->name('procedure-room.walk-in');
    Route::get('/procedure-room/walk-in/patients', [\App\Http\Controllers\ProcedureWalkInController::class, 'searchPatients'])
        ->middleware('permission:B4.7,view')->name('procedure-room.walk-in.patients');
    Route::get('/procedure-room/walk-in/procedures', [\App\Http\Controllers\ProcedureWalkInController::class, 'searchProcedures'])
        ->middleware('permission:B4.7,view')->name('procedure-room.walk-in.procedures');
    Route::post('/procedure-room/walk-in', [\App\Http\Controllers\ProcedureWalkInController::class, 'store'])
        ->middleware('permission:B4.7,create')->name('procedure-room.walk-in.store');
    Route::post('/procedure-room/walk-in/{order}/cancel', [\App\Http\Controllers\ProcedureWalkInController::class, 'cancel'])
        ->middleware('permission:B4.7,void')->name('procedure-room.walk-in.cancel');

    // B4.8 — the operative record: dictate (op_note + anaesthesia
    // chart on deep-anaesthesia lines) → submit → second signature
    // (Z-4; B4.8S is the assignable self-approval override) → C-5
    // amendments. Item closes `approved` only when every required
    // document is signed. B4.9 prints approved versions only.
    Route::get('/procedure-room/items/{item}/record', [\App\Http\Controllers\ProcedureRecordController::class, 'record'])
        ->middleware('permission:B4.8,view')->name('procedure-room.items.record');
    Route::post('/procedure-room/items/{item}/record', [\App\Http\Controllers\ProcedureRecordController::class, 'storeRecord'])
        ->middleware('permission:B4.8,create')->name('procedure-room.items.record.store');
    Route::post('/procedure-room/records/{record}/finalize', [\App\Http\Controllers\ProcedureRecordController::class, 'finalize'])
        ->middleware('permission:B4.8,edit')->name('procedure-room.records.finalize');
    Route::post('/procedure-room/records/{record}/approve', [\App\Http\Controllers\ProcedureRecordController::class, 'approve'])
        ->middleware('permission:B4.8,approve')->name('procedure-room.records.approve');
    Route::post('/procedure-room/records/{record}/reject', [\App\Http\Controllers\ProcedureRecordController::class, 'reject'])
        ->middleware('permission:B4.8,approve')->name('procedure-room.records.reject');
    Route::post('/procedure-room/records/{record}/amend', [\App\Http\Controllers\ProcedureRecordController::class, 'amend'])
        ->middleware('permission:B4.8,edit')->name('procedure-room.records.amend');
    // B4.9 — the procedure sheet prints any performed line (the record
    // print below additionally requires a signed version).
    Route::get('/procedure-room/items/{item}/sheet', [\App\Http\Controllers\ProcedurePrintController::class, 'sheet'])
        ->middleware('permission:B4.9,view')->name('procedure-room.items.sheet');
    Route::get('/procedure-room/records/{record}/print', [\App\Http\Controllers\ProcedurePrintController::class, 'show'])
        ->middleware('permission:B4.9,view')->name('procedure-room.records.print');

    // B4.10 — consumable kits (the per-procedure materials map) and
    // the usage capture: `complete` deducts materials in its tx; this
    // endpoint records/corrects usage while the item stays `done`.
    Route::get('/procedure-room/kits', [\App\Http\Controllers\ProcedureConsumableController::class, 'index'])
        ->middleware('permission:B4.10,view')->name('procedure-room.kits');
    Route::get('/procedure-room/kits/{procedure}', [\App\Http\Controllers\ProcedureConsumableController::class, 'show'])
        ->middleware('permission:B4.10,view')->name('procedure-room.kits.show');
    Route::post('/procedure-room/kits/{procedure}/items', [\App\Http\Controllers\ProcedureConsumableController::class, 'storeItem'])
        ->middleware('permission:B4.10,create')->name('procedure-room.kits.items.store');
    Route::put('/procedure-room/kits/items/{kit}', [\App\Http\Controllers\ProcedureConsumableController::class, 'updateItem'])
        ->middleware('permission:B4.10,edit')->name('procedure-room.kits.items.update');
    Route::delete('/procedure-room/kits/items/{kit}', [\App\Http\Controllers\ProcedureConsumableController::class, 'destroyItem'])
        ->middleware('permission:B4.10,void')->name('procedure-room.kits.items.destroy');
    Route::get('/procedure-room/consumables/search', [\App\Http\Controllers\ProcedureConsumableController::class, 'searchConsumables'])
        ->middleware('permission:B4.10,view')->name('procedure-room.consumables.search');
    Route::get('/procedure-room/items/{item}/consumables/{drug}/batches', [\App\Http\Controllers\ProcedureConsumableController::class, 'consumableBatches'])
        ->middleware('permission:B4.10,view')->name('procedure-room.consumables.batches');
    Route::post('/procedure-room/items/{item}/materials', [\App\Http\Controllers\ProcedureConsumableController::class, 'recordMaterials'])
        ->middleware('permission:B4.10,edit')->name('procedure-room.items.materials');

    // B4.11 — scanned consent forms: attach (multi-file allow-list),
    // open inline, detach (soft delete, binary retained — D-7).
    Route::post('/procedure-room/items/{item}/consent-docs', [\App\Http\Controllers\ProcedureConsentDocumentController::class, 'store'])
        ->middleware('permission:B4.11,create')->name('procedure-room.items.consent-docs.store');
    Route::get('/procedure-room/consent-docs/{doc}', [\App\Http\Controllers\ProcedureConsentDocumentController::class, 'show'])
        ->middleware('permission:B4.11,view')->name('procedure-room.consent-docs.show');
    Route::delete('/procedure-room/consent-docs/{doc}', [\App\Http\Controllers\ProcedureConsentDocumentController::class, 'destroy'])
        ->middleware('permission:B4.11,edit')->name('procedure-room.consent-docs.destroy');

    // B5.10 — Referral Letters: destination feed + compose / send /
    // cancel + the printable letter. B3.6 owns the response tracker.
    Route::get('/referrers/search', [\App\Http\Controllers\ReferralLetterController::class, 'searchReferrers'])
        ->middleware('permission:B5.10,view')->name('referrers.search');
    Route::post('/visits/{visit}/consult/referral-letters', [\App\Http\Controllers\ReferralLetterController::class, 'store'])
        ->middleware('permission:B5.10,create')->name('visits.consult.referral-letters.store');
    Route::post('/visits/{visit}/consult/referral-letters/{referral}/send', [\App\Http\Controllers\ReferralLetterController::class, 'send'])
        ->middleware('permission:B5.10,edit')->name('visits.consult.referral-letters.send');
    Route::post('/visits/{visit}/consult/referral-letters/{referral}/cancel', [\App\Http\Controllers\ReferralLetterController::class, 'cancel'])
        ->middleware('permission:B5.10,edit')->name('visits.consult.referral-letters.cancel');
    Route::get('/referral-letters/{referral}/print', [\App\Http\Controllers\ReferralLetterController::class, 'print'])
        ->middleware('permission:B5.10,view')->name('referral-letters.print');

    // B5.11 — medical certificates / sick notes (A5.17 boilerplate).
    Route::post('/visits/{visit}/consult/certificates', [\App\Http\Controllers\MedicalCertificateController::class, 'store'])
        ->middleware('permission:B5.11,create')->name('visits.consult.certificates.store');
    Route::post('/visits/{visit}/consult/certificates/{certificate}/cancel', [\App\Http\Controllers\MedicalCertificateController::class, 'cancel'])
        ->middleware('permission:B5.11,edit')->name('visits.consult.certificates.cancel');
    Route::get('/certificates/{certificate}/print', [\App\Http\Controllers\MedicalCertificateController::class, 'print'])
        ->middleware('permission:B5.11,view')->name('certificates.print');

    // B5.12 — follow-up / review scheduling from the chart.
    Route::post('/visits/{visit}/consult/follow-ups', [\App\Http\Controllers\FollowUpController::class, 'store'])
        ->middleware('permission:B5.12,create')->name('visits.consult.follow-ups.store');
    Route::get('/follow-ups/slots', [\App\Http\Controllers\FollowUpController::class, 'slots'])
        ->middleware('permission:B5.12,view')->name('follow-ups.slots');
    Route::post('/visits/{visit}/consult/follow-ups/{followUp}/book', [\App\Http\Controllers\FollowUpController::class, 'book'])
        ->middleware('permission:B5.12,edit')->name('visits.consult.follow-ups.book');
    Route::post('/visits/{visit}/consult/follow-ups/{followUp}/cancel', [\App\Http\Controllers\FollowUpController::class, 'cancel'])
        ->middleware('permission:B5.12,edit')->name('visits.consult.follow-ups.cancel');

    // B5.5 — Allergy & Chronic Condition List (patient-level safety
    // record; reached from the patient profile and the chart banner)
    Route::get('/patients/{patient}/allergies', [\App\Http\Controllers\ClinicalListController::class, 'show'])
        ->middleware('permission:B5.5,view')->name('patients.allergies');
    Route::post('/patients/{patient}/allergies', [\App\Http\Controllers\ClinicalListController::class, 'storeAllergy'])
        ->middleware('permission:B5.5,create')->name('patients.allergies.store');
    Route::post('/patients/allergies/{allergy}/resolve', [\App\Http\Controllers\ClinicalListController::class, 'resolveAllergy'])
        ->middleware('permission:B5.5,edit')->name('patients.allergies.resolve');
    Route::post('/patients/{patient}/conditions', [\App\Http\Controllers\ClinicalListController::class, 'storeCondition'])
        ->middleware('permission:B5.5,create')->name('patients.conditions.store');
    Route::patch('/patients/conditions/{condition}/status', [\App\Http\Controllers\ClinicalListController::class, 'transitionCondition'])
        ->middleware('permission:B5.5,edit')->name('patients.conditions.status');

    // B6.x — the lab bench: order worklist → collect (LAB- accession +
    // printable tube label) → receive (accession scan or row action) →
    // reject (A6.16 reason mandatory; items return to the draw list).
    Route::get('/laboratory', [\App\Http\Controllers\LabWorklistController::class, 'index'])
        ->middleware('permission:B6.1,view')->name('laboratory.worklist');
    Route::post('/laboratory/orders/{order}/collect', [\App\Http\Controllers\LabSampleController::class, 'collect'])
        ->middleware('permission:B6.2,edit')->name('laboratory.collect');
    Route::get('/laboratory/samples/{sample}/label', [\App\Http\Controllers\LabSampleController::class, 'label'])
        ->middleware('permission:B6.2,view')->name('laboratory.label');
    Route::post('/laboratory/samples/receive', [\App\Http\Controllers\LabSampleController::class, 'receiveByAccession'])
        ->middleware('permission:B6.3,edit')->name('laboratory.receive-accession');
    Route::post('/laboratory/samples/{sample}/receive', [\App\Http\Controllers\LabSampleController::class, 'receive'])
        ->middleware('permission:B6.3,edit')->name('laboratory.receive');
    Route::post('/laboratory/samples/{sample}/reject', [\App\Http\Controllers\LabSampleController::class, 'reject'])
        ->middleware('permission:B6.4,edit')->name('laboratory.reject');

    // B6.5 — Result Entry: the received-items queue and the parameter
    // grid (A6.4 map drives the inputs; C-4 flags resolve at save).
    Route::get('/laboratory/results', [\App\Http\Controllers\LabResultEntryController::class, 'index'])
        ->middleware('permission:B6.5,view')->name('laboratory.results');
    Route::get('/laboratory/results/items/{item}/enter', [\App\Http\Controllers\LabResultEntryController::class, 'enter'])
        ->middleware('permission:B6.5,view')->name('laboratory.results.enter');
    Route::post('/laboratory/results/items/{item}', [\App\Http\Controllers\LabResultEntryController::class, 'store'])
        ->middleware('permission:B6.5,create')->name('laboratory.results.store');

    // B6.6 — Validation / Approval: second signature (SoD), then
    // amendments — a new version with a mandatory reason (C-5).
    Route::get('/laboratory/validation', [\App\Http\Controllers\LabValidationController::class, 'index'])
        ->middleware('permission:B6.6,view')->name('laboratory.validation');
    Route::post('/laboratory/results/{result}/verify', [\App\Http\Controllers\LabValidationController::class, 'verify'])
        ->middleware('permission:B6.6,approve')->name('laboratory.results.verify');
    Route::get('/laboratory/results/{result}/amend', [\App\Http\Controllers\LabValidationController::class, 'amend'])
        ->middleware('permission:B6.6,edit')->name('laboratory.results.amend');
    Route::post('/laboratory/results/{result}/amend', [\App\Http\Controllers\LabValidationController::class, 'storeAmend'])
        ->middleware('permission:B6.6,edit')->name('laboratory.results.amend.store');

    // B6.7 — Release & report: released_at is the C-6 gate — nothing
    // reaches the chart or the printer before it.
    Route::get('/laboratory/reports', [\App\Http\Controllers\LabResultReportController::class, 'index'])
        ->middleware('permission:B6.7,view')->name('laboratory.reports');
    Route::get('/laboratory/results/{result}/print', [\App\Http\Controllers\LabResultReportController::class, 'print'])
        ->middleware('permission:B6.7,view')->name('laboratory.results.print');
    Route::post('/laboratory/results/{result}/release', [\App\Http\Controllers\LabResultReportController::class, 'release'])
        ->middleware('permission:B6.7,edit')->name('laboratory.results.release');

    // B6.8 — Critical Value Alerts: the queue C-4 raises into; a note
    // is mandatory on acknowledge — nothing is silently dismissed.
    Route::get('/laboratory/alerts', [\App\Http\Controllers\LabAlertController::class, 'index'])
        ->middleware('permission:B6.8,view')->name('laboratory.alerts');
    Route::post('/laboratory/alerts/{alert}/acknowledge', [\App\Http\Controllers\LabAlertController::class, 'acknowledge'])
        ->middleware('permission:B6.8,approve')->name('laboratory.alerts.acknowledge');

    // S-10 — break-glass: a reason buys a 15-minute read-only open of
    // ONE restricted record. No single page key fits (the target's own
    // page permission is checked in the controller — B6.5 for items,
    // B6.6/B6.7 for results — with a `denied` audit on refusal).
    Route::post('/laboratory/break-glass', [\App\Http\Controllers\LabBreakGlassController::class, 'store'])
        ->name('laboratory.break-glass');

    // B6.9 — QC records: control runs, server-decided pass/fail where
    // a band exists; wrong rows void with a reason (D-7).
    Route::get('/laboratory/qc', [\App\Http\Controllers\LabQcController::class, 'index'])
        ->middleware('permission:B6.9,view')->name('laboratory.qc');
    Route::post('/laboratory/qc', [\App\Http\Controllers\LabQcController::class, 'store'])
        ->middleware('permission:B6.9,create')->name('laboratory.qc.store');
    Route::post('/laboratory/qc/{record}/void', [\App\Http\Controllers\LabQcController::class, 'void'])
        ->middleware('permission:B6.9,void')->name('laboratory.qc.void');

    // B6.10 — Analyzer Interface Logs: read view of the V-13 ingest,
    // plus the two operator actions on the pipeline: reprocess a stuck
    // inbound frame, dispatch an outbound order frame.
    Route::get('/laboratory/analyzer-logs', [\App\Http\Controllers\LabAnalyzerLogController::class, 'index'])
        ->middleware('permission:B6.10,view')->name('laboratory.analyzer-logs');
    Route::post('/laboratory/analyzer-messages/{message}/reprocess', [\App\Http\Controllers\LabAnalyzerLogController::class, 'reprocess'])
        ->middleware('permission:B6.10,edit')->name('laboratory.analyzer-messages.reprocess');
    Route::post('/laboratory/orders/{order}/analyzer-dispatch', [\App\Http\Controllers\LabAnalyzerLogController::class, 'dispatch'])
        ->middleware('permission:B6.10,edit')->name('laboratory.orders.analyzer-dispatch');

    // B6.11 — Referral Lab Tracking: send-out → result-back | cancelled.
    Route::get('/laboratory/referrals', [\App\Http\Controllers\LabReferralController::class, 'index'])
        ->middleware('permission:B6.11,view')->name('laboratory.referrals');
    Route::post('/laboratory/referrals', [\App\Http\Controllers\LabReferralController::class, 'send'])
        ->middleware('permission:B6.11,create')->name('laboratory.referrals.send');
    Route::post('/laboratory/referrals/{referral}/receive', [\App\Http\Controllers\LabReferralController::class, 'receive'])
        ->middleware('permission:B6.11,edit')->name('laboratory.referrals.receive');
    Route::post('/laboratory/referrals/{referral}/cancel', [\App\Http\Controllers\LabReferralController::class, 'cancel'])
        ->middleware('permission:B6.11,void')->name('laboratory.referrals.cancel');

    // B6.12 — Lab Stock: the reagent list + the I-1 movement ledger.
    Route::get('/laboratory/stock', [\App\Http\Controllers\LabStockController::class, 'index'])
        ->middleware('permission:B6.12,view')->name('laboratory.stock');
    Route::post('/laboratory/stock/reagents', [\App\Http\Controllers\LabStockController::class, 'storeReagent'])
        ->middleware('permission:B6.12,create')->name('laboratory.stock.reagents.store');
    Route::put('/laboratory/stock/reagents/{reagent}', [\App\Http\Controllers\LabStockController::class, 'updateReagent'])
        ->middleware('permission:B6.12,edit')->name('laboratory.stock.reagents.update');
    Route::post('/laboratory/stock/movements', [\App\Http\Controllers\LabStockController::class, 'storeMovement'])
        ->middleware('permission:B6.12,create')->name('laboratory.stock.movements.store');

    // B7.x — the radiology desk: worklist lanes → book/drop slots →
    // perform → dictate (draft → submit) → second-signature approval
    // (Z-4; B7.3S is the assignable self-approval override) → C-5
    // amendments. `approved_at` is the visibility gate — the chart
    // and print only ever see approved versions.
    Route::get('/radiology', [\App\Http\Controllers\RadiologyWorklistController::class, 'index'])
        ->middleware('permission:B7.1,view')->name('radiology.worklist');
    Route::post('/radiology/items/{item}/schedule', [\App\Http\Controllers\RadiologyReportController::class, 'schedule'])
        ->middleware('permission:B7.2,edit')->name('radiology.items.schedule');
    Route::post('/radiology/items/{item}/unschedule', [\App\Http\Controllers\RadiologyReportController::class, 'unschedule'])
        ->middleware('permission:B7.2,edit')->name('radiology.items.unschedule');
    Route::post('/radiology/items/{item}/perform', [\App\Http\Controllers\RadiologyReportController::class, 'perform'])
        ->middleware('permission:B7.2,edit')->name('radiology.items.perform');
    // Phase-2 — the contrast pre-checklist gates `perform` on
    // contrast studies (C-2 hardening).
    Route::post('/radiology/items/{item}/contrast-checklist', [\App\Http\Controllers\RadiologyReportController::class, 'checklist'])
        ->middleware('permission:B7.2,edit')->name('radiology.items.contrast-checklist');
    Route::get('/radiology/items/{item}/report', [\App\Http\Controllers\RadiologyReportController::class, 'report'])
        ->middleware('permission:B7.3,view')->name('radiology.items.report');
    Route::post('/radiology/items/{item}/report', [\App\Http\Controllers\RadiologyReportController::class, 'storeReport'])
        ->middleware('permission:B7.3,create')->name('radiology.items.report.store');
    Route::post('/radiology/reports/{report}/finalize', [\App\Http\Controllers\RadiologyReportController::class, 'finalize'])
        ->middleware('permission:B7.3,edit')->name('radiology.reports.finalize');
    Route::post('/radiology/reports/{report}/approve', [\App\Http\Controllers\RadiologyReportController::class, 'approve'])
        ->middleware('permission:B7.3,approve')->name('radiology.reports.approve');
    Route::post('/radiology/reports/{report}/reject', [\App\Http\Controllers\RadiologyReportController::class, 'reject'])
        ->middleware('permission:B7.3,approve')->name('radiology.reports.reject');
    Route::post('/radiology/reports/{report}/amend', [\App\Http\Controllers\RadiologyReportController::class, 'amend'])
        ->middleware('permission:B7.3,edit')->name('radiology.reports.amend');
    // B7.4 — report attachments: strict allow-list, private disk,
    // downloads always through this scoped route (S-4).
    Route::post('/radiology/reports/{report}/images', [\App\Http\Controllers\RadiologyImageController::class, 'store'])
        ->middleware('permission:B7.4,create')->name('radiology.reports.images.store');
    Route::get('/radiology/images/{image}', [\App\Http\Controllers\RadiologyImageController::class, 'show'])
        ->middleware('permission:B7.4,view')->name('radiology.images.show');
    Route::delete('/radiology/images/{image}', [\App\Http\Controllers\RadiologyImageController::class, 'destroy'])
        ->middleware('permission:B7.4,edit')->name('radiology.images.destroy');
    // B7.4 — the PACS link half: manual linking when the node doesn't
    // push to the `pacs`-scope integration endpoint (api.php).
    Route::post('/radiology/items/{item}/pacs-link', [\App\Http\Controllers\RadiologyReportController::class, 'linkPacs'])
        ->middleware('permission:B7.4,edit')->name('radiology.items.pacs-link');
    // B7.5 — the printable report: approved versions only (the same
    // visibility gate as the chart read-back).
    Route::get('/radiology/reports/{report}/print', [\App\Http\Controllers\RadiologyPrintController::class, 'show'])
        ->middleware('permission:B7.5,view')->name('radiology.reports.print');

    // B7.6 — walk-in imaging: the desk raises a requisition for a
    // patient with no appointment (shell visit+encounter behind it);
    // the order bills at creation and lands in the to-perform lane.
    Route::get('/radiology/walk-in', [\App\Http\Controllers\RadiologyWalkInController::class, 'index'])
        ->middleware('permission:B7.6,view')->name('radiology.walk-in');
    Route::get('/radiology/walk-in/patients', [\App\Http\Controllers\RadiologyWalkInController::class, 'searchPatients'])
        ->middleware('permission:B7.6,view')->name('radiology.walk-in.patients');
    Route::get('/radiology/walk-in/tests', [\App\Http\Controllers\RadiologyWalkInController::class, 'searchTests'])
        ->middleware('permission:B7.6,view')->name('radiology.walk-in.tests');
    Route::post('/radiology/walk-in', [\App\Http\Controllers\RadiologyWalkInController::class, 'store'])
        ->middleware('permission:B7.6,create')->name('radiology.walk-in.store');
    Route::post('/radiology/walk-in/{order}/cancel', [\App\Http\Controllers\RadiologyWalkInController::class, 'cancel'])
        ->middleware('permission:B7.6,void')->name('radiology.walk-in.cancel');

    // B8.x — pharmacy dispensing: signed-Rx queue → dispense desk (FEFO
    // batch picks, partial issue, controlled double-signature, allergy
    // re-check, per-dispense pay-first|dispense-first choice) → counter
    // sales, returns, stock ledger, expiry alerts, controlled register.
    // One pharmacy store per branch, resolved server-side (S-2/I-9);
    // stock movements + charge post in one transaction (I-4); the ledger
    // is append-only and balances are derived (I-1).
    Route::get('/pharmacy', [\App\Http\Controllers\PharmacyController::class, 'queue'])
        ->middleware('permission:B8.1,view')->name('pharmacy.queue');
    Route::get('/pharmacy/prescriptions/{rx}', [\App\Http\Controllers\PharmacyController::class, 'dispensePage'])
        ->middleware('permission:B8.2,view')->name('pharmacy.dispense');
    Route::post('/pharmacy/prescriptions/{rx}/dispense', [\App\Http\Controllers\PharmacyController::class, 'dispense'])
        ->middleware('permission:B8.2,create')->name('pharmacy.dispense.store');
    Route::get('/pharmacy/sale', [\App\Http\Controllers\PharmacyController::class, 'salePage'])
        ->middleware('permission:B8.3,view')->name('pharmacy.sale');
    Route::get('/pharmacy/sale/search', [\App\Http\Controllers\PharmacyController::class, 'salePatientSearch'])
        ->middleware('permission:B8.3,view')->name('pharmacy.sale.search');
    Route::post('/pharmacy/sale', [\App\Http\Controllers\PharmacyController::class, 'sale'])
        ->middleware('permission:B8.3,create')->name('pharmacy.sale.store');
    Route::post('/pharmacy/sales/{dispensation}/dispense', [\App\Http\Controllers\PharmacyController::class, 'dispenseSale'])
        ->middleware('permission:B8.3,create')->name('pharmacy.sales.dispense');
    Route::post('/pharmacy/items/{item}/return', [\App\Http\Controllers\PharmacyController::class, 'returnItem'])
        ->middleware('permission:B8.5,create')->name('pharmacy.items.return');
    Route::post('/pharmacy/items/{item}/counselling', [\App\Http\Controllers\PharmacyController::class, 'counsel'])
        ->middleware('permission:B8.8,create')->name('pharmacy.items.counsel');
    Route::post('/pharmacy/dispensations/{dispensation}/cancel', [\App\Http\Controllers\PharmacyController::class, 'cancelDispensation'])
        ->middleware('permission:B8.2,void')->name('pharmacy.dispensations.cancel');
    Route::get('/pharmacy/stock', [\App\Http\Controllers\PharmacyController::class, 'stock'])
        ->middleware('permission:B8.6,view')->name('pharmacy.stock');
    Route::post('/pharmacy/stock/receive', [\App\Http\Controllers\PharmacyController::class, 'receiveStock'])
        ->middleware('permission:B8.6,create')->name('pharmacy.stock.receive');
    Route::post('/pharmacy/stock/adjust', [\App\Http\Controllers\PharmacyController::class, 'adjustStock'])
        ->middleware('permission:B8.6,edit')->name('pharmacy.stock.adjust');
    // A8.20 — per-store min/max level overrides on the stock page.
    Route::post('/pharmacy/stock/levels', [\App\Http\Controllers\PharmacyController::class, 'saveLevel'])
        ->middleware('permission:B8.6,edit')->name('pharmacy.stock.levels');
    Route::post('/pharmacy/batches/{batch}/quarantine', [\App\Http\Controllers\PharmacyController::class, 'quarantineBatch'])
        ->middleware('permission:B8.6,edit')->name('pharmacy.batches.quarantine');
    Route::get('/pharmacy/expiry', [\App\Http\Controllers\PharmacyController::class, 'expiry'])
        ->middleware('permission:B8.7,view')->name('pharmacy.expiry');
    Route::post('/pharmacy/batches/{batch}/write-off', [\App\Http\Controllers\PharmacyController::class, 'writeOff'])
        ->middleware('permission:B8.7,edit')->name('pharmacy.batches.writeoff');
    Route::get('/pharmacy/controlled-register', [\App\Http\Controllers\PharmacyController::class, 'controlledRegister'])
        ->middleware('permission:B8.6,view')->name('pharmacy.controlled');
    Route::get('/pharmacy/controlled-register-export', [\App\Http\Controllers\PharmacyController::class, 'controlledRegisterExport'])
        ->middleware('permission:B8.6,export')->name('pharmacy.controlled.export');
    // A8.24 — effective-dated drug prices with Z-4 approval.
    Route::get('/pharmacy/prices', [\App\Http\Controllers\DrugPriceController::class, 'index'])
        ->middleware('permission:A8.24,view')->name('pharmacy.prices');
    Route::post('/pharmacy/prices', [\App\Http\Controllers\DrugPriceController::class, 'store'])
        ->middleware('permission:A8.24,create')->name('pharmacy.prices.store');
    Route::put('/pharmacy/prices/{price}', [\App\Http\Controllers\DrugPriceController::class, 'update'])
        ->middleware('permission:A8.24,edit')->name('pharmacy.prices.update');
    Route::post('/pharmacy/prices/{price}/approve', [\App\Http\Controllers\DrugPriceController::class, 'approve'])
        ->middleware('permission:A8.24,approve')->name('pharmacy.prices.approve');
    Route::delete('/pharmacy/prices/{price}', [\App\Http\Controllers\DrugPriceController::class, 'destroy'])
        ->middleware('permission:A8.24,void')->name('pharmacy.prices.destroy');

    // B9.3 — payment collection: open-invoice worklist → collect →
    // receipt (F-9 counted reprints) → reversal (F-1, Z-4 second user).
    // Invoices/payments resolve inside the actor's branch via tenant
    // scopes; recordPayment/reversePayment lock the rows (V-9) and
    // replay on client_ref (V-8). Shift binding is B9.8 (F-6 deferred).
    Route::get('/payments', [\App\Http\Controllers\CashierController::class, 'index'])
        ->middleware('permission:B9.3,view')->name('payments.index');
    Route::get('/payments/invoices/{invoice}', [\App\Http\Controllers\CashierController::class, 'show'])
        ->middleware('permission:B9.3,view')->name('payments.show');
    Route::post('/payments/invoices/{invoice}', [\App\Http\Controllers\CashierController::class, 'collect'])
        ->middleware('permission:B9.3,create')->name('payments.collect');
    // V-13 — cashier-initiated gateway request (outbound half); the
    // provider's reply lands on /api/payments/callback.
    Route::post('/payments/invoices/{invoice}/payment-request', [\App\Http\Controllers\CashierController::class, 'requestGateway'])
        ->middleware('permission:B9.3,create')->name('payments.request-gateway');
    Route::post('/payments/{payment}/reverse', [\App\Http\Controllers\CashierController::class, 'reverse'])
        ->middleware('permission:B9.3,void')->name('payments.reverse');
    Route::get('/payments/{payment}/receipt', [\App\Http\Controllers\CashierController::class, 'receipt'])
        ->middleware('permission:B9.3,view')->name('payments.receipt');

    // B9.7 — refunds: pay the credit balance (paid_total > total left by
    // returns) back to the patient. issue → voucher (F-9 counted) →
    // reversal (F-1, Z-4 second user), same grammar as B9.3.
    Route::post('/payments/invoices/{invoice}/refund', [\App\Http\Controllers\CashierController::class, 'refund'])
        ->middleware('permission:B9.7,create')->name('payments.refund');
    Route::post('/refunds/{refund}/reverse', [\App\Http\Controllers\CashierController::class, 'reverseRefund'])
        ->middleware('permission:B9.7,void')->name('refunds.reverse');
    Route::get('/refunds/{refund}/receipt', [\App\Http\Controllers\CashierController::class, 'refundReceipt'])
        ->middleware('permission:B9.7,view')->name('refunds.receipt');

    // B9.8 — cashier shifts (F-6): every payment/refund binds to the
    // cashier's open shift; close declares counted cash (variance
    // reason when ≠ 0); supervisor approves (Z-4, B9.8S override).
    Route::get('/shifts', [\App\Http\Controllers\CashierShiftController::class, 'index'])
        ->middleware('permission:B9.8,view')->name('shifts.index');
    Route::post('/shifts', [\App\Http\Controllers\CashierShiftController::class, 'open'])
        ->middleware('permission:B9.8,create')->name('shifts.open');
    Route::get('/shifts/{cashierShift}', [\App\Http\Controllers\CashierShiftController::class, 'show'])
        ->middleware('permission:B9.8,view')->name('shifts.show');
    Route::post('/shifts/{cashierShift}/close', [\App\Http\Controllers\CashierShiftController::class, 'close'])
        ->middleware('permission:B9.8,edit')->name('shifts.close');
    Route::post('/shifts/{cashierShift}/approve', [\App\Http\Controllers\CashierShiftController::class, 'approve'])
        ->middleware('permission:B9.8,approve')->name('shifts.approve');

    // B9.1 — the billing record surface: every invoice (manual, visit
    // auto-charge, dispensation) is viewable here; manual bills post
    // with a mandatory F-4 reason, lines append to open bills, payer
    // assignment is B9.5's verb, cancel refuses once money moved.
    Route::get('/billing/invoices', [\App\Http\Controllers\BillingController::class, 'index'])
        ->middleware('permission:B9.1,view')->name('billing.invoices.index');
    Route::get('/billing/invoices/create', [\App\Http\Controllers\BillingController::class, 'create'])
        ->middleware('permission:B9.1,create')->name('billing.invoices.create');
    Route::get('/billing/invoices/patient-search', [\App\Http\Controllers\BillingController::class, 'patientSearch'])
        ->middleware('permission:B9.1,view')->name('billing.invoices.patient-search');
    // OP consolidated invoice — the patient's whole episode folded
    // into one document: consultation → labs → imaging → pharmacy.
    Route::get('/billing/op-invoice', [\App\Http\Controllers\BillingController::class, 'opInvoices'])
        ->middleware('permission:B9.1,view')->name('billing.op-invoices');
    Route::get('/billing/op-invoice/{patient}', [\App\Http\Controllers\BillingController::class, 'opInvoice'])
        ->middleware('permission:B9.1,view')->name('billing.op-invoice');
    Route::post('/billing/invoices', [\App\Http\Controllers\BillingController::class, 'store'])
        ->middleware('permission:B9.1,create')->name('billing.invoices.store');
    Route::get('/billing/invoices/{invoice}', [\App\Http\Controllers\BillingController::class, 'show'])
        ->middleware('permission:B9.1,view')->name('billing.invoices.show');
    Route::post('/billing/invoices/{invoice}/lines', [\App\Http\Controllers\BillingController::class, 'addLine'])
        ->middleware('permission:B9.1,edit')->name('billing.invoices.add-line');
    Route::post('/billing/invoices/{invoice}/cancel', [\App\Http\Controllers\BillingController::class, 'cancel'])
        ->middleware('permission:B9.1,void')->name('billing.invoices.cancel');

    // B9.5 — credit / sponsor billing: point an untouched bill at the
    // patient's in-force coverage; sponsor-billed invoices refuse till
    // payments (ChargeService) and claim through B9.4 instead.
    Route::post('/billing/invoices/{invoice}/payer', [\App\Http\Controllers\BillingController::class, 'assignPayer'])
        ->middleware('permission:B9.5,edit')->name('billing.invoices.payer');

    // B9.6 — discounts & waivers (F-4): reasoned requests; a DIFFERENT
    // user approves (Z-4 — no override) and the approval posts a
    // negative ledger line, never an edit (F-1/F-10).
    Route::post('/billing/invoices/{invoice}/discounts', [\App\Http\Controllers\BillingDiscountController::class, 'store'])
        ->middleware('permission:B9.6,create')->name('billing.discounts.store');
    Route::post('/billing/discounts/{discount}/approve', [\App\Http\Controllers\BillingDiscountController::class, 'approve'])
        ->middleware('permission:B9.6,approve')->name('billing.discounts.approve');
    Route::post('/billing/discounts/{discount}/reject', [\App\Http\Controllers\BillingDiscountController::class, 'reject'])
        ->middleware('permission:B9.6,approve')->name('billing.discounts.reject');

    // B9.4 — claim preparation: CLM- shells on sponsor-billed invoices,
    // draft → submitted (B11 owns the rest of the lifecycle).
    Route::get('/billing/claims', [\App\Http\Controllers\BillingClaimController::class, 'index'])
        ->middleware('permission:B9.4,view')->name('billing.claims.index');
    Route::post('/billing/invoices/{invoice}/claim', [\App\Http\Controllers\BillingClaimController::class, 'store'])
        ->middleware('permission:B9.4,create')->name('billing.claims.prepare');
    Route::post('/billing/claims/{claim}/submit', [\App\Http\Controllers\BillingClaimController::class, 'submit'])
        ->middleware('permission:B9.4,edit')->name('billing.claims.submit');

    // B11.2/B11.3 — claim lifecycle after submission: the tracking page
    // (events feed, bill set, remittance legs), insurer query/answer,
    // withdrawal (Z-4 second user once sent), and the printable paper.
    Route::get('/billing/claims/{claim}', [\App\Http\Controllers\BillingClaimController::class, 'show'])
        ->middleware('permission:B11.3,view')->name('billing.claims.show');
    Route::get('/billing/claims/{claim}/print', [\App\Http\Controllers\BillingClaimController::class, 'print'])
        ->middleware('permission:B11.3,view')->name('billing.claims.print');
    Route::post('/billing/claims/{claim}/query', [\App\Http\Controllers\BillingClaimController::class, 'query'])
        ->middleware('permission:B11.2,edit')->name('billing.claims.query');
    Route::post('/billing/claims/{claim}/answer', [\App\Http\Controllers\BillingClaimController::class, 'answer'])
        ->middleware('permission:B11.2,edit')->name('billing.claims.answer');
    Route::post('/billing/claims/{claim}/cancel', [\App\Http\Controllers\BillingClaimController::class, 'cancel'])
        ->middleware('permission:B11.2,void')->name('billing.claims.cancel');

    // B11.4 — sponsor settlement: remittance legs stamp paid_total and
    // roll both invoice and claim status; reversal is second-user Z-4
    // with no override (corporate money unwinding is the leak case).
    Route::post('/billing/claims/{claim}/remittances', [\App\Http\Controllers\BillingClaimController::class, 'remit'])
        ->middleware('permission:B11.4,create')->name('billing.claims.remit');
    Route::post('/billing/remittances/{remittance}/reverse', [\App\Http\Controllers\BillingClaimController::class, 'reverseRemittance'])
        ->middleware('permission:B11.4,void')->name('billing.remittances.reverse');

    // B11.5 — rejection is an insurer fact we record (edit cap, not
    // Z-4); resubmission re-issues the same paper, attempt++ (create).
    Route::post('/billing/claims/{claim}/reject', [\App\Http\Controllers\BillingClaimController::class, 'reject'])
        ->middleware('permission:B11.5,edit')->name('billing.claims.reject');
    Route::post('/billing/claims/{claim}/resubmit', [\App\Http\Controllers\BillingClaimController::class, 'resubmit'])
        ->middleware('permission:B11.5,create')->name('billing.claims.resubmit');

    // B9.12 — later billing: sponsor-papered bills queue here (the till
    // worklist excludes them); settlement runs through B9.4 claims —
    // one claim paper per patient coverage group.
    Route::get('/billing/later-billing', [\App\Http\Controllers\LaterBillingController::class, 'index'])
        ->middleware('permission:B9.12,view')->name('billing.later-billing');
    Route::get('/billing/later-billing/{patientSponsor}', [\App\Http\Controllers\LaterBillingController::class, 'show'])
        ->middleware('permission:B9.12,view')->name('billing.later-billing.show');
    Route::post('/billing/later-billing/{patientSponsor}/claim', [\App\Http\Controllers\LaterBillingController::class, 'prepareClaim'])
        ->middleware('permission:B9.4,create')->name('billing.later-billing.claim');

    // B11.1 — pre-authorization register: requests ride coverage links;
    // the insurer's verdict lands under approve-cap (it unlocks claim
    // money). Armed sponsors gate claim submission on coverage here.
    Route::get('/billing/preauths', [\App\Http\Controllers\InsurancePreauthController::class, 'index'])
        ->middleware('permission:B11.1,view')->name('billing.preauths.index');
    Route::post('/billing/preauths', [\App\Http\Controllers\InsurancePreauthController::class, 'store'])
        ->middleware('permission:B11.1,create')->name('billing.preauths.store');
    Route::get('/billing/preauths/{preauth}', [\App\Http\Controllers\InsurancePreauthController::class, 'show'])
        ->middleware('permission:B11.1,view')->name('billing.preauths.show');
    Route::post('/billing/preauths/{preauth}/submit', [\App\Http\Controllers\InsurancePreauthController::class, 'submit'])
        ->middleware('permission:B11.1,create')->name('billing.preauths.submit');
    Route::post('/billing/preauths/{preauth}/verdict', [\App\Http\Controllers\InsurancePreauthController::class, 'verdict'])
        ->middleware('permission:B11.1,approve')->name('billing.preauths.verdict');

    // B9.11 — deposits / advances (F-6 shift-bound, F-5 idempotent,
    // F-10 derived balance); applying mints a 'deposit' RCP receipt.
    Route::get('/billing/deposits', [\App\Http\Controllers\DepositController::class, 'index'])
        ->middleware('permission:B9.11,view')->name('billing.deposits.index');
    Route::get('/billing/deposits/patient-search', [\App\Http\Controllers\DepositController::class, 'patientSearch'])
        ->middleware('permission:B9.11,view')->name('billing.deposits.patient-search');
    Route::post('/billing/deposits', [\App\Http\Controllers\DepositController::class, 'store'])
        ->middleware('permission:B9.11,create')->name('billing.deposits.store');
    Route::post('/billing/deposits/{deposit}/apply', [\App\Http\Controllers\DepositController::class, 'apply'])
        ->middleware('permission:B9.11,edit')->name('billing.deposits.apply');
    Route::post('/billing/deposits/{deposit}/reverse', [\App\Http\Controllers\DepositController::class, 'reverse'])
        ->middleware('permission:B9.11,void')->name('billing.deposits.reverse');

    // A9.4 — service tariffs (effective-dated, M-6/Z-4 approve; A9.4S
    // is the self-approval override — same grammar as drug prices).
    Route::get('/billing/service-prices', [\App\Http\Controllers\ServicePriceController::class, 'index'])
        ->middleware('permission:A9.4,view')->name('billing.service-prices.index');
    Route::post('/billing/service-prices', [\App\Http\Controllers\ServicePriceController::class, 'store'])
        ->middleware('permission:A9.4,create')->name('billing.service-prices.store');
    Route::post('/billing/service-prices/{price}/approve', [\App\Http\Controllers\ServicePriceController::class, 'approve'])
        ->middleware('permission:A9.4,approve')->name('billing.service-prices.approve');
    Route::delete('/billing/service-prices/{price}', [\App\Http\Controllers\ServicePriceController::class, 'destroy'])
        ->middleware('permission:A9.4,void')->name('billing.service-prices.destroy');

    // B9.9 / B9.10 — billing reports (ledger-derived, F-10); CSV under
    // the export cap, same -export route convention as the masters.
    Route::get('/billing/reports/daily-collection', [\App\Http\Controllers\BillingReportController::class, 'dailyCollection'])
        ->middleware('permission:B9.9,view')->name('billing.reports.daily-collection');
    Route::get('/billing/reports/daily-collection-export', [\App\Http\Controllers\BillingReportController::class, 'dailyCollectionExport'])
        ->middleware('permission:B9.9,export')->name('billing.reports.daily-collection-export');
    Route::get('/billing/reports/debtors', [\App\Http\Controllers\BillingReportController::class, 'debtors'])
        ->middleware('permission:B9.10,view')->name('billing.reports.debtors');
    Route::get('/billing/reports/debtors-export', [\App\Http\Controllers\BillingReportController::class, 'debtorsExport'])
        ->middleware('permission:B9.10,export')->name('billing.reports.debtors-export');

    // B10.1–B10.4 — procurement chain: requisition → PO → GRN →
    // supplier invoice (I-7 match). All rules live in
    // ProcurementService; documents 404 cross-branch via tenant scopes.
    Route::get('/procurement/requisitions', [\App\Http\Controllers\ProcurementController::class, 'requisitions'])
        ->middleware('permission:B10.1,view')->name('procurement.requisitions');
    Route::get('/procurement/requisitions/new', [\App\Http\Controllers\ProcurementController::class, 'requisitionForm'])
        ->middleware('permission:B10.1,view')->name('procurement.requisitions.new');
    Route::post('/procurement/requisitions', [\App\Http\Controllers\ProcurementController::class, 'storeRequisition'])
        ->middleware('permission:B10.1,create')->name('procurement.requisitions.store');
    Route::get('/procurement/requisitions/{requisition}', [\App\Http\Controllers\ProcurementController::class, 'requisitionShow'])
        ->middleware('permission:B10.1,view')->name('procurement.requisitions.show');
    Route::get('/procurement/requisitions/{requisition}/edit', [\App\Http\Controllers\ProcurementController::class, 'editRequisition'])
        ->middleware('permission:B10.1,edit')->name('procurement.requisitions.edit');
    Route::put('/procurement/requisitions/{requisition}', [\App\Http\Controllers\ProcurementController::class, 'updateRequisition'])
        ->middleware('permission:B10.1,edit')->name('procurement.requisitions.update');
    Route::post('/procurement/requisitions/{requisition}/cancel', [\App\Http\Controllers\ProcurementController::class, 'cancelRequisition'])
        ->middleware('permission:B10.1,void')->name('procurement.requisitions.cancel');
    Route::post('/procurement/requisitions/{requisition}/submit', [\App\Http\Controllers\ProcurementController::class, 'submitRequisition'])
        ->middleware('permission:B10.1,create')->name('procurement.requisitions.submit');
    Route::post('/procurement/requisitions/{requisition}/approve', [\App\Http\Controllers\ProcurementController::class, 'approveRequisition'])
        ->middleware('permission:B10.1,approve')->name('procurement.requisitions.approve');
    Route::post('/procurement/requisitions/{requisition}/reject', [\App\Http\Controllers\ProcurementController::class, 'rejectRequisition'])
        ->middleware('permission:B10.1,approve')->name('procurement.requisitions.reject');

    Route::get('/procurement/orders', [\App\Http\Controllers\ProcurementController::class, 'orders'])
        ->middleware('permission:B10.2,view')->name('procurement.orders');
    Route::get('/procurement/orders/new', [\App\Http\Controllers\ProcurementController::class, 'orderForm'])
        ->middleware('permission:B10.2,view')->name('procurement.orders.new');
    Route::post('/procurement/orders', [\App\Http\Controllers\ProcurementController::class, 'storeOrder'])
        ->middleware('permission:B10.2,create')->name('procurement.orders.store');
    Route::get('/procurement/orders/{purchaseOrder}', [\App\Http\Controllers\ProcurementController::class, 'order'])
        ->middleware('permission:B10.2,view')->name('procurement.orders.show');
    Route::get('/procurement/orders/{purchaseOrder}/edit', [\App\Http\Controllers\ProcurementController::class, 'editOrder'])
        ->middleware('permission:B10.2,edit')->name('procurement.orders.edit');
    Route::put('/procurement/orders/{purchaseOrder}', [\App\Http\Controllers\ProcurementController::class, 'updateOrder'])
        ->middleware('permission:B10.2,edit')->name('procurement.orders.update');
    Route::post('/procurement/orders/{purchaseOrder}/submit', [\App\Http\Controllers\ProcurementController::class, 'submitOrder'])
        ->middleware('permission:B10.2,create')->name('procurement.orders.submit');
    Route::post('/procurement/orders/{purchaseOrder}/approve', [\App\Http\Controllers\ProcurementController::class, 'approveOrder'])
        ->middleware('permission:B10.2,approve')->name('procurement.orders.approve');
    Route::post('/procurement/orders/{purchaseOrder}/send', [\App\Http\Controllers\ProcurementController::class, 'sendOrder'])
        ->middleware('permission:B10.2,edit')->name('procurement.orders.send');
    Route::post('/procurement/orders/{purchaseOrder}/cancel', [\App\Http\Controllers\ProcurementController::class, 'cancelOrder'])
        ->middleware('permission:B10.2,void')->name('procurement.orders.cancel');
    Route::post('/procurement/orders/{purchaseOrder}/close', [\App\Http\Controllers\ProcurementController::class, 'closeOrder'])
        ->middleware('permission:B10.2,edit')->name('procurement.orders.close');
    Route::get('/procurement/orders/{purchaseOrder}/print', [\App\Http\Controllers\ProcurementController::class, 'printOrder'])
        ->middleware('permission:B10.2,view')->name('procurement.orders.print');
    Route::post('/procurement/orders/{purchaseOrder}/email', [\App\Http\Controllers\ProcurementController::class, 'emailOrder'])
        ->middleware('permission:B10.2,edit')->name('procurement.orders.email');

    Route::get('/procurement/orders/{purchaseOrder}/receive', [\App\Http\Controllers\ProcurementController::class, 'grnForm'])
        ->middleware('permission:B10.3,view')->name('procurement.grn.form');
    Route::post('/procurement/orders/{purchaseOrder}/receive', [\App\Http\Controllers\ProcurementController::class, 'postGrn'])
        ->middleware('permission:B10.3,create')->name('procurement.grn.post');

    Route::get('/procurement/invoices', [\App\Http\Controllers\ProcurementController::class, 'invoices'])
        ->middleware('permission:B10.4,view')->name('procurement.invoices');
    Route::get('/procurement/invoices/new', [\App\Http\Controllers\ProcurementController::class, 'invoiceForm'])
        ->middleware('permission:B10.4,view')->name('procurement.invoices.new');
    Route::post('/procurement/invoices', [\App\Http\Controllers\ProcurementController::class, 'storeInvoice'])
        ->middleware('permission:B10.4,create')->name('procurement.invoices.store');
    Route::get('/procurement/invoices/{supplierInvoice}', [\App\Http\Controllers\ProcurementController::class, 'invoiceShow'])
        ->middleware('permission:B10.4,view')->name('procurement.invoices.show');
    Route::get('/procurement/invoices/{supplierInvoice}/edit', [\App\Http\Controllers\ProcurementController::class, 'editInvoice'])
        ->middleware('permission:B10.4,edit')->name('procurement.invoices.edit');
    Route::put('/procurement/invoices/{supplierInvoice}', [\App\Http\Controllers\ProcurementController::class, 'updateInvoice'])
        ->middleware('permission:B10.4,edit')->name('procurement.invoices.update');
    Route::post('/procurement/invoices/{supplierInvoice}/cancel', [\App\Http\Controllers\ProcurementController::class, 'cancelInvoice'])
        ->middleware('permission:B10.4,void')->name('procurement.invoices.cancel');
    Route::post('/procurement/invoices/{supplierInvoice}/confirm', [\App\Http\Controllers\ProcurementController::class, 'confirmInvoice'])
        ->middleware('permission:B10.4,approve')->name('procurement.invoices.confirm');
    Route::post('/procurement/invoices/{supplierInvoice}/pay', [\App\Http\Controllers\ProcurementController::class, 'payInvoice'])
        ->middleware('permission:B10.4,create')->name('procurement.invoices.pay');
    Route::post('/procurement/supplier-payments/{supplierPayment}/reverse', [\App\Http\Controllers\ProcurementController::class, 'reverseSupplierPayment'])
        ->middleware('permission:B10.4,void')->name('procurement.payments.reverse');

    // B10.7 — inter-store transfers: create+dispatch is the source side
    // (create), receive is the destination side (approve), cancel is
    // void. I-9 store membership enforced in the service.
    Route::get('/transfers', [\App\Http\Controllers\StockTransferController::class, 'index'])
        ->middleware('permission:B10.7,view')->name('transfers.index');
    Route::get('/transfers/new', [\App\Http\Controllers\StockTransferController::class, 'create'])
        ->middleware('permission:B10.7,view')->name('transfers.new');
    Route::post('/transfers', [\App\Http\Controllers\StockTransferController::class, 'store'])
        ->middleware('permission:B10.7,create')->name('transfers.store');
    Route::get('/transfers/{stockTransfer}', [\App\Http\Controllers\StockTransferController::class, 'show'])
        ->middleware('permission:B10.7,view')->name('transfers.show');
    Route::post('/transfers/{stockTransfer}/dispatch', [\App\Http\Controllers\StockTransferController::class, 'dispatch'])
        ->middleware('permission:B10.7,create')->name('transfers.dispatch');
    Route::post('/transfers/{stockTransfer}/receive', [\App\Http\Controllers\StockTransferController::class, 'receive'])
        ->middleware('permission:B10.7,approve')->name('transfers.receive');
    Route::post('/transfers/{stockTransfer}/cancel', [\App\Http\Controllers\StockTransferController::class, 'cancel'])
        ->middleware('permission:B10.7,void')->name('transfers.cancel');

    // B10.8 — department indents: dept side raises/cancels, store side
    // approves/issues; memberships enforced in IndentService.
    Route::get('/indents', [\App\Http\Controllers\IndentController::class, 'index'])
        ->middleware('permission:B10.8,view')->name('indents.index');
    Route::get('/indents/new', [\App\Http\Controllers\IndentController::class, 'create'])
        ->middleware('permission:B10.8,view')->name('indents.new');
    Route::post('/indents', [\App\Http\Controllers\IndentController::class, 'store'])
        ->middleware('permission:B10.8,create')->name('indents.store');
    Route::get('/indents/{departmentIndent}', [\App\Http\Controllers\IndentController::class, 'show'])
        ->middleware('permission:B10.8,view')->name('indents.show');
    Route::post('/indents/{departmentIndent}/submit', [\App\Http\Controllers\IndentController::class, 'submit'])
        ->middleware('permission:B10.8,create')->name('indents.submit');
    Route::post('/indents/{departmentIndent}/approve', [\App\Http\Controllers\IndentController::class, 'approve'])
        ->middleware('permission:B10.8,approve')->name('indents.approve');
    Route::post('/indents/{departmentIndent}/reject', [\App\Http\Controllers\IndentController::class, 'reject'])
        ->middleware('permission:B10.8,approve')->name('indents.reject');
    Route::post('/indents/{departmentIndent}/issue', [\App\Http\Controllers\IndentController::class, 'issue'])
        ->middleware('permission:B10.8,edit')->name('indents.issue');
    Route::post('/indents/{departmentIndent}/close', [\App\Http\Controllers\IndentController::class, 'close'])
        ->middleware('permission:B10.8,edit')->name('indents.close');
    Route::post('/indents/{departmentIndent}/cancel', [\App\Http\Controllers\IndentController::class, 'cancel'])
        ->middleware('permission:B10.8,void')->name('indents.cancel');

    // B10.12 — reorder alerts: derived worklist + one-click PRQ draft
    // (the write rides B10.1.create — it IS a requisition).
    Route::get('/alerts/reorder', [\App\Http\Controllers\ReorderAlertController::class, 'index'])
        ->middleware('permission:B10.12,view')->name('alerts.reorder');
    Route::post('/alerts/reorder/requisition', [\App\Http\Controllers\ReorderAlertController::class, 'draftRequisition'])
        ->middleware('permission:B10.1,create')->name('alerts.reorder.requisition');

    // B10.10 — stock take / physical count: snapshot a store's batches,
    // count, submit with a variance reason (counter), approve posts
    // adjustment movements (Z-4 — supervisor, B10.10S override).
    Route::get('/stock-takes', [\App\Http\Controllers\StockTakeController::class, 'index'])
        ->middleware('permission:B10.10,view')->name('stock-takes.index');
    Route::post('/stock-takes', [\App\Http\Controllers\StockTakeController::class, 'store'])
        ->middleware('permission:B10.10,create')->name('stock-takes.store');
    Route::get('/stock-takes/{stockTake}', [\App\Http\Controllers\StockTakeController::class, 'show'])
        ->middleware('permission:B10.10,view')->name('stock-takes.show');
    Route::post('/stock-takes/{stockTake}/count', [\App\Http\Controllers\StockTakeController::class, 'count'])
        ->middleware('permission:B10.10,edit')->name('stock-takes.count');
    Route::post('/stock-takes/{stockTake}/submit', [\App\Http\Controllers\StockTakeController::class, 'submit'])
        ->middleware('permission:B10.10,edit')->name('stock-takes.submit');
    Route::post('/stock-takes/{stockTake}/approve', [\App\Http\Controllers\StockTakeController::class, 'approve'])
        ->middleware('permission:B10.10,approve')->name('stock-takes.approve');
    Route::post('/stock-takes/{stockTake}/cancel', [\App\Http\Controllers\StockTakeController::class, 'cancel'])
        ->middleware('permission:B10.10,void')->name('stock-takes.cancel');

    // B10.11 — returns to supplier: store side drafts, a SECOND user
    // dispatches (Z-4 — goods physically leave; B10.11S override),
    // the credit claim settles against matched supplier invoices.
    Route::get('/supplier-returns', [\App\Http\Controllers\SupplierReturnController::class, 'index'])
        ->middleware('permission:B10.11,view')->name('supplier-returns.index');
    Route::get('/supplier-returns/new', [\App\Http\Controllers\SupplierReturnController::class, 'create'])
        ->middleware('permission:B10.11,view')->name('supplier-returns.new');
    Route::get('/supplier-returns/grn-items', [\App\Http\Controllers\SupplierReturnController::class, 'grnItems'])
        ->middleware('permission:B10.11,view')->name('supplier-returns.grn-items');
    Route::get('/supplier-returns/batches', [\App\Http\Controllers\SupplierReturnController::class, 'batches'])
        ->middleware('permission:B10.11,view')->name('supplier-returns.batches');
    Route::post('/supplier-returns', [\App\Http\Controllers\SupplierReturnController::class, 'store'])
        ->middleware('permission:B10.11,create')->name('supplier-returns.store');
    Route::get('/supplier-returns/{supplierReturn}', [\App\Http\Controllers\SupplierReturnController::class, 'show'])
        ->middleware('permission:B10.11,view')->name('supplier-returns.show');
    Route::get('/supplier-returns/{supplierReturn}/print', [\App\Http\Controllers\SupplierReturnController::class, 'print'])
        ->middleware('permission:B10.11,view')->name('supplier-returns.print');
    Route::post('/supplier-returns/{supplierReturn}/dispatch', [\App\Http\Controllers\SupplierReturnController::class, 'dispatch'])
        ->middleware('permission:B10.11,approve')->name('supplier-returns.dispatch');
    Route::post('/supplier-returns/{supplierReturn}/cancel', [\App\Http\Controllers\SupplierReturnController::class, 'cancel'])
        ->middleware('permission:B10.11,void')->name('supplier-returns.cancel');
    Route::post('/supplier-returns/{supplierReturn}/credit', [\App\Http\Controllers\SupplierReturnController::class, 'credit'])
        ->middleware('permission:B10.11,edit')->name('supplier-returns.credit');
    Route::post('/supplier-returns/{supplierReturn}/writeoff', [\App\Http\Controllers\SupplierReturnController::class, 'writeoff'])
        ->middleware('permission:B10.11,edit')->name('supplier-returns.writeoff');
    Route::post('/supplier-returns/{supplierReturn}/refund', [\App\Http\Controllers\SupplierReturnController::class, 'refund'])
        ->middleware('permission:B10.11,edit')->name('supplier-returns.refund');

    // B14 — reporting hub: a permission-free catalog filtered to the
    // entries the actor can view; each report route gates itself.
    Route::get('/reports', [\App\Http\Controllers\ReportsController::class, 'index'])
        ->name('reports.index');

    // B10.13 — consumption reports: a derived ledger rollup. Consumption
    // (dispense/issue/usage) vs losses (write-offs/returns/adjustments);
    // transfers memo'd. Store filter rides assigned stores (I-9).
    Route::get('/reports/consumption', [\App\Http\Controllers\ConsumptionReportController::class, 'index'])
        ->middleware('permission:B10.13,view')->name('reports.consumption');
    Route::get('/reports/consumption-export', [\App\Http\Controllers\ConsumptionReportController::class, 'export'])
        ->middleware('permission:B10.13,export')->name('reports.consumption.export');

    // B14.1 / B14.3 — clinical reports: daily OPD statistics and patient
    // demographics (registrations + census). Derived reads (F-10); view
    // and export audited. Engines: DailyOpdReportService /
    // DemographicsReportService; window via ReportRange.
    Route::get('/reports/daily-opd', [\App\Http\Controllers\ClinicalReportsController::class, 'dailyOpd'])
        ->middleware('permission:B14.1,view')->name('reports.daily-opd');
    Route::get('/reports/daily-opd-export', [\App\Http\Controllers\ClinicalReportsController::class, 'dailyOpdExport'])
        ->middleware('permission:B14.1,export')->name('reports.daily-opd.export');
    Route::get('/reports/demographics', [\App\Http\Controllers\ClinicalReportsController::class, 'demographics'])
        ->middleware('permission:B14.3,view')->name('reports.demographics');
    Route::get('/reports/demographics-export', [\App\Http\Controllers\ClinicalReportsController::class, 'demographicsExport'])
        ->middleware('permission:B14.3,export')->name('reports.demographics.export');
    Route::get('/reports/morbidity', [\App\Http\Controllers\ClinicalReportsController::class, 'morbidity'])
        ->middleware('permission:B14.2,view')->name('reports.morbidity');
    Route::get('/reports/morbidity-export', [\App\Http\Controllers\ClinicalReportsController::class, 'morbidityExport'])
        ->middleware('permission:B14.2,export')->name('reports.morbidity.export');
    Route::get('/reports/notifiable-diseases', [\App\Http\Controllers\ClinicalReportsController::class, 'notifiable'])
        ->middleware('permission:B14.9,view')->name('reports.notifiable-diseases');
    Route::get('/reports/notifiable-diseases-export', [\App\Http\Controllers\ClinicalReportsController::class, 'notifiableExport'])
        ->middleware('permission:B14.9,export')->name('reports.notifiable-diseases.export');
    Route::get('/reports/doctor-performance', [\App\Http\Controllers\ClinicalReportsController::class, 'doctorPerformance'])
        ->middleware('permission:B14.4,view')->name('reports.doctor-performance');
    Route::get('/reports/doctor-performance-export', [\App\Http\Controllers\ClinicalReportsController::class, 'doctorPerformanceExport'])
        ->middleware('permission:B14.4,export')->name('reports.doctor-performance.export');
    Route::get('/reports/revenue', [\App\Http\Controllers\BillingReportController::class, 'revenue'])
        ->middleware('permission:B14.5,view')->name('reports.revenue');
    Route::get('/reports/revenue-export', [\App\Http\Controllers\BillingReportController::class, 'revenueExport'])
        ->middleware('permission:B14.5,export')->name('reports.revenue.export');
    Route::get('/reports/lab-workload', [\App\Http\Controllers\ClinicalReportsController::class, 'labWorkload'])
        ->middleware('permission:B14.6,view')->name('reports.lab-workload');
    Route::get('/reports/lab-workload-export', [\App\Http\Controllers\ClinicalReportsController::class, 'labWorkloadExport'])
        ->middleware('permission:B14.6,export')->name('reports.lab-workload.export');
    Route::get('/reports/expiry', [\App\Http\Controllers\ConsumptionReportController::class, 'expiry'])
        ->middleware('permission:B14.8,view')->name('reports.expiry');
    Route::get('/reports/expiry-export', [\App\Http\Controllers\ConsumptionReportController::class, 'expiryExport'])
        ->middleware('permission:B14.8,export')->name('reports.expiry.export');
    Route::get('/reports/stock-valuation', [\App\Http\Controllers\ConsumptionReportController::class, 'stockValuation'])
        ->middleware('permission:B14.7,view')->name('reports.stock-valuation');
    Route::get('/reports/stock-valuation-export', [\App\Http\Controllers\ConsumptionReportController::class, 'stockValuationExport'])
        ->middleware('permission:B14.7,export')->name('reports.stock-valuation.export');
    Route::get('/reports/dhis2', [\App\Http\Controllers\ClinicalReportsController::class, 'dhis2'])
        ->middleware('permission:B14.10,view')->name('reports.dhis2');
    Route::get('/reports/dhis2-export', [\App\Http\Controllers\ClinicalReportsController::class, 'dhis2Export'])
        ->middleware('permission:B14.10,export')->name('reports.dhis2.export');
    // V-13 — the live push: endpoint config + POST of the dataValueSet
    // ride the same export capability.
    Route::put('/reports/dhis2-outbound', [\App\Http\Controllers\Dhis2OutboundController::class, 'update'])
        ->middleware('permission:B14.10,export')->name('reports.dhis2-outbound.update');
    Route::post('/reports/dhis2-push', [\App\Http\Controllers\Dhis2OutboundController::class, 'push'])
        ->middleware('permission:B14.10,export')->name('reports.dhis2-push');
    Route::get('/statistics', [\App\Http\Controllers\ManagementDashboardController::class, 'index'])
        ->middleware('permission:B14.11,view')->name('statistics');
    Route::get('/reports/audit', [\App\Http\Controllers\AuditReportsController::class, 'index'])
        ->middleware('permission:B14.12,view')->name('reports.audit');
    Route::get('/reports/audit-export', [\App\Http\Controllers\AuditReportsController::class, 'export'])
        ->middleware('permission:B14.12,export')->name('reports.audit.export');

    // B12.1 — General Ledger journal entries: manual vouchers, draft/post
    // lifecycle, and immutable reversal (F-1).
    Route::get('/finance/journals', [\App\Http\Controllers\JournalEntryController::class, 'index'])
        ->middleware('permission:B12.1,view')->name('finance.journals.index');
    Route::get('/finance/journals/new', [\App\Http\Controllers\JournalEntryController::class, 'create'])
        ->middleware('permission:B12.1,create')->name('finance.journals.create');
    Route::post('/finance/journals', [\App\Http\Controllers\JournalEntryController::class, 'store'])
        ->middleware('permission:B12.1,create')->name('finance.journals.store');
    Route::get('/finance/journals/{journal}', [\App\Http\Controllers\JournalEntryController::class, 'show'])
        ->middleware('permission:B12.1,view')->name('finance.journals.show');
    Route::post('/finance/journals/{journal}/post', [\App\Http\Controllers\JournalEntryController::class, 'postDraft'])
        ->middleware('permission:B12.1,edit')->name('finance.journals.post');
    Route::post('/finance/journals/{journal}/reverse', [\App\Http\Controllers\JournalEntryController::class, 'reverse'])
        ->middleware('permission:B12.1,void')->name('finance.journals.reverse');
    Route::get('/finance/journals-export', [\App\Http\Controllers\JournalEntryController::class, 'export'])
        ->middleware('permission:B12.1,export')->name('finance.journals.export');

    // B12.4 — Operating expenses: petty cash, overheads, GL auto-posting,
    // F-9 duplicate print tracking, and reversal on void (F-1).
    Route::get('/finance/expenses', [\App\Http\Controllers\ExpenseController::class, 'index'])
        ->middleware('permission:B12.4,view')->name('finance.expenses.index');
    Route::get('/finance/expenses/new', [\App\Http\Controllers\ExpenseController::class, 'create'])
        ->middleware('permission:B12.4,create')->name('finance.expenses.create');
    Route::post('/finance/expenses', [\App\Http\Controllers\ExpenseController::class, 'store'])
        ->middleware('permission:B12.4,create')->name('finance.expenses.store');
    Route::get('/finance/expenses/{expense}', [\App\Http\Controllers\ExpenseController::class, 'show'])
        ->middleware('permission:B12.4,view')->name('finance.expenses.show');
    Route::get('/finance/expenses/{expense}/print', [\App\Http\Controllers\ExpenseController::class, 'print'])
        ->middleware('permission:B12.4,view')->name('finance.expenses.print');
    Route::post('/finance/expenses/{expense}/void', [\App\Http\Controllers\ExpenseController::class, 'void'])
        ->middleware('permission:B12.4,void')->name('finance.expenses.void');
    Route::get('/finance/expenses-export', [\App\Http\Controllers\ExpenseController::class, 'export'])
        ->middleware('permission:B12.4,export')->name('finance.expenses.export');

    // B12.3 — Supplier Payments: AP disbursement register, payment posting,
    // and Z-4 reversal.
    Route::get('/finance/supplier-payments', [\App\Http\Controllers\FinanceSupplierPaymentController::class, 'index'])
        ->middleware('permission:B12.3,view')->name('finance.supplier-payments.index');
    Route::post('/finance/supplier-payments', [\App\Http\Controllers\FinanceSupplierPaymentController::class, 'store'])
        ->middleware('permission:B12.3,create')->name('finance.supplier-payments.store');
    Route::post('/finance/supplier-payments/{payment}/reverse', [\App\Http\Controllers\FinanceSupplierPaymentController::class, 'reverse'])
        ->middleware('permission:B12.3,void')->name('finance.supplier-payments.reverse');
    Route::get('/finance/supplier-payments-export', [\App\Http\Controllers\FinanceSupplierPaymentController::class, 'export'])
        ->middleware('permission:B12.3,export')->name('finance.supplier-payments.export');

    // B12.2 — Receivables & Payables aging schedules: derived debtor & creditor
    // balances with aging buckets (F-10).
    Route::get('/finance/ar-ap', [\App\Http\Controllers\ArApReportController::class, 'index'])
        ->middleware('permission:B12.2,view')->name('finance.ar-ap.index');
    Route::get('/finance/ar-ap-export', [\App\Http\Controllers\ArApReportController::class, 'export'])
        ->middleware('permission:B12.2,export')->name('finance.ar-ap.export');

    // B12.5 — Financial Statements: Trial Balance, Income Statement (P&L),
    // Balance Sheet, and General Ledger account drilldowns.
    Route::get('/finance/statements', [\App\Http\Controllers\FinancialStatementsController::class, 'index'])
        ->middleware('permission:B12.5,view')->name('finance.statements.index');
    Route::get('/finance/statements-export', [\App\Http\Controllers\FinancialStatementsController::class, 'export'])
        ->middleware('permission:B12.5,export')->name('finance.statements.export');

    // B13.3 — duty roster: branch + department + month plans. Cells are
    // edited only on drafts; publish feeds B13.1 attendance; reopening
    // is refused once attendance references a shift. Rules: DutyRosterService.
    Route::get('/hr/roster', [\App\Http\Controllers\DutyRosterController::class, 'index'])
        ->middleware('permission:B13.3,view')->name('hr.roster.index');
    Route::post('/hr/roster', [\App\Http\Controllers\DutyRosterController::class, 'store'])
        ->middleware('permission:B13.3,create')->name('hr.roster.store');
    Route::get('/hr/roster/{roster}', [\App\Http\Controllers\DutyRosterController::class, 'show'])
        ->middleware('permission:B13.3,view')->name('hr.roster.show');
    Route::post('/hr/roster/{roster}/shifts', [\App\Http\Controllers\DutyRosterController::class, 'assign'])
        ->middleware('permission:B13.3,create')->name('hr.roster.assign');
    Route::post('/hr/roster/{roster}/publish', [\App\Http\Controllers\DutyRosterController::class, 'publish'])
        ->middleware('permission:B13.3,edit')->name('hr.roster.publish');
    Route::post('/hr/roster/{roster}/reopen', [\App\Http\Controllers\DutyRosterController::class, 'reopen'])
        ->middleware('permission:B13.3,edit')->name('hr.roster.reopen');
    Route::post('/hr/roster/{roster}/archive', [\App\Http\Controllers\DutyRosterController::class, 'archive'])
        ->middleware('permission:B13.3,edit')->name('hr.roster.archive');
    Route::delete('/hr/roster/{roster}', [\App\Http\Controllers\DutyRosterController::class, 'destroy'])
        ->middleware('permission:B13.3,void')->name('hr.roster.destroy');
    Route::get('/hr/roster/{roster}/export', [\App\Http\Controllers\DutyRosterController::class, 'export'])
        ->middleware('permission:B13.3,export')->name('hr.roster.export');

    // B13.2 — leave management: requests (Z-4 two-person approval), derived
    // yearly balances (F-10), private-disk documents (S-17). Rules: LeaveService.
    Route::get('/hr/leaves', [\App\Http\Controllers\LeaveController::class, 'index'])
        ->middleware('permission:B13.2,view')->name('hr.leaves.index');
    Route::post('/hr/leaves', [\App\Http\Controllers\LeaveController::class, 'store'])
        ->middleware('permission:B13.2,create')->name('hr.leaves.store');
    Route::post('/hr/leaves/{leaveRequest}/approve', [\App\Http\Controllers\LeaveController::class, 'approve'])
        ->middleware('permission:B13.2,approve')->name('hr.leaves.approve');
    Route::post('/hr/leaves/{leaveRequest}/reject', [\App\Http\Controllers\LeaveController::class, 'reject'])
        ->middleware('permission:B13.2,edit')->name('hr.leaves.reject');
    Route::post('/hr/leaves/{leaveRequest}/cancel', [\App\Http\Controllers\LeaveController::class, 'cancel'])
        ->middleware('permission:B13.2,void')->name('hr.leaves.cancel');
    Route::get('/hr/leaves/{leaveRequest}/document', [\App\Http\Controllers\LeaveController::class, 'document'])
        ->middleware('permission:B13.2,view')->name('hr.leaves.document');
    Route::post('/hr/leaves/balances/adjust', [\App\Http\Controllers\LeaveController::class, 'adjustBalance'])
        ->middleware('permission:B13.2,edit')->name('hr.leaves.balance-adjust');
    Route::get('/hr/leaves-export', [\App\Http\Controllers\LeaveController::class, 'export'])
        ->middleware('permission:B13.2,export')->name('hr.leaves.export');

    // B13.1 — attendance: punches + supervisor sheet measured against the
    // PUBLISHED roster; verification is the month-end freeze payroll reads.
    // Rules: AttendanceService.
    Route::get('/hr/attendance', [\App\Http\Controllers\AttendanceController::class, 'index'])
        ->middleware('permission:B13.1,view')->name('hr.attendance.index');
    Route::post('/hr/attendance/clock', [\App\Http\Controllers\AttendanceController::class, 'clock'])
        ->middleware('permission:B13.1,create')->name('hr.attendance.clock');
    Route::post('/hr/attendance/sheet', [\App\Http\Controllers\AttendanceController::class, 'sheet'])
        ->middleware('permission:B13.1,create')->name('hr.attendance.sheet');
    Route::put('/hr/attendance/{record}', [\App\Http\Controllers\AttendanceController::class, 'update'])
        ->middleware('permission:B13.1,edit')->name('hr.attendance.update');
    Route::post('/hr/attendance/verify', [\App\Http\Controllers\AttendanceController::class, 'verify'])
        ->middleware('permission:B13.1,approve')->name('hr.attendance.verify');
    Route::post('/hr/attendance/close-day', [\App\Http\Controllers\AttendanceController::class, 'closeDay'])
        ->middleware('permission:B13.1,create')->name('hr.attendance.close-day');
    Route::get('/hr/attendance-export', [\App\Http\Controllers\AttendanceController::class, 'export'])
        ->middleware('permission:B13.1,export')->name('hr.attendance.export');

    // B13.4 — payroll: prepare → calculate → approve (Z-4 + GL accrual
    // JE) → pay (GL settlement JE). Payslip self-view for the linked
    // employee; everything else behind B13.4 caps. Engine: PayrollService.
    Route::get('/hr/my-payslips', [\App\Http\Controllers\PayrollController::class, 'myPayslips'])
        ->name('hr.my-payslips');
    Route::get('/hr/payroll', [\App\Http\Controllers\PayrollController::class, 'index'])
        ->middleware('permission:B13.4,view')->name('hr.payroll.index');
    Route::post('/hr/payroll', [\App\Http\Controllers\PayrollController::class, 'store'])
        ->middleware('permission:B13.4,create')->name('hr.payroll.store');
    Route::get('/hr/payroll/{run}', [\App\Http\Controllers\PayrollController::class, 'show'])
        ->middleware('permission:B13.4,view')->name('hr.payroll.show');
    Route::post('/hr/payroll/{run}/recalculate', [\App\Http\Controllers\PayrollController::class, 'recalculate'])
        ->middleware('permission:B13.4,edit')->name('hr.payroll.recalculate');
    Route::post('/hr/payroll/{run}/approve', [\App\Http\Controllers\PayrollController::class, 'approve'])
        ->middleware('permission:B13.4,approve')->name('hr.payroll.approve');
    Route::post('/hr/payroll/{run}/pay', [\App\Http\Controllers\PayrollController::class, 'pay'])
        ->middleware('permission:B13.4,approve')->name('hr.payroll.pay');
    Route::post('/hr/payroll/{run}/cancel', [\App\Http\Controllers\PayrollController::class, 'cancel'])
        ->middleware('permission:B13.4,void')->name('hr.payroll.cancel');
    Route::put('/hr/payroll/profiles/{staff}', [\App\Http\Controllers\PayrollController::class, 'saveProfile'])
        ->middleware('permission:B13.4,edit')->name('hr.payroll.profiles.save');
    Route::get('/hr/payroll/payslips/{payslip}', [\App\Http\Controllers\PayrollController::class, 'payslip'])
        ->name('hr.payroll.payslip');
    Route::get('/hr/payroll/payslips/{payslip}/print', [\App\Http\Controllers\PayrollController::class, 'payslipPrint'])
        ->name('hr.payroll.payslip.print');
    Route::get('/hr/payroll/{run}/bank-export', [\App\Http\Controllers\PayrollController::class, 'bankExport'])
        ->middleware('permission:B13.4,export')->name('hr.payroll.bank-export');
});

require __DIR__.'/auth.php';
