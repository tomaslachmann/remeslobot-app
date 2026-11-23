@use('App\Http\Input\CustomerMessageText')
@use('App\Domain\CustomerPortal\Quotes\Steps\Accept\AcceptanceCode')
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
        {{-- Nabídky (#274): obsah poslední odeslané verze, dotaz a přijetí. Formuláře jdou POST bez `action`
             na tutéž adresu, token v HTML není (ADR 0047). Přijetí nese verzi, kterou stránka ukázala; „Přijímám“
             nejdřív pošle kód z SMS, s čekajícím kódem stránka ukáže jeho pole a formulář s klíčem, na který je vázaný. --}}
        @foreach ($page->quotes as $quote)
            <section>
                <h2>{{ __('portal.quote.title') }}</h2>
                <table>
                    @foreach ($quote->lines as $line)
                        <tr><td>{{ $line['name'] }}</td><td>{{ $line['quantity'] }}</td><td>{{ $line['amount'] }}</td></tr>
                    @endforeach
                </table>
                <p>{{ $quote->total !== null ? __('portal.quote.total', ['amount' => $quote->total]) : __('portal.quote.no_total') }}</p>
                @if ($quote->validUntil !== null)
                    <p>{{ __('portal.quote.valid_until', ['date' => $quote->validUntil]) }}</p>
                @endif
                @if ($quote->state !== null)
                    <p>{{ __('portal.quote.state.'.$quote->state) }}</p>
                @endif
                @if ($quote->acceptKey !== null)
                    <form method="post">
                        <input type="hidden" name="step" value="accept">
                        <input type="hidden" name="subject" value="{{ $quote->revisionId }}">
                        <input type="hidden" name="key" value="{{ $quote->acceptKey }}">
                        <p>{{ __('portal.quote.accept.code_sent') }}</p>
                        <label for="code-{{ $quote->acceptKey }}">{{ __('portal.quote.accept.code') }}</label>
                        <input id="code-{{ $quote->acceptKey }}" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="{{ AcceptanceCode::DIGITS }}" required>
                        <button type="submit">{{ __('portal.quote.accept.confirm') }}</button>
                    </form>
                @endif
                @if ($quote->requestKey !== null)
                    <form method="post">
                        <input type="hidden" name="step" value="request_code">
                        <input type="hidden" name="subject" value="{{ $quote->revisionId }}">
                        <input type="hidden" name="key" value="{{ $quote->requestKey }}">
                        @if ($quote->acceptKey === null)
                            <p>{{ __('portal.quote.accept.hint') }}</p>
                        @endif
                        <button type="submit">{{ __($quote->acceptKey === null ? 'portal.quote.accept.send' : 'portal.quote.accept.resend') }}</button>
                    </form>
                @endif
                <h3>{{ __('portal.quote.question.title') }}</h3>
                <form method="post">
                    <input type="hidden" name="step" value="ask">
                    <input type="hidden" name="subject" value="{{ $quote->quoteId }}">
                    <input type="hidden" name="key" value="{{ $quote->questionKey }}">
                    <label for="question-{{ $quote->questionKey }}">{{ __('portal.quote.question.label') }}</label>
                    <textarea id="question-{{ $quote->questionKey }}" name="text" maxlength="{{ CustomerMessageText::MAX_LENGTH }}" required>{{ ($draft['subject'] ?? null) === $quote->quoteId ? $draft['text'] : '' }}</textarea>
                    <button type="submit">{{ __('portal.quote.question.send') }}</button>
                </form>
            </section>
        @endforeach
        <p>{{ $page->assistantSignature }}</p>
    </main>
    <footer>Remeslobot</footer>
</body>
</html>
