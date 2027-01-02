<?php

use App\Http\Controllers\Admin\DashboardController as AdminDashboard;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\BodyController;
use App\Http\Controllers\Admin\CredentialController;
use App\Http\Controllers\Admin\InstitutionController as AdminInstitutionController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Body\CapabilityMatrixController;
use App\Http\Controllers\Body\BudgetSheetController as BodyBudgetSheetController;
use App\Http\Controllers\Body\ComplianceController;
use App\Http\Controllers\Body\DaybookController as BodyDaybookController;
use App\Http\Controllers\Body\RegulationController;
use App\Http\Controllers\Body\ConsolidationController;
use App\Http\Controllers\Body\DashboardController as BodyDashboard;
use App\Http\Controllers\Body\GuideController;
use App\Http\Controllers\Body\FindingController;
use App\Http\Controllers\Body\InstitutionController;
use App\Http\Controllers\Body\RoleController;
use App\Http\Middleware\EnsureBodyView;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Console routes
|--------------------------------------------------------------------------
|
| Two surfaces with different audiences (brief §1):
|   /admin — the EdutrustPay operator
|   /body  — the body's own people
|
| Coarse `role:` gating at the group level, fine-grained `permission:` on the
| actions, which is edutrustshsm's defence-in-depth arrangement.
|
*/

// First run. Opened from the link `php artisan edutrustpay:install` prints;
// once an account exists it only ever redirects to the login page.
Route::get('install/{token?}', [\App\Http\Controllers\InstallController::class, 'show'])->name('install.show');
Route::post('install/{token}', [\App\Http\Controllers\InstallController::class, 'store'])
    ->middleware('throttle:6,1')->name('install.store');

// The console as an app (PWA): its manifest, its icons and the offline page,
// open to everyone (a browser fetches them before anyone signs in).
Route::get('app.webmanifest', [\App\Http\Controllers\PwaController::class, 'manifest'])->name('pwa.manifest');
Route::get('app-icon/{key}/{size}.png', [\App\Http\Controllers\PwaController::class, 'icon'])
    ->where(['key' => '[A-Za-z0-9-]+', 'size' => '[0-9]+'])->name('pwa.icon');
Route::get('offline', [\App\Http\Controllers\PwaController::class, 'offline'])->name('pwa.offline');

Route::get('/', function () {
    if (! auth()->check()) {
        return redirect()->route('login');
    }

    return redirect()->route(auth()->user()->isSuperAdmin() ? 'admin.dashboard' : 'body.dashboard');
});

// ═══════════════════════════════════════════════════════════════════
// Authentication
// ═══════════════════════════════════════════════════════════════════

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'show'])->name('login');
    // A body's own sign-in page on the main address (its own address, once ready, takes over).
    Route::get('b/{name}', [LoginController::class, 'showBody'])->where('name', '[A-Za-z0-9-]+')->name('login.body');
    Route::post('login', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

Route::post('logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

// Your own password: changed any time, and chosen at first sign-in when an administrator set it.
Route::middleware('auth')->group(function () {
    Route::get('account/password', [\App\Http\Controllers\Auth\PasswordController::class, 'edit'])->name('account.password');
    Route::post('account/password', [\App\Http\Controllers\Auth\PasswordController::class, 'update'])->name('account.password.update');
});

/*
 * Leaving "view as body" sits OUTSIDE the /admin group on purpose: that whole
 * group is redirected away while impersonating, so a way out placed inside it
 * would redirect to the console it is trying to leave.
 */
Route::post('impersonate/stop', [ImpersonationController::class, 'destroy'])
    ->middleware(['auth', 'role:super_admin'])->name('impersonate.stop');

// Accepting an invitation. Public by necessity — the invitee has no account yet
// — but the token is single-use, expires, and is destroyed on redemption.
Route::get('invite/{token}', [InvitationController::class, 'show'])->name('invite.show');
Route::post('invite/{token}', [InvitationController::class, 'store'])
    ->middleware('throttle:6,1')->name('invite.store');

// ═══════════════════════════════════════════════════════════════════
// Body console
// ═══════════════════════════════════════════════════════════════════

Route::middleware(['auth', EnsureBodyView::class])->prefix('body')->name('body.')->group(function () {

    Route::get('/', BodyDashboard::class)->name('dashboard');

    // The activity bubble: what needs you now, what is not finished, what came in today.
    Route::get('live', fn (\Illuminate\Http\Request $request, \App\Services\ActivityService $activity) => response()
        ->json($activity->for($request->user()))
        ->header('Cache-Control', 'no-store'))->name('live');

    // "Ask about your body": the AI assistant in the bubble (Support\Ai\BodyAssistant).
    Route::post('ask', \App\Http\Controllers\Body\AskController::class)->middleware('throttle:20,1')->name('ask');

    // A body over schools and health works in one panel at a time.
    Route::post('panel/{panel}', function (string $panel) {
        abort_unless(\App\Support\Sector::hasPanels(), 404);
        request()->session()->put(\App\Support\Sector::sessionKey(), $panel);

        return redirect()->route('body.dashboard');
    })->whereIn('panel', [\App\Support\Sector::SCHOOLS, \App\Support\Sector::HEALTH])->name('panel');

    // The health console's own pages.
    Route::middleware('permission:institution.view')->prefix('health')->name('health.')->group(function () {
        Route::get('dashboard', [\App\Http\Controllers\Body\HealthController::class, 'dashboard'])->name('dashboard');
        Route::get('diseases', [\App\Http\Controllers\Body\HealthController::class, 'diseases'])->name('diseases');
        Route::get('pharmacy', [\App\Http\Controllers\Body\HealthController::class, 'pharmacy'])->name('pharmacy');
        Route::get('days', [\App\Http\Controllers\Body\HealthController::class, 'days'])->name('days');
    });

    // A business body's pages: one owner's branches (contract 1.11).
    Route::middleware('permission:institution.view')->prefix('shops')->name('business.')->group(function () {
        Route::get('sales', [\App\Http\Controllers\Body\BusinessController::class, 'sales'])->middleware('permission:finance.view')->name('sales');
        Route::get('stock', [\App\Http\Controllers\Body\BusinessController::class, 'stock'])->name('stock');
        Route::get('moves', [\App\Http\Controllers\Body\BusinessController::class, 'moves'])->name('moves');
        Route::get('checks', [\App\Http\Controllers\Body\BusinessController::class, 'checks'])->name('checks');
        // The owner orders goods to be sent from one place to another (contract 1.12).
        Route::middleware('permission:goods.order')->group(function () {
            Route::get('order', [\App\Http\Controllers\Body\GoodsOrderController::class, 'create'])->name('order');
            Route::post('order', [\App\Http\Controllers\Body\GoodsOrderController::class, 'store'])->name('order.store');
            Route::post('moves/{move:uuid}/withdraw', [\App\Http\Controllers\Body\GoodsOrderController::class, 'withdraw'])->name('order.withdraw');
        });
        Route::post('share-stock', [\App\Http\Controllers\Body\BusinessController::class, 'shareStock'])->middleware('permission:body.update')->name('share-stock');
    });

    // An owner's warehouse, kept in this console.
    require __DIR__.'/warehouse.php';

    // Open to everyone in the body: it explains the console, and shows each
    // person only the pages they can open.
    Route::get('guide', [GuideController::class, 'show'])->name('guide');
    Route::post('guide/hide', [GuideController::class, 'hide'])->name('guide.hide');
    Route::post('guide/show', [GuideController::class, 'restore'])->name('guide.restore');

    Route::middleware('permission:institution.view')->group(function () {
        Route::get('institutions', [InstitutionController::class, 'index'])->name('institutions.index');
        Route::get('institutions/{institution}', [InstitutionController::class, 'show'])->name('institutions.show');

        /*
         * Deeper than the overview, and still above the transaction line.
         *
         * `return` is one month in full — every block the contract carries,
         * including the ones this institution cannot report. `year` is the
         * same figures accumulated into the five-column statement the
         * institution's own bursar already reads.
         */
        Route::get('institutions/{institution}/year', [InstitutionController::class, 'annual'])
            ->middleware('permission:finance.view')
            ->name('institutions.annual');
        Route::get('institutions/{institution}/return/{period}', [InstitutionController::class, 'monthly'])
            ->where('period', '[0-9]{4}-[0-9]{2}')
            ->name('institutions.monthly');
        // A month sent more than once: two of its versions, figure by figure.
        Route::get('institutions/{institution}/return/{period}/versions', \App\Http\Controllers\Body\MonthVersionsController::class)
            ->where('period', '[0-9]{4}-[0-9]{2}')
            ->middleware('permission:finance.view')
            ->name('institutions.versions');
        Route::get('institutions/{institution}/budget', [BodyBudgetSheetController::class, 'show'])
            ->middleware('permission:finance.view')
            ->name('institutions.budget');
        Route::get('institutions/{institution}/daybook', [BodyDaybookController::class, 'show'])
            ->middleware(['permission:daybook.view', 'permission:finance.view'])
            ->name('institutions.daybook');
        // The same rows as the pages, as files for Excel, with the same permissions.
        Route::get('institutions/{institution}/daybook.xlsx', [\App\Http\Controllers\Body\ExportController::class, 'daybook'])
            ->middleware(['permission:daybook.view', 'permission:finance.view'])->name('institutions.daybook.xlsx');
        Route::get('institutions/{institution}/staff.xlsx', [\App\Http\Controllers\Body\ExportController::class, 'staff'])
            ->middleware('permission:staff.view')->name('institutions.staff.xlsx');
        Route::get('institutions/{institution}/budget.xlsx', [\App\Http\Controllers\Body\ExportController::class, 'budget'])
            ->middleware('permission:finance.view')
            ->name('institutions.budget.xlsx');
        Route::post('institutions/{institution}/notes', [\App\Http\Controllers\Body\InstitutionNoteController::class, 'store'])
            ->middleware('permission:institution.note')->name('institutions.notes.store');
        // Whom to call, and nothing else of its set-up.
        Route::put('institutions/{institution}/contact', [\App\Http\Controllers\Body\InstitutionContactController::class, 'update'])
            ->middleware('permission:institution.contact|institution.update')->name('institutions.contact');
        // Names people (number, name, department, post), so it has its own permission.
        Route::get('institutions/{institution}/staff', [\App\Http\Controllers\Body\StaffController::class, 'show'])
            ->middleware('permission:staff.view')
            ->name('institutions.staff');

        // The people of all the schools: counted, listed, and the visits and calls made to them.
        Route::get('pupils-and-staff', [\App\Http\Controllers\Body\PeopleController::class, 'index'])
            ->middleware('permission:report.view')->name('people.index');
        Route::get('pupils-and-staff.xlsx', [\App\Http\Controllers\Body\PeopleController::class, 'export'])
            ->middleware(['permission:report.view', 'permission:report.export'])->name('people.export');
        Route::get('all-staff', [\App\Http\Controllers\Body\PeopleController::class, 'staff'])
            ->middleware('permission:staff.view')->name('people.staff');
        Route::get('all-staff.xlsx', [\App\Http\Controllers\Body\PeopleController::class, 'staffExport'])
            ->middleware('permission:staff.view')->name('people.staff.export');
        Route::get('visits', [\App\Http\Controllers\Body\VisitController::class, 'index'])->name('visits.index');
        Route::post('visits', [\App\Http\Controllers\Body\VisitController::class, 'store'])
            ->middleware('permission:institution.note')->name('visits.store');
    });

    // Who did what: the record the console has always kept, readable by administrators and auditors.
    Route::get('activity', [\App\Http\Controllers\Body\ActivityController::class, 'index'])
        ->middleware('permission:audit.view')->name('activity');

    Route::get('capabilities', CapabilityMatrixController::class)
        ->middleware('permission:capability.view')->name('capabilities');

    Route::middleware('permission:finding.view')->group(function () {
        Route::get('findings', [FindingController::class, 'index'])->name('findings.index');
        Route::get('findings/{finding}', [FindingController::class, 'show'])->name('findings.show');
    });

    // Answering a finding is a separate permission from seeing one: an auditor
    // who can close the findings they are auditing is not an auditor.
    Route::post('findings/{finding}/resolve', [FindingController::class, 'resolve'])
        ->middleware('permission:finding.resolve')->name('findings.resolve');
    Route::post('findings/{finding}/ask', [FindingController::class, 'ask'])
        ->middleware('permission:finding.resolve')->name('findings.ask');

    /*
     * The rules a body sets, and how its schools measure up. The body console's
     * reason to exist for an Education Secretary.
     */
    Route::get('daybook/compare', [BodyDaybookController::class, 'compare'])
        ->middleware(['permission:daybook.compare', 'permission:finance.view'])
        ->name('daybook.compare');
    Route::get('daybook/compare.xlsx', [BodyDaybookController::class, 'compareXlsx'])
        ->middleware(['permission:daybook.compare', 'permission:finance.view'])
        ->name('daybook.compare.xlsx');

    Route::prefix('compliance')->name('compliance.')->group(function () {
        Route::get('/', [ComplianceController::class, 'index'])->middleware('permission:compliance.view')->name('index');

        Route::get('rules', [RegulationController::class, 'index'])->middleware('permission:compliance.view')->name('regulations.index');
        Route::get('rules/create', [RegulationController::class, 'create'])->middleware('permission:compliance.manage')->name('regulations.create');
        Route::post('rules', [RegulationController::class, 'store'])->middleware('permission:compliance.manage')->name('regulations.store');
        Route::get('rules/{regulation}/edit', [RegulationController::class, 'edit'])->middleware('permission:compliance.manage')->name('regulations.edit');
        Route::put('rules/{regulation}', [RegulationController::class, 'update'])->middleware('permission:compliance.manage')->name('regulations.update');
        Route::get('rules/{regulation}/next-year', [RegulationController::class, 'next'])->middleware('permission:compliance.manage')->name('regulations.next');
        Route::post('rules/{regulation}/next-year', [RegulationController::class, 'copy'])->middleware('permission:compliance.manage')->name('regulations.copy');
        Route::post('rules/{regulation}/toggle', [RegulationController::class, 'toggle'])->middleware('permission:compliance.manage')->name('regulations.toggle');

        Route::get('{regulation}/{institution}', [ComplianceController::class, 'show'])->whereNumber('regulation')->middleware('permission:compliance.view')->name('show');
        Route::post('{regulation}/{institution}/mappings', [ComplianceController::class, 'saveMappings'])->whereNumber('regulation')->middleware('permission:compliance.manage')->name('mappings');
        Route::post('{regulation}/{institution}/waiver', [ComplianceController::class, 'waive'])->whereNumber('regulation')->middleware('permission:compliance.waive')->name('waiver');
        Route::post('{regulation}/{institution}/waiver/{waiver}/revoke', [ComplianceController::class, 'revokeWaiver'])->whereNumber('regulation')->middleware('permission:compliance.waive')->name('waiver.revoke');
        Route::post('{regulation}/{institution}/attest', [ComplianceController::class, 'attest'])->whereNumber('regulation')->middleware('permission:compliance.follow_up')->name('attest');
        Route::post('{regulation}/{institution}/follow-up', [ComplianceController::class, 'openCase'])->whereNumber('regulation')->middleware('permission:compliance.follow_up')->name('cases.open');
        Route::post('{regulation}/{institution}/follow-up/{case}/change', [ComplianceController::class, 'changeCase'])->whereNumber('regulation')->middleware('permission:compliance.follow_up')->name('cases.change');
        // The person a follow-up was given to may close it too: the controller checks which.
        Route::post('{regulation}/{institution}/follow-up/{case}/close', [ComplianceController::class, 'closeCase'])->whereNumber('regulation')->middleware('permission:compliance.view')->name('cases.close');
    });

    /*
     * The body runs its own schools and staff. Same screens as the operator's,
     * limited to this body and those nested inside it. Permission checked per
     * action, so a role can be given exactly what it needs.
     */
    Route::prefix('manage')->name('manage.')->group(function () {
        Route::get('institutions/create', [AdminInstitutionController::class, 'create'])
            ->middleware('permission:institution.create')->name('institutions.create');
        Route::post('institutions', [AdminInstitutionController::class, 'store'])
            ->middleware('permission:institution.create')->name('institutions.store');
        Route::get('institutions/{institution}', [AdminInstitutionController::class, 'show'])
            ->middleware('permission:institution.update|capability.declare|credential.view')->name('institutions.show');
        Route::get('institutions/{institution}/edit', [AdminInstitutionController::class, 'edit'])
            ->middleware('permission:institution.update')->name('institutions.edit');
        Route::put('institutions/{institution}', [AdminInstitutionController::class, 'update'])
            ->middleware('permission:institution.update')->name('institutions.update');
        Route::put('institutions/{institution}/capabilities', [AdminInstitutionController::class, 'capabilities'])
            ->middleware('permission:capability.declare')->name('institutions.capabilities');
        Route::post('institutions/{institution}/onboarding', [AdminInstitutionController::class, 'onboarding'])
            ->middleware('permission:institution.update')->name('institutions.onboarding');

        Route::post('institutions/{institution}/credentials', [CredentialController::class, 'store'])
            ->middleware('permission:credential.issue')->name('credentials.store');
        Route::post('institutions/{institution}/credentials/{credential}/rotate', [CredentialController::class, 'rotate'])
            ->middleware('permission:credential.rotate')->name('credentials.rotate');
        Route::post('institutions/{institution}/credentials/{credential}/revoke', [CredentialController::class, 'revoke'])
            ->middleware('permission:credential.revoke')->name('credentials.revoke');

        Route::get('people', [UserController::class, 'index'])->middleware('permission:user.view')->name('users.index');
        Route::get('people/create', [UserController::class, 'create'])->middleware('permission:user.invite')->name('users.create');
        Route::post('people', [UserController::class, 'store'])->middleware('permission:user.invite')->name('users.store');
        Route::get('people/{user}/edit', [UserController::class, 'edit'])->middleware('permission:user.update')->name('users.edit');
        Route::put('people/{user}', [UserController::class, 'update'])->middleware('permission:user.update')->name('users.update');
        Route::post('people/{user}/reinvite', [UserController::class, 'reinvite'])->middleware('permission:user.invite')->name('users.reinvite');
        Route::get('people/{user}/password', [UserController::class, 'password'])->middleware('permission:user.update')->name('users.password');
        Route::post('people/{user}/password', [UserController::class, 'setPassword'])->middleware('permission:user.update')->name('users.password.update');
        Route::post('people/{user}/toggle', [UserController::class, 'toggle'])->middleware('permission:user.deactivate')->name('users.toggle');

        Route::get('roles', [RoleController::class, 'index'])->middleware('permission:role.view')->name('roles.index');
        Route::get('roles/create', [RoleController::class, 'create'])->middleware('permission:role.manage')->name('roles.create');
        Route::post('roles', [RoleController::class, 'store'])->middleware('permission:role.manage')->name('roles.store');
        Route::get('roles/{role}/edit', [RoleController::class, 'edit'])->middleware('permission:role.manage')->name('roles.edit');
        Route::put('roles/{role}', [RoleController::class, 'update'])->middleware('permission:role.manage')->name('roles.update');
        Route::delete('roles/{role}', [RoleController::class, 'destroy'])->middleware('permission:role.manage')->name('roles.destroy');
    });

    Route::middleware(['permission:consolidation.view', 'permission:finance.view'])->group(function () {
        Route::get('consolidation', [ConsolidationController::class, 'show'])->name('consolidation');
        // Every school's budget on its totals, side by side. Its lines stay on its own budget page.
        Route::get('budgets', [\App\Http\Controllers\Body\BudgetCompareController::class, 'index'])->name('budgets.compare');
        Route::get('consolidation/export', [ConsolidationController::class, 'export'])
            ->middleware('permission:consolidation.export')->name('consolidation.export');
        Route::get('consolidation.xlsx', [ConsolidationController::class, 'excel'])
            ->middleware('permission:consolidation.export')->name('consolidation.xlsx');
        Route::get('budgets.xlsx', [\App\Http\Controllers\Body\BudgetCompareController::class, 'export'])
            ->middleware('permission:consolidation.export')->name('budgets.compare.xlsx');
        // One row for each school: owed to it, owed by it, staff pay, taxes still to pay over.
        Route::get('owed', [\App\Http\Controllers\Body\OwedController::class, 'index'])->name('owed');
        Route::get('owed.xlsx', [\App\Http\Controllers\Body\OwedController::class, 'export'])
            ->middleware('permission:consolidation.export')->name('owed.xlsx');
    });

    // Statistics: indicators the body defines and its institutions report (contract 1.6).
    Route::prefix('statistics')->name('indicators.')->group(function () {
        $c = \App\Http\Controllers\Body\IndicatorController::class;
        Route::middleware('permission:indicator.view')->group(function () use ($c) {
            Route::get('/', [$c, 'index'])->name('index');
            Route::get('{dataset}', [$c, 'show'])->whereNumber('dataset')->name('show');
            Route::get('{dataset}/results', [$c, 'results'])->name('results');
            Route::get('{dataset}/statistics.xlsx', [$c, 'export'])->name('export');
            Route::get('{dataset}/report', [$c, 'report'])->name('report');
            Route::get('{dataset}/analyse', [$c, 'analyse'])->name('analyse');
            Route::get('{dataset}/analyse.xlsx', [$c, 'analyseCsv'])->name('analyse.xlsx');
            Route::get('{dataset}/dhis2.{format}', [$c, 'dhis2'])->whereIn('format', ['json', 'csv'])->name('dhis2');
        });
        Route::middleware('permission:indicator.manage')->group(function () use ($c) {
            Route::get('new', [$c, 'create'])->name('create');
            Route::post('/', [$c, 'store'])->name('store');
            Route::post('starter', [$c, 'starter'])->name('starter');
            Route::get('starter/{set}/update', [$c, 'starterUpdate'])->whereIn('set', ['chs', 'rma2-2026'])->name('starter.update');
            Route::post('starter/{set}/update', [$c, 'applyStarterUpdate'])->whereIn('set', ['chs', 'rma2-2026'])->name('starter.apply');
            Route::get('{dataset}/edit', [$c, 'edit'])->name('edit');
            Route::put('{dataset}', [$c, 'update'])->name('update');
            Route::post('{dataset}/assign', [$c, 'assign'])->name('assign');
            Route::get('{dataset}/indicators/new', [$c, 'createIndicator'])->name('indicators.create');
            Route::post('{dataset}/indicators', [$c, 'storeIndicator'])->name('indicators.store');
            Route::get('{dataset}/indicators/{indicator}/edit', [$c, 'editIndicator'])->name('indicators.edit');
            Route::put('{dataset}/indicators/{indicator}', [$c, 'updateIndicator'])->name('indicators.update');
            Route::post('{dataset}/rules', [$c, 'storeRule'])->name('rules.store');
            Route::post('{dataset}/computed', [$c, 'storeComputed'])->name('computed.store');
            Route::post('{dataset}/computed/usual', [$c, 'usualComputed'])->name('computed.usual');
            Route::delete('{dataset}/computed/{computed}', [$c, 'deleteComputed'])->name('computed.destroy');
            Route::delete('{dataset}/rules/{rule}', [$c, 'deleteRule'])->name('rules.destroy');
        });
        Route::middleware('permission:indicator.enter')->group(function () use ($c) {
            Route::get('{dataset}/enter/{institution}', [$c, 'entry'])->name('entry');
            Route::post('{dataset}/enter/{institution}', [$c, 'saveEntry'])->name('entry.save');
        });
    });
});

// ═══════════════════════════════════════════════════════════════════
// Superadmin
// ═══════════════════════════════════════════════════════════════════

Route::middleware(['auth', 'role:super_admin'])->prefix('admin')->name('admin.')->group(function () {

    Route::get('/', AdminDashboard::class)->name('dashboard');

    // Bodies nest, so `parent` is accepted as a query parameter on create.
    Route::resource('bodies', BodyController::class)->parameters(['bodies' => 'body']);

    // Look at the platform as this body's own people see it. Read-only; see
    // HandleImpersonation for why that is enforced rather than trusted.
    Route::post('bodies/{body}/impersonate', [ImpersonationController::class, 'store'])
        ->name('bodies.impersonate');

    Route::resource('institutions', AdminInstitutionController::class)->except(['destroy']);

    /*
     * Capabilities and the onboarding checklist hang off an institution rather
     * than being resources of their own: neither means anything apart from the
     * institution it describes.
     */
    Route::put('institutions/{institution}/capabilities', [AdminInstitutionController::class, 'capabilities'])
        ->name('institutions.capabilities');
    Route::post('institutions/{institution}/onboarding', [AdminInstitutionController::class, 'onboarding'])
        ->name('institutions.onboarding');

    // Credential lifecycle. Rotation and revocation are one click by design —
    // a departing bursar with a live key is a real risk (brief §9).
    Route::post('institutions/{institution}/credentials', [CredentialController::class, 'store'])
        ->name('credentials.store');
    Route::post('institutions/{institution}/credentials/{credential}/rotate', [CredentialController::class, 'rotate'])
        ->name('credentials.rotate');
    Route::post('institutions/{institution}/credentials/{credential}/revoke', [CredentialController::class, 'revoke'])
        ->name('credentials.revoke');

    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::get('users/create', [UserController::class, 'create'])->name('users.create');
    Route::post('users', [UserController::class, 'store'])->name('users.store');
    Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
    Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::post('users/{user}/reinvite', [UserController::class, 'reinvite'])->name('users.reinvite');
    Route::get('users/{user}/password', [UserController::class, 'password'])->name('users.password');
    Route::post('users/{user}/password', [UserController::class, 'setPassword'])->name('users.password.update');
    Route::post('users/{user}/toggle', [UserController::class, 'toggle'])->name('users.toggle');

    // The backups of the schools that run EduTrust, as their check-ins say.
    Route::get('backups', [\App\Http\Controllers\Admin\BackupController::class, 'index'])->name('backups.index');

    // Licences of the schools that run EduTrust: prices, lists of codes, and the code to send.
    Route::controller(\App\Http\Controllers\Admin\LicenceController::class)->prefix('licences')->name('licences.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::put('rates', 'rates')->name('rates');
        Route::post('items', 'item')->name('items.store');
        Route::put('items/{item}', 'item')->name('items.update');
        Route::post('key', 'key')->name('key');
        Route::get('key', 'publicKey')->name('key.public');
        Route::post('schools', 'add')->name('schools.store');
        Route::get('{school}', 'show')->name('show');
        Route::put('{school}/list', 'book')->name('book');
        Route::get('{school}/list', 'file')->name('file');
        Route::post('{school}/codes', 'sell')->name('sell');
        Route::put('{school}/codes/{sale}', 'payment')->name('payment');
        Route::post('{school}/clock', 'clock')->name('clock');
        Route::put('{school}', 'details')->name('schools.update');
        Route::put('{school}/enrolled', 'join')->name('schools.join');
        Route::delete('{school}', 'remove')->name('schools.remove');
    });

    // The AI assistant for every body: on or off, the services and their keys, the limits, the usage.
    Route::get('ai', [\App\Http\Controllers\Admin\AiAssistantController::class, 'settings'])->name('ai.settings');
    Route::post('ai', [\App\Http\Controllers\Admin\AiAssistantController::class, 'save'])->name('ai.save');
    Route::post('ai/test', [\App\Http\Controllers\Admin\AiAssistantController::class, 'test'])->middleware('throttle:10,1')->name('ai.test');
});
