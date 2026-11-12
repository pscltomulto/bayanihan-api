<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>FAKE checkout</title>
    <style>
        body { margin: 0; font-family: system-ui, sans-serif; background: #f5f5f4; color: #1c1917; }
        .banner { background: #b91c1c; color: #fff; text-align: center; padding: 20px 16px; font-size: 24px; font-weight: 800; letter-spacing: .04em; }
        main { max-width: 420px; margin: 32px auto; padding: 0 16px; }
        .card { background: #fff; border: 1px solid #e7e5e4; border-radius: 12px; padding: 24px; }
        .amount { font-size: 32px; font-weight: 700; margin: 4px 0 16px; font-variant-numeric: tabular-nums; }
        .muted { color: #57534e; font-size: 14px; margin: 0; word-break: break-all; }
        .done { background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 8px; padding: 12px; margin-bottom: 16px; }
        .error { color: #b91c1c; font-size: 14px; }
        form { display: flex; gap: 8px; margin-top: 24px; }
        button { flex: 1; padding: 12px; border-radius: 8px; border: 1px solid #d6d3d1; background: #fff; font-size: 16px; font-weight: 600; cursor: pointer; }
        button.pay { background: #15803d; border-color: #15803d; color: #fff; }
    </style>
</head>
<body>
    <div class="banner">FAKE — no real money</div>
    <main>
        <div class="card">
            @if (session('fake_gateway_outcome'))
                <p class="done">Sent: {{ session('fake_gateway_outcome') }}. The fake provider is calling the app's webhook; go back to the app.</p>
            @endif
            <p class="muted">Amount to pay ({{ $channel }})</p>
            <p class="amount">₱{{ $amount }}</p>
            <p class="muted">Checkout {{ $ref }}</p>
            @error('outcome')
                <p class="error">{{ $message }}</p>
            @enderror
            <form method="post" action="{{ $action }}">
                @csrf
                <button class="pay" name="outcome" value="pay">Pay</button>
                <button name="outcome" value="fail">Fail</button>
                <button name="outcome" value="cancel">Cancel</button>
            </form>
        </div>
    </main>
</body>
</html>
