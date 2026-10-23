<?php

namespace App\Http\Requests\Api\V1;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

class RequestOtpRequest extends FormRequest
{
    /**
     * The X-Device-Id header is validated as device_id.
     */
    protected function prepareForValidation(): void
    {
        $this->merge(['device_id' => $this->header('X-Device-Id')]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:'.PhoneNumber::PATTERN],
            'device_id' => ['required', 'string', 'min:8', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['phone.regex' => 'Enter a Philippine mobile number, e.g. 09171234567.'];
    }

    public function phone(): string
    {
        return (string) PhoneNumber::normalize($this->validated('phone'));
    }

    public function deviceId(): string
    {
        return $this->validated('device_id');
    }
}
