<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $profile->name }}</title>
</head>
<body>
    <main>
        <h1>{{ $profile->name }}</h1>
        @if ($profile->trade !== null)
            <p>Obor: {{ $profile->trade }}</p>
        @endif
        @if ($profile->region !== null)
            <p>Působnost: {{ $profile->region }}</p>
        @endif
        @if ($sent)
            <p role="status">Zpráva byla přijata.</p>
        @endif
        @if ($error !== null)
            <p role="alert">{{ $error }}</p>
        @endif
        <form method="post" action="{{ route('storefront.send', ['slug' => $slug]) }}">
            <input type="hidden" name="_token" value="{{ $token }}">
            <label for="text">Zpráva</label>
            <textarea id="text" name="text" rows="5" maxlength="{{ $maxText }}" required></textarea>
            <button type="submit">Odeslat</button>
        </form>
    </main>
    <footer>Remeslobot · Odpovídá AI.</footer>
</body>
</html>
