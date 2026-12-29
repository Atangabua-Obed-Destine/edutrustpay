<?php

namespace App\Support;

use App\Models\Body;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Which of the platform's standard roles and permissions a body has any use
 * for. All kinds of console share them: an Education Secretary means nothing
 * to the owner of two shops, nor statistics forms, nor a Health Coordinator
 * to a body of schools. What was made for another kind is not offered or
 * listed, unless somebody there holds it: then it must be seen, and can be
 * taken away.
 *
 * It decides which roles a page OFFERS and which may be given, never what a
 * person may do: that is the permission itself, checked where it is used. The
 * platform operator sees and may give all, and so does a body over both schools
 * and health.
 */
final class RoleFit
{
    /** A standard role made for some kinds of body only; one not named here is for all. */
    private const ROLES = [
        'education_secretary' => [Sector::SCHOOLS],
        'health_coordinator' => [Sector::HEALTH],
        // A diocese's finance lead, over its schools or its health service.
        'bursary_head' => [Sector::SCHOOLS, Sector::HEALTH],
        // Runs an owner's warehouse.
        'storekeeper' => [Sector::BUSINESS],
    ];

    /** Permissions of pages an owner of shops does not have: statistics, rules, daybooks, the staff list, the accounts added up. */
    private const NOT_FOR_SHOPS = ['Indicator', 'Compliance', 'Daybook', 'Staff', 'Consolidation'];

    /** Permissions of pages only an owner of shops has: goods sent from one of his places to another, and his warehouse. */
    private const FOR_SHOPS_ONLY = ['Goods', 'Warehouse'];

    /**
     * The kinds of body in view: this one, and those of the parts inside it
     * that say otherwise. Null when nothing is left out.
     *
     * @return list<string>|null
     */
    public static function sectors(): ?array
    {
        if (BodyContext::isSuperAdmin()) {
            return null;
        }

        // A form asks this for each permission on it: read once a request.
        $asked = request()->attributes;

        if (! $asked->has(self::class)) {
            $asked->set(self::class, Body::query()->whereIn('id', BodyContext::accessibleIds())->whereNotNull('sector')->distinct()->pluck('sector')
                ->push(Sector::ofCurrentBody())->unique()->values()->all());
        }

        $sectors = $asked->get(self::class);

        return in_array(Sector::BOTH, $sectors, true) ? null : $sectors;
    }

    /**
     * The roles to offer or list, of these.
     *
     * @param  Collection<int, Role>  $roles
     * @return Collection<int, Role>
     */
    public static function roles(Collection $roles): Collection
    {
        $sectors = self::sectors();

        if ($sectors === null && BodyContext::isSuperAdmin()) {
            return $roles->values();
        }
        // Over schools and health: every role of either, and none of an owner of shops.
        $sectors ??= [Sector::SCHOOLS, Sector::HEALTH];

        $fits = fn (Role $role) => $role->body_id !== null || ! isset(self::ROLES[$role->name]) || array_intersect(self::ROLES[$role->name], $sectors) !== [];
        $others = $roles->reject($fits)->pluck('id');
        // Asked only when there is something to leave out.
        $held = $others->isEmpty() ? collect() : User::query()->accessible()
            ->join('role_user', 'role_user.user_id', '=', 'users.id')->whereIn('role_user.role_id', $others)->distinct()->pluck('role_user.role_id');

        return $roles->filter(fn (Role $role) => $fits($role) || $held->contains($role->id))->values();
    }

    /** Is this permission about something this console has? */
    public static function offers(Permission $permission): bool
    {
        $sectors = self::sectors();

        return match (true) {
            in_array($permission->group_name, self::FOR_SHOPS_ONLY, true) => $sectors === null ? BodyContext::isSuperAdmin() : in_array(Sector::BUSINESS, $sectors, true),
            default => $sectors !== [Sector::BUSINESS] || ! in_array($permission->group_name, self::NOT_FOR_SHOPS, true),
        };
    }

    /** Is this permission about pages of an owner of shops, in a console that has none? */
    public static function opensNothing(string $permission): bool
    {
        $sectors = self::sectors();

        return $sectors !== null && ! in_array(Sector::BUSINESS, $sectors, true)
            && in_array(ucfirst(strtok($permission, '.')), self::FOR_SHOPS_ONLY, true);
    }

    /** What a permission allows, in the words of this kind of console. */
    public static function label(Permission $permission): string
    {
        $sectors = self::sectors() ?? [Sector::SCHOOLS, Sector::HEALTH];
        $one = $sectors === [Sector::BUSINESS] ? __('a branch') : ($sectors === [Sector::HEALTH] ? __('a health facility') : ($sectors === [Sector::SCHOOLS] ? __('a school') : __('a school or health facility')));

        return match ($permission->name) {
            'institution.note' => __('Write notes on :one', ['one' => $one]),
            'institution.contact' => __('Record whom to call at :one', ['one' => $one]),
            'finance.view' => match ($sectors) {
                [Sector::BUSINESS] => __('See the money: sales, profit, cash and debts'),
                [Sector::HEALTH] => __('See the money: cash, ledgers, budgets and insurers'),
                [Sector::SCHOOLS] => __('See the money: cash, ledgers, fees and budgets'),
                default => __($permission->display_name),
            },
            default => __((string) $permission->display_name),
        };
    }

    /** What a role is for, in the words of this kind of console. */
    public static function description(Role $role): ?string
    {
        return $role->name === 'institution_liaison' && self::sectors() === [Sector::BUSINESS]
            ? __('One branch only: its figures, what needs looking into there, and whether it is sending.')
            : $role->description;
    }
}
