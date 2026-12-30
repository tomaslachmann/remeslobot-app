<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Večerní uzávěrka (#76): složka firmy nese, co Bára dnes udělala (`done_today`), jako počty kroků deníku.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | dnes žádný krok | `done_today` ve složce firmy není |
 * | kroky dnes | počty podle druhu a toho, čeho se krok týkal (příkaz, jinak nástroj), od nejčastějšího |
 * | krok ze včerejška | nepočítá se |
 * | víc skupin, než se vejde | poslední položka `rest` nese zbytek, součet sedí s deníkem |
 * | složka člověka a zakázky | `done_today` nemá |
 * | kroky firmy B | ve složce firmy A nejsou |
 *
 * „Teď“ je pondělí 9. 11. 2026 18:00.
 */

uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 18:00')));

/** Zapíše krok deníku firmy v právě nastaveném čase. @param array<string, mixed>|null $result */
function doneStep(Company $company, StepKind $kind, ?string $command = null, ?array $result = null): void
{
    static $n = 0;
    app(Steps::class)->record(Actor::system($company->id), new RecordStep($kind, deferredCommand: $command, result: $result), 'test:done:'.(++$n));
}

it('firma bez dnešních kroků done_today nemá a včerejší krok se nepočítá', function () {
    $this->travelTo(Appointments::at('2026-11-08 18:00'));
    $company = Companies::create('Hájek podlahy');
    doneStep($company, StepKind::Did, 'send_message');

    $this->travelTo(Appointments::at('2026-11-09 18:00'));

    expect(Dossiers::of($company, CueSubject::COMPANY, $company->id)['open_items'])->not->toHaveKey('done_today');
});

it('dnešní kroky sečte podle druhu a toho, čeho se týkaly, od nejčastějšího', function () {
    $company = Companies::create('Hájek podlahy');
    doneStep($company, StepKind::Did, 'send_message');
    doneStep($company, StepKind::Did, 'send_message', ['tool' => 'reply_customer', 'outcome' => 'ok']);
    doneStep($company, StepKind::Did, 'send_message');
    doneStep($company, StepKind::Proposed, 'send_message');
    doneStep($company, StepKind::Discarded, result: ['tool' => 'create_appointment', 'outcome' => 'rejected', 'reason' => 'slot_taken']);
    doneStep($company, StepKind::Discarded, result: ['tool' => 'create_appointment', 'outcome' => 'rejected', 'reason' => 'slot_taken']);
    doneStep($company, StepKind::Did);

    expect(Dossiers::of($company, CueSubject::COMPANY, $company->id)['open_items']['done_today'])->toBe([
        ['kind' => 'did', 'what' => 'send_message', 'count' => 3],
        ['kind' => 'discarded', 'what' => 'create_appointment', 'count' => 2],
        ['kind' => 'did', 'count' => 1],
        ['kind' => 'proposed', 'what' => 'send_message', 'count' => 1],
    ]);
});

it('done_today je jen ve složce firmy a kroky jiné firmy v ní nejsou', function () {
    $a = Appointments::scene(Companies::create('Hájek podlahy'));
    $b = Appointments::scene(Companies::create('Novák střechy'));
    doneStep($a->company, StepKind::Did, 'send_message');
    doneStep($b->company, StepKind::Proposed, 'send_message');
    doneStep($b->company, StepKind::Proposed, 'send_message');

    expect(Dossiers::of($a->company, CueSubject::COMPANY, $a->company->id)['open_items']['done_today'])->toBe([['kind' => 'did', 'what' => 'send_message', 'count' => 1]])
        ->and(Dossiers::of($b->company, CueSubject::COMPANY, $b->company->id)['open_items']['done_today'])->toBe([['kind' => 'proposed', 'what' => 'send_message', 'count' => 2]])
        ->and(Dossiers::of($a->company, CueSubject::ROOM, Dossiers::room($a->company, $a->customerId))['open_items'])->not->toHaveKey('done_today')
        ->and(Dossiers::of($a->company, CueSubject::JOB, $a->jobId)['open_items'])->not->toHaveKey('done_today');
});

it('skupiny nad limit složky sečte do položky rest, součet zůstává celý', function () {
    $company = Companies::create('Hájek podlahy');
    $groups = Dossier::PER_PART + 1;
    foreach (range(1, $groups) as $n) {
        doneStep($company, StepKind::Did, 'command_'.chr(ord('a') + $n - 1));
    }

    $done = Dossiers::of($company, CueSubject::COMPANY, $company->id)['open_items']['done_today'];

    expect($done)->toHaveCount(Dossier::PER_PART)
        ->and($done[0])->toBe(['kind' => 'did', 'what' => 'command_a', 'count' => 1])
        ->and(end($done))->toBe(['rest' => true, 'count' => 2])
        ->and(array_sum(array_column($done, 'count')))->toBe($groups);
});
