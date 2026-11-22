<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $page->tradesmanName }}</title>
</head>
<body>
    <main>
        <h1>{{ $page->tradesmanName }}</h1>
        <p>Zakázka: {{ $page->jobTitle }}</p>
        @isset($notice)
            <p role="alert">{{ $notice }}</p>
        @endisset
        @foreach ($page->appointments as $appointment)
            @include('portal.appointment', ['appointment' => $appointment, 'token' => $token])
        @endforeach
        <p>{{ $page->assistantSignature }}</p>
    </main>
    <footer>Remeslobot</footer>
</body>
</html>
