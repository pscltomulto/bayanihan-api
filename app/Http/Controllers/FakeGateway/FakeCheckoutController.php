<?php

namespace App\Http\Controllers\FakeGateway;

use App\Http\Controllers\Controller;
use App\Jobs\SendFakeWebhook;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The fake provider's hosted checkout page. Everything it shows comes from its
 * signed URL, as a real provider's page knows only its own checkout; it never
 * touches the cash-in. Pay or Fail only queues the provider's webhook.
 */
class FakeCheckoutController extends Controller
{
    public function show(Request $request, string $ref): View
    {
        return view('fake-gateway.checkout', [
            'ref' => $ref,
            'amount' => number_format($request->integer('amount') / 100, 2),
            'channel' => $request->string('channel')->toString(),
            'action' => $request->fullUrl(),
        ]);
    }

    public function submit(Request $request, string $ref): RedirectResponse
    {
        $outcome = $request->validate(['outcome' => ['required', 'string', 'in:pay,fail,cancel']])['outcome'];
        $data = ['ref' => $ref, 'amount_centavos' => $request->integer('amount'), 'channel' => $request->string('channel')->toString()];

        SendFakeWebhook::dispatch(
            $outcome === 'pay' ? 'checkout.paid' : 'checkout.failed',
            $outcome === 'pay' ? $data : $data + ['failure_code' => $outcome === 'fail' ? 'declined' : 'cancelled'],
        );

        return redirect()->to($request->fullUrl())->with('fake_gateway_outcome', $outcome);
    }
}
