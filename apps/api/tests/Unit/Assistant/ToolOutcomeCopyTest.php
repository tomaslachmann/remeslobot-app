<?php

use App\Domain\Assistant\Outcome\ReplyDestination;
use App\Domain\Assistant\Outcome\ToolCards;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outcome\ToolNotice;
use App\Domain\Assistant\Outcome\ToolTemplate;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\InitiatedBy;

/*
 * Kopie výsledku nástroje (#227 část 2b, mutace #1286): pojmenované kopírovací metody změní jen svoje pole, zbytek
 * (ID návrhu, odložené oznámení, oznámení po předání, věta do Rozhovoru…) zůstane. `notified()` odložené oznámení
 * odebere, ať jádro tahu nezaloží oznámení dvakrát. Tok tahu tyhle kopie nečte všude, proto jednotkově.
 */

/** Výsledek s vyplněnými poli, která kopie musí přenést. */
function outcomeCopySource(): ToolOutcome
{
    return (new ToolOutcome(
        'Hotovo.',
        actionInvocationId: '019a0000-0000-7000-8000-000000000001',
        proposalId: '019a0000-0000-7000-8000-000000000002',
        endsTurn: true,
        notice: new ToolNotice('Poslala jsem zákazníkovi zprávu.', afterHandOver: true),
        pendingNotice: new PendingNotice('Poslala jsem zákazníkovi zprávu.', new SubjectRef('room', '019a0000-0000-7000-8000-000000000004'), About::noArea()),
        handover: new ToolHandover(
            conversationNote: 'Kartu jsem stáhla.',
            template: new ToolTemplate('still_confirming', key: 'call:key'),
        ),
        cards: new ToolCards(pendingQuestion: 'clash'),
        reachedTradesman: 'notified',
    ))->touching(new RecordAddress('person', '019a0000-0000-7000-8000-000000000003'))
        ->watching(['address' => 'agreements/019a0000-0000-7000-8000-000000000007']);
}

/** @return array<string, mixed> pole výsledku bez `$changed` */
function outcomeCopyFields(ToolOutcome $outcome, string ...$changed): array
{
    $fields = get_object_vars($outcome);
    unset($fields['memory']);

    return array_diff_key([...$fields, ...get_object_vars($outcome->memory)], array_flip($changed));
}

it('kopírovací metody změní jen svoje pole, ID návrhu i odložené oznámení zůstanou', function (Closure $copy, array $changed) {
    $source = outcomeCopySource();
    $copied = $copy($source);

    expect(outcomeCopyFields($copied, ...$changed))->toEqual(outcomeCopyFields($source, ...$changed))
        ->and($copied->proposalId)->toBe($source->proposalId)
        ->and($copied->pendingNotice)->toBe($source->pendingNotice)
        ->and($copied->notice?->afterHandOver)->toBeTrue()
        ->and($copied->handover->conversationNote)->toBe('Kartu jsem stáhla.');
})->with([
    'saying' => [fn (ToolOutcome $o) => $o->saying('Jinak.'), ['text']],
    'touching' => [fn (ToolOutcome $o) => $o->touching(new RecordAddress('job', '019a0000-0000-7000-8000-000000000005')), ['touched']],
    'reached' => [fn (ToolOutcome $o) => $o->reached('asked'), ['reachedTradesman']],
    'watching' => [fn (ToolOutcome $o) => $o->watching(['agreements' => [['address' => 'agreements/019a0000-0000-7000-8000-000000000008']]]), ['watched']],
]);

it('změna karty a přehrávání na kopii ponechá původní výsledek beze změny', function () {
    $source = outcomeCopySource();
    $copy = $source->waitingCard()->inputOnly()->inAnswer()->saying('Jinak.');

    expect($source->text)->toBe('Hotovo.')
        ->and($source->cards->waitingId)->toBeNull()
        ->and($source->memory->replaysInputOnly)->toBeFalse()
        ->and($source->memory->partOfAnswer)->toBeFalse()
        ->and($copy->cards->waitingId)->toBe($source->proposalId)
        ->and($copy->cards->pendingQuestion)->toBe('clash')
        ->and($copy->memory->replaysInputOnly)->toBeTrue()
        ->and($copy->memory->partOfAnswer)->toBeTrue()
        ->and($copy->memory->watched)->toBe($source->memory->watched);
});

it('endingTurn() ukončí tah jen na kopii a nic jiného nezmění (#56)', function () {
    $source = (new ToolOutcome('Čeká to.', proposalId: '019a0000-0000-7000-8000-000000000002'))->waitingCard();
    $ending = $source->endingTurn();

    expect($ending->endsTurn)->toBeTrue()
        ->and($source->endsTurn)->toBeFalse()
        ->and(outcomeCopyFields($ending, 'endsTurn'))->toEqual(outcomeCopyFields($source, 'endsTurn'));
});

it('notified() nastaví ID návrhu oznámení a odložené oznámení odebere; ostatní zůstane', function () {
    $source = outcomeCopySource();
    $notified = $source->notified('019a0000-0000-7000-8000-000000000006');

    expect($notified->proposalId)->toBe('019a0000-0000-7000-8000-000000000006')
        ->and($notified->pendingNotice)->toBeNull()
        ->and(outcomeCopyFields($notified, 'proposalId', 'pendingNotice'))->toEqual(outcomeCopyFields($source, 'proposalId', 'pendingNotice'));
});

it('proveď a oznam spotřebuje oznámení, nechá čekající otázku a nepřenese karty ani cíl zprávy', function () {
    $destination = new ReplyDestination('019a0000-0000-7000-8000-00000000000c', InitiatedBy::Tradesman, 'Neodešlo: %s');
    $source = (new ToolOutcome(
        'Hotovo.',
        notice: new ToolNotice('Napsala jsem zákazníkovi.', afterHandOver: true),
        handover: new ToolHandover(conversationNote: 'Věta.', destination: $destination),
        cards: new ToolCards('clash', 'waiting', ['presented']),
    ))->inputOnly();
    $notified = $source->withNotification('019a0000-0000-7000-8000-000000000006', null);

    expect($notified->proposalId)->toBe('019a0000-0000-7000-8000-000000000006')
        ->and($notified->notice)->toBeNull()
        ->and($notified->cards)->toEqual(new ToolCards(pendingQuestion: 'clash'))
        ->and($notified->handover)->toEqual(new ToolHandover(conversationNote: 'Věta.'))
        ->and($notified->memory)->toBe($source->memory)
        ->and($source->handover->destination)->toBe($destination);
});

it('watching() vezme z výsledku adresy záznamů pod klíčem address, nic jiného (#1717)', function () {
    $watching = (new ToolOutcome('x'))->watching(['address' => 'jobs/019a0000-0000-7000-8000-000000000009', 'id' => '019a0000-0000-7000-8000-00000000000a',
        'agreements' => [['address' => 'agreements/019a0000-0000-7000-8000-000000000008', 'sentence' => 'jobs/019a0000-0000-7000-8000-00000000000b']], 'customer' => ['address' => 'bez lomítka']]);

    expect(array_map(fn (RecordAddress $address) => $address->toString(), $watching->memory->watched))->toBe(['jobs/019a0000-0000-7000-8000-000000000009', 'agreements/019a0000-0000-7000-8000-000000000008'])
        ->and(ToolOutcome::error('Nic.')->watching(['address' => 'jobs/019a0000-0000-7000-8000-000000000009'])->memory->watched)->toBe([]);
});

it('příznak „součást odpovědi“ přežije každou kopii, i chyby (#1717)', function () {
    $answer = (new ToolOutcome('Otázku řemeslník uvidí.'))->inAnswer();
    $error = ToolOutcome::error('Nic se nepoložilo.')->inAnswer();

    expect($answer->memory->partOfAnswer)->toBeTrue()
        ->and($answer->saying('Jinak.')->memory->partOfAnswer)->toBeTrue()
        ->and($answer->touching(new RecordAddress('job', '019a0000-0000-7000-8000-000000000005'))->memory->partOfAnswer)->toBeTrue()
        ->and($answer->inputOnly()->memory->partOfAnswer)->toBeTrue()
        ->and($error->isError)->toBeTrue()
        ->and($error->memory->partOfAnswer)->toBeTrue()
        ->and((new ToolOutcome('x'))->memory->partOfAnswer)->toBeFalse();
});
