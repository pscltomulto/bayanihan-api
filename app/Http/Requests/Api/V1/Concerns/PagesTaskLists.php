<?php

namespace App\Http\Requests\Api\V1\Concerns;

/**
 * per_page and cursor of the task lists (feed, /me/tasks, /me/jobs, /me/applications).
 */
trait PagesTaskLists
{
    /**
     * @return array<string, list<string>>
     */
    protected function pagingRules(): array
    {
        return [
            'per_page' => ['nullable', 'integer', 'between:1,50'],
            'cursor' => ['nullable', 'string', 'max:512'],
        ];
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? 20);
    }

    public function cursor(): ?string
    {
        return $this->validated('cursor');
    }
}
