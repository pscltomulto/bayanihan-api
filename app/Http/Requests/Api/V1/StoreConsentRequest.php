<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ConsentKind;
use App\Services\ConsentService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreConsentRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'terms_version' => ['required', 'string', Rule::in([ConsentService::version(ConsentKind::Terms)])],
            'privacy_version' => ['required', 'string', Rule::in([ConsentService::version(ConsentKind::Privacy)])],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $stale = 'These terms have been updated. Reload and read them again.';

        return ['terms_version.in' => $stale, 'privacy_version.in' => $stale];
    }
}
