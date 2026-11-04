<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\HasQueryParameters;
use App\Http\Requests\Api\V1\Concerns\PagesTaskLists;
use Illuminate\Foundation\Http\FormRequest;

class NotificationListRequest extends FormRequest
{
    use HasQueryParameters;
    use PagesTaskLists;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'unread' => ['nullable', 'boolean'],
        ] + $this->pagingRules();
    }

    public function unreadOnly(): bool
    {
        return $this->boolean('unread');
    }
}
