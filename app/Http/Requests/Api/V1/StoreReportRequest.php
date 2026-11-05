<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\ReportReason;
use App\Http\Requests\Api\V1\Concerns\ChecksFreeText;
use App\Services\ReportService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReportRequest extends FormRequest
{
    public const DETAILS_MAX = 500;

    use ChecksFreeText;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', Rule::in(ReportService::TYPES)],
            'target' => ['required', 'string', 'ulid'],
            'reason' => ['required', 'string', Rule::enum(ReportReason::class)],
            'details' => ['nullable', 'string', ...$this->textRules(), 'max:'.self::DETAILS_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return $this->freeTextMessages();
    }

    public function type(): string
    {
        return (string) $this->validated('type');
    }

    public function target(): string
    {
        return (string) $this->validated('target');
    }

    public function reason(): ReportReason
    {
        return ReportReason::from((string) $this->validated('reason'));
    }

    public function details(): ?string
    {
        $details = $this->validated('details');

        return is_string($details) && $details !== '' ? $details : null;
    }
}
