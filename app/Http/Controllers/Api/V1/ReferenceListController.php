<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\BarangayResource;
use App\Http\Resources\V1\CategoryResource;
use App\Models\Barangay;
use App\Models\Category;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * @group Reference lists
 *
 * The active barangays and task categories, for pickers and filters. Each is
 * the whole list in one response, not paginated (decision 0012). Responses are
 * `Cache-Control: private, no-cache` with a weak `ETag`; send it back in
 * `If-None-Match` to get a 304 with no body while the list is unchanged.
 */
class ReferenceListController extends Controller
{
    /**
     * List barangays
     *
     * The active barangays, ordered by name. Each key is accepted by
     * `PATCH /me` (barangay), `POST /tasks` (barangay) and the feed filter.
     *
     * @authenticated
     *
     * @header If-None-Match W/"3f0c1d6a9b2e4f5a7c8d9e0f1a2b3c4d5e6f7a8b"
     *
     * @response 200 {"data": [{"key": "bagacay", "name": "Bagacay"}, {"key": "bajumpandan", "name": "Bajumpandan"}, {"key": "candau-ay", "name": "Candau-ay"}, {"key": "piapi", "name": "Piapi"}, {"key": "poblacion-1", "name": "Poblacion 1"}]}
     * @response 304 scenario="Unchanged since the ETag sent in If-None-Match"
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     * @response 403 {"message": "This account is closed.", "code": "ACCOUNT_CLOSED", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function barangays(Request $request): JsonResponse
    {
        $barangays = Barangay::query()->where('active', true)->orderBy('name')->orderBy('key')->get();

        return $this->conditional($request, BarangayResource::collection($barangays)->resolve($request));
    }

    /**
     * List categories
     *
     * The active task categories in display order, labelled in the user's
     * language (the ETag changes with it). Each key is accepted by
     * `PUT /me/skills`, `POST /tasks` (category) and the feed filter.
     *
     * @authenticated
     *
     * @header If-None-Match W/"3f0c1d6a9b2e4f5a7c8d9e0f1a2b3c4d5e6f7a8b"
     *
     * @response 200 {"data": [{"key": "house_cleaning", "label": "Paglilinis ng bahay", "icon": "cleaning_services"}, {"key": "laundry", "label": "Paglalaba", "icon": "local_laundry_service"}, {"key": "errands_delivery", "label": "Utos at padala", "icon": "delivery_dining"}, {"key": "others", "label": "Iba pa", "icon": "more_horiz"}]}
     * @response 304 scenario="Unchanged since the ETag sent in If-None-Match"
     * @response 401 {"message": "Unauthenticated.", "code": "UNAUTHENTICATED", "errors": {}}
     * @response 403 {"message": "This account is closed.", "code": "ACCOUNT_CLOSED", "errors": {}}
     * @response 429 {"message": "Too many requests.", "code": "TOO_MANY_REQUESTS", "errors": {"retry_after": 60}}
     */
    public function categories(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $categories = Category::query()->where('active', true)->orderBy('sort')->orderBy('key')->get();

        return $this->conditional($request, $categories->map(fn (Category $category) => (new CategoryResource($category, $user->language))->resolve($request))->all());
    }

    /**
     * @param  array<int, mixed>  $items
     */
    private function conditional(Request $request, array $items): JsonResponse
    {
        $response = response()->json(['data' => $items]);
        $response->setEtag(sha1((string) $response->getContent()), true);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');
        $response->isNotModified($request);

        return $response;
    }
}
