<?php

namespace App\Http\Requests\Api\V1\Concerns;

use Closure;

trait ChecksFreeText
{
    /**
     * Free text must be valid UTF-8 (so the keyword filter can't be skipped) and
     * free of invisible characters that hide or reorder text: every format
     * character except the zero-width joiner, and the Hangul fillers. The joiner
     * and variation selectors (not format characters) stay, so emoji sequences work.
     *
     * @return list<mixed>
     */
    protected function textRules(): array
    {
        return [
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
                    $fail('The :attribute must be valid UTF-8 text.');
                }
            },
            'not_regex:/[^\P{Cf}\x{200D}]|[\x{115F}\x{1160}\x{3164}\x{FFA0}]/u',
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function freeTextMessages(): array
    {
        return [
            '*.not_regex' => 'Remove the invisible characters (zero-width spaces, direction controls) from the :attribute.',
        ];
    }
}
