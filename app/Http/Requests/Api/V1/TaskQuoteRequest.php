<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class TaskQuoteRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'points' => ['required', 'integer', 'min:1', 'max:1000000'],
        ];
    }

    /**
     * Tells Scribe these rules are query parameters; the controller docblock
     * describes them.
     *
     * @return array<string, mixed>
     */
    public function queryParameters(): array
    {
        return [];
    }
}
