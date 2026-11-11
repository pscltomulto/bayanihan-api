<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CategoryRequest extends FormRequest
{
    /**
     * Creating needs every field; an edit sends only what changes and never the key.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $present = $creating ? 'required' : 'sometimes';

        return [
            'key' => $creating ? ['required', 'string', 'max:32', 'regex:/\A[a-z][a-z0-9_]*\z/', Rule::unique('categories', 'key')] : ['prohibited'],
            'label_en' => [$present, 'string', 'max:40'],
            'label_fil' => [$present, 'string', 'max:40'],
            'icon' => [$present, 'string', 'max:40'],
            'sort' => [$present, 'integer', 'between:0,65535'],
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

        if (array_key_exists('sort', $fields)) {
            $fields['sort'] = (int) $fields['sort'];
        }

        if (array_key_exists('active', $fields)) {
            $fields['active'] = filter_var($fields['active'], FILTER_VALIDATE_BOOLEAN);
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'key.regex' => 'The key is lower-case letters, digits and underscores, starting with a letter.',
        ];
    }
}
