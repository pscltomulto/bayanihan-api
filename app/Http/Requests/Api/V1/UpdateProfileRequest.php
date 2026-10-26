<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\Language;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Only the fields sent are changed. A tier 1 field that is already set can't
     * be blanked (decision 0003, default 2).
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User|null $user (null only when Scribe reads the rules) */
        $user = $this->user();
        $keep = fn (mixed $current) => $current === null ? 'nullable' : 'required';

        return [
            'display_name' => ['sometimes', $keep($user?->display_name), 'string', 'min:2', 'max:40'],
            'bio' => ['sometimes', $keep($user?->bio), 'string', 'max:300'],
            'language' => ['sometimes', 'required', Rule::enum(Language::class)],
            'barangay' => ['sometimes', $keep($user?->barangay_id), 'string', Rule::exists('barangays', 'key')->where('active', true)],
        ];
    }
}
