<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Overdue disputes</title></head>
<body style="font-family: sans-serif; color: #1f2937;">
<p>These disputes are past their decision due time and still need a ruling. Times are in Manila.</p>
<ul>
@foreach ($decisionOverdue as $row)
    <li>{{ $row['title'] }} &mdash; dispute {{ $row['ulid'] }} &mdash; decision due {{ $row['due'] }}</li>
@endforeach
</ul>
@if ($responseOverdue !== [])
<p>Still awaiting the worker's response past the response due time:</p>
<ul>
@foreach ($responseOverdue as $row)
    <li>{{ $row['title'] }} &mdash; dispute {{ $row['ulid'] }} &mdash; response due {{ $row['due'] }}</li>
@endforeach
</ul>
@endif
<p>Nothing has been decided automatically. Rule on each from the disputes queue in the admin console.</p>
</body>
</html>
