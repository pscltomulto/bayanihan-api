<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Requests\Api\V1\Concerns\ChecksFreeText;
use App\Models\Application;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreApplicationMessageRequest extends FormRequest
{
    use ChecksFreeText;

    public function authorize(): Response
    {
        /** @var Application $application */
        $application = $this->route('application');

        return Gate::inspect('message', $application);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', ...$this->textRules(), 'max:300'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            '*.not_regex' => 'Remove the invisible characters (zero-width spaces, direction controls) from the :attribute.',
        ];
    }
}
