{{-- Termín na stránce portálu (#35): stav, kroky zákazníka a jiné časy. Kroky i klíče dává PortalAppointment. --}}
{{-- Formuláře jsou bez `action`: POST jde na tutéž adresu `/p/{token}` a token v HTML není (ADR 0047). --}}
<section>
    <h2>{{ __($appointment->copy.'.title') }}</h2>
    <p>{{ __($appointment->copy.'.text', ['when' => $appointment->when, 'deadline' => $appointment->deadline ?? '']) }}</p>

    @if ($appointment->confirmKey !== null)
        <form method="post">
            <input type="hidden" name="step" value="confirm">
            <input type="hidden" name="appointment" value="{{ $appointment->id }}">
            <input type="hidden" name="key" value="{{ $appointment->confirmKey }}">
            <input type="hidden" name="version" value="{{ $appointment->version }}">
            <button type="submit">Potvrdit termín</button>
        </form>
    @endif

    @foreach (['move' => ['Přesunout na jiný čas:', $appointment->moves], 'pick' => ['Volné časy:', $appointment->picks]] as $step => [$label, $times])
        @if ($times !== [])
            <p>{{ $label }}</p>
            @foreach ($times as $time)
                <form method="post">
                    <input type="hidden" name="step" value="{{ $step }}">
                    <input type="hidden" name="appointment" value="{{ $appointment->id }}">
                    <input type="hidden" name="key" value="{{ $time['key'] }}">
                    <input type="hidden" name="version" value="{{ $appointment->version }}">
                    <input type="hidden" name="starts_at" value="{{ $time['starts_at'] }}">
                    <input type="hidden" name="ends_at" value="{{ $time['ends_at'] }}">
                    <button type="submit">{{ $time['label'] }}</button>
                </form>
            @endforeach
        @endif
    @endforeach

    @if ($appointment->cancelKey !== null)
        <form method="post">
            <input type="hidden" name="step" value="cancel">
            <input type="hidden" name="appointment" value="{{ $appointment->id }}">
            <input type="hidden" name="key" value="{{ $appointment->cancelKey }}">
            <input type="hidden" name="version" value="{{ $appointment->version }}">
            <button type="submit">{{ __($appointment->copy.'.cancel') }}</button>
        </form>
    @endif
</section>
