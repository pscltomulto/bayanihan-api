<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

/**
 * Regenerates the API docs and copies the OpenAPI file and the Postman
 * collection into docs/api/, where they are committed for the app developer
 * (decision 0010, Q6).
 */
class DocsPublishCommand extends Command
{
    protected $signature = 'docs:publish';

    protected $description = 'Generate the API docs and copy openapi.yaml and collection.json to docs/api/';

    public function handle(): int
    {
        if ($this->call('scribe:generate', ['--force' => true]) !== self::SUCCESS) {
            $this->error('scribe:generate failed; docs/api/ was not changed.');

            return self::FAILURE;
        }

        $target = base_path('docs/api');
        File::ensureDirectoryExists($target);

        foreach (['openapi.yaml', 'collection.json'] as $file) {
            File::put("{$target}/{$file}", (string) Storage::disk('local')->get("scribe/{$file}"));
            $this->info("Wrote docs/api/{$file}");
        }

        return self::SUCCESS;
    }
}
