<!doctype html>
<html lang="cs">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $profile->name }}</title>
</head>
<body>
    @php($received = 'Zpráva byla přijata.')
    <main>
        <h1>{{ $profile->name }}</h1>
        @if ($profile->trade !== null)
            <p>Obor: {{ $profile->trade }}</p>
        @endif
        @if ($profile->region !== null)
            <p>Působnost: {{ $profile->region }}</p>
        @endif
        @if ($sent)
            {{-- S živým spojením vidí zákazník svou zprávu v rozhovoru; potvrzení je jen bez JS a bez spojení (klient ho ukáže). --}}
            @if ($gateway !== '')
                <noscript><p role="status">{{ $received }}</p></noscript>
                <p id="storefront-received" role="status" hidden>{{ $received }}</p>
            @else
                <p role="status">{{ $received }}</p>
            @endif
        @endif
        @if ($error !== null)
            <p role="alert">{{ $error }}</p>
        @endif
        @if ($gateway !== '')
            <section id="storefront-live" data-slug="{{ $slug }}" data-gateway="{{ $gateway }}" data-assistant="{{ $assistantName }}" data-send="{{ route('storefront.send', ['slug' => $slug]) }}" data-token="{{ $token }}">
                <div id="storefront-replies" role="log" aria-label="Odpovědi"></div>
                <p id="storefront-typing" role="status"></p>
            </section>
            <script src="{{ rtrim($gateway, '/') }}/storefront-client.js" defer></script>
        @endif
        <form method="post" action="{{ route('storefront.send', ['slug' => $slug]) }}">
            <input type="hidden" name="_token" value="{{ $token }}">
            <label for="text">Zpráva</label>
            <textarea id="text" name="text" rows="5" maxlength="{{ $maxText }}" required>{{ $draft }}</textarea>
            <button type="submit">Odeslat</button>
        </form>
    </main>
    <footer>Remeslobot · Odpovídá AI.</footer>
</body>
</html>
