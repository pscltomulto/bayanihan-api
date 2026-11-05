<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Dispute;
use App\Support\Settings;
use Illuminate\Auth\Access\Response;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;

class StoreDisputeEvidenceRequest extends FormRequest
{
    public function authorize(): Response
    {
        /** @var Dispute $dispute */
        $dispute = $this->route('dispute');

        return Gate::inspect('evidence', $dispute);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'photos' => ['required', 'array', 'min:1', 'max:'.(int) Settings::get('limits.max_dispute_photos')],
            'photos.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
        ];
    }

    /**
     * @return list<UploadedFile>
     */
    public function photos(): array
    {
        return array_values(array_filter((array) $this->file('photos', []), fn ($file) => $file instanceof UploadedFile));
    }
}
