<?php

namespace App\Http\Controllers\Admin;

use App\Enums\AdminAbility;
use App\Enums\VerificationRejectReason;
use App\Enums\VerificationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveVerificationRequest;
use App\Http\Requests\Admin\RejectVerificationRequest;
use App\Http\Resources\Admin\VerificationQueueItemResource;
use App\Http\Resources\Admin\VerificationReviewResource;
use App\Models\AdminUser;
use App\Models\User;
use App\Models\Verification;
use App\Services\Admin\AdminGate;
use App\Services\Admin\AdminLogger;
use App\Services\ConsentService;
use App\Services\VerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The ID queue (pending, oldest first, 24-hour target) and the review page,
 * addressed by the user's ulid: the page shows their latest verification
 * and the earlier attempts.
 */
class VerificationController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request): Response
    {
        $page = Verification::query()
            ->where('status', VerificationStatus::Pending)
            ->with(['user' => fn ($query) => $query->withTrashed()->with('barangay')])
            ->orderBy('created_at')
            ->orderBy('id')
            ->cursorPaginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('Admin/Verifications/Index', [
            'verifications' => [
                'data' => VerificationQueueItemResource::collection($page->items())->resolve($request),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
        ]);
    }

    public function show(Request $request, User $user, AdminGate $gate, AdminLogger $logger, ConsentService $consents): Response
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $verifications = $user->verifications()->orderByDesc('id')->get();
        $latest = $verifications->first() ?? abort(404);
        $latest->setRelation('user', $user);
        $ownAccount = $gate->isSelf($staff, $latest);
        $pending = ! $ownAccount && $latest->status === VerificationStatus::Pending;
        $showStored = $pending && VerificationService::comparesIdentity($latest, $user);
        $dormant = $pending && VerificationService::isDormantFirstCheck($latest, $user);

        if (! $ownAccount) {
            $logger->view($staff, $latest, match (true) {
                $showStored => 'Opened the ID review (re-verification: stored legal name and birth date shown)',
                $dormant => 'Opened the ID review ('.VerificationService::DORMANT_NOTE.')',
                default => 'Opened the ID review',
            });
        }

        $idConsent = $consents->idConsentFor($latest);

        return Inertia::render('Admin/Verifications/Show', [
            'user' => [
                'ulid' => $user->ulid,
                'display_name' => $user->display_name,
                'phone' => $user->phone,
                'barangay' => $user->barangay?->name,
                'tier' => $user->tier->value,
                'status' => $user->status->value,
                'joined_at' => $user->created_at?->toIso8601ZuluString(),
            ],
            'verification' => (new VerificationReviewResource($latest, showImages: ! $ownAccount))->resolve($request),
            'attempts' => $verifications->slice(1)->map(fn (Verification $attempt) => [
                'status' => $attempt->status->value,
                'reject_reason' => $attempt->reject_reason?->value,
                'submitted_at' => $attempt->created_at?->toIso8601ZuluString(),
                'reviewed_at' => $attempt->reviewed_at?->toIso8601ZuluString(),
            ])->values()->all(),
            'own_account' => $ownAccount,
            'id_consent' => $idConsent === null ? null : ['version' => $idConsent->version, 'given_at' => $idConsent->accepted_at->toIso8601ZuluString()],
            'stored_identity' => $showStored ? [
                'legal_name' => $user->legal_name,
                'birth_date' => $user->birth_date?->format('Y-m-d'),
            ] : null,
            // Owner decision O7: the amount held is for staff who see money; moderators get the label only.
            'dormant' => $dormant ? ['points' => $gate->allows($staff, AdminAbility::MoneyView) ? VerificationService::pointsHeld($user) : null] : null,
            'reject_reasons' => array_map(fn (VerificationRejectReason $reason) => $reason->value, VerificationRejectReason::cases()),
        ]);
    }

    public function approve(ApproveVerificationRequest $request, User $user, VerificationService $service): RedirectResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $verification = $service->approve($this->reviewed($request, $user), $staff, $request->string('legal_name')->toString(), $request->string('birth_date')->toString());

        return redirect()->back()->with('flash.success', $verification->status === VerificationStatus::Approved
            ? "{$user->display_name} is now ID verified."
            : "Not approved: {$verification->reject_reason?->value}. The user has been told.");
    }

    public function reject(RejectVerificationRequest $request, User $user, VerificationService $service): RedirectResponse
    {
        /** @var AdminUser $staff */
        $staff = $request->user('admin');
        $service->reject($this->reviewed($request, $user), $staff, $request->enum('reason', VerificationRejectReason::class) ?? abort(422));

        return redirect()->back()->with('flash.success', 'ID check rejected. The user has been told.');
    }

    /**
     * The verification the reviewer's page showed; a stale page whose row was
     * decided meanwhile is then refused as not pending instead of acting on a
     * newer submission the reviewer never saw.
     */
    private function reviewed(Request $request, User $user): Verification
    {
        return $user->verifications()->whereKey($request->integer('verification_id'))->firstOrFail();
    }
}
