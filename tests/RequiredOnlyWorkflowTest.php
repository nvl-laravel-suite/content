<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Nvl\Content\Providers\ContentServiceProvider;
use Nvl\Content\Schema\ContentDefinitionSource;
use Nvl\Content\Services\ContentBlocks;
use Nvl\Content\Services\ContentDefinitionRegistry;
use Nvl\Content\Services\ContentDefinitions;
use Nvl\Content\Services\ContentDoctor;
use Nvl\Content\Services\ContentOwnerRegistry;
use Nvl\Content\Services\ContentPlacements;
use Nvl\Content\Services\ContentReader;
use Nvl\Content\Services\ContentRenderer;
use Nvl\Content\Services\ContentSnapshotService;
use Nvl\Content\Tests\Fixtures\PlainContentOwner;
use Nvl\Content\Tests\StandaloneContentTestCase;
use Nvl\Support\Enums\SystemActor;
use Symfony\Component\Process\Process;

uses(StandaloneContentTestCase::class);

it('compiles synchronizes and edits localized Content without optional Media providers', function (): void {
    expect(app()->getLoadedProviders())->not->toHaveKeys(['Nvl\\Media\\Providers\\MediaServiceProvider', 'Nvl\\Ownership\\Providers\\OwnershipServiceProvider']);
    $plan = app(ContentDefinitions::class)->sync(SystemActor::Background);
    expect($plan['create'])->toBe(['standalone-copy'])->and($plan['applied'])->toBeTrue();
    $block = app(ContentBlocks::class)->create([
        'definition' => 'standalone-copy', 'key' => 'lean-copy', 'scope' => 'global', 'scopeKey' => '*',
        'translations' => ['en' => ['title' => 'Required dependencies only']],
    ], SystemActor::Background);

    expect(app(ContentReader::class)->get($block, SystemActor::Background)->translated('values', 'en')['title'])->toBe('Required dependencies only');
    expect(fn () => app(ContentReader::class)->get($block, new GenericUser(['id' => 1])))
        ->toThrow(AuthorizationException::class);
    expect(app(ContentDoctor::class)->inspect()['healthy'])->toBeTrue();
});

it('registers and renders the default block view without host view setup', function (): void {
    config()->set('nvl-content.rendering.strict_views', true);
    app(ContentDefinitionRegistry::class)->register(new ContentDefinitionSource(
        key: 'standalone-rich',
        name: 'Standalone rich',
        description: null,
        category: 'testing',
        version: 1,
        view: null,
        schema: [
            'fields' => [
                ['key' => 'title', 'type' => 'text', 'label' => 'Title', 'localized' => true],
                ['key' => 'body', 'type' => 'rich_text', 'label' => 'Body', 'localized' => true],
                ['key' => 'payload', 'type' => 'json', 'label' => 'Payload', 'settings' => ['schema' => ['type' => 'object']]],
            ],
        ],
    ));
    app(ContentDefinitions::class)->sync(SystemActor::Background);

    Schema::create('content_string_test_owners', function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('name');
        $table->timestamps();
    });
    app(ContentOwnerRegistry::class)->register(PlainContentOwner::class, PlainContentOwner::class, ['default']);
    $owner = PlainContentOwner::query()->create(['id' => 'standalone-page', 'name' => 'Standalone page']);

    $parentBlock = app(ContentBlocks::class)->create([
        'definition' => 'standalone-rich',
        'key' => 'default-view-parent',
        'values' => ['payload' => ['html' => '<script>alert(1)</script>']],
        'translations' => ['en' => ['title' => 'Safe <Title>', 'body' => '<p>Hello</p><script>alert(1)</script>']],
    ], SystemActor::Background);
    $parentBlock = app(ContentBlocks::class)->publish($parentBlock, $parentBlock->revision, SystemActor::Background);
    $childBlock = app(ContentBlocks::class)->create([
        'definition' => 'standalone-copy',
        'key' => 'default-view-child',
        'translations' => ['en' => ['title' => 'Child block']],
    ], SystemActor::Background);
    $childBlock = app(ContentBlocks::class)->publish($childBlock, $childBlock->revision, SystemActor::Background);

    $parentPlacement = app(ContentPlacements::class)->place($parentBlock, $owner, 'default', ['key' => 'parent', 'region' => 'main', 'sortOrder' => 0], SystemActor::Background);
    app(ContentPlacements::class)->place($childBlock, $owner, 'default', ['key' => 'child', 'region' => 'main', 'parentId' => $parentPlacement->id, 'sortOrder' => 0], SystemActor::Background);

    $doctor = app(ContentDoctor::class)->inspect();
    $live = app(ContentRenderer::class)->render($owner, ['actor' => SystemActor::Background, 'group' => 'default', 'locale' => 'en']);
    $snapshot = app(ContentSnapshotService::class)->capture($owner, 'default', SystemActor::Background);
    $renderedSnapshot = app(ContentSnapshotService::class)->render($snapshot, 'en', SystemActor::Background);
    $html = view($live['blocks'][0]['view'], ['block' => $live['blocks'][0]])->render();

    expect(view()->exists('nvl-content::blocks.default'))->toBeTrue()
        ->and(ServiceProvider::pathsToPublish(ContentServiceProvider::class, 'nvl-content-views'))->not->toBeEmpty()
        ->and($doctor['view.default'])->toBeTrue()
        ->and($doctor['healthy'])->toBeTrue()
        ->and($live['blocks'][0]['view'])->toBe('nvl-content::blocks.default')
        ->and($renderedSnapshot['blocks'][0]['view'])->toBe('nvl-content::blocks.default')
        ->and($html)->toContain('Safe &lt;Title&gt;')
        ->and($html)->toContain('<p>Hello</p>')
        ->and($html)->toContain('Child block')
        ->and($html)->not->toContain('<script>');
});

it('caches lean native configuration without loading optional provider classes', function (): void {
    $directory = sys_get_temp_dir().'/nvl-content-lean-'.bin2hex(random_bytes(8));
    $files = new Filesystem;
    try {
        foreach (['bootstrap/cache', 'config', 'database', 'storage/framework/views', 'storage/framework/cache/data', 'storage/logs'] as $path) {
            $files->ensureDirectoryExists($directory.'/'.$path);
        }
        touch($directory.'/database/database.sqlite');
        file_put_contents($directory.'/bootstrap/app.php', <<<'PHP'
<?php
return Illuminate\Foundation\Application::configure(basePath: dirname(__DIR__))
    ->withProviders([
        Nvl\Support\Providers\LocaleServiceProvider::class,
        Nvl\Translatable\Providers\TranslatableServiceProvider::class,
        Nvl\Content\Providers\ContentServiceProvider::class,
        Nvl\Content\Tests\Fixtures\StandaloneContentServiceProvider::class,
    ])->create();
PHP);
        file_put_contents($directory.'/config/nvl-content.php', '<?php return '.var_export([
            'media' => ['enabled' => false],
            'locales' => ['available' => ['en']],
            'definitions' => config('nvl-content.definitions'),
        ], true).';');
        $autoload = dirname(InstalledVersions::getInstallPath('laravel/framework') ?? throw new RuntimeException('Laravel test dependencies are not installed.'), 2).'/autoload.php';
        $script = 'require '.var_export($autoload, true).';'.<<<'PHP'
$app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
if ($kernel->call('config:cache') !== 0 || $kernel->call('migrate', ['--force' => true]) !== 0) {
    throw new RuntimeException('Lean Content cache or migration failed.');
}
$app->make(Nvl\Content\Services\ContentDefinitions::class)->sync(Nvl\Support\Enums\SystemActor::Background);
echo json_encode([
    'cached' => is_file($app->getCachedConfigPath()),
    'healthy' => $app->make(Nvl\Content\Services\ContentDoctor::class)->inspect()['healthy'],
    'media_loaded' => class_exists('Nvl\Media\Models\MediaAssociation', false),
    'media_provider' => isset($app->getLoadedProviders()['Nvl\Media\Providers\MediaServiceProvider']),
], JSON_THROW_ON_ERROR);
PHP;
        $process = new Process([PHP_BINARY, '-r', $script], $directory, [
            'APP_ENV' => 'testing', 'APP_KEY' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $directory.'/database/database.sqlite',
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        ]);
        $process->mustRun();
        expect(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))
            ->toBe(['cached' => true, 'healthy' => true, 'media_loaded' => false, 'media_provider' => false]);
    } finally {
        $files->deleteDirectory($directory);
    }
});
