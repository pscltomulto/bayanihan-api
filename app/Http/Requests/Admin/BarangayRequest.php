<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\ReferenceDataService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BarangayRequest extends FormRequest
{
    public const MAX_RADIUS_M = 20_000;

    /**
     * Creating needs every field; an edit sends only what changes and never the key.
     * The centre moves as a pair.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $present = $creating ? 'required' : 'sometimes';
        $max = self::MAX_RADIUS_M;

        return [
            'key' => $creating
                ? ['required', 'string', 'max:40', 'regex:/\A[a-z0-9]+(-[a-z0-9]+)*\z/', Rule::unique('barangays', 'key')->where('municipality', ReferenceDataService::MUNICIPALITY)]
                : ['prohibited'],
            'name' => [$present, 'string', 'max:60'],
            'lat' => [$present, 'required_with:lng', 'numeric', 'between:-90,90'],
            'lng' => [$present, 'required_with:lat', 'numeric', 'between:-180,180'],
            'radius_m' => [$present, 'integer', "between:1,{$max}"],
            'active' => [$present, 'boolean'],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fields(): array
    {
        $fields = $this->safe()->except('reason');
        $casts = ['lat' => 'float', 'lng' => 'float', 'radius_m' => 'int', 'active' => 'bool'];

        foreach ($casts as $field => $type) {
            if (array_key_exists($field, $fields)) {
                $fields[$field] = match ($type) {
                    'float' => (float) $fields[$field],
                    'int' => (int) $fields[$field],
                    'bool' => filter_var($fields[$field], FILTER_VALIDATE_BOOLEAN),
                };
            }
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'key.regex' => 'The key is lower-case letters and digits, words joined by hyphens.',
        ];
    }
}
