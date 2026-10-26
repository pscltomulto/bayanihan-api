<?php

namespace App\Http\Requests\Api\V1;

use App\Support\PhoneNumber;
use Illuminate\Foundation\Http\FormRequest;

class VerifyOtpRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phone' => ['required', 'string', 'regex:'.PhoneNumber::PATTERN],
            'code' => ['required', 'string', 'regex:/\A\d{6}\z/'],
            'device_name' => ['nullable', 'string', 'regex:/\A[\pL\pN ._()-]{1,40}\z/u'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a Philippine mobile number, e.g. 09171234567.',
            'code.regex' => 'The code is 6 digits.',
            'device_name.regex' => 'The device name may use letters, numbers, spaces and . _ ( ) -, at most 40 characters.',
        ];
    }

    public function phone(): string
    {
        return (string) PhoneNumber::normalize($this->validated('phone'));
    }
}
