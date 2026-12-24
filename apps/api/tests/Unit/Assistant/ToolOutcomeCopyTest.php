<?php

use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Subjects\SubjectRef;

/*
 * Kopie výsledku nástroje (#227 část 2b, mutace #1286): pojmenované kopírovací metody změní jen svoje pole, zbytek
 * (ID návrhu, odložené oznámení, oznámení po předání, věta do Rozhovoru…) zůstane. `notified()` odložené oznámení
 * odebere, ať jádro tahu nezaloží oznámení dvakrát. Tok tahu tyhle kopie nečte všude, proto jednotkově.
 */

/** Výsledek s vyplněnými poli, která kopie musí přenést. */
function outcomeCopySource(): ToolOutcome
{
    return new ToolOutcome(
        'Hotovo.',
        actionInvocationId: '019a0000-0000-7000-8000-000000000001',
        proposalId: '019a0000-0000-7000-8000-000000000002',
        notice: 'Poslala jsem zákazníkovi zprávu.',
        pendingQuestion: 'clash',
        endsTurn: true,
        reachedTradesman: 'notified',
        touched: [new RecordAddress('person', '019a0000-0000-7000-8000-000000000003')],
        watched: [new RecordAddress('agreements', '019a0000-0000-7000-8000-000000000007')],
        template: 'still_confirming',
        templateKey: 'call:key',
        noticeAfterHandOver: true,
        pendingNotice: new PendingNotice('Poslala jsem zákazníkovi zprávu.', new SubjectRef('room', '019a0000-0000-7000-8000-000000000004')),
        conversationNote: 'Kartu jsem stáhla.',
    );
}

/** @return array<string, mixed> pole výsledku bez `$changed` */
function outcomeCopyFields(ToolOutcome $outcome, string ...$changed): array
{
    return array_diff_key(get_object_vars($outcome), array_flip($changed));
}

it('kopírovací metody změní jen svoje pole, ID návrhu i odložené oznámení zůstanou', function (Closure $copy, array $changed) {
    $source = outcomeCopySource();
    $copied = $copy($source);

    expect(outcomeCopyFields($copied, ...$changed))->toEqual(outcomeCopyFields($source, ...$changed))
        ->and($copied->proposalId)->toBe($source->proposalId)
        ->and($copied->pendingNotice)->toBe($source->pendingNotice)
        ->and($copied->noticeAfterHandOver)->toBeTrue()
        ->and($copied->conversationNote)->toBe('Kartu jsem stáhla.');
})->with([
    'saying' => [fn (ToolOutcome $o) => $o->saying('Jinak.'), ['text']],
    'touching' => [fn (ToolOutcome $o) => $o->touching(new RecordAddress('job', '019a0000-0000-7000-8000-000000000005')), ['touched']],
    'reached' => [fn (ToolOutcome $o) => $o->reached('asked'), ['reachedTradesman']],
    'watching' => [fn (ToolOutcome $o) => $o->watching(['agreements' => [['address' => 'agreements/019a0000-0000-7000-8000-000000000008']]]), ['watched']],
]);

it('notified() nastaví ID návrhu oznámení a odložené oznámení odebere; ostatní zůstane', function () {
    $source = outcomeCopySource();
    $notified = $source->notified('019a0000-0000-7000-8000-000000000006');

    expect($notified->proposalId)->toBe('019a0000-0000-7000-8000-000000000006')
        ->and($notified->pendingNotice)->toBeNull()
        ->and(outcomeCopyFields($notified, 'proposalId', 'pendingNotice'))->toEqual(outcomeCopyFields($source, 'proposalId', 'pendingNotice'));
});

it('watching() vezme z výsledku adresy záznamů pod klíčem address, nic jiného (#1717)', function () {
    $watching = (new ToolOutcome('x'))->watching(['address' => 'jobs/019a0000-0000-7000-8000-000000000009', 'id' => '019a0000-0000-7000-8000-00000000000a',
        'agreements' => [['address' => 'agreements/019a0000-0000-7000-8000-000000000008', 'sentence' => 'jobs/019a0000-0000-7000-8000-00000000000b']], 'customer' => ['address' => 'bez lomítka']]);

    expect(array_map(fn (RecordAddress $address) => $address->toString(), $watching->watched))->toBe(['jobs/019a0000-0000-7000-8000-000000000009', 'agreements/019a0000-0000-7000-8000-000000000008'])
        ->and(ToolOutcome::error('Nic.')->watching(['address' => 'jobs/019a0000-0000-7000-8000-000000000009'])->watched)->toBe([]);
});

it('příznak „součást odpovědi“ přežije každou kopii, i chyby (#1717)', function () {
    $answer = (new ToolOutcome('Otázku řemeslník uvidí.'))->inAnswer();
    $error = ToolOutcome::error('Nic se nepoložilo.')->inAnswer();

    expect($answer->partOfAnswer)->toBeTrue()
        ->and($answer->saying('Jinak.')->partOfAnswer)->toBeTrue()
        ->and($answer->touching(new RecordAddress('job', '019a0000-0000-7000-8000-000000000005'))->partOfAnswer)->toBeTrue()
        ->and($answer->inputOnly()->partOfAnswer)->toBeTrue()
        ->and($error->isError)->toBeTrue()
        ->and($error->partOfAnswer)->toBeTrue()
        ->and((new ToolOutcome('x'))->partOfAnswer)->toBeFalse();
});
