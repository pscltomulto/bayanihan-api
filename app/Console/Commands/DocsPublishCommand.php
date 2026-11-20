<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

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
        try {
            $generated = $this->call('scribe:generate', ['--force' => true]);
        } catch (CommandNotFoundException) {
            return $this->refuse('scribe:generate is not installed (Scribe is a dev dependency).');
        }

        if ($generated !== self::SUCCESS) {
            return $this->refuse('scribe:generate failed.');
        }

        $outputs = [];

        foreach (['openapi.yaml', 'collection.json'] as $file) {
            $contents = Storage::disk('local')->get("scribe/{$file}");

            if ($contents === null || trim($contents) === '') {
                return $this->refuse("Scribe wrote no {$file}.");
            }

            if (! $this->parses($file, $contents)) {
                return $this->refuse("Scribe's {$file} does not parse.");
            }

            $outputs[$file] = $contents;
        }

        $target = base_path('docs/api');
        File::ensureDirectoryExists($target);

        foreach ($outputs as $file => $contents) {
            File::put("{$target}/{$file}", $contents);
            $this->info("Wrote docs/api/{$file}");
        }

        return self::SUCCESS;
    }

    private function parses(string $file, string $contents): bool
    {
        if ($file === 'collection.json') {
            return is_array(json_decode($contents, true));
        }

        try {
            return is_array(Yaml::parse($contents));
        } catch (ParseException) {
            return false;
        }
    }

    private function refuse(string $reason): int
    {
        $this->error("{$reason} docs/api/ was not changed.");

        return self::FAILURE;
    }
}
