<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\BarangayRequest;
use App\Models\AdminUser;
use App\Models\Barangay;
use App\Services\Admin\ReferenceDataService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class BarangayController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/Barangays/Index', [
            'barangays' => $this->query()->withCount('tasks')->orderBy('name')->get()->map(fn (Barangay $barangay) => [
                'key' => $barangay->key,
                'name' => $barangay->name,
                'lat' => $barangay->center->latitude,
                'lng' => $barangay->center->longitude,
                'radius_m' => $barangay->radius_m,
                'active' => $barangay->active,
                'tasks_count' => (int) $barangay->getAttribute('tasks_count'),
            ])->all(),
            'max_radius_m' => BarangayRequest::MAX_RADIUS_M,
            'lat_range' => BarangayRequest::LAT_RANGE,
            'lng_range' => BarangayRequest::LNG_RANGE,
        ]);
    }

    public function store(BarangayRequest $request, ReferenceDataService $service): RedirectResponse
    {
        /** @var array{key: string, name: string, lat: float, lng: float, radius_m: int, active: bool} $fields */
        $fields = $request->fields();
        $service->createBarangay($this->staff($request), $fields, $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Barangay added. Pins inside it are accepted now.');
    }

    public function update(BarangayRequest $request, string $barangay, ReferenceDataService $service): RedirectResponse
    {
        $service->updateBarangay(
            $this->staff($request),
            $this->query()->where('key', $barangay)->firstOrFail(),
            $request->fields(),
            $request->string('reason')->toString(),
        );

        return redirect()->back()->with('flash.success', 'Barangay saved. Tasks already posted keep their barangay.');
    }

    /**
     * @return Builder<Barangay>
     */
    private function query(): Builder
    {
        return Barangay::query()->where('municipality', ReferenceDataService::MUNICIPALITY);
    }

    private function staff(BarangayRequest $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }
}
