<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'Laravel Wrapped')</title>
    <link rel="stylesheet" href="{{ route('wrapped.asset', ['file' => 'wrapped.css', 'v' => $assets ?? '1']) }}">
    <script src="{{ route('wrapped.asset', ['file' => 'wrapped.js', 'v' => $assets ?? '1']) }}" defer></script>
</head>
<body class="wrapped">
@yield('content')
</body>
</html>
