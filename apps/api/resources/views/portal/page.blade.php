@use('App\Http\Input\CustomerMessageText')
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
            @include('portal.appointment', ['appointment' => $appointment])
        @endforeach
        {{-- Dotaz k nabídce (#274): POST bez `action` na tutéž adresu, token v HTML není (ADR 0047). --}}
        @foreach ($page->questions as $question)
            <section>
                <h2>{{ __('portal.quote.question.title') }}</h2>
                <form method="post">
                    <input type="hidden" name="step" value="ask">
                    <input type="hidden" name="subject" value="{{ $question['quote_id'] }}">
                    <input type="hidden" name="key" value="{{ $question['key'] }}">
                    <label for="question-{{ $question['key'] }}">{{ __('portal.quote.question.label') }}</label>
                    <textarea id="question-{{ $question['key'] }}" name="text" maxlength="{{ CustomerMessageText::MAX_LENGTH }}" required>{{ ($draft['subject'] ?? null) === $question['quote_id'] ? $draft['text'] : '' }}</textarea>
                    <button type="submit">{{ __('portal.quote.question.send') }}</button>
                </form>
            </section>
        @endforeach
        <p>{{ $page->assistantSignature }}</p>
    </main>
    <footer>Remeslobot</footer>
</body>
</html>
