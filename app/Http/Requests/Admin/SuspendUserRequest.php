<?php

namespace App\Http\Requests\Admin;

use App\Services\ReportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SuspendUserRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:255'],
            'report_type' => ['nullable', 'string', Rule::in(ReportService::TYPES)],
            'report_target' => ['nullable', 'required_with:report_type', 'string', 'max:26'],
            'fraud_flag' => ['nullable', 'string', 'size:26'],
        ];
    }
}
