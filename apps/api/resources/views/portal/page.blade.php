<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $profile->name }}</title>
</head>
<body>
    <main>
        <h1>{{ $profile->name }}</h1>
        <p>Zakázka: {{ $title }}</p>
        <p><a href="{{ route('storefront.show', ['slug' => $slug]) }}" rel="noreferrer">Napsat řemeslníkovi</a></p>
    </main>
    <footer>Remeslobot</footer>
</body>
</html>
