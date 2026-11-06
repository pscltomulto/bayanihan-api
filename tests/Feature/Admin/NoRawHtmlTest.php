<?php

use Symfony\Component\Finder\Finder;

/*
| Plan task 3 and decision 0007 "For Phase 8": report details, statements,
| chat, notes and admin notes are user text. No console source may render
| raw HTML: no v-html and no innerHTML anywhere under resources/js. Vue's
| {{ }} escapes, so a page that shows user text with {{ }} is safe.
*/

/**
 * @return array<string, string> relative path => contents
 */
function consoleSources(): array
{
    $files = [];

    foreach ((new Finder)->files()->in(resource_path('js'))->name(['*.vue', '*.js', '*.ts']) as $file) {
        $files[$file->getRelativePathname()] = $file->getContents();
    }

    return $files;
}

it('finds the console sources it checks', function () {
    expect(consoleSources())->toHaveKey('admin.js');
});

it('never uses v-html in any console source', function () {
    foreach (consoleSources() as $path => $source) {
        expect(preg_match('/\bv-html\b/', $source))->toBe(0, "{$path} uses v-html");
    }
});

it('never writes innerHTML or outerHTML in any console source', function () {
    foreach (consoleSources() as $path => $source) {
        expect(preg_match('/\b(innerHTML|outerHTML|insertAdjacentHTML)\b/', $source))->toBe(0, "{$path} writes raw HTML");
    }
});

it('renders report details, statements and notes on the 8a pages with text interpolation (:dataset)', function (string $page, string $field) {
    $path = resource_path("js/Pages/Admin/{$page}.vue");
    expect(file_exists($path))->toBeTrue("{$page}.vue is missing");

    $source = (string) file_get_contents($path);
    expect($source)->toContain($field)
        ->and(preg_match('/\{\{[^}]*\b'.preg_quote($field, '/').'\b[^}]*\}\}/', $source))->toBe(1, "{$page}.vue does not show {$field} with {{ }}");
})->with([
    'report details' => ['Reports/Show', 'details'],
    'poster statement' => ['Disputes/Show', 'statement_poster'],
    'worker statement' => ['Disputes/Show', 'statement_worker'],
]);
