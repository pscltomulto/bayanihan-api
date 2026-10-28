<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ApplicationStatus;
use App\Http\Requests\Api\V1\Concerns\HasQueryParameters;
use App\Http\Requests\Api\V1\Concerns\PagesTaskLists;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MyApplicationListRequest extends FormRequest
{
    use HasQueryParameters;
    use PagesTaskLists;

    /**
     * @var array<string, list<ApplicationStatus>>
     */
    private const GROUPS = [
        'active' => [ApplicationStatus::Pending, ApplicationStatus::Accepted],
        'closed' => [ApplicationStatus::NotSelected, ApplicationStatus::Withdrawn, ApplicationStatus::Expired, ApplicationStatus::Released],
    ];

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(array_keys(self::GROUPS))],
        ] + $this->pagingRules();
    }

    /**
     * @return list<ApplicationStatus>|null null for every status
     */
    public function statuses(): ?array
    {
        $group = $this->validated('status');

        return $group === null ? null : self::GROUPS[$group];
    }
}
