<?php

declare(strict_types=1);
use Illuminate\Auth\GenericUser;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Cache\Store as CacheStore;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Nvl\Content\Contracts\ContentCatalogCopyAccess;
use Nvl\Content\Enums\ContentAlignment;
use Nvl\Content\Enums\ContentHeadingLevel;
use Nvl\Content\Enums\ContentLinkRelationship;
use Nvl\Content\Enums\ContentMutationMode;
use Nvl\Content\Enums\ContentPlacementEvent;
use Nvl\Content\Enums\ContentStatus;
use Nvl\Content\Enums\ContentVisibility;
use Nvl\Content\Events\ContentBlockChanged;
use Nvl\Content\Events\ContentPlacementChanged;
use Nvl\Content\Exceptions\StaleContentException;
use Nvl\Content\Models\ContentBlock;
use Nvl\Content\Models\ContentPlacement;
use Nvl\Content\Models\ContentRevision;
use Nvl\Content\Schema\ContentDefinitionSource;
use Nvl\Content\Schema\ContentFieldDefinition;
use Nvl\Content\Schema\ContentSchema;
use Nvl\Content\Services\CanonicalJson;
use Nvl\Content\Services\ContentBlocks;
use Nvl\Content\Services\ContentCatalogCopyRegistry;
use Nvl\Content\Services\ContentDefinitionLoader;
use Nvl\Content\Services\ContentDefinitionRegistry;
use Nvl\Content\Services\ContentDefinitions;
use Nvl\Content\Services\ContentDoctor;
use Nvl\Content\Services\ContentModelRegistry;
use Nvl\Content\Services\ContentPayloadGuard;
use Nvl\Content\Services\ContentPlacements;
use Nvl\Content\Services\ContentReader;
use Nvl\Content\Services\ContentReferenceRegistry;
use Nvl\Content\Services\ContentRenderer;
use Nvl\Content\Services\ContentSnapshotService;
use Nvl\Content\Tests\Fixtures\Consumer\ContentRouteConfiguration;
use Nvl\Content\Tests\Fixtures\Consumer\Http\ContentResponseData;
use Nvl\Content\Tests\Fixtures\DoctorSourceContentBlock;
use Nvl\Content\Tests\Fixtures\TestContentMember;
use Nvl\Content\Tests\Fixtures\TestContentOwner;
use Nvl\Content\Tests\Fixtures\UnsafeReferenceResolver;
use Nvl\Content\Validation\ContentValidationContext;
use Nvl\Media\Enums\MediaLifecycleStatus;
use Nvl\Media\Enums\MediaType;
use Nvl\Media\Enums\MediaVisibility;
use Nvl\Media\Models\Media;
use Nvl\Media\Models\MediaAssociation;
use Nvl\Media\Services\MediaPathResolver;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\OwnerRegistry;

beforeEach(function (): void {
    Storage::fake('public');
    app(ContentDefinitions::class)->sync(SystemActor::Background);
});
it('provides the complete revision-safe block lifecycle through the facade', function (): void {
    $actor = SystemActor::Background;
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'facade-lifecycle', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => [], 'translations' => ['en' => ['title' => 'Facade lifecycle']], 'metadata' => []], $actor);
    $updated = app(ContentBlocks::class)->update($block, ['expected_revision' => $block->revision, 'mode' => ContentMutationMode::Patch, 'visibility' => null, 'values' => [], 'translations' => [], 'metadata' => ['source' => 'facade']], $actor);
    $published = app(ContentBlocks::class)->publish($updated, $updated->revision, $actor);
    $archived = app(ContentBlocks::class)->archive($published, $published->revision, $actor);
    app(ContentBlocks::class)->delete($archived, $archived->revision, $actor);
    $deleted = ContentBlock::withTrashed()->findOrFail($archived->id);
    $restored = app(ContentBlocks::class)->restore($deleted, $deleted->revision, $actor);
    expect($restored->status)->toBe(ContentStatus::Draft)->and($restored->revision)->toBe(6)->and($restored->metadata)->toBe(['source' => 'facade'])->and($restored->trashed())->toBeFalse();
});
it('creates publishes places and renders a sanitized translatable composition', function (): void {
    $media = Media::factory()->create(['mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => MediaType::IMAGE, 'is_public' => true, 'visibility' => MediaVisibility::Public, 'status' => MediaLifecycleStatus::Available]);
    Storage::disk('public')->put(app(MediaPathResolver::class)->mediaPath($media), 'image');
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'homepage-hero', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['image' => $media->id, 'links' => [['label' => 'Visit', 'url' => 'https://example.com']], 'layout' => ['columns' => 2], 'metrics' => [['label' => 'Conversion', 'value' => 4.2]], 'article' => 'article-1'], 'translations' => ['en' => ['title' => 'Welcome', 'body' => '<p>Hello</p><script>alert(1)</script>'], 'bg' => ['title' => 'Добре дошли']], 'metadata' => []], SystemActor::Background);
    expect($block->status)->toBe(ContentStatus::Draft)->and($block->definition_schema->fieldCount())->toBe(12)->and($block->values['links'][0]['_key'])->toBeString()->and(MediaAssociation::query()->where('associable_id', $block->id)->count())->toBe(1);
    $published = app(ContentBlocks::class)->publish($block, $block->revision, SystemActor::Background);
    $owner = TestContentOwner::query()->create(['name' => 'Homepage']);
    app(ContentPlacements::class)->place($published, $owner, 'default', ['key' => 'hero', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], SystemActor::Background);
    $composition = app(ContentRenderer::class)->render($owner, ['group' => 'default', 'locale' => 'en', 'actor' => SystemActor::Background]);
    $rendered = $composition['blocks'][0];
    config()->set(['nvl-content.locales.available' => ['en', 'bg', 'de'], 'nvl-translatable.locales' => ['en', 'bg', 'de'], 'nvl-translatable.fallback_locales' => ['bg'], 'nvl-translatable.default_locale' => 'en']);
    $snapshot = app(ContentSnapshotService::class)->capture($owner, 'default', SystemActor::Background);
    $snapshotFallback = app(ContentSnapshotService::class)->render($snapshot, 'de', SystemActor::Background);
    $liveFallback = app(ContentRenderer::class)->render($owner, ['group' => 'default', 'locale' => 'de', 'actor' => SystemActor::Background]);
    expect($published->status)->toBe(ContentStatus::Published)->and($rendered['values']['title'])->toBe('Welcome')->and($rendered['values']['body'])->toBeArray()->and($rendered['values']['body']['html'])->not->toContain('<script')->and($rendered['values']['article']['title'])->toBe('Article (en)')->and($rendered['values']['article']['owner_id'])->toBe($owner->id)->and($rendered['values']['article']['group'])->toBe('default')->and($rendered['values']['article']['public_only'])->toBeTrue()->and($composition['regions']['main'][0]['id'])->toBe($block->id)->and($composition['version'])->toHaveLength(64)->and(contentRenderedValue($snapshotFallback, 'hero.title', false))->toBe('Добре дошли')->and(contentRenderedValue($liveFallback, 'hero.title', false))->toBe('Добре дошли');
    $html = Blade::render('<x-nvl-content::composition :composition="$composition" />', ['composition' => $composition]);
    expect($html)->toContain('Welcome')->and($html)->toContain('<p>Hello</p>')->and($html)->toContain('<img')->and($html)->toContain('<table')->and($html)->not->toContain('<script');
});
it('compiles rich semantic presets and deeply localizes their typed values', function (): void {
    $actor = SystemActor::Background;
    $definition = new ContentDefinitionSource(key: 'homepage-banner', name: 'Homepage banner', description: 'A reusable typed homepage banner.', category: 'marketing', version: 1, view: null, schema: ['fields' => [['key' => 'banner', 'preset' => 'banner', 'label' => 'Banner', 'required' => true]]], allowedScopes: ['site']);
    app(ContentDefinitionRegistry::class)->register($definition);
    app(ContentDefinitions::class)->sync($actor);
    $compiled = app(ContentDefinitionRegistry::class)->get('homepage-banner');
    $presets = app(ContentDefinitions::class)->presets($actor);
    $media = Media::factory()->create(['mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => MediaType::IMAGE, 'is_public' => true, 'visibility' => MediaVisibility::Public, 'status' => MediaLifecycleStatus::Available]);
    Storage::disk('public')->put(app(MediaPathResolver::class)->mediaPath($media), 'image');
    $block = app(ContentBlocks::class)->create(['definition' => 'homepage-banner', 'key' => 'homepage-banner', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['banner' => ['image' => ['media' => $media->id, 'decorative' => false, 'focal_x' => 0.4, 'focal_y' => 0.6], 'primary_action' => ['href' => '/donate', 'target' => '_blank', 'rel' => ['nofollow']], 'alignment' => 'center']], 'translations' => ['en' => ['banner' => ['heading' => ['eyebrow' => 'Our mission', 'title' => 'Help today', 'description' => '<p>Make a lasting difference.</p>'], 'image' => ['alt' => 'Volunteers preparing donations', 'caption' => '<p>Our volunteer team.</p>'], 'primary_action' => ['label' => 'Donate now', 'title' => 'Donate to our mission']]], 'bg' => ['banner' => ['heading' => ['title' => 'Помогнете днес'], 'image' => ['alt' => null], 'primary_action' => ['label' => 'Дарете сега']]]], 'metadata' => []], $actor);
    $published = app(ContentBlocks::class)->publish($block, $block->revision, $actor);
    $owner = TestContentOwner::query()->create(['name' => 'Rich homepage']);
    app(ContentPlacements::class)->place($published, $owner, 'homepage', ['key' => 'banner', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    $live = app(ContentRenderer::class)->render($owner, ['group' => 'homepage', 'locale' => 'bg', 'actor' => $actor]);
    $snapshot = app(ContentSnapshotService::class)->capture($owner, 'homepage', $actor);
    $hydratedSnapshot = $snapshot;
    $snapshotRender = app(ContentSnapshotService::class)->render($snapshot, 'bg', $actor);
    $banner = contentRenderedValue($live, 'banner.banner', false);
    $snapshotBanner = contentRenderedValue($snapshotRender, 'banner.banner', false);
    $api = json_decode(json_encode(ContentResponseData::composition($live), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
    expect($compiled['schema'])->toBeInstanceOf(ContentSchema::class)->and($compiled['schema']->fields[0])->toBeInstanceOf(ContentFieldDefinition::class)->and($compiled['schema']->fields[0]->type)->toBe('object')->and($compiled['schema']->fields[0]->preset)->toBe('banner')->and($compiled['schema']->fields[0]->fields[0]->preset)->toBe('heading')->and($presets->first()['field'])->toBeInstanceOf(ContentFieldDefinition::class)->and($compiled['jsonSchema']['properties']['banner']['x-content-preset'])->toBe('banner')->and($presets->pluck('alias')->all())->toBe(['banner', 'button', 'heading', 'image', 'link'])->and($presets->firstWhere('alias', 'banner')['jsonSchema']['x-content-preset'])->toBe('banner')->and($compiled['jsonSchema']['properties']['banner']['properties']['image']['allOf'][0]['then']['required'])->toBe(['alt'])->and($snapshot['blocks'][0])->toBeArray()->and($hydratedSnapshot['blocks'][0])->toBeArray()->and($hydratedSnapshot['blocks'][0]['definitionSchema'])->toBeArray()->and($live['blocks'][0]['fieldTypes']['banner'])->toBe('banner')->and($banner)->toBeArray()->and($snapshotBanner)->toBeArray()->and($banner['heading'])->toBeArray()->and($banner['heading']['title'])->toBe('Помогнете днес')->and($banner['heading']['eyebrow'])->toBe('Our mission')->and($banner['heading']['description'])->toBeArray()->and($banner['heading']['level'])->toBe(ContentHeadingLevel::H1)->and($banner['image'])->toBeArray()->and($banner['image']['media'])->toBeArray()->and($banner['image']['alt'])->toBe('Volunteers preparing donations')->and($banner['image']['caption'])->toBeArray()->and($banner['image']['focalX'])->toBe(0.4)->and($banner['primaryAction'])->toBeArray()->and($banner['primaryAction']['label'])->toBe('Дарете сега')->and($banner['primaryAction']['title'])->toBe('Donate to our mission')->and($banner['primaryAction']['href'])->toBe('/donate')->and($banner['primaryAction']['rel'])->toBe([ContentLinkRelationship::NoFollow, ContentLinkRelationship::NoOpener, ContentLinkRelationship::NoReferrer])->and($banner['alignment'])->toBe(ContentAlignment::Center)->and($snapshotBanner['heading']['title'])->toBe('Помогнете днес')->and($snapshotBanner['image']['alt'])->toBe('Volunteers preparing donations')->and($api['blocks'][0]['values']['banner']['alignment'])->toBe('center')->and($api['blocks'][0]['values']['banner']['primaryAction']['target'])->toBe('_blank')->and($api['blocks'][0]['values']['banner']['primaryAction']['rel'])->toBe(['nofollow', 'noopener', 'noreferrer']);
    expect(fn () => app(ContentBlocks::class)->create(['definition' => 'homepage-banner', 'key' => 'unsafe-banner-link', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['banner' => ['primary_action' => ['href' => 'javascript:alert(1)']]], 'translations' => ['en' => ['banner' => ['heading' => ['title' => 'Unsafe'], 'primary_action' => ['label' => 'Unsafe']]]], 'metadata' => []], $actor))->toThrow(InvalidArgumentException::class);
    $missingAlt = app(ContentBlocks::class)->create(['definition' => 'homepage-banner', 'key' => 'missing-image-alt', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['banner' => ['image' => ['media' => $media->id, 'decorative' => false]]], 'translations' => ['en' => ['banner' => ['heading' => ['title' => 'Missing image alt']]]], 'metadata' => []], $actor);
    expect(fn () => app(ContentBlocks::class)->publish($missingAlt, $missingAlt->revision, $actor))->toThrow(InvalidArgumentException::class);
    $decorativeImage = app(ContentBlocks::class)->create(['definition' => 'homepage-banner', 'key' => 'decorative-image', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['banner' => ['image' => ['media' => $media->id, 'decorative' => true]]], 'translations' => ['en' => ['banner' => ['heading' => ['title' => 'Decorative image']]]], 'metadata' => []], $actor);
    expect(app(ContentBlocks::class)->publish($decorativeImage, $decorativeImage->revision, $actor)->status)->toBe(ContentStatus::Published);
    expect(fn () => app(ContentDefinitionRegistry::class)->register(new ContentDefinitionSource(key: 'invalid-preset-override', name: 'Invalid preset override', description: null, category: 'testing', version: 1, view: null, schema: ['fields' => [['key' => 'banner', 'preset' => 'banner', 'type' => 'text']]], allowedScopes: ['site'])))->toThrow(InvalidArgumentException::class);
});
it('enforces optimistic concurrency and json schema constraints', function (): void {
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'hero', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['layout' => ['columns' => 1]], 'translations' => ['en' => ['title' => 'One']], 'metadata' => []], SystemActor::Background);
    $updated = app(ContentBlocks::class)->update($block, ['expected_revision' => 1, 'mode' => ContentMutationMode::Patch, 'visibility' => null, 'values' => ['layout' => ['columns' => 3]], 'translations' => [], 'metadata' => []], SystemActor::Background);
    expect($updated->revision)->toBe(2)->and($updated->values['layout']['columns'])->toBe(3);
    expect(fn () => app(ContentBlocks::class)->update($updated, ['expected_revision' => 1, 'mode' => ContentMutationMode::Patch, 'visibility' => null, 'values' => [], 'translations' => [], 'metadata' => []], SystemActor::Background))->toThrow(StaleContentException::class);
    expect(fn () => app(ContentBlocks::class)->update($updated, ['expected_revision' => 2, 'mode' => ContentMutationMode::Patch, 'visibility' => null, 'values' => ['layout' => ['columns' => 0]], 'translations' => ['en' => ['title' => 'Invalid']], 'metadata' => []], SystemActor::Background))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(ContentDefinitionRegistry::class)->register(new ContentDefinitionSource(key: 'unsafe-json-reference', name: 'Unsafe JSON reference', description: null, category: 'testing', version: 1, view: null, schema: ['fields' => [['key' => 'payload', 'type' => 'json', 'label' => 'Payload', 'settings' => ['schema' => ['$dynamicRef' => 'https://schemas.example.test/content.json']]]]])))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(ContentDefinitionRegistry::class)->register(new ContentDefinitionSource(key: 'misspelled-setting', name: 'Misspelled setting', description: null, category: 'testing', version: 1, view: null, schema: ['fields' => [['key' => 'title', 'type' => 'text', 'label' => 'Title', 'settings' => ['max_lenght' => 100]]]])))->toThrow(InvalidArgumentException::class);
});
it('enforces private media uploader ownership', function (): void {
    $owned = Media::factory()->create(['is_public' => false, 'visibility' => MediaVisibility::Private, 'status' => MediaLifecycleStatus::Available, 'uploaded_by_type' => 'member', 'uploaded_by' => '42', 'mime_type' => 'image/jpeg']);
    $actor = TestContentMember::query()->create(['id' => '42', 'name' => 'Member']);
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'private', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Private, 'values' => ['image' => $owned->id], 'translations' => [], 'metadata' => []], $actor);
    expect(MediaAssociation::query()->where('associable_id', $block->id)->exists())->toBeTrue();
    $foreign = Media::factory()->create(['is_public' => false, 'visibility' => MediaVisibility::Private, 'status' => MediaLifecycleStatus::Available, 'uploaded_by_type' => 'member', 'uploaded_by' => '84', 'mime_type' => 'image/jpeg']);
    expect(fn () => app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'foreign', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Private, 'values' => ['image' => $foreign->id], 'translations' => [], 'metadata' => []], $actor))->toThrow(InvalidArgumentException::class);
});
it('keeps routes disabled by default and reports a healthy installation', function (): void {
    expect(config('nvl-content.routes.management.enabled'))->toBeFalse()->and(config('nvl-content.routes.public.enabled'))->toBeFalse();
    $this->artisan('nvl:content:doctor', ['--strict' => true, '--format' => 'json'])->assertSuccessful()->expectsOutputToContain('"healthy": true');
});
it('does not probe optional Media storage while the integration is disabled', function (): void {
    config(['nvl-content.media.enabled' => false, 'nvl-media.connection' => 'unavailable_optional_media']);

    $checks = app(ContentDoctor::class)->inspect();
    expect($checks['media.atomic_connection'])->toBeTrue()
        ->and($checks)->not->toHaveKey('media.connection_error');

    config(['nvl-content.media.enabled' => true]);
    expect(app(ContentDoctor::class)->inspect()['media.atomic_connection'])->toBeFalse();
});
it('diagnoses Media atomicity against the configured block source', function (): void {
    $morphMap = Relation::morphMap();
    $configuration = new Repository(config()->all());
    $configuration->set('nvl-content.models.block', DoctorSourceContentBlock::class);
    config(['database.connections.content_doctor_source' => config('database.connections.'.config('database.default'))]);
    app()->instance(ContentModelRegistry::class, new ContentModelRegistry($configuration, new OwnerRegistry($configuration)));

    try {
        expect(ContentModelRegistry::newInstance()->getConnection()->getName())->toBe('content_doctor_source')
            ->and(app(ContentDoctor::class)->inspect()['media.atomic_connection'])->toBeFalse();

        config(['nvl-media.connection' => 'content_doctor_source']);
        expect(app(ContentDoctor::class)->inspect()['media.atomic_connection'])->toBeTrue();
    } finally {
        Relation::morphMap($morphMap, false);
    }
});
it('lists reads archives and deletes blocks through revision-safe actions', function (): void {
    Event::fake([ContentBlockChanged::class]);
    $media = Media::factory()->create(['mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => MediaType::IMAGE, 'is_public' => true, 'visibility' => MediaVisibility::Public, 'status' => MediaLifecycleStatus::Available]);
    $actor = SystemActor::Background;
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'lifecycle', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['image' => $media->id], 'translations' => [], 'metadata' => []], $actor);
    $read = app(ContentReader::class)->get($block->id, $actor);
    $page = app(ContentReader::class)->paginate([], $actor, 10);
    expect($read->id)->toBe($block->id)->and($page->total())->toBe(1)->and($page->items()[0]->id)->toBe($block->id);
    $archived = app(ContentBlocks::class)->archive($block, $block->revision, $actor);
    expect($archived->status)->toBe(ContentStatus::Archived)->and($archived->revision)->toBe(2);
    expect(fn () => app(ContentBlocks::class)->delete($archived, 1, $actor))->toThrow(StaleContentException::class);
    app(ContentBlocks::class)->delete($archived, $archived->revision, $actor);
    expect(ContentBlock::withTrashed()->findOrFail($block->id)->trashed())->toBeTrue()->and(MediaAssociation::query()->where('associable_id', $block->id)->exists())->toBeFalse()->and(ContentRevision::query()->where('content_block_id', $block->id)->count())->toBe(3);
    Event::assertDispatched(ContentBlockChanged::class, 3);
    $deleted = ContentBlock::withTrashed()->findOrFail($block->id);
    $restored = app(ContentBlocks::class)->restore($deleted->id, $deleted->revision, $actor);
    expect($restored->trashed())->toBeFalse()->and($restored->status)->toBe(ContentStatus::Draft)->and($restored->revision)->toBe(4)->and(MediaAssociation::query()->where('associable_id', $block->id)->exists())->toBeTrue()->and(ContentRevision::query()->where('content_block_id', $block->id)->count())->toBe(4);
    Event::assertDispatched(ContentBlockChanged::class, 4);
});
it('updates placement trees and rejects stale revisions and cycles', function (): void {
    Event::fake([ContentPlacementChanged::class]);
    $actor = SystemActor::Background;
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'tree', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => [], 'translations' => [], 'metadata' => []], $actor);
    $owner = TestContentOwner::query()->create(['name' => 'Tree page']);
    $parent = app(ContentPlacements::class)->place($block, $owner, 'default', ['key' => 'parent', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    $child = app(ContentPlacements::class)->place($block, $owner, 'default', ['key' => 'child', 'region' => 'main', 'parentId' => $parent->id, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    expect(fn () => app(ContentPlacements::class)->update($child, ['expected_revision' => $child->revision, 'region' => 'sidebar', 'parentId' => $parent->id, 'sortOrder' => 20, 'isVisible' => false, 'overrides' => []], $actor))->toThrow(InvalidArgumentException::class);
    $updated = app(ContentPlacements::class)->update($child, ['expected_revision' => $child->revision, 'region' => 'main', 'parentId' => $parent->id, 'sortOrder' => 20, 'isVisible' => false, 'overrides' => ['enabled' => false]], $actor);
    expect($updated->revision)->toBe(2)->and($updated->region)->toBe('main')->and($updated->sort_order)->toBe(20)->and($updated->is_visible)->toBeFalse()->and($updated->overrides)->toBe(['enabled' => false]);
    expect(fn () => app(ContentPlacements::class)->update($updated, ['expected_revision' => 1, 'region' => 'main', 'parentId' => $parent->id, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor))->toThrow(StaleContentException::class);
    expect(fn () => app(ContentPlacements::class)->update($parent, ['expected_revision' => $parent->revision, 'region' => 'main', 'parentId' => $child->id, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor))->toThrow(InvalidArgumentException::class);
    Event::assertDispatched(ContentPlacementChanged::class, 3);
});
it('loads deterministic definition files and guards custom view destinations', function (): void {
    $temporary = sys_get_temp_dir().'/nvl-content-'.Str::uuid();
    $definitionRoot = $temporary.'/definitions';
    $viewRoot = $temporary.'/views';
    $outsideViewRoot = $temporary.'/outside-views';
    File::ensureDirectoryExists($definitionRoot);
    File::ensureDirectoryExists($viewRoot);
    File::ensureDirectoryExists($outsideViewRoot);
    try {
        File::put($definitionRoot.'/z.content.json', json_encode(['z-block' => ['name' => 'Z block', 'schema' => ['fields' => []]]], JSON_THROW_ON_ERROR));
        File::put($definitionRoot.'/a.content.json', json_encode(['a-block' => ['name' => 'A block', 'schema' => ['fields' => []]]], JSON_THROW_ON_ERROR));
        config()->set(['nvl-content.definitions' => [], 'nvl-content.definition_paths' => [$definitionRoot], 'nvl-content.allowed_definition_roots' => [$temporary], 'nvl-content.view_publishing.allowed_roots' => [$viewRoot]]);
        $definitions = app(ContentDefinitionLoader::class)->load();
        expect(array_map(static fn ($definition): string => $definition->key, $definitions))->toBe(['a-block', 'z-block']);
        $destination = $viewRoot.'/starter';
        $this->artisan('nvl:content:views:publish', ['--path' => $destination])->assertSuccessful();
        expect(File::exists($destination.'/components/composition.blade.php'))->toBeTrue();
        $this->artisan('nvl:content:views:publish', ['--path' => $destination])->assertSuccessful()->expectsOutputToContain('Skipped existing');
        $this->artisan('nvl:content:views:publish', ['--path' => $destination, '--force' => true])->assertSuccessful();
        expect(fn () => $this->artisan('nvl:content:views:publish', ['--path' => ''])->run())->toThrow(InvalidArgumentException::class);
        $fileDestination = $viewRoot.'/not-a-directory';
        File::put($fileDestination, 'file');
        expect(fn () => $this->artisan('nvl:content:views:publish', ['--path' => $fileDestination])->run())->toThrow(InvalidArgumentException::class);
        expect(fn () => $this->artisan('nvl:content:views:publish', ['--path' => $temporary.'/outside']))->toThrow(InvalidArgumentException::class);
        config()->set('nvl-content.view_publishing.allowed_roots', []);
        expect(fn () => $this->artisan('nvl:content:views:publish', ['--path' => $destination])->run())->toThrow(InvalidArgumentException::class);
        config()->set('nvl-content.view_publishing.allowed_roots', [$temporary.'/missing-root']);
        expect(fn () => $this->artisan('nvl:content:views:publish', ['--path' => $temporary.'/missing-root/views'])->run())->toThrow(InvalidArgumentException::class);
        config()->set('nvl-content.view_publishing.allowed_roots', [$viewRoot]);
        $symlink = $viewRoot.'/linked-outside';
        symlink($outsideViewRoot, $symlink);
        expect(fn () => $this->artisan('nvl:content:views:publish', ['--path' => $symlink, '--force' => true]))->toThrow(InvalidArgumentException::class);
        unlink($symlink);
    } finally {
        if (isset($symlink) && is_link($symlink)) {
            unlink($symlink);
        }
        File::deleteDirectory($temporary);
    }
});
it('exposes independently configurable authorized management and public APIs', function (): void {
    $this->actingAs(new GenericUser(['id' => 'content-http-editor']));
    config()->set(['nvl-content.routes.management.enabled' => true, 'nvl-content.routes.management.prefix' => 'api/internal/content-manager', 'nvl-content.routes.management.name' => 'consumer.content.management', 'nvl-content.routes.management.middleware' => [], 'nvl-content.routes.public.enabled' => true, 'nvl-content.routes.public.prefix' => 'api/site-content', 'nvl-content.routes.public.name' => 'consumer.content.public', 'nvl-content.routes.public.middleware' => []]);
    require __DIR__.'/../Fixtures/Consumer/routes/api.php';
    app('router')->getRoutes()->refreshNameLookups();
    expect(Route::has('consumer.content.management.blocks.store'))->toBeTrue()->and(Route::has('consumer.content.management.presets.index'))->toBeTrue()->and(Route::has('consumer.content.management.definitions.index'))->toBeTrue()->and(Route::has('consumer.content.management.placements.index'))->toBeTrue()->and(Route::has('consumer.content.management.editor.show'))->toBeTrue()->and(Route::has('consumer.content.management.compositions.preview'))->toBeTrue()->and(Route::has('consumer.content.management.placements.destroy'))->toBeTrue()->and(Route::has('consumer.content.management.blocks.restore'))->toBeTrue()->and(Route::has('consumer.content.public.compositions.show'))->toBeTrue();
    $this->getJson('/api/internal/content-manager/presets')->assertOk()->assertJsonPath('data.0.alias', 'banner')->assertJsonPath('data.0.field.preset', 'banner')->assertJsonPath('data.0.jsonSchema.x-content-preset', 'banner');
    $this->getJson('/api/internal/content-manager/definitions')->assertOk()->assertJsonPath('data.0.key', 'hero')->assertJsonPath('data.0.jsonSchema.$schema', 'https://json-schema.org/draft/2020-12/schema');
    $this->postJson('/api/internal/content-manager/blocks', ['definition' => 'hero', 'key' => 'invalid-object-shape', 'scope' => 'site', 'scopeKey' => 'main-site', 'values' => ['not-an-object']])->assertUnprocessable();
    $created = $this->postJson('/api/internal/content-manager/blocks', ['definition' => 'hero', 'key' => 'api-hero', 'scope' => 'site', 'scopeKey' => 'main-site', 'translations' => ['en' => ['title' => 'API title']]])->assertCreated()->assertJsonPath('data.definition', 'hero')->assertJsonPath('data.revision', 1);
    $blockId = $created->json('data.id');
    expect($blockId)->toBeString();
    expect(ContentBlock::query()->find($blockId))->toBeInstanceOf(ContentBlock::class);
    $this->getJson('/api/internal/content-manager/blocks?per_page=1')->assertOk()->assertJsonPath('data.0.id', $blockId)->assertJsonPath('meta.per_page', 1)->assertJsonPath('meta.total', 1);
    $this->getJson("/api/internal/content-manager/blocks/{$blockId}")->assertOk()->assertJsonPath('data.id', $blockId)->assertJsonPath('data.revision', 1);
    $this->putJson("/api/internal/content-manager/blocks/{$blockId}", ['expected_revision' => 1, 'metadata' => ['source' => 'management-api']])->assertOk()->assertJsonPath('data.revision', 2)->assertJsonPath('data.metadata.source', 'management-api');
    $this->postJson("/api/internal/content-manager/blocks/{$blockId}/publish", ['expected_revision' => 2])->assertOk()->assertJsonPath('data.status', 'published')->assertJsonPath('data.revision', 3);
    $this->putJson("/api/internal/content-manager/blocks/{$blockId}", ['expected_revision' => 1])->assertConflict()->assertJsonPath('error.code', 'stale_content')->assertJsonPath('error.context.expected_revision', 1)->assertJsonPath('error.context.actual_revision', 3);
    $owner = TestContentOwner::query()->create(['name' => 'API page']);
    $placement = $this->postJson("/api/internal/content-manager/owners/page/{$owner->id}/groups/main/blocks/{$blockId}/placements", ['key' => 'hero', 'region' => 'main', 'sortOrder' => '0', 'isVisible' => '1'])->assertCreated()->assertJsonPath('data.ownerType', TestContentOwner::class)->assertJsonPath('data.ownerId', $owner->id)->assertJsonPath('data.group', 'main')->assertJsonPath('data.sortOrder', 0)->assertJsonPath('data.isVisible', true);
    $placementId = $placement->json('data.id');
    $this->getJson("/api/internal/content-manager/owners/page/{$owner->id}/groups")->assertOk()->assertJsonPath('data', ['default', 'homepage', 'main', 'primary', 'secondary']);
    $this->getJson("/api/internal/content-manager/owners/page/{$owner->id}/groups/main/placements")->assertOk()->assertJsonPath('data.0.id', $placementId)->assertJsonPath('data.0.revision', 1);
    $this->getJson("/api/internal/content-manager/owners/page/{$owner->id}/groups/main/editor")->assertOk()->assertJsonPath('data.ownerType', TestContentOwner::class)->assertJsonPath('data.ownerId', $owner->id)->assertJsonPath('data.group', 'main')->assertJsonPath('data.placementLimit', 1000)->assertJsonPath('data.definitions.0.key', 'hero')->assertJsonPath('data.presets.0.alias', 'banner')->assertJsonPath('data.placements.0.id', $placementId)->assertJsonPath('data.placements.0.block.definition', 'hero')->assertJsonPath('data.placements.0.block.translations.en.title', 'API title');
    $this->getJson("/api/internal/content-manager/owners/page/{$owner->id}/groups/main/preview?locale=en")->assertOk()->assertJsonPath('data.blocks.0.key', 'hero');
    $this->getJson("/api/site-content/owners/page/{$owner->id}/groups/main/composition?locale=en")->assertOk()->assertJsonPath('data.group', 'main')->assertJsonPath('data.blocks.0.key', 'hero')->assertJsonPath('data.blocks.0.values.title', 'API title');
    expect($placementId)->toBeString();
    $this->putJson("/api/internal/content-manager/placements/{$placementId}", ['expected_revision' => '1', 'region' => 'main', 'parentId' => null, 'sortOrder' => '10', 'isVisible' => '0'])->assertOk()->assertJsonPath('data.revision', 2)->assertJsonPath('data.sortOrder', 10)->assertJsonPath('data.isVisible', false);
    $this->deleteJson("/api/internal/content-manager/placements/{$placementId}", ['expected_revision' => 2])->assertOk()->assertJsonPath('data.deleted', true);
    $this->postJson("/api/internal/content-manager/blocks/{$blockId}/archive", ['expected_revision' => 3])->assertOk()->assertJsonPath('data.status', 'archived')->assertJsonPath('data.revision', 4);
    $this->deleteJson("/api/internal/content-manager/blocks/{$blockId}", ['expected_revision' => 4])->assertOk()->assertJsonPath('data.deleted', true);
    $this->postJson("/api/internal/content-manager/blocks/{$blockId}/restore", ['expected_revision' => 5])->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.revision', 6);
});

it('validates native HTTP mutations while preserving omitted maps and explicit nested nulls', function (): void {
    $this->actingAs(new GenericUser(['id' => 'content-http-editor']));
    config()->set(['nvl-content.routes.management.enabled' => true, 'nvl-content.routes.management.prefix' => 'api/native-content', 'nvl-content.routes.management.name' => 'native.content.', 'nvl-content.routes.management.middleware' => []]);
    require __DIR__.'/../Fixtures/Consumer/routes/api.php';
    app('router')->getRoutes()->refreshNameLookups();

    $created = $this->postJson('/api/native-content/blocks', [
        'definition' => 'hero',
        'key' => 'native-sparse',
        'scope' => 'site',
        'scopeKey' => 'main-site',
        'visibility' => 'private',
        'values' => ['enabled' => false],
        'translations' => ['en' => ['title' => 'Retained title', 'body' => '<p>Clear me</p>']],
        'metadata' => ['consumerField' => ['orderCode' => null, 'isReviewed' => false]],
    ])->assertCreated();
    $blockId = $created->json('data.id');

    $updated = $this->putJson("/api/native-content/blocks/{$blockId}", ['expected_revision' => '1', 'translations' => ['en' => ['body' => null]]])
        ->assertOk()->assertJsonPath('data.revision', 2)->assertJsonPath('data.visibility', 'private')
        ->assertJsonPath('data.values.enabled', false)->assertJsonPath('data.translations.en.title', 'Retained title')
        ->assertJsonPath('data.translations.en.body', null);
    expect($updated->json('data.metadata'))->toBe(['consumerField' => ['orderCode' => null, 'isReviewed' => false]]);

    $this->putJson("/api/native-content/blocks/{$blockId}", ['expected_revision' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors(['expected_revision']);
});
it('keeps patch updates non-destructive by default and resolves nested block values', function (): void {
    $actor = TestContentMember::query()->create(['id' => (string) Str::uuid(), 'name' => 'Member']);
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'safe-default-patch', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['layout' => ['columns' => 2], 'enabled' => true], 'translations' => ['en' => ['title' => 'Nested title']], 'metadata' => ['editor' => 'content-team']], $actor);
    $updated = app(ContentBlocks::class)->update($block, ['expected_revision' => $block->revision, 'mode' => ContentMutationMode::Patch, 'visibility' => null, 'values' => [], 'translations' => [], 'metadata' => []], $actor);
    expect($updated->values)->toMatchArray(['layout' => ['columns' => 2], 'enabled' => true])->and($updated->metadata)->toBe(['editor' => 'content-team'])->and($updated->translations)->toHaveCount(1)->and($updated->created_by_id)->toBe($actor->getAuthIdentifier())->and($updated->updated_by_id)->toBe($actor->getAuthIdentifier());
    $published = app(ContentBlocks::class)->publish($updated, $updated->revision, $actor);
    $owner = TestContentOwner::query()->create(['name' => 'Nested page']);
    $parent = app(ContentPlacements::class)->place($published, $owner, 'default', ['key' => 'parent', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    app(ContentPlacements::class)->place($published, $owner, 'default', ['key' => 'child', 'region' => 'main', 'parentId' => $parent->id, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    $composition = app(ContentRenderer::class)->render($owner, ['group' => 'default', 'locale' => 'en', 'actor' => $actor]);
    expect(contentRenderedValue($composition, 'child.title', false))->toBe('Nested title')->and(contentRenderedValue($composition, 'title', true))->toBe('Nested title');
});
it('prunes hidden and non-public placement subtrees without promoting children', function (): void {
    $actor = SystemActor::Background;
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'subtree', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => [], 'translations' => ['en' => ['title' => 'Secret child']], 'metadata' => []], $actor);
    $block = app(ContentBlocks::class)->publish($block, $block->revision, $actor);
    $owner = TestContentOwner::query()->create(['name' => 'Subtree page']);
    $parent = app(ContentPlacements::class)->place($block, $owner, 'default', ['key' => 'hidden-parent', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    app(ContentPlacements::class)->place($block, $owner, 'default', ['key' => 'visible-child', 'region' => 'main', 'parentId' => $parent->id, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    app(ContentPlacements::class)->update($parent, ['expected_revision' => $parent->revision, 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => false, 'overrides' => []], $actor);
    $live = app(ContentRenderer::class)->render($owner, ['group' => 'default', 'locale' => 'en', 'actor' => $actor]);
    $snapshot = app(ContentSnapshotService::class)->capture($owner, 'default', $actor);
    expect($live['blocks'])->toBe([])->and($live['regions'])->toBe([])->and($snapshot['blocks'])->toBe([]);
});
it('binds snapshots to owners and rejects missing parents and cycles', function (): void {
    $actor = SystemActor::Background;
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'snapshot-integrity', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => [], 'translations' => [], 'metadata' => []], $actor);
    $owner = TestContentOwner::query()->create(['name' => 'Snapshot owner']);
    $otherOwner = TestContentOwner::query()->create(['name' => 'Other owner']);
    app(ContentPlacements::class)->place($block, $owner, 'default', ['key' => 'snapshot-block', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    $snapshot = app(ContentSnapshotService::class)->capture($owner, 'default', $actor);
    $ownerTampered = ['ownerType' => 'page', 'ownerId' => $otherOwner->id, 'group' => 'default', 'blocks' => $snapshot['blocks'], 'version' => $snapshot['version'], 'tenantId' => null, 'formatVersion' => 1, 'ownershipContext' => null];
    expect(fn () => app(ContentSnapshotService::class)->render($ownerTampered, 'en', $actor))->toThrow(InvalidArgumentException::class);
    $records = $snapshot['blocks'];
    $records[0] = [...$records[0], 'parentId' => $records[0]['placementId']];
    $version = app(CanonicalJson::class)->hash(['owner_type' => 'page', 'owner_id' => $owner->id, 'group' => 'default', 'blocks' => array_map(static fn (array $record): array => $record, $records)]);
    $cyclic = ['ownerType' => 'page', 'ownerId' => $owner->id, 'group' => 'default', 'blocks' => $records, 'version' => $version, 'tenantId' => null, 'formatVersion' => 1, 'ownershipContext' => null];
    expect(fn () => app(ContentSnapshotService::class)->render($cyclic, 'en', $actor))->toThrow(InvalidArgumentException::class);
    $snapshotFor = static function (array $records) use ($owner): array {
        return ['ownerType' => 'page', 'ownerId' => $owner->id, 'group' => 'default', 'blocks' => $records, 'version' => app(CanonicalJson::class)->hash(['owner_type' => 'page', 'owner_id' => $owner->id, 'group' => 'default', 'blocks' => array_map(static fn (array $record): array => $record, $records)]), 'tenantId' => null, 'formatVersion' => 1, 'ownershipContext' => null];
    };
    $root = $snapshot['blocks'][0];
    $missingParent = [...$root, 'parentId' => (string) Str::uuid()];
    expect(fn () => app(ContentSnapshotService::class)->render($snapshotFor([$root, $root]), 'en', $actor))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(ContentSnapshotService::class)->render($snapshotFor([$missingParent]), 'en', $actor))->toThrow(InvalidArgumentException::class);
    $child = [...$root, 'placementId' => (string) Str::uuid(), 'parentId' => $root['placementId']];
    $differentRegionChild = [...$child, 'region' => 'sidebar'];
    expect(fn () => app(ContentSnapshotService::class)->render($snapshotFor([$root, $differentRegionChild]), 'en', $actor))->toThrow(InvalidArgumentException::class);
    $nested = app(ContentSnapshotService::class)->render($snapshotFor([$root, $child]), 'en', $actor);
    expect($nested['blocks'][0]['children'])->toHaveCount(1);
    config()->set('nvl-content.placements.maximum_per_group', 1);
    expect(fn () => app(ContentSnapshotService::class)->render($snapshotFor([$root, $child]), 'en', $actor))->toThrow(InvalidArgumentException::class);
    config()->set('nvl-content.placements.maximum_per_group', 1000);
    $withoutView = [...$root, 'definitionView' => null];
    config()->set('nvl-content.rendering.default_view', '');
    expect(fn () => app(ContentSnapshotService::class)->render($snapshotFor([$withoutView]), 'en', $actor))->toThrow(InvalidArgumentException::class);
    config()->set('nvl-content.rendering.default_view', 'missing::content-view');
    expect(fn () => app(ContentSnapshotService::class)->render($snapshotFor([$withoutView]), 'en', $actor))->toThrow(InvalidArgumentException::class);
    app(ContentBlocks::class)->update($block, ['expected_revision' => $block->revision, 'mode' => ContentMutationMode::Patch, 'visibility' => null, 'values' => [], 'translations' => ['en' => ['title' => 'Snapshot publish validation']], 'metadata' => []], $actor);
    config()->set('nvl-content.rendering.default_view', 'nvl-content::blocks.default');
    expect(app(ContentSnapshotService::class)->capture($owner, 'default', $actor, publishing: true)['blocks'])->toHaveCount(1);
});
it('lists definitions and safely unplaces leaf nodes before deleting blocks', function (): void {
    Event::fake([ContentPlacementChanged::class]);
    $actor = SystemActor::Background;
    $definitions = app(ContentDefinitions::class)->all($actor);
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'unplace', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => [], 'translations' => [], 'metadata' => []], $actor);
    $owner = TestContentOwner::query()->create(['name' => 'Unplace page']);
    $parent = app(ContentPlacements::class)->place($block, $owner, 'default', ['key' => 'parent', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    $child = app(ContentPlacements::class)->place($block, $owner, 'default', ['key' => 'child', 'region' => 'main', 'parentId' => $parent->id, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    expect($definitions->pluck('key')->all())->toContain('hero');
    expect(fn () => app(ContentBlocks::class)->delete($block, $block->revision, $actor))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(ContentPlacements::class)->delete($parent, $parent->revision, $actor))->toThrow(InvalidArgumentException::class);
    app(ContentPlacements::class)->delete($child, $child->revision, $actor);
    app(ContentPlacements::class)->delete($parent, $parent->revision, $actor);
    app(ContentBlocks::class)->delete($block, $block->revision, $actor);
    expect(ContentPlacement::query()->count())->toBe(0)->and(ContentBlock::withTrashed()->findOrFail($block->id)->trashed())->toBeTrue();
    Event::assertDispatched(ContentPlacementChanged::class, 4);
    Event::assertDispatched(ContentPlacementChanged::class, static fn (ContentPlacementChanged $event): bool => $event->placementId === $child->id && $event->event === ContentPlacementEvent::Deleted && $event->ownerType === TestContentOwner::class && $event->ownerId === $owner->id && $event->group === 'default' && $event->blockId === $block->id);
});
it('preserves localized media association identity and returns typed private projections', function (): void {
    $definition = new ContentDefinitionSource(key: 'localized-media', name: 'Localized media', description: null, category: 'media', version: 1, view: null, schema: ['fields' => [['key' => 'asset', 'type' => 'media', 'label' => 'Asset', 'localized' => true, 'settings' => ['mime_types' => ['image/jpeg']]]]], allowedScopes: ['site']);
    app(ContentDefinitionRegistry::class)->register($definition);
    app(ContentDefinitions::class)->sync(SystemActor::Background);
    $public = Media::factory()->create(['mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => MediaType::IMAGE, 'is_public' => true, 'visibility' => MediaVisibility::Public, 'status' => MediaLifecycleStatus::Available]);
    $localized = app(ContentBlocks::class)->create(['definition' => 'localized-media', 'key' => 'localized-media', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => [], 'translations' => ['bg' => ['asset' => $public->id]], 'metadata' => []], SystemActor::Background);
    expect(MediaAssociation::query()->where('associable_id', $localized->id)->value('locale'))->toBe('bg');
    $actor = TestContentMember::query()->create(['id' => '42', 'name' => 'Member']);
    $private = Media::factory()->create(['mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => MediaType::IMAGE, 'is_public' => false, 'visibility' => MediaVisibility::Private, 'status' => MediaLifecycleStatus::Available, 'uploaded_by_type' => 'member', 'uploaded_by' => '42']);
    $privateBlock = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'private-projection', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Private, 'values' => ['image' => $private->id], 'translations' => ['en' => ['title' => 'Private']], 'metadata' => []], $actor);
    $owner = TestContentOwner::query()->create(['name' => 'Private page']);
    app(ContentPlacements::class)->place($privateBlock, $owner, 'default', ['key' => 'private', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    $composition = app(ContentRenderer::class)->render($owner, ['group' => 'default', 'locale' => 'en', 'actor' => $actor, 'publicOnly' => false]);
    expect(contentRenderedValue($composition, 'private.image', false))->toBeArray();
});
it('serves a rendered private media URL when a system actor is not the uploader', function (): void {
    config(['nvl-media.delivery.maximum_ttl' => 120]);
    Relation::morphMap(['member' => TestContentMember::class]);
    TestContentMember::query()->create(['id' => 'uploader-42', 'name' => 'Uploader']);
    $private = Media::factory()->create(['mime_type' => 'image/jpeg', 'extension' => 'jpg', 'type' => MediaType::IMAGE, 'is_public' => false, 'visibility' => MediaVisibility::Private, 'status' => MediaLifecycleStatus::Available, 'uploaded_by_type' => 'member', 'uploaded_by' => 'uploader-42']);
    Storage::disk('public')->put(app(MediaPathResolver::class)->mediaPath($private), 'private image');
    $actor = SystemActor::Background;
    $block = app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'private-system-projection', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Private, 'values' => ['image' => $private->id], 'translations' => ['en' => ['title' => 'Private']], 'metadata' => []], $actor);
    $owner = TestContentOwner::query()->create(['name' => 'Private system page']);
    app(ContentPlacements::class)->place($block, $owner, 'default', ['key' => 'private-system', 'region' => 'main', 'parentId' => null, 'sortOrder' => 0, 'isVisible' => true, 'overrides' => []], $actor);
    $composition = app(ContentRenderer::class)->render($owner, ['group' => 'default', 'locale' => 'en', 'actor' => $actor, 'publicOnly' => false]);
    $rendered = contentRenderedValue($composition, 'private-system.image', false);
    parse_str((string) parse_url($rendered['url'], PHP_URL_QUERY), $parameters);
    expect((int) $parameters['expires'])->toBeLessThanOrEqual(now()->addSeconds(120)->getTimestamp());
    expect($rendered)->toBeArray()->and(parse_url($rendered['url'], PHP_URL_PATH))->toBe("/nvl/media/private/uploader-42/{$private->id}");
    $this->get($rendered['url'])->assertSuccessful()->assertHeader('Content-Type', 'image/jpeg');
});
it('fails closed for invalid route middleware unsafe URLs and unbounded definition discovery', function (): void {
    config()->set('nvl-content.routes.management.middleware', ['api', null]);
    expect(fn () => ContentRouteConfiguration::middleware('management'))->toThrow(InvalidArgumentException::class);
    expect(fn () => app(ContentBlocks::class)->create(['definition' => 'hero', 'key' => 'unsafe-url', 'scope' => 'site', 'scopeKey' => 'main-site', 'visibility' => ContentVisibility::Public, 'values' => ['links' => [['label' => 'Unsafe', 'url' => 'http://example.com']]], 'translations' => [], 'metadata' => []], SystemActor::Background))->toThrow(InvalidArgumentException::class);
    $references = new ContentReferenceRegistry(app(), app(ContentPayloadGuard::class));
    $references->register('unsafe', UnsafeReferenceResolver::class);
    expect(fn () => $references->display('unsafe', 'resource-1', new ContentValidationContext(SystemActor::Background, 'en', 'unsafe', ContentVisibility::Private)))->toThrow(InvalidArgumentException::class);
    $temporary = sys_get_temp_dir().'/nvl-content-limit-'.Str::uuid();
    File::ensureDirectoryExists($temporary);
    try {
        File::put($temporary.'/a.content.json', '{"a":{"name":"A","schema":{"fields":[]}}}');
        File::put($temporary.'/b.content.json', '{"b":{"name":"B","schema":{"fields":[]}}}');
        config()->set(['nvl-content.definition_paths' => [$temporary], 'nvl-content.allowed_definition_roots' => [$temporary], 'nvl-content.definition_limits.maximum_files' => 1]);
        expect(fn () => app(ContentDefinitionLoader::class)->load())->toThrow(InvalidArgumentException::class);
        config()->set(['nvl-content.definition_paths' => [], 'nvl-content.required_definition_paths' => [$temporary.'/missing']]);
        expect(fn () => app(ContentDefinitionLoader::class)->load())->toThrow(InvalidArgumentException::class);
    } finally {
        File::deleteDirectory($temporary);
    }
});

it('diagnoses lock support against configured placement and definition lock stores', function (): void {
    Cache::extend('non-locking-test', static function (): CacheRepository {
        $store = new class implements CacheStore
        {
            public function get($key): mixed
            {
                return null;
            }

            public function many(array $keys): array
            {
                return [];
            }

            public function put($key, $value, $seconds): bool
            {
                return true;
            }

            public function putMany(array $values, $seconds): bool
            {
                return true;
            }

            public function increment($key, $value = 1): int|bool
            {
                return false;
            }

            public function decrement($key, $value = 1): int|bool
            {
                return false;
            }

            public function forever($key, $value): bool
            {
                return true;
            }

            public function touch($key, $seconds): bool
            {
                return true;
            }

            public function forget($key): bool
            {
                return true;
            }

            public function flush(): bool
            {
                return true;
            }

            public function getPrefix(): string
            {
                return '';
            }
        };

        return new CacheRepository($store);
    });
    config([
        'cache.default' => 'array',
        'cache.stores.non_locking' => ['driver' => 'non-locking-test'],
        'nvl-content.locks.placements.store' => 'non_locking',
        'nvl-content.locks.definitions.store' => 'array',
    ]);

    $checks = app(ContentDoctor::class)->inspect();

    expect($checks['cache.placement_locks'])->toBeFalse()
        ->and($checks['cache.definition_sync_locks'])->toBeTrue()
        ->and($checks['healthy'])->toBeFalse();
});

it('rejects snapshot media import cleanly when the optional media adapter is disabled', function (): void {
    $definition = new ContentDefinitionSource(
        key: 'snapshot-media-only',
        name: 'Snapshot media only',
        description: null,
        category: 'media',
        version: 1,
        view: null,
        schema: ['fields' => [['key' => 'image', 'type' => 'media', 'label' => 'Image', 'settings' => ['mime_types' => ['image/jpeg']]]]],
        allowedScopes: ['site'],
    );
    app(ContentDefinitionRegistry::class)->register($definition);
    app(ContentDefinitions::class)->sync(SystemActor::Background);

    $media = Media::factory()->create([
        'mime_type' => 'image/jpeg',
        'extension' => 'jpg',
        'type' => MediaType::IMAGE,
        'is_public' => true,
        'visibility' => MediaVisibility::Public,
        'status' => MediaLifecycleStatus::Available,
    ]);
    $block = app(ContentBlocks::class)->create([
        'definition' => 'snapshot-media-only',
        'key' => 'snapshot-media-guard',
        'scope' => 'site',
        'scopeKey' => 'main-site',
        'visibility' => ContentVisibility::Public,
        'values' => ['image' => $media->id],
        'translations' => [],
        'metadata' => [],
    ], SystemActor::Background);
    $sourceOwner = TestContentOwner::query()->create(['name' => 'Source']);
    $targetOwner = TestContentOwner::query()->create(['name' => 'Target']);
    app(ContentPlacements::class)->place($block, $sourceOwner, 'default', [
        'key' => 'hero',
        'region' => 'main',
        'parentId' => null,
        'sortOrder' => 0,
        'isVisible' => true,
        'overrides' => [],
    ], SystemActor::Background);
    $snapshot = app(ContentReader::class)->exportSnapshot($sourceOwner, 'default', SystemActor::Background);
    $sourceOwner->setAttribute('content_snapshot', $snapshot);
    $sourceOwner->setAttribute('revision', 1);

    $access = new class($sourceOwner) implements ContentCatalogCopyAccess
    {
        public function __construct(private readonly TestContentOwner $owner) {}

        public function canonicalSource(string $ownerId, string $group, string $grantId, bool $lock = false): Model
        {
            return $this->owner;
        }
    };
    app()->instance($access::class, $access);
    app(ContentCatalogCopyRegistry::class)->register('page', $access::class);

    $exported = app(ContentReader::class)->exportForCopy('page', (string) $sourceOwner->id, 'default', 'grant-1');
    expect($exported['mediaIds'])->toBe([$media->id]);

    config(['nvl-content.media.enabled' => false]);

    expect(fn (): array => app(ContentReader::class)->importSnapshot(
        $targetOwner,
        $exported,
        [$media->id => (string) Str::uuid()],
        SystemActor::Background,
    ))->toThrow(InvalidArgumentException::class, 'nvl/media');
});
