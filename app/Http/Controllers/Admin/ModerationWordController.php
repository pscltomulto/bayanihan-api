<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ModerationAction;
use App\Enums\ModerationLanguage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ModerationReasonRequest;
use App\Http\Requests\Admin\StoreModerationWordRequest;
use App\Http\Requests\Admin\UpdateModerationWordRequest;
use App\Models\AdminUser;
use App\Models\ModerationWord;
use App\Services\Admin\ReferenceDataService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ModerationWordController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/ModerationWords/Index', [
            'words' => ModerationWord::query()->orderBy('language')->orderBy('word')->get()->map(fn (ModerationWord $word) => [
                'id' => $word->id,
                'word' => $word->word,
                'language' => $word->language->value,
                'action' => $word->action->value,
            ])->all(),
            'languages' => array_column(ModerationLanguage::cases(), 'value'),
            'actions' => array_column(ModerationAction::cases(), 'value'),
        ]);
    }

    public function store(StoreModerationWordRequest $request, ReferenceDataService $service): RedirectResponse
    {
        $service->addWord(
            $this->staff($request),
            $request->string('word')->toString(),
            ModerationLanguage::from($request->string('language')->toString()),
            ModerationAction::from($request->string('action')->toString()),
            $request->string('reason')->toString(),
        );

        return redirect()->back()->with('flash.success', 'Word added. New posts and messages are checked against it from now on.');
    }

    public function update(UpdateModerationWordRequest $request, string $word, ReferenceDataService $service): RedirectResponse
    {
        $service->changeWord(
            $this->staff($request),
            ModerationWord::query()->findOrFail((int) $word),
            ModerationAction::from($request->string('action')->toString()),
            $request->string('reason')->toString(),
        );

        return redirect()->back()->with('flash.success', 'Word changed.');
    }

    public function destroy(ModerationReasonRequest $request, string $word, ReferenceDataService $service): RedirectResponse
    {
        $service->deleteWord($this->staff($request), ModerationWord::query()->findOrFail((int) $word), $request->string('reason')->toString());

        return redirect()->back()->with('flash.success', 'Word removed.');
    }

    private function staff(Request $request): AdminUser
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');

        return $staff;
    }
}
