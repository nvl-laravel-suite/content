<?php

declare(strict_types=1);

namespace Nvl\Content\Services;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Nvl\Content\Models\ContentBlock;
use Nvl\Support\Models\ConfiguredModelResolver;
use Nvl\Support\OwnerRegistry;
use ReflectionClass;
use ReflectionMethod;

/**
 * Resolves the one configured ContentBlock extension through the shared native model identity.
 *
 * @api
 */
final class ContentModelRegistry
{
    /** @var class-string<ContentBlock>|null */
    private ?string $definition = null;

    private bool $validated = false;

    /** Retain deployment configuration and the shared identity registry. */
    public function __construct(
        private readonly Repository $configuration,
        private readonly OwnerRegistry $identities,
    ) {}

    /**
     * Resolve and freeze the concrete ContentBlock class.
     *
     * @internal
     *
     * @return class-string<ContentBlock>
     */
    public function prepare(): string
    {
        if ($this->definition !== null) {
            return $this->definition;
        }
        $configured = $this->configuration->get('nvl-content.models.block', ContentBlock::class);
        if (! is_string($configured) || ! is_a($configured, Model::class, true) || ! is_a($configured, ContentBlock::class, true)
            || ! (new ReflectionClass($configured))->isInstantiable()) {
            throw new InvalidArgumentException('ContentBlock model configuration must name a concrete ContentBlock subclass.');
        }
        $class = (new ConfiguredModelResolver)->resolve($configured, ContentBlock::class);
        $this->identities->registerReplacement('content.blocks', ContentBlock::class, $class);

        return $this->definition = $class;
    }

    /** Validate native capabilities after Laravel installs Eloquent's dispatcher.
     * @return class-string<ContentBlock>
     */
    public function blockClass(): string
    {
        $class = $this->prepare();
        if (! $this->validated) {
            $this->assertCapabilities(new $class, new ContentBlock);
            $this->validated = true;
        }

        return $class;
    }

    /**
     * Resolve the immutable model from native framework entry points.
     *
     * @internal
     *
     * @return class-string<ContentBlock>
     */
    public static function modelClass(): string
    {
        return Container::getInstance()->make(self::class)->blockClass();
    }

    /**
     * Construct the configured root.
     *
     * @internal
     *
     * @param  array<string,mixed>  $attributes
     */
    public static function newInstance(array $attributes = []): ContentBlock
    {
        $class = Container::getInstance()->make(self::class)->blockClass();

        return new $class($attributes);
    }

    /**
     * Persist a package-authored attribute map.
     *
     * @internal
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function create(array $attributes): ContentBlock
    {
        $model = self::newInstance();
        $model->forceFill($attributes)->save();

        return $model;
    }

    /** Return bounded native projection columns.
     * @param  list<string>  $columns
     * @return list<string>
     */
    public static function projectionColumns(array $columns): array
    {
        return $columns;
    }

    /**
     * Create the exact configured query.
     *
     * @internal
     *
     * @return Builder<ContentBlock>
     */
    public static function query(): Builder
    {
        return self::newInstance()->newQuery();
    }

    /** Validate required casts, canonical query hooks, and native UUID identity. */
    private function assertCapabilities(ContentBlock $configured, ContentBlock $base): void
    {
        foreach ($base->getCasts() as $attribute => $cast) {
            if (($configured->getCasts()[$attribute] ?? null) !== $cast) {
                throw new InvalidArgumentException('Configured models must retain required package casts.');
            }
        }
        foreach (['save', 'delete', 'increment', 'decrement', 'incrementQuietly', 'decrementQuietly', 'incrementOrDecrement', 'incrementEach', 'decrementEach', 'incrementEachQuietly', 'decrementEachQuietly', 'incrementOrDecrementEach', 'newQueryForRestoration', 'newQuery', 'newModelQuery', 'registerGlobalScopes', 'newEloquentBuilder', 'newInstance', 'newFromBuilder', 'getConnection'] as $method) {
            if ((new ReflectionMethod($configured, $method))->getDeclaringClass()->getName()
                !== (new ReflectionMethod($base, $method))->getDeclaringClass()->getName()) {
                throw new InvalidArgumentException('Configured models must retain canonical query and persistence hooks.');
            }
        }
        if ($configured->getKeyName() !== $base->getKeyName() || $configured->getKeyType() !== 'string' || $configured->getIncrementing()) {
            throw new InvalidArgumentException('Configured models must retain native UUID identity.');
        }
    }
}
