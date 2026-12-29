<?php

namespace App\Support;

use App\Models\Body;
use App\Models\Institution;
use Illuminate\Support\Collection;

/**
 * One owner's shops: the business body a shop belongs to, and its sisters.
 *
 * The group is the highest body above the shop (or its own) that manages a
 * business: every shop below it is a sister. A shop under any other kind of
 * body has no group, and the shop questions (moves, sister stock) answer 403.
 */
final class ShopGroup
{
    public static function root(Institution $shop): ?Body
    {
        $body = Body::withoutGlobalScopes()->find($shop->body_id);
        if (! $body || Sector::ofBody($body) !== Sector::BUSINESS) {
            return null;
        }

        $ids = array_map('intval', array_filter(explode('/', (string) $body->path)));
        $chain = Body::withoutGlobalScopes()->whereIn('id', $ids ?: [$body->id])->get()->keyBy('id');

        // From the top down, the first body that is a business holds the whole group.
        foreach ($ids as $id) {
            $b = $chain[$id] ?? null;
            if ($b && Sector::ofBody($b) === Sector::BUSINESS) {
                return $b;
            }
        }

        return $body;
    }

    /** Is this the owner's whole business, and not a part of it? What passes between his places is kept there. */
    public static function isRoot(?Body $body): bool
    {
        if (! $body || Sector::ofBody($body) !== Sector::BUSINESS) {
            return false;
        }

        $above = array_diff(array_map('intval', array_filter(explode('/', (string) $body->path))), [$body->id]);

        return Body::withoutGlobalScopes()->whereIn('id', $above ?: [0])->get()
            ->every(fn (Body $b) => Sector::ofBody($b) !== Sector::BUSINESS);
    }

    /**
     * Every active shop of the group, the asking one included.
     *
     * @return Collection<int, Institution>
     */
    public static function shops(Body $root): Collection
    {
        $bodyIds = Body::withoutGlobalScopes()->where('path', 'like', $root->path.'%')->pluck('id');

        return Institution::withoutGlobalScopes()->whereIn('body_id', $bodyIds)->where('is_active', true)->orderBy('name')->get();
    }

    /** The name a shop goes by beside its sisters: "Douala" rather than "Maison Bois Royal Douala (demo)". */
    public static function shortName(Institution $shop, ?Body $root = null): string
    {
        $name = $shop->name;
        if ($root) {
            $owner = trim(preg_replace('/\s*\(demo\)\s*$/i', '', $root->name));
            if ($owner !== '' && stripos($name, $owner) === 0) {
                $name = trim(substr($name, strlen($owner)), " -–—·");
            }
        }
        $name = trim(preg_replace('/\s*\(demo\)\s*$/i', '', $name));

        return $name !== '' ? $name : $shop->name;
    }
}
