<?php

namespace App\Http\Resources\V1;

use App\Enums\Language;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A category labelled in the user's language, with its Material symbol name.
 *
 * @property Category $resource
 */
class CategoryResource extends JsonResource
{
    public function __construct(Category $category, private readonly Language $language)
    {
        parent::__construct($category);
    }

    /**
     * @return array{key: string, label: string, icon: string}
     */
    public function toArray(Request $request): array
    {
        return ['key' => $this->resource->key, 'label' => $this->resource->label($this->language), 'icon' => $this->resource->icon];
    }
}
