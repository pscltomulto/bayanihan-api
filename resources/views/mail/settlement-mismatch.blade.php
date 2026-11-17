<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Settlement check</title></head>
<body style="font-family: sans-serif; color: #1f2937;">
<p>The settlement check for {{ $day }} (Manila) against the {{ $provider }} provider's report found something to look at.</p>
<table cellpadding="4" style="border-collapse: collapse;">
    <tr><th align="left"></th><th align="right">Ours</th><th align="right">Provider</th></tr>
    <tr><td>Cash-ins</td><td align="right">{{ $pesos($comparison['totals']['cash_in']['ours']) }}</td><td align="right">{{ $pesos($comparison['totals']['cash_in']['theirs']) }}</td></tr>
    <tr><td>Payouts</td><td align="right">{{ $pesos($comparison['totals']['payout']['ours']) }}</td><td align="right">{{ $pesos($comparison['totals']['payout']['theirs']) }}</td></tr>
</table>
@if ($comparison['mismatches'] !== [])
<p>Differences:</p>
<ul>
@foreach ($comparison['mismatches'] as $row)
    <li>{{ $row['kind'] === 'cash_in' ? 'Cash-in' : 'Payout' }} {{ $row['ref'] }} &mdash; {{ $problems[$row['problem']] ?? $row['problem'] }} &mdash; ours {{ $pesos($row['ours']) }}, provider {{ $pesos($row['theirs']) }}</li>
@endforeach
</ul>
@endif
@if ($comparison['webhook_problems'] !== [])
<p>Provider events that need a person:</p>
<ul>
@foreach ($comparison['webhook_problems'] as $row)
    <li>{{ $row['event_type'] }} {{ $row['event_ref'] ?? '(no ref)' }} &mdash; {{ $row['error'] }} &mdash; {{ $row['attempts'] }} attempt(s)</li>
@endforeach
</ul>
@endif
<p>Nothing has been changed automatically. Open Settlements in the admin console for the day's details.</p>
</body>
</html>
