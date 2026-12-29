<?php

namespace App\Models;

use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * A person who uses the console.
 *
 * Two kinds:
 *   - the EdutrustPay operator (`role` = super_admin), who has no body;
 *   - a body's own people — body admin, bursary head, auditor, institution
 *     liaison — who belong to one body and see it and everything beneath it.
 *
 * Note that User is NOT body-scoped by a global scope. Applying BodyScope here
 * would mean the authentication lookup itself runs through the scope before
 * anyone is authenticated, which is both circular and exactly the sort of thing
 * BodyScope's re-entrancy guard exists to survive. User visibility is filtered
 * explicitly with scopeAccessible().
 */
class User extends Authenticatable
{
    use Auditable;
    use HasFactory;
    use Notifiable;

    protected $fillable = [
        'body_id', 'institution_id', 'name', 'email', 'password', 'role',
        'is_active', 'invite_token', 'invite_sent_at', 'invite_accepted_at', 'last_login_at',
    ];

    protected $hidden = ['password', 'remember_token', 'invite_token'];

    /**
     * What a person held to one institution cannot do, whatever their roles say:
     * these change something for every institution of the body, or reach the
     * people who oversee them. Without this, an administrator held to one school
     * could make a second account that is not held to it.
     */
    public const FOR_THE_WHOLE_BODY = [
        'body.create', 'body.update', 'body.delete',
        'institution.create', 'institution.delete',
        'user.view', 'user.invite', 'user.update', 'user.deactivate',
        'role.view', 'role.manage',
        'compliance.manage', 'indicator.manage', 'goods.order',
        'settings.view', 'settings.update',
    ];

    /**
     * Memoized permission names for this request.
     *
     * @var array<int, string>|null
     */
    private ?array $permissionNames = null;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'invite_sent_at' => 'datetime',
            'invite_accepted_at' => 'datetime',
            'last_login_at' => 'datetime',
            'must_change_password' => 'boolean',
            'guide_hidden_at' => 'datetime',
        ];
    }

    // ---------------------------------------------------------------
    // Relationships
    // ---------------------------------------------------------------

    public function body()
    {
        return $this->belongsTo(Body::class);
    }

    /**
     * The one institution this person is held to, whatever their roles: they
     * see its pages and figures only. Null for everybody who sees the whole of
     * their body. Read without the body scope, because it is shown to people
     * who may be looking at another part or panel at the time, and a limit that
     * could not be read there would look like no limit.
     */
    public function institution()
    {
        return $this->belongsTo(Institution::class)->withoutGlobalScope(Scopes\BodyScope::class);
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class, 'role_user')->withTimestamps();
    }

    // ---------------------------------------------------------------
    // Authorisation
    // ---------------------------------------------------------------

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function hasPermission(string $permission): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        return in_array($permission, $this->permissionNames(), true);
    }

    /** Is this person held to one institution, seeing nothing of the others? */
    public function seesOneInstitution(): bool
    {
        return ! $this->isSuperAdmin() && $this->institution_id !== null;
    }

    /**
     * Every permission name this user holds, through their roles, less what a
     * person held to one institution cannot do (FOR_THE_WHOLE_BODY).
     *
     * Memoized per request: this is consulted by the Gate bridge on every @can
     * in every Blade template, and the sidebar alone asks a dozen times.
     *
     * @return array<int, string>
     */
    public function permissionNames(): array
    {
        return $this->permissionNames ??= $this->roles()
            ->with('permissions:id,name')
            ->get()
            ->pluck('permissions')
            ->flatten()
            ->pluck('name')
            ->unique()
            ->when($this->seesOneInstitution(), fn ($names) => $names->diff(self::FOR_THE_WHOLE_BODY))
            // Held to a branch, nobody runs the warehouse, whatever their role says: its product list and its suppliers are the owner's.
            ->when($this->seesOneInstitution() && ! $this->institution?->isWarehouse(), fn ($names) => $names->reject(fn (string $n) => str_starts_with($n, 'warehouse.')))
            ->values()
            ->all();
    }

    /**
     * Drop the memo — after a role change, so the user does not keep stale
     * permissions for the rest of the request.
     */
    public function forgetPermissions(): void
    {
        $this->permissionNames = null;
    }

    public function hasRole(string $name): bool
    {
        return $this->roles->contains('name', $name);
    }

    // ---------------------------------------------------------------
    // Scopes
    // ---------------------------------------------------------------

    /**
     * Users the current viewer may see. A person held to one institution sees
     * themselves and whoever else is held to it.
     */
    public function scopeAccessible(Builder $query): Builder
    {
        if (\App\Support\BodyContext::isSuperAdmin()) {
            return $query;
        }

        $ids = \App\Support\BodyContext::scopeIds();

        $only = auth()->user()?->institution_id;

        return $query->whereIn('body_id', $ids ?: [0])
            ->when($only, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('institution_id', $only)->orWhere('id', auth()->id())));
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
