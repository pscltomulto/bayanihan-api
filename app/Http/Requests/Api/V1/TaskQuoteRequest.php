<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\HasQueryParameters;
use Illuminate\Foundation\Http\FormRequest;

class TaskQuoteRequest extends FormRequest
{
    use HasQueryParameters;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'points' => ['required', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}
