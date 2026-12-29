<?php

use App\Models\AuditLog;
use App\Models\Body;
use App\Models\Permission;
use App\Models\Role;
use App\Support\Sector;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Migrations\Migration;

/**
 * The rights of the warehouse, and of the owner's orders of goods.
 *
 * The platform's own roles get them from the seeder. A business body's own role
 * gets them only when it already runs that body (it adds places, makes roles
 * and sees the money): without this the owner who works with a role of his own
 * could make a warehouse and neither open it nor give anybody the right to.
 * Every other role of a body stays as its people made it.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new RolesAndPermissionsSeeder)->run();

        $new = Permission::query()->where('name', 'like', 'warehouse.%')->orWhere('name', 'goods.order')->pluck('id', 'name');

        foreach (Role::query()->whereNotNull('body_id')->with('permissions:id,name')->get() as $role) {
            $body = Body::withoutGlobalScopes()->find($role->body_id);
            $held = $role->permissions->pluck('name');
            if (! $body || Sector::ofBody($body) !== Sector::BUSINESS || $held->intersect(['institution.create', 'role.manage', 'finance.view'])->count() < 3) {
                continue;
            }

            $role->permissions()->syncWithoutDetaching($new->values()->all());
            AuditLog::log('role.given_warehouse', Role::class, $role->id, null, ['role' => $role->display_name, 'permissions' => $new->keys()->all()], $body->id);
        }
    }

    public function down(): void
    {
        Permission::query()->where('name', 'like', 'warehouse.%')->get()->each(function (Permission $p) {
            $p->roles()->detach();
            $p->delete();
        });
    }
};
