<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title inertia>Bayanihan Admin</title>
        @vite(['resources/js/admin.js'])
        @inertiaHead
    </head>
    <body class="bg-canvas text-ink antialiased">
        @inertia
    </body>
</html>
