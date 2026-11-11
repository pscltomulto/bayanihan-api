<?php

namespace App\Http\Requests\Admin;

use App\Enums\ModerationAction;
use App\Enums\ModerationLanguage;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreModerationWordRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'word' => ['required', 'string', 'max:80', Rule::unique('moderation_words', 'word')->where('language', $this->string('language')->toString())],
            'language' => ['required', Rule::enum(ModerationLanguage::class)],
            'action' => ['required', Rule::enum(ModerationAction::class)],
            'reason' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'word.unique' => 'This word is already on the list for that language.',
        ];
    }
}
