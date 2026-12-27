<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Tools\AgreementReasons\AgreementReasons;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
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
 * | s `job_id` jiné její zakázky | totéž | karta se zněním, důvodem a zakázkou: zakázku Bára jen navrhuje, potvrdí ji řemeslník |
 * | s `job_id` zakázky | žádná dohoda na jiné zakázce | odejde |
 * | s `job_id` zakázky se zákazem | totéž | nic neodejde, zákaz zakázky |
 * | s `job_id` zakázky jiného zákazníka | totéž | chyba volání, nic neodejde |
 * | bez zakázky, o Koupelně i s `job_id` jiné zakázky (15) | zprávy „dej vědět“ (firma), na zakázce Koupelna „zeptej se“ | karta se zněním a důvodem; u navržené zakázky i s ní |
 */

uses(CleanDatabase::class);

const JOB_SCOPE_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky, ať to pan Hájek může nacenit.';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    $this->default = Rules::messagesDefault($this->scene->company);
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

it('scénář 14: zprávu bez zakázky zákaz na jedné z otevřených zakázek zastaví a Bára se má zeptat, které se týká; se zakázkou, kterou navrhne, jde na kartu k potvrzení', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));

    $first = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Které zakázky se to týká, koupelny, nebo kuchyně?')]);
    WriteCustomerScene::drain();
    $nothing = [($this->bodies)(), WriteCustomerScene::cards($this->scene)];
    TradesmanTurns::ask($this->scene, 'Kuchyně.', [($this->write)($this->kitchen, 'call_again'), Reply::withText('Připravila jsem ti ji k potvrzení.')]);
    WriteCustomerScene::drain();

    $which = sprintf(CustomerBans::WHICH_JOB, 'Sama nezahajuj zprávy.', 'zakázka „Koupelna“ (Jana Nováková)')
        .sprintf(AgreementReasons::MET, sprintf(AgreementReasons::ITEM, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama a dej vědět.', 'celá firma'));
    $cards = WriteCustomerScene::cards($this->scene);
    expect(ReplyTurns::results($first))->toBe([[$which, true]])
        ->and($nothing)->toBe([[], []])
        // Zakázku navrhla Bára: zpráva neodejde, řemeslník ji potvrdí na kartě se zněním, důvodem a zakázkou.
        ->and(($this->bodies)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and(WriteCustomerScene::cardText($cards[0]))->toEndWith('Napsala bych takhle. Můžu to poslat?'.sprintf(OwnTextCardNote::ASKED, '„Sama nezahajuj zprávy.“').sprintf(OwnTextCardNote::JOB, 'Kuchyň'));
});

it('zprávu se zakázkou pošle Bára sama, když na žádné jiné zakázce zákazníka přísnější dohoda není', function () {
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli kuchyni.', [($this->write)($this->kitchen), Reply::withText('Napsala jsem jí.')]);
    WriteCustomerScene::drain();

    expect(($this->bodies)())->toBe([JOB_SCOPE_TEXT])
        ->and(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'))->toBe([]);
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

it('scénář 15: „zeptej se“ na jedné z otevřených zakázek dá zprávu na kartu s důvodem, ať je bez zakázky, o ní, nebo o jiné zakázce, kterou navrhla Bára', function (?string $job, string $note) {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'job', $this->bathroom, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)($job === null ? null : $this->{$job}), Reply::withText('Hotovo.')]);
    WriteCustomerScene::drain();

    $approvals = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
    expect(($this->bodies)())->toBe([])
        ->and($approvals)->toHaveCount(1)
        ->and(WriteCustomerScene::cardText($approvals[0]))->toEndWith('Napsala bych takhle. Můžu to poslat?'.sprintf(OwnTextCardNote::ASKED, '„Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.“').$note);
})->with([
    'bez zakázky' => [null, ''],
    'o zakázce s „zeptej se“: Bára ji jen navrhuje' => ['bathroom', sprintf(OwnTextCardNote::JOB, 'Koupelna')],
    'o jiné zakázce: Bára ji jen navrhuje' => ['kitchen', sprintf(OwnTextCardNote::JOB, 'Kuchyň')],
]);

it('karta jmenuje každou dohodu, kvůli které se Bára ptá: křížící se „zeptej se“ o zprávách a o penězích', function () {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $this->default));
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']));

    TradesmanTurns::ask($this->scene, 'Připomeň Novákové nabídku.', [WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => JOB_SCOPE_TEXT, 'topic' => 'quote_follow_ups']), Reply::withText('Hotovo.')]);
    WriteCustomerScene::drain();

    [$card] = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
    expect(WriteCustomerScene::cardText($card))->toContain(' Ptám se, protože jsme si řekli: „')
        ->and(WriteCustomerScene::cardText($card))->toContain('se nejdřív zeptej.“ a „Ve věcech o')
        ->and(substr_count(WriteCustomerScene::cardText($card), 'se nejdřív zeptej.“'))->toBe(2);
});

it('karta nejmenuje „zeptej se“, které přebila konkrétnější dohoda', function () {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']));
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->novakova['person'], Rules::COMPOSED, ['level' => 'ask', 'area' => 'quote_follow_ups']));

    TradesmanTurns::ask($this->scene, 'Připomeň Novákové nabídku.', [WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => JOB_SCOPE_TEXT, 'topic' => 'quote_follow_ups']), Reply::withText('Hotovo.')]);
    WriteCustomerScene::drain();

    [$card] = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
    expect(WriteCustomerScene::cardText($card))->toEndWith(sprintf(OwnTextCardNote::ASKED, '„Ve věcech o připomínání odeslaných nabídek zákazníkům se nejdřív zeptej.“'));
});
