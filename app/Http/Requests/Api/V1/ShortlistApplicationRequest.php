<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Application;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class ShortlistApplicationRequest extends FormRequest
{
    public function authorize(): Response
    {
        /** @var Application $application */
        $application = $this->route('application');

        return Gate::inspect('shortlist', $application);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'shortlisted' => ['required', 'boolean'],
        ];
    }
}
