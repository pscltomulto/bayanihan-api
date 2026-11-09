<?php

namespace App\Http\Requests\Admin;

use App\Services\Admin\UserAdminService;
use App\Services\ReportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WarnUserRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:'.UserAdminService::WARNING_MAX],
            'report_type' => ['nullable', 'string', Rule::in(ReportService::TYPES)],
            'report_target' => ['nullable', 'required_with:report_type', 'string', 'max:26'],
        ];
    }
}
