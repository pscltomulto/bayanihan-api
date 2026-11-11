<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CategoryRequest;
use App\Models\AdminUser;
use App\Models\Category;
use App\Services\Admin\ReferenceDataService;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/Categories/Index', [
            'categories' => Category::query()->withCount('tasks')->orderBy('sort')->orderBy('key')->get()->map(fn (Category $category) => [
                'key' => $category->key,
                'label_en' => $category->label_en,
                'label_fil' => $category->label_fil,
                'icon' => $category->icon,
                'sort' => $category->sort,
                'active' => $category->active,
                'tasks_count' => (int) $category->getAttribute('tasks_count'),
            ])->all(),
        ]);
    }

    public function store(CategoryRequest $request, ReferenceDataService $service): RedirectResponse
    {
        /** @var array{key: string, label_en: string, label_fil: string, icon: string, sort: int, active: bool} $fields */
        $fields = $request->fields();
        $service->createCategory($this->staff($request), $fields, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Category added. New tasks can use it now.');
    }

    public function update(CategoryRequest $request, string $category, ReferenceDataService $service): RedirectResponse
    {
        $service->updateCategory(
            $this->staff($request),
            Category::query()->where('key', $category)->firstOrFail(),
            $request->fields(),
            $request->string('reason')->toString(),
        );

        return redirect()->back()->with('flash.success', 'Category saved. Tasks already posted keep their category.');
    }

    private function staff(CategoryRequest $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }
}
