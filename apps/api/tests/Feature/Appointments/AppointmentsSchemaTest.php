<?php

use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Proposer;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Calendar\AppointmentState;
use Tests\Support\CheckConstraints;

/*
 * CHECKy termínu mají v migraci zmrazený seznam. Když se výčet v kódu změní, tenhle test
 * připomene novou migraci CHECKu.
 */

it('hodnoty v kódu a CHECK v databázi se shodují', function (string $constraint, array $values) {
    expect(CheckConstraints::values($constraint))->toEqualCanonicalizing($values);
})->with([
    'druh' => fn () => ['appointments_kind_check', array_column(AppointmentKind::cases(), 'value')],
    'stav' => fn () => ['appointments_state_check', array_column(AppointmentState::cases(), 'value')],
    'kdo navrhl' => fn () => ['appointments_proposed_by_check', array_column(Proposer::cases(), 'value')],
    'důvod konce' => fn () => ['appointments_end_reason_check', array_column(EndReason::cases(), 'value')],
    'stavy s důvodem konce' => fn () => ['appointments_end_reason_required_check', array_column(array_filter(AppointmentState::cases(), fn (AppointmentState $state) => ! $state->occupiesTime()), 'value')],
    'stavy s lhůtou' => fn () => ['appointments_hold_check', [AppointmentState::AwaitingTradesman->value, AppointmentState::AwaitingCustomer->value]],
]);
