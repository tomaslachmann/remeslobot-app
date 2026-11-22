{{-- Termín na stránce portálu (#35): stav, kroky zákazníka a jiné časy. Kroky nabízí PortalAppointment. --}}
@php($route = fn (string $step) => route('portal.appointment.'.$step, ['token' => $token, 'appointment' => $appointment->id]))
<section>
    <h2>{{ __('portal.appointment.'.$appointment->state.'.title') }}</h2>
    <p>{{ __('portal.appointment.'.$appointment->state.'.text', ['when' => $appointment->when, 'deadline' => $appointment->deadline ?? '']) }}</p>

    @if ($appointment->canConfirm)
        <form method="post" action="{{ $route('confirm') }}">
            <input type="hidden" name="key" value="{{ $appointment->key }}">
            <input type="hidden" name="version" value="{{ $appointment->version }}">
            <button type="submit">Potvrdit termín</button>
        </form>
    @endif

    @foreach (['move' => ['Přesunout na jiný čas:', $appointment->moves], 'pick' => ['Volné časy:', $appointment->picks]] as $step => [$label, $times])
        @if ($times !== [])
            <p>{{ $label }}</p>
            @foreach ($times as $time)
                <form method="post" action="{{ $route($step) }}">
                    <input type="hidden" name="key" value="{{ $appointment->key }}">
                    <input type="hidden" name="version" value="{{ $appointment->version }}">
                    <input type="hidden" name="starts_at" value="{{ $time['starts_at'] }}">
                    <input type="hidden" name="ends_at" value="{{ $time['ends_at'] }}">
                    <button type="submit">{{ $time['label'] }}</button>
                </form>
            @endforeach
        @endif
    @endforeach

    @if ($appointment->canCancel)
        <form method="post" action="{{ $route('cancel') }}">
            <input type="hidden" name="key" value="{{ $appointment->key }}">
            <input type="hidden" name="version" value="{{ $appointment->version }}">
            <button type="submit">Zrušit termín</button>
        </form>
    @endif
</section>
