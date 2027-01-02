<?php

namespace App\Support;

use App\Models\Institution;
use App\Services\Warehouse\Owner;

/**
 * The console's menu, once: the title bar's menus, the phone's menu and the
 * "Go to…" search (Ctrl K) all read it, so a page a person may not open is
 * offered nowhere. Each item says what it is, where it goes, whether it is
 * the page on screen, and its icon.
 */
final class ConsoleMenu
{
    /**
     * @return list<array{label: string, icon: string, items: list<array{label: string, url: string, active: bool, icon: string, badge: int|null}>}>
     */
    public static function groups(?int $openFindings = null): array
    {
        $user = auth()->user();

        if (! $user) {
            return [];
        }

        $item = fn (string $label, string $route, string|array $pattern, string $icon, ?int $badge = null) => [
            'label' => $label, 'url' => route($route), 'active' => request()->routeIs($pattern), 'icon' => $icon, 'badge' => $badge ?: null,
        ];

        if (BodyContext::isSuperAdmin()) {
            return [[
                'label' => __('Operator'), 'icon' => 'shield-check', 'items' => [
                    $item(__('Platform overview'), 'admin.dashboard', 'admin.dashboard', 'layout-dashboard'),
                    $item(__('Bodies'), 'admin.bodies.index', 'admin.bodies.*', 'building-community'),
                    $item(__('Enrolment'), 'admin.institutions.index', 'admin.institutions.*', 'plug-connected'),
                    $item(__('People'), 'admin.users.index', 'admin.users.*', 'users'),
                    $item(__('Licences'), 'admin.licences.index', 'admin.licences.*', 'key'),
                    $item(__('Backups'), 'admin.backups.index', 'admin.backups.*', 'history'),
                    $item(__('AI assistant'), 'admin.ai.settings', 'admin.ai.*', 'sparkles'),
                ],
            ]];
        }

        // A business body: one owner's branches, and nothing of schools or health.
        if (Sector::isBusiness()) {
            return self::business($item, $user);
        }

        $health = Sector::panel() === Sector::HEALTH;
        $words = institution_words();
        $groups = [];

        $oversight = [$item(__('Overview'), 'body.dashboard', 'body.dashboard', 'layout-dashboard')];
        if ($health && $user->can('institution.view')) {
            $oversight[] = $item(__('Dashboard'), 'body.health.dashboard', 'body.health.dashboard', 'chart-pie');
        }
        if ($user->can('finding.view')) {
            $oversight[] = $item(__('To look into'), 'body.findings.index', 'body.findings.*', 'zoom-question', $openFindings);
        }
        if ($user->can('compliance.view')) {
            $oversight[] = $item(__('Compliance'), 'body.compliance.index', 'body.compliance.*', 'scale');
        }
        $groups[] = ['label' => __('Oversight'), 'icon' => 'layout-dashboard', 'items' => $oversight];

        $units = [];
        if ($user->can('institution.view')) {
            $units[] = $item(__('All :many', ['many' => $words['many']]), 'body.institutions.index', 'body.institutions.*', $health ? 'building-hospital' : 'school')
                + ['active' => request()->routeIs('body.institutions.*') || request()->routeIs('body.manage.institutions.*')];
        }
        if (! $health && $user->can('institution.view') && $user->can('report.view')) {
            $units[] = $item(__('Pupils and staff'), 'body.people.index', 'body.people.index', 'users');
        }
        if ($user->can('institution.view') && $user->can('staff.view')) {
            $units[] = $item(__('All staff'), 'body.people.staff', 'body.people.staff', 'user-search');
        }
        if ($user->can('institution.view')) {
            $units[] = $item(__('Visits and calls'), 'body.visits.index', 'body.visits.index', 'phone');
        }
        if ($user->can('indicator.view')) {
            $units[] = $item($health ? __('Statistics (RMA, CHS)') : __('Statistics'), 'body.indicators.index', 'body.indicators.*', 'chart-bar');
        }
        if ($health && $user->can('institution.view')) {
            $units[] = $item(__('Day by day'), 'body.health.days', 'body.health.days', 'calendar-event');
            $units[] = $item(__('Disease alerts'), 'body.health.diseases', 'body.health.diseases', 'bug');
            $units[] = $item(__('Pharmacy and stock'), 'body.health.pharmacy', 'body.health.pharmacy', 'pill');
        }
        if ($user->can('capability.view')) {
            $units[] = $item(__('What :many send', ['many' => $words['many']]), 'body.capabilities', 'body.capabilities', 'plug-connected');
        }
        if ($units) {
            $groups[] = ['label' => $health ? __('Health facilities') : __('Schools'), 'icon' => $health ? 'building-hospital' : 'school', 'items' => $units];
        }

        // The money is given, not assumed: "See the money" (finance.view).
        if ($user->can('finance.view')) {
            $money = [];
            if ($user->can('consolidation.view')) {
                $money[] = $item(__('All :many together', ['many' => $words['many']]), 'body.consolidation', 'body.consolidation', 'coins');
            }
            if ($user->can('daybook.compare')) {
                $money[] = $item(__('Compare :many', ['many' => $words['many']]), 'body.daybook.compare', 'body.daybook.*', 'receipt');
            }
            if ($user->can('consolidation.view')) {
                $money[] = $item(__('Budgets compared'), 'body.budgets.compare', 'body.budgets.*', 'file-analytics');
                // A school's debts and taxes. A health facility's are on its own pages.
                if (! $health) {
                    $money[] = $item(__('What is owed'), 'body.owed', 'body.owed', 'cash');
                }
            }
            if ($money) {
                $groups[] = ['label' => __('Finances'), 'icon' => 'building-bank', 'items' => $money];
            }
        }

        $manage = [];
        if ($user->can('user.view')) {
            $manage[] = $item(__('People'), 'body.manage.users.index', 'body.manage.users.*', 'users');
        }
        if ($user->can('role.view')) {
            $manage[] = $item(__('Roles'), 'body.manage.roles.index', 'body.manage.roles.*', 'shield-check');
        }
        if ($user->can('audit.view')) {
            $manage[] = $item(__('Activity'), 'body.activity', 'body.activity', 'history');
        }
        if ($manage) {
            $groups[] = ['label' => __('Manage'), 'icon' => 'users', 'items' => $manage];
        }

        $groups[] = ['label' => __('Help'), 'icon' => 'help-circle', 'items' => [
            $item(__('How this console works'), 'body.guide', 'body.guide', 'help-circle'),
        ]];

        return $groups;
    }

    /**
     * The menu of a business body: today, sales, stock, goods between branches, what to look into.
     *
     * @return list<array{label: string, icon: string, items: list<array<string, mixed>>}>
     */
    private static function business(\Closure $item, $user): array
    {
        $groups = [];
        $shops = [$item(__('Overview'), 'body.dashboard', 'body.dashboard', 'layout-dashboard')];
        if ($user->can('institution.view')) {
            if ($user->can('finance.view')) {
                $shops[] = $item(__('Sales and profit'), 'body.business.sales', 'body.business.sales', 'chart-pie');
            }
            $shops[] = $item(__('Stock across the branches'), 'body.business.stock', 'body.business.stock', 'package');
            $shops[] = $item(__('Goods between branches'), 'body.business.moves', ['body.business.moves', 'body.business.order'], 'truck');
            $shops[] = $item(__('To look into'), 'body.business.checks', 'body.business.checks', 'zoom-question');
        }
        // Without a right to the branches there is no overview of them, only the warehouse.
        if ($user->can('institution.view') || BodyContext::isImpersonating()) {
            $groups[] = ['label' => __('Branches'), 'icon' => 'building-store', 'items' => $shops];
        }
        if ($warehouse = self::warehouse($user)) {
            $groups[] = $warehouse;
        }

        $manage = [];
        if ($user->can('user.view')) {
            $manage[] = $item(__('People'), 'body.manage.users.index', 'body.manage.users.*', 'users');
        }
        if ($user->can('role.view')) {
            $manage[] = $item(__('Roles'), 'body.manage.roles.index', 'body.manage.roles.*', 'shield-check');
        }
        if ($user->can('audit.view')) {
            $manage[] = $item(__('Activity'), 'body.activity', 'body.activity', 'history');
        }
        if ($manage) {
            $groups[] = ['label' => __('Manage'), 'icon' => 'users', 'items' => $manage];
        }

        $groups[] = ['label' => __('Help'), 'icon' => 'help-circle', 'items' => [
            $item(__('How this console works'), 'body.guide', 'body.guide', 'help-circle'),
        ]];

        return $groups;
    }

    /**
     * The pages of the warehouse this request is in, else of the first the
     * person may open; and, for who may add one where there is none, the way to.
     *
     * @return array{label: string, icon: string, items: list<array<string, mixed>>}|null
     */
    private static function warehouse($user): ?array
    {
        $owner = Owner::current();
        if (! $owner || ! ($user->can('warehouse.view') || BodyContext::isImpersonating())) {
            return null;
        }

        $mine = $owner->warehousesFor($user);
        $here = request()->route('warehouse');
        $w = $here instanceof Institution ? $here : $mine->first();
        if (! $w) {
            return $user->can('institution.create') && ! $user->seesOneInstitution() ? ['label' => __('Warehouse'), 'icon' => 'building-warehouse', 'items' => [
                ['label' => __('Add a warehouse'), 'url' => route('body.warehouse.create'), 'active' => request()->routeIs('body.warehouse.create'), 'icon' => 'building-warehouse', 'badge' => null],
            ]] : null;
        }

        $item = fn (string $label, string $route, string|array $pattern, string $icon, ?int $badge = null) => [
            'label' => $label, 'url' => route($route, $w), 'active' => request()->routeIs($pattern), 'icon' => $icon, 'badge' => $badge ?: null,
        ];
        $p = 'body.warehouse.';
        $items = [
            $item($mine->count() > 1 ? $owner->shortName($w) : __('The warehouse'), $p.'home', $p.'home', 'building-warehouse'),
            $item(__('Products and stock'), $p.'products', [$p.'products', $p.'products.*', $p.'matching*'], 'package'),
            $item(__('Deliveries'), $p.'moves', [$p.'moves', $p.'moves.*', $p.'send*'], 'truck'),
        ];
        if ($user->can('warehouse.purchase') || $user->can('warehouse.costs')) {
            $items[] = $item(__('Purchases'), $p.'purchases', [$p.'purchases', $p.'purchases.*', $p.'opening*'], 'receipt');
        }
        if ($user->can('warehouse.costs')) {
            $items[] = $item(__('Suppliers'), $p.'suppliers', [$p.'suppliers', $p.'suppliers.*'], 'users');
        }
        $items[] = $item(__('Counts and losses'), $p.'counts', [$p.'counts', $p.'counts.*', $p.'losses*'], 'clipboard-list');
        $items[] = $item(__('History'), $p.'history', $p.'history*', 'history');

        return ['label' => __('Warehouse'), 'icon' => 'building-warehouse', 'items' => $items];
    }

    /**
     * Everything "Go to…" can open: every page in the menu, and each of the
     * body's institutions by name.
     *
     * @return list<array{label: string, hint: string, url: string}>
     */
    public static function destinations(): array
    {
        $out = [];

        foreach (self::groups() as $group) {
            foreach ($group['items'] as $item) {
                $out[] = ['label' => $item['label'], 'hint' => $group['label'], 'url' => $item['url']];
            }
        }

        $user = auth()->user();
        if ($user && ! BodyContext::isSuperAdmin() && $user->can('institution.view') && ! Sector::isBusiness()) {
            $kind = Sector::panel() === Sector::HEALTH ? __('Health facility') : __('School');
            foreach (Institution::query()->active()->orderBy('name')->get(array_unique(['id', 'name', (new Institution)->getRouteKeyName()])) as $institution) {
                $out[] = ['label' => $institution->name, 'hint' => $kind, 'url' => route('body.institutions.show', $institution)];
            }
        }

        $out[] = ['label' => __('Change password'), 'hint' => __('Account'), 'url' => route('account.password')];

        return $out;
    }
}
