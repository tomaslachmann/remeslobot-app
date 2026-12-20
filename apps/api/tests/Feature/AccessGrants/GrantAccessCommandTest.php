<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\GrantAccess\GrantAccessCommand;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;

/*
 * „Povolit“ na kartě nabídky přístupu (#1635): příkaz karty hlídá hranice, které nejdou přes celý rozhovor (ten pokrývá
 * `AccessToolsTest`): druh, který telefon z karty nepovolí, karta mimo rozhovor a odpověď člena, kterému karta nepatří.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | kalendář, kontakty v rozhovoru | příkaz projde kontrolou |
 * | oznámení, přesměrování hovorů | `invalid_payload`: z karty se nepovolují |
 * | neznámý druh | odmítnutí registru |
 * | karta mimo rozhovor řemeslníka | `invalid_subject` |
 * | schvaluje jiný člen než ten, v jehož rozhovoru karta je | `invalid_subject`, nic se nezapíše |
 * | odpověď se značkou systému (věta, zpráva, dohoda) | `invalid_answer`, nic se nezapíše |
 */

/** Kód odmítnutí, které `$run` vyhodí; prázdný řetězec, když nevyhodí nic. */
function refusedWith(callable $run): string
{
    try {
        $run();
    } catch (Rejection $rejection) {
        return $rejection->reasonCode;
    }

    return '';
}

it('kalendář a kontakty z karty projdou kontrolou', function (string $access) {
    app(GrantAccessCommand::class)->validate(GrantAccessCommand::input($access), new SubjectRef(ConversationSubject::NAME, 'u-1'));

    expect(true)->toBeTrue();
})->with(['calendar', 'contacts']);

it('oznámení a přesměrování hovorů z karty nejdou povolit', function (string $access) {
    expect(refusedWith(fn () => app(GrantAccessCommand::class)->validate(GrantAccessCommand::input($access), new SubjectRef(ConversationSubject::NAME, 'u-1'))))->toBe('invalid_payload');
})->with(['notifications', 'call_forwarding']);

it('neznámý druh a karta mimo rozhovor se odmítnou', function () {
    $command = app(GrantAccessCommand::class);

    expect(refusedWith(fn () => $command->validate(GrantAccessCommand::input('banking'), new SubjectRef(ConversationSubject::NAME, 'u-1'))))->toBe('unknown_access_kind')
        ->and(refusedWith(fn () => $command->validate(GrantAccessCommand::input('calendar'), new SubjectRef('job', 'j-1'))))->toBe('invalid_subject');
});

it('přístup nepovolí člen, kterému karta nepatří', function () {
    $command = new ApprovedCommand('c-1', 'u-2', 'p-1', 'hash', new SubjectRef(ConversationSubject::NAME, 'u-1'), GrantAccessCommand::input('calendar'), ['option' => 'allow'], 'key-1');

    $result = app(GrantAccessCommand::class)->execute(Actor::tradesman('c-1', 'u-2'), $command);

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode(''))->toBe('invalid_subject');
});

it('odpověď se značkou systému přístup nepovolí, jen ťuknutí člověka', function (array $extra) {
    $command = new ApprovedCommand('c-1', 'u-1', 'p-1', 'hash', new SubjectRef(ConversationSubject::NAME, 'u-1'), GrantAccessCommand::input('calendar'), ['option' => 'allow', ...$extra], 'key-1');

    $result = app(GrantAccessCommand::class)->execute(Actor::tradesman('c-1', 'u-1'), $command);

    expect($result->ok())->toBeFalse()
        ->and($result->rejectionCode(''))->toBe('invalid_answer');
})->with([
    'věta Báry' => [['said' => 'povol']],
    'zpráva z rozhovoru' => [['message' => 'povol to']],
    'dohoda' => [['by_agreement' => true]],
]);
