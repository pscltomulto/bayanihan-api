<?php

namespace App\Http\Requests\Admin;

use App\Enums\DisputeOutcome;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The share's range (1 to points − 1) is checked by DisputeService under
 * the task lock and refused as INVALID_SPLIT.
 */
class ResolveDisputeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'outcome' => ['required', Rule::enum(DisputeOutcome::class)],
            'worker_share' => ['nullable', 'required_if:outcome,'.DisputeOutcome::Split->value, 'integer'],
            'note' => ['required', 'string', 'min:10', 'max:1000'],
            'internal_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
