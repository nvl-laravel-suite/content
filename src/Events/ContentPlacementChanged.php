<?php

declare(strict_types=1);

namespace Nvl\Content\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Nvl\Content\Enums\ContentPlacementEvent;
use Nvl\Support\Contracts\DomainEvent;
use Nvl\Support\Enums\SystemActor;

/**
 * Announces a committed placement creation, update, or removal.
 *
 * @api
 */
final class ContentPlacementChanged implements DomainEvent
{
    /** Retain the canonical services and immutable inputs for this workflow. */
    public function __construct(public readonly string $placementId, public readonly ContentPlacementEvent $event, public readonly int $revision, Authenticatable|SystemActor $actor, public readonly ?string $ownerType = null, public readonly ?string $ownerId = null, public readonly ?string $group = null, public readonly ?string $blockId = null, public readonly int $schemaVersion = 1)
    {
        $this->actor = ['type' => $actor instanceof SystemActor ? 'system' : ($actor instanceof Model ? $actor->getMorphClass() : $actor::class), 'id' => $actor instanceof SystemActor ? null : $actor->getAuthIdentifier(), 'system' => $actor instanceof SystemActor];
    }

    /** @var array{type:string,id:mixed,system:bool} */
    public readonly array $actor;

    /** Return the immutable event payload schema version. */
    public function schemaVersion(): int
    {
        return $this->schemaVersion;
    }
}
