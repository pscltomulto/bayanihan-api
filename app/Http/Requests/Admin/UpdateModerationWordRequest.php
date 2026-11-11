<?php

namespace App\Http\Requests\Admin;

use App\Enums\ModerationAction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateModerationWordRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'action' => ['required', Rule::enum(ModerationAction::class)],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }
}
