<?php

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Console\Input\InputOption;

/*
| Fix round 1 (10b), K2: docs:publish never overwrites docs/api/ with a
| missing, empty or broken Scribe output. scribe:generate is replaced by a
| fake that writes (or does not write) the Scribe output on a faked local
| disk, so the committed docs/api/ files are only ever compared, never
| changed by a passing run.
*/

const DOCS_PUBLISH_FILES = ['openapi.yaml', 'collection.json'];

beforeEach(function () {
    Storage::fake('local');

    $this->docsBefore = [];
    foreach (DOCS_PUBLISH_FILES as $file) {
        $this->docsBefore[$file] = file_get_contents(base_path("docs/api/{$file}"));
    }
});

afterEach(function () {
    foreach ($this->docsBefore as $file => $contents) {
        file_put_contents(base_path("docs/api/{$file}"), $contents);
    }
});

/**
 * @param  Closure(): int  $handle
 */
function fakeScribeGenerate(Closure $handle): void
{
    $command = new class($handle) extends Command
    {
        protected $name = 'scribe:generate';

        public function __construct(private Closure $run)
        {
            parent::__construct();
            $this->getDefinition()->addOption(new InputOption('force', null, InputOption::VALUE_NONE));
        }

        public function handle(): int
        {
            return ($this->run)();
        }
    };

    app(Kernel::class)->registerCommand($command);
}

/**
 * @param  array<string, string>  $files
 */
function fakeScribeOutput(array $files): void
{
    fakeScribeGenerate(function () use ($files) {
        foreach ($files as $name => $contents) {
            Storage::disk('local')->put("scribe/{$name}", $contents);
        }

        return Command::SUCCESS;
    });
}

function expectDocsUnchanged(): void
{
    foreach (test()->docsBefore as $file => $contents) {
        expect(file_get_contents(base_path("docs/api/{$file}")))->toBe($contents, "docs/api/{$file} was changed");
    }
}

it('fails and leaves docs/api alone when scribe:generate is not installed', function () {
    fakeScribeGenerate(fn () => throw new CommandNotFoundException('Command "scribe:generate" is not defined.'));

    $this->artisan('docs:publish')
        ->expectsOutputToContain('scribe:generate is not installed (Scribe is a dev dependency). docs/api/ was not changed')
        ->assertFailed();

    expectDocsUnchanged();
});

it('fails and leaves docs/api alone when scribe:generate fails', function () {
    fakeScribeGenerate(fn () => Command::FAILURE);

    $this->artisan('docs:publish')->assertFailed();

    expectDocsUnchanged();
});

it('fails and leaves docs/api alone when the Scribe output is missing', function () {
    fakeScribeOutput(['openapi.yaml' => "openapi: 3.0.3\npaths: {}\n"]);

    $this->artisan('docs:publish')
        ->expectsOutputToContain('collection.json')
        ->assertFailed();

    expectDocsUnchanged();
});

it('fails and leaves docs/api alone when a Scribe output file is empty', function (string $empty) {
    $files = ['openapi.yaml' => "openapi: 3.0.3\npaths: {}\n", 'collection.json' => '{"info": {}, "item": []}'];
    $files[$empty] = '';
    fakeScribeOutput($files);

    $this->artisan('docs:publish')
        ->expectsOutputToContain($empty)
        ->assertFailed();

    expectDocsUnchanged();
})->with(DOCS_PUBLISH_FILES);

it('fails and leaves docs/api alone when the OpenAPI output is not YAML', function () {
    fakeScribeOutput(['openapi.yaml' => "openapi: [3.0.3\n  paths: {", 'collection.json' => '{"info": {}, "item": []}']);

    $this->artisan('docs:publish')
        ->expectsOutputToContain('openapi.yaml')
        ->assertFailed();

    expectDocsUnchanged();
});

it('fails and leaves docs/api alone when the Postman output is not JSON', function () {
    fakeScribeOutput(['openapi.yaml' => "openapi: 3.0.3\npaths: {}\n", 'collection.json' => '{"info": {}, "item": [']);

    $this->artisan('docs:publish')
        ->expectsOutputToContain('collection.json')
        ->assertFailed();

    expectDocsUnchanged();
});

it('copies valid Scribe output to docs/api', function () {
    fakeScribeOutput(['openapi.yaml' => "openapi: 3.0.3\npaths: {}\n", 'collection.json' => '{"info": {}, "item": []}']);

    $this->artisan('docs:publish')->assertSuccessful();

    expect(file_get_contents(base_path('docs/api/openapi.yaml')))->toBe("openapi: 3.0.3\npaths: {}\n")
        ->and(json_decode((string) file_get_contents(base_path('docs/api/collection.json')), true))->toMatchArray(['item' => []]);
});
