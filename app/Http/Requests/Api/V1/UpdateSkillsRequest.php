<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSkillsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'categories' => ['present', 'array', 'list', 'max:5'],
            'categories.*' => ['string', 'distinct', Rule::exists('categories', 'key')->where('active', true)],
        ];
    }
}
