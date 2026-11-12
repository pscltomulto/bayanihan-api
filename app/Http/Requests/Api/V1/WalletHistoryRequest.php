<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\HasQueryParameters;
use Illuminate\Foundation\Http\FormRequest;

class WalletHistoryRequest extends FormRequest
{
    use HasQueryParameters;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'cursor' => ['nullable', 'string', 'max:512'],
        ];
    }

    public function cursor(): ?string
    {
        return $this->validated('cursor');
    }
}
