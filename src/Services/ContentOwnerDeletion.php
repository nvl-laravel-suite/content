<?php

declare(strict_types=1);

namespace Nvl\Content\Services;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use InvalidArgumentException;
use Nvl\Content\Exceptions\ContentOwnerDeletionCancelled;
use Nvl\Content\Models\ContentPlacement;
use Nvl\Support\Enums\SystemActor;
use Throwable;

/**
 * Coordinates owner hard deletion with atomic placement and Media-association cleanup.
 *
 * @api
 */
final readonly class ContentOwnerDeletion
{
    /** Retain the canonical services and immutable inputs for this workflow. */
    public function __construct(private ContentOwnerRegistry $owners, private ContentIdentityGuard $identities, private ContentPlacementOwnerLock $locks, private ContentMediaSynchronizer $media) {}

    /**
     * Delete an owner and its Content usages under every declared composition lock.
     *
     * @param  Closure(): (bool|null)  $delete
     */
    public function execute(Model $owner, Closure $delete): ?bool
    {
        $ownerKey = $owner->getKey();
        if (! is_int($ownerKey) && ! is_string($ownerKey)) {
            throw new InvalidArgumentException('Content owners require a scalar identity.');
        }
        try {
            $ownerType = $this->owners->type($owner);
        } catch (InvalidArgumentException $exception) {
            if (! ContentPlacement::query()->where('owner_type', $owner->getMorphClass())->where('owner_id', (string) $ownerKey)->exists()) {
                return $delete();
            }
            throw $exception;
        }
        $ownerId = $this->owners->id($owner);
        $this->identities->owner($ownerType, $ownerId);
        $groups = $this->owners->groups($owner);
        foreach (ContentPlacement::query()->where('owner_type', $owner->getMorphClass())->where('owner_id', (string) $ownerKey)->distinct()->pluck('group') as $group) {
            if (! is_string($group)) {
                throw new InvalidArgumentException('Persisted Content placement groups must be strings.');
            }
            $this->identities->group($group);
            $groups[] = $group;
        }
        $groups = array_values(array_unique($groups));
        sort($groups);

        return $this->withLocks($ownerType, $ownerId, $groups, function () use ($owner, $ownerKey, $delete): ?bool {
            $connection = $owner->getConnection();
            $contentConnection = (new ContentPlacement)->getConnection();
            if ($connection->getName() !== $contentConnection->getName()) {
                if (ContentPlacement::query()->where('owner_type', $owner->getMorphClass())->where('owner_id', (string) $ownerKey)->exists()) {
                    throw new InvalidArgumentException('Content owners with placements must be deleted on the same named database connection as Content.');
                }

                return $delete();
            }
            $existed = $owner->exists;
            try {
                return $connection->transaction(function () use ($owner, $ownerKey, $delete): ?bool {
                    $owner->newQuery()->withoutGlobalScope(SoftDeletingScope::class)->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
                    $placements = ContentPlacement::query()->where('owner_type', $owner->getMorphClass())->where('owner_id', (string) $ownerKey)->orderBy('id')->lockForUpdate()->get();
                    $deleted = $delete();
                    if ($deleted !== true) {
                        return $deleted;
                    }
                    foreach ($placements as $placement) {
                        $this->media->detachAll($placement, SystemActor::Background);
                        if ($placement->delete() !== true) {
                            throw new InvalidArgumentException('Content placement deletion was canceled.');
                        }
                    }

                    return true;
                });
            } catch (Throwable $exception) {
                $owner->exists = $existed;
                if ($exception instanceof ContentOwnerDeletionCancelled) {
                    return $exception->result;
                }
                throw $exception;
            }
        });
    }

    /**
     * Acquire owner group locks in deterministic order before deleting any rows.
     *
     * @param  list<string>  $groups
     * @param  Closure(): (bool|null)  $callback
     */
    private function withLocks(string $ownerType, string $ownerId, array $groups, Closure $callback): ?bool
    {
        $group = array_shift($groups);

        return $group === null ? $callback() : $this->locks->run($ownerType, $ownerId, $group, fn (): ?bool => $this->withLocks($ownerType, $ownerId, $groups, $callback));
    }
}
