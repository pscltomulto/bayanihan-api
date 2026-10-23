<?php

namespace App\Http\Resources\V1;

use App\Enums\Language;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A skill (category) labelled in the user's language.
 *
 * @property Category $resource
 */
class SkillResource extends JsonResource
{
    public function __construct(Category $category, private readonly Language $language)
    {
        parent::__construct($category);
    }

    /**
     * @return array{key: string, label: string}
     */
    public function toArray(Request $request): array
    {
        return ['key' => $this->resource->key, 'label' => $this->resource->label($this->language)];
    }
}
