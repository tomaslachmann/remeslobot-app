<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Tools\AgreementReasons\AgreementReasons;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Rules;

/*
 * Vlastní text Báry z rozhovoru s řemeslníkem a dohody na rozsahu zakázky (#2537; scénáře 14, 15 a 23 přílohy ADR 0051).
 * Zpráva „napiš Novákové“ žádný záznam nenese: může se týkat kterékoli její otevřené zakázky. O úkonu rozhodují dohody
 * jednou, nad celým úkonem (`OwnTextAgreement::decision()`); kontrakt rozhodnutí drží `AuthorizationScopeTest`.
 *
 * | Zpráva | Dohody | Co se stane |
 * |---|---|---|
 * | bez zakázky (14) | zprávy „dej vědět“ (firma), na zakázce Koupelna nepiš | nic neodejde, karta nevznikne, Bára se má zeptat, které zakázky se zpráva týká |
 * | s `job_id` jiné její zakázky (23) | totéž | odejde |
 * | s `job_id` zakázky se zákazem | totéž | nic neodejde, zákaz zakázky |
 * | s `job_id` zakázky jiného zákazníka | totéž | chyba volání, nic neodejde |
 * | bez zakázky (15) | zprávy „dej vědět“ (firma), na zakázce Koupelna „zeptej se“ | karta se zněním |
 * | s `job_id` jiné její zakázky | totéž | odejde bez karty |
 */

uses(CleanDatabase::class);

const JOB_SCOPE_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky, ať to pan Hájek může nacenit.';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    Rules::messagesDefault($this->scene->company);
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    $this->bathroom = Jobs::create($this->scene->company, $this->novakova['person'], 'Koupelna');
    $this->kitchen = Jobs::create($this->scene->company, $this->novakova['person'], 'Kuchyň');
    foreach ([$this->bathroom, $this->kitchen, $this->scene->jobId] as $job) {
        BlindFake::knows($job, 'zakázku by Bára našla přes search_records; hledání tu test nehraje');
    }
    $this->write = fn (?string $job, string $id = 'call_write'): Closure => WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => JOB_SCOPE_TEXT, 'job_id' => $job], $id);
    $this->bodies = fn (): array => array_map(fn ($message) => $message->body, WriteCustomerScene::sent($this->scene));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('scénář 14: zprávu bez zakázky zákaz na jedné z otevřených zakázek zastaví a Bára se má zeptat, které se týká; se zakázkou bez zákazu odejde', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));

    $first = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Které zakázky se to týká, koupelny, nebo kuchyně?')]);
    WriteCustomerScene::drain();
    $nothing = [($this->bodies)(), WriteCustomerScene::cards($this->scene)];
    $second = TradesmanTurns::ask($this->scene, 'Kuchyně.', [($this->write)($this->kitchen, 'call_again'), Reply::withText('Napsala jsem jí.')]);
    WriteCustomerScene::drain();

    $which = sprintf(CustomerBans::WHICH_JOB, 'Sama nezahajuj zprávy.', 'zakázka „Koupelna“ (Jana Nováková)')
        .sprintf(AgreementReasons::MET, sprintf(AgreementReasons::ITEM, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama a dej vědět.', 'celá firma'));
    expect(ReplyTurns::results($first))->toBe([[$which, true]])
        ->and($nothing)->toBe([[], []])
        ->and(ReplyTurns::results($second)[0][1])->toBeFalse()
        ->and(($this->bodies)())->toBe([JOB_SCOPE_TEXT]);
});

it('scénář 23: zprávu o zakázce se zákazem zákaz drží; job_id zakázky jiného zákazníka je chyba volání', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));

    $about = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli koupelně.', [($this->write)($this->bathroom), Reply::withText('O koupelně jí sama nepíšu.')]);
    $foreign = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové.', [($this->write)($this->scene->jobId, 'call_foreign'), Reply::withText('Nešlo to.')]);
    WriteCustomerScene::drain();

    expect(ReplyTurns::results($about)[0][0])->toStartWith(TradesmanWriting::NEVER)
        ->and(ReplyTurns::results($about)[0][0])->not->toContain('Zeptej se řemeslníka, které zakázky')
        ->and(ReplyTurns::results($foreign))->toBe([[TradesmanWriting::OTHER_JOB, true]])
        ->and(($this->bodies)())->toBe([])
        ->and(WriteCustomerScene::cards($this->scene))->toBe([]);
});

it('scénář 15: „zeptej se“ na jedné z otevřených zakázek dá zprávu bez zakázky i zprávu o ní na kartu; o jiné zakázce odejde sama', function (?string $job, array $sent, int $cards) {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'job', $this->bathroom, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)($job === null ? null : $this->{$job}), Reply::withText('Hotovo.')]);
    WriteCustomerScene::drain();

    $approvals = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
    expect(($this->bodies)())->toBe($sent)
        ->and($approvals)->toHaveCount($cards)
        ->and($cards === 0 ? '' : WriteCustomerScene::cardText($approvals[0]))->toContain($cards === 0 ? '' : 'Napsala bych takhle. Můžu to poslat?');
})->with([
    'bez zakázky' => [null, [], 1],
    'o zakázce s „zeptej se“' => ['bathroom', [], 1],
    'o jiné zakázce' => ['kitchen', [JOB_SCOPE_TEXT], 0],
]);
