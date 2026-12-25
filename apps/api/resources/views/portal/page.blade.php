@use('App\Http\Input\CustomerMessageText')
@use('App\Domain\Quotes\Actions\DeclineQuote')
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
        {{-- Odkaz na člověka (#1881) zakázku nemá: stránka je bez řádku zakázky, jen s jeho doklady. --}}
        @if ($page->jobTitle !== null)
            <p>Zakázka: {{ $page->jobTitle }}</p>
        @endif
        @isset($notice)
            <p role="alert">{{ $notice }}</p>
        @endisset
        @foreach ($page->appointments as $appointment)
            @include('portal.appointment', ['appointment' => $appointment])
        @endforeach
        {{-- Nabídky (#274): obsah poslední odeslané verze, dotaz, přijetí a odmítnutí (#1542). Formuláře jdou POST bez `action`
             na tutéž adresu, token v HTML není (ADR 0047). Přijetí nese verzi, kterou stránka ukázala, a je jeden
             krok bez kódu (ADR 0005). PDF zobrazené verze (#2009) je dotaz na tutéž adresu jako u dokladu; bez hotového PDF se neukáže nic. --}}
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
                @if ($quote->pdfReady)
                    <p><a href="?pdf={{ $quote->revisionId }}" download>{{ __('portal.document.pdf') }}</a></p>
                @endif
                @if ($quote->acceptKey !== null)
                    <form method="post">
                        <input type="hidden" name="step" value="accept">
                        <input type="hidden" name="subject" value="{{ $quote->revisionId }}">
                        <input type="hidden" name="key" value="{{ $quote->acceptKey }}">
                        <button type="submit">{{ __('portal.quote.accept.send') }}</button>
                    </form>
                @endif
                {{-- „Odmítám“ (#1542): potvrzovací dotaz bez skriptu, formulář s nepovinným důvodem se ukáže až po rozbalení. --}}
                @if ($quote->declineKey !== null)
                    @php($declineDraft = ($draft['subject'] ?? null) === $quote->revisionId ? $draft['text'] : null)
                    <details{{ $declineDraft !== null ? ' open' : '' }}>
                        <summary>{{ __('portal.quote.decline.open') }}</summary>
                        <form method="post">
                            <input type="hidden" name="step" value="decline">
                            <input type="hidden" name="subject" value="{{ $quote->revisionId }}">
                            <input type="hidden" name="key" value="{{ $quote->declineKey }}">
                            <p>{{ __('portal.quote.decline.question') }}</p>
                            <label for="decline-{{ $quote->declineKey }}">{{ __('portal.quote.decline.reason') }}</label>
                            <textarea id="decline-{{ $quote->declineKey }}" name="reason" maxlength="{{ DeclineQuote::REASON_LIMIT }}">{{ $declineDraft ?? '' }}</textarea>
                            <button type="submit">{{ __('portal.quote.decline.send') }}</button>
                        </form>
                    </details>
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
        {{-- Vystavené doklady (#278): doklad včetně QR vždy jako v PDF, stav úhrady samostatným řádkem. PDF je dotaz na tutéž adresu, token v HTML není
             (ADR 0047). QR je SVG z vlastní knihovny ze zapečetěných platebních údajů, ne vstup zákazníka. --}}
        @foreach ($page->documents as $document)
            <section>
                <h2>{{ $document->title }}</h2>
                <p>{{ __('portal.document.number', ['number' => $document->number]) }}</p>
                <p>{{ __('portal.document.amount', ['label' => $document->amountLabel, 'amount' => $document->amount]) }}</p>
                <p>{{ __('portal.document.due', ['date' => $document->dueDate]) }}</p>
                @if ($document->state !== null)
                    <p>{{ __('portal.document.state.'.$document->state, ['amount' => $document->outstanding, 'paid' => $document->paid]) }}</p>
                @endif
                @if ($document->qr !== null)
                    <figure>
                        {!! $document->qr !!}
                        <figcaption>{{ __('portal.document.qr') }}</figcaption>
                    </figure>
                @endif
                @if ($document->account !== null)
                    <p>{{ __('portal.document.account', ['account' => $document->account, 'symbol' => $document->variableSymbol]) }}</p>
                @endif
                @if ($document->pdfReady)
                    <p><a href="?pdf={{ $document->documentId }}" download>{{ __('portal.document.pdf') }}</a></p>
                @else
                    <p>{{ __('portal.document.pdf_pending') }}</p>
                @endif
            </section>
        @endforeach
        {{-- Podepsané předávací protokoly zakázky (#1579): den podpisu, práce a výhrady, jak je zákazník podepsal; fotky
             a podpis jsou v PDF. PDF je dotaz na tutéž adresu jako u dokladu, token v HTML není (ADR 0047). --}}
        @foreach ($page->handovers as $handover)
            <section>
                <h2>{{ __('portal.handover.title') }}</h2>
                <p>{{ __('portal.handover.signed', ['date' => $handover->signedOn]) }}</p>
                <p>{{ $handover->work }}</p>
                @if ($handover->reservations !== null)
                    <p>{{ __('portal.handover.reservations', ['text' => $handover->reservations]) }}</p>
                @endif
                @if ($handover->pdfReady)
                    <p><a href="?pdf={{ $handover->protocolId }}" download>{{ __('portal.document.pdf') }}</a></p>
                @else
                    <p>{{ __('portal.document.pdf_pending') }}</p>
                @endif
            </section>
        @endforeach
        {{-- Dokumenty, které zákazníkovi odnesla zpráva (#2288): název a PDF odeslané verze, stejným dotazem jako u dokladu. --}}
        @if ($page->papers !== [])
            <section>
                <h2>{{ __('portal.papers.title') }}</h2>
                @foreach ($page->papers as $paper)
                    <h3>{{ $paper->title }}</h3>
                    @if ($paper->pdfReady)
                        <p><a href="?pdf={{ $paper->versionId }}" download>{{ __('portal.document.pdf') }}</a></p>
                    @else
                        <p>{{ __('portal.document.pdf_pending') }}</p>
                    @endif
                @endforeach
            </section>
        @endif
        <p>{{ $page->assistantSignature }}</p>
    </main>
    <footer>Remeslobot</footer>
</body>
</html>
