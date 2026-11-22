<?php

use App\Domain\Events\CueSubject;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Večerní uzávěrka (#76): složka firmy nese otázky po dnešních skončených návštěvách, na které řemeslník ještě
 * neodpověděl (`visit_questions_unanswered`). Otázka je karta nad místností zákazníka, takže mezi čekajícími
 * kartami složky firmy (rozhovor vlastníka) není.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | otázka u zákazníka položená po konci dnešní návštěvy čeká | je ve složce firmy se zněním, termínem a zakázkou |
 * | otázka položená před koncem návštěvy | není (nemůže být o jejím výsledku) |
 * | řemeslník na otázku odpověděl | není |
 * | odpověděl v poledne, odpoledne čeká otázka na slevu | v části je jen otázka na slevu se svým zněním; že jde o slevu, ne o výsledek návštěvy, čte Bára z `text` (kód znění nečte) |
 * | další den | není |
 * | složka člověka | tu část nemá |
 * | firma B | otázky firmy A nevidí |
 *
 * Termín je středa 11. 11. 2026 9:00–10:00, domlouvá se v pondělí 9. 11. 2026 8:00.
 */

uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 08:00')));

const VISIT_QUESTION = ['kind' => 'text', 'text' => 'Měl jsi zaměření u Novákové. Jak to dopadlo?', 'topic_kind' => 'other'];

it('nezodpovězená otázka po dnešní návštěvě je ve složce firmy, dřívější otázka ne', function () {
    $a = Appointments::scene(Companies::create('Hájek podlahy'));
    $b = Appointments::scene(Companies::create('Novák střechy'));
    $room = Dossiers::room($a->company, $a->customerId);
    $id = $a->agreed(Appointments::slot('2026-11-11 09:00'));
    $b->agreed(Appointments::slot('2026-11-11 09:00'));
    Proposals::raise($a->company, 'question', ['kind' => 'text', 'text' => 'Mám Novákové potvrdit středu?', 'topic_kind' => 'other'], $room);

    $this->travelTo(Appointments::at('2026-11-11 10:10'));
    $asked = Proposals::id(Proposals::raise($a->company, 'question', VISIT_QUESTION, $room));
    $this->travelTo(Appointments::at('2026-11-11 18:00'));

    $ofA = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items'];

    expect($ofA['visit_questions_unanswered'])->toHaveCount(1)
        ->and($ofA['visit_questions_unanswered'][0])->toMatchArray([
            'id' => $asked, 'asked_at' => '2026-11-11T10:10:00+01:00', 'text' => VISIT_QUESTION['text'], 'appointment_id' => $id, 'job_id' => $a->jobId,
        ])
        ->and(Dossiers::of($b->company, CueSubject::COMPANY, $b->company->id)['open_items'])->not->toHaveKey('visit_questions_unanswered')
        ->and(Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items'])->not->toHaveKey('visit_questions_unanswered');

    $this->travelTo(Appointments::at('2026-11-12 07:00'));

    expect(Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items'])->not->toHaveKey('visit_questions_unanswered');
});

it('zodpovězená otázka po návštěvě už mezi nezodpovězené nepatří', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $a->agreed(Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-11 10:10'));
    $asked = Proposals::id(Proposals::raise($a->company, 'question', VISIT_QUESTION, $room));
    expect(Proposals::answer($a->company, $a->workerId, $asked, ['text' => 'Dopadlo to dobře, pošli jí nabídku.'])->ok())->toBeTrue();
    $this->travelTo(Appointments::at('2026-11-11 18:00'));

    expect(Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items'])->not->toHaveKey('visit_questions_unanswered');
});

it('po zodpovězené otázce na výsledek zbude v části jen jiná čekající otázka, se svým zněním', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $a->agreed(Appointments::slot('2026-11-11 09:00'));

    $this->travelTo(Appointments::at('2026-11-11 10:10'));
    $outcome = Proposals::id(Proposals::raise($a->company, 'question', VISIT_QUESTION, $room));
    $this->travelTo(Appointments::at('2026-11-11 12:00'));
    expect(Proposals::answer($a->company, $a->workerId, $outcome, ['text' => 'Dobrý, pošli nabídku.'])->ok())->toBeTrue();
    $this->travelTo(Appointments::at('2026-11-11 14:00'));
    $discount = Proposals::id(Proposals::raise($a->company, 'question', ['kind' => 'text', 'text' => 'Paní Nováková chce slevu. Dáš jí ji?', 'topic_kind' => 'other'], $room));
    $this->travelTo(Appointments::at('2026-11-11 18:00'));

    $waiting = Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items']['visit_questions_unanswered'];

    expect(array_column($waiting, 'id'))->toBe([$discount])
        ->and($waiting[0]['text'])->toBe('Paní Nováková chce slevu. Dáš jí ji?');
});
