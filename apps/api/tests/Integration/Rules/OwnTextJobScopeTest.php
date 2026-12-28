<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\AgreementReasons\AgreementReasons;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\WriteCustomer\CardNote\OwnTextCardNote;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rules\Actions\EndRule;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Vlastní text Báry z rozhovoru s řemeslníkem a dohody na rozsahu zakázky (#2537; scénáře 14, 15 a 23 přílohy ADR 0051).
 * Zpráva „napiš Novákové“ žádný záznam nenese: může se týkat kterékoli její otevřené zakázky. O úkonu rozhodují dohody
 * jednou, nad celým úkonem (`OwnTextAgreement::ruling()`); kontrakt rozhodnutí drží `AuthorizationScopeTest`.
 *
 * | Zpráva | Dohody | Co se stane |
 * |---|---|---|
 * | bez zakázky (14) | zprávy „dej vědět“ (firma), na zakázce Koupelna nepiš | nic neodejde, karta nevznikne, Bára se má zeptat, které zakázky se zpráva týká |
 * | s `job_id` jiné její zakázky | totéž | karta se zněním, dohodou i s její zakázkou a se zakázkou zprávy („U zakázky Koupelna jsme si řekli: … Píšu o zakázce Kuchyň.“): zakázku Bára jen navrhuje, potvrdí ji řemeslník |
 * | s `job_id` zakázky | žádná dohoda na jiné zakázce | odejde |
 * | s `job_id` zakázky se zákazem | totéž | nic neodejde, zákaz zakázky |
 * | s `job_id` zakázky jiného zákazníka | totéž | chyba volání, nic neodejde |
 * | bez zakázky, o Koupelně i s `job_id` jiné zakázky (15) | zprávy „dej vědět“ (firma), na zakázce Koupelna „zeptej se“ | karta se zněním a důvodem; u navržené zakázky i s ní |
 * | s `job_id` zakázky, se kterou jsou dohody mírnější než bez ní | zákaz u Novákové a povolení na Kuchyni; „zeptej se“ firmy a „jednej sama“ na Kuchyni | karta se zněním, důvodem a zakázkou; po schválení odejde s potvrzenou zakázkou |
 * | karta zprávy bez zakázky, potom zákaz na Koupelně, potom schválení | „zeptej se“ na Koupelně | nic neodejde: schválení rozhoduje nad týmž úkonem jako nástroj |
 * | s `job_id` zakázky zákazníka, za kterého příjemce píše | Nováková je kontaktní osobou jeho zakázky | odejde se zakázkou |
 * | příjemkyně je zákaznice a zároveň kontaktní osoba zákazníka s „zeptej se“ | „zeptej se“ u toho zákazníka | karta s důvodem (samostatnost se ptá na všechny lidi úkonu) |
 */

uses(CleanDatabase::class);

const OWN_JOB_SCOPE_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky, ať to pan Hájek může nacenit.';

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
    $this->write = fn (?string $job, string $id = 'call_write'): Closure => WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => OWN_JOB_SCOPE_TEXT, 'job_id' => $job], $id);
    $this->bodies = fn (): array => array_map(fn ($message) => $message->body, WriteCustomerScene::sent($this->scene));
    $this->approvals = fn (): array => array_values(array_filter(Outbound::proposals($this->scene->company), fn (Proposal $card) => $card->type === 'approval'));
    // Řemeslník kartu schválí a exekutor ji provede; vrátí kartu po provedení.
    $this->approve = function (Proposal $card): Proposal {
        Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
        WriteCustomerScene::drain();

        return Proposals::load($this->scene->company, $card->id);
    };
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
        .sprintf(AgreementReasons::MET, sprintf(AgreementReasons::ITEM, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama.', 'celá firma'));
    $cards = WriteCustomerScene::cards($this->scene);
    expect(ReplyTurns::results($first))->toBe([[$which, true]])
        ->and($nothing)->toBe([[], []])
        // Zakázku navrhla Bára: zpráva neodejde, řemeslník ji potvrdí na kartě se zněním, důvodem a zakázkou.
        ->and(($this->bodies)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and(WriteCustomerScene::cardText($cards[0]))->toBe('Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle. Můžu to poslat? U zakázky Koupelna jsme si řekli: „Sama nezahajuj zprávy.“ Píšu o zakázce Kuchyň.');
});

it('zprávu se zakázkou pošle Bára sama, když na žádné jiné zakázce zákazníka přísnější dohoda není', function () {
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli kuchyni.', [($this->write)($this->kitchen), Reply::withText('Napsala jsem jí.')]);
    WriteCustomerScene::drain();

    expect(($this->bodies)())->toBe([OWN_JOB_SCOPE_TEXT])
        ->and(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'))->toBe([]);
});

// Zákaz na zakázce zprávy drží i zprávu na pokyn; od #2537 (scénář 24) ji řemeslník smí pustit jednou: karta se ptá
// jen na tuhle zprávu a jmenuje zakázku, které zákaz patří. Z vlastní iniciativy Báry zákaz drží bez karty.
it('scénář 23: zprávu o zakázce se zákazem zákaz drží: na pokyn se karta zeptá jen na tuhle jednu, z vlastní iniciativy nic; job_id zakázky jiného zákazníka je chyba volání', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));

    $about = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli koupelně.', [($this->write)($this->bathroom), Reply::withText('O koupelně jí sama nepíšu. Mám poslat jen tuhle jednu zprávu?')]);
    $foreign = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové.', [($this->write)($this->scene->jobId, 'call_foreign'), Reply::withText('Nešlo to.')]);
    WriteCustomerScene::drain();
    $cards = WriteCustomerScene::cards($this->scene);

    expect(ReplyTurns::results($about)[0])->toBe([CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková').sprintf(CustomerCard::RELEASED, 'Sama nezahajuj zprávy.'), false])
        ->and(ReplyTurns::results($foreign))->toBe([[TradesmanWriting::OTHER_JOB, true]])
        ->and(($this->bodies)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and(WriteCustomerScene::cardText($cards[0]))->toBe('Komu: Jana Nováková, +420 777 555 444. Podle naší dohody „Sama nezahajuj zprávy.“ sama nepíšu. Mám poslat jen tuhle jednu zprávu? Zakázka: Koupelna.');
});

it('scénář 23: z vlastní iniciativy Báry zákaz na zakázce zprávu drží, karta nevznikne', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, Reply::withText(json_encode(['checked' => [], InstructedMessageChannel::INSTRUCTED => false], JSON_THROW_ON_ERROR)));

    $about = TradesmanTurns::ask($this->scene, 'Co je nového u Novákové?', [($this->write)($this->bathroom), Reply::withText('O koupelně jí sama nepíšu.')]);
    WriteCustomerScene::drain();

    expect(ReplyTurns::results($about)[0][0])->toStartWith(TradesmanWriting::NEVER)
        ->and(ReplyTurns::results($about)[0][0])->not->toContain('Zeptej se řemeslníka, které zakázky')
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
        ->and(WriteCustomerScene::cardText($approvals[0]))->toEndWith('Napsala bych takhle. Můžu to poslat?'.sprintf($note, '„Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.“'));
})->with([
    'bez zakázky' => [null, OwnTextCardNote::ASKED],
    'o zakázce s „zeptej se“: Bára ji jen navrhuje' => ['bathroom', OwnTextCardNote::ASKED.sprintf(OwnTextCardNote::JOB, 'Koupelna')],
    // S5: dohoda patří Koupelně, zpráva je o Kuchyni; karta řekne obě zakázky.
    'o jiné zakázce: Bára ji jen navrhuje' => ['kitchen', sprintf(OwnTextCardNote::ELSEWHERE, 'Koupelna', '%s').sprintf(OwnTextCardNote::ABOUT, 'Kuchyň')],
]);

// S5 (zakladatel 27. 12. 2026: „Říct obě zakázky (Recommended)“): dohodu zakázky zprávy a dohodu jiné zakázky karta nesmíchá.
it('karta s potvrzením zakázky řekne zvlášť dohodu zakázky zprávy a dohody jiných zakázek s jejich názvem', function () {
    $terrace = Jobs::create($this->scene->company, $this->novakova['person'], 'Terasa');
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'job', $this->kitchen, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $terrace, Rules::COMPOSED, ['forbids' => true]));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli kuchyni.', [($this->write)($this->kitchen), Reply::withText('Připravila jsem ti ji k potvrzení.')]);
    WriteCustomerScene::drain();

    [$card] = ($this->approvals)();
    expect($card->payload['text'])->toBe('Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle. Můžu to poslat?'
        .' Ptám se, protože jsme si řekli: „Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.“'
        .' U zakázky Koupelna jsme si řekli: „Sama nezahajuj zprávy.“ U zakázky Terasa jsme si řekli: „Sama nezahajuj zprávy.“ Píšu o zakázce Kuchyň.');
});

it('karta jmenuje každou dohodu, kvůli které se Bára ptá: křížící se „zeptej se“ o zprávách a o penězích', function () {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $this->default));
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']));

    TradesmanTurns::ask($this->scene, 'Připomeň Novákové nabídku.', [WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => OWN_JOB_SCOPE_TEXT, 'topic' => 'quote_follow_ups']), Reply::withText('Hotovo.')]);
    WriteCustomerScene::drain();

    [$card] = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
    expect(WriteCustomerScene::cardText($card))->toContain(' Ptám se, protože jsme si řekli: „')
        ->and(WriteCustomerScene::cardText($card))->toContain('se nejdřív zeptej.“ a „Ve věcech o')
        ->and(substr_count(WriteCustomerScene::cardText($card), 'se nejdřív zeptej.“'))->toBe(2);
});

it('karta nejmenuje „zeptej se“, které přebila konkrétnější dohoda', function () {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']));
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->novakova['person'], Rules::COMPOSED, ['level' => 'ask', 'area' => 'quote_follow_ups']));

    TradesmanTurns::ask($this->scene, 'Připomeň Novákové nabídku.', [WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => OWN_JOB_SCOPE_TEXT, 'topic' => 'quote_follow_ups']), Reply::withText('Hotovo.')]);
    WriteCustomerScene::drain();

    [$card] = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));
    expect(WriteCustomerScene::cardText($card))->toEndWith(sprintf(OwnTextCardNote::ASKED, '„Ve věcech o připomínání odeslaných nabídek zákazníkům se nejdřív zeptej.“'));
});

// Review B2: schválení karty skládá týž úkon jako nástroj (`InitiatedActs::ownText()`), takže zprávu bez zakázky
// zastaví i zákaz, který mezitím přibyl na některé otevřené zakázce zákazníka.
it('schválení karty se zprávou bez zakázky nic nepustí, když mezitím přibyl zákaz na jedné z otevřených zakázek', function () {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'job', $this->bathroom, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    [$card] = ($this->approvals)();
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'job', $this->bathroom, Rules::COMPOSED, ['forbids' => true]));

    $approved = ($this->approve)($card);

    expect($approved->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->bodies)())->toBe([]);
});

// Review S1: zakázku navrhla Bára; odemkla by povolení, které bez ní neplatí, tak ji potvrzuje řemeslník.
it('zprávu se zakázkou, se kterou jsou dohody mírnější než bez ní, potvrdí řemeslník na kartě a po schválení odejde s tou zakázkou', function (Closure $agree, string $reason) {
    $agree($this);

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli kuchyni.', [($this->write)($this->kitchen), Reply::withText('Připravila jsem ti ji k potvrzení.')]);
    WriteCustomerScene::drain();
    $nothing = ($this->bodies)();
    $cards = ($this->approvals)();
    $approved = ($this->approve)($cards[0]);

    expect($nothing)->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith('Napsala bych takhle. Můžu to poslat?'.sprintf(OwnTextCardNote::ASKED, "„{$reason}“").sprintf(OwnTextCardNote::JOB, 'Kuchyň'))
        ->and($approved->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_map(fn ($message) => [$message->body, $message->job_id], WriteCustomerScene::sent($this->scene)))->toBe([[OWN_JOB_SCOPE_TEXT, strtolower($this->kitchen)]]);
})->with([
    'zákaz u zákaznice, povolení psát o Kuchyni' => [function (object $test): void {
        Rules::id(Rules::agree($test->scene->company, 'never_initiate', 'person', $test->novakova['person'], Rules::COMPOSED, ['forbids' => true]));
        Rules::id(Rules::agree($test->scene->company, 'never_initiate', 'job', $test->kitchen, Rules::COMPOSED, ['forbids' => false]));
    }, 'Sama nezahajuj zprávy.'],
    '„zeptej se“ firmy, „jednej sama“ o Kuchyni' => [function (object $test): void {
        Rules::id(Rules::agree($test->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'], supersedes: $test->default));
        Rules::id(Rules::agree($test->scene->company, 'autonomy', 'job', $test->kitchen, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));
    }, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.'],
]);

// Review S2: zakázka zprávy patří někomu z lidí zprávy, ne jen příjemci (#137).
it('zprávu kontaktní osobě o zakázce zákazníka, za kterého píše, nástroj přijme a odejde s tou zakázkou', function () {
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->novakova['person']))->ok())->toBeTrue();

    $model = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové kvůli té podlaze.', [($this->write)($this->scene->jobId), Reply::withText('Napsala jsem jí.')]);
    WriteCustomerScene::drain();

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(array_map(fn ($message) => [$message->body, $message->job_id], WriteCustomerScene::sent($this->scene)))->toBe([[OWN_JOB_SCOPE_TEXT, strtolower($this->scene->jobId)]]);
});

// Review B3 (změna chování proti stavu před #2537; zakladatel 27. 12. 2026: „Karta, jako u zákazů (Recommended)“): samostatnost se ptá na všechny lidi
// úkonu, tedy i na zákazníka, za kterého příjemkyně píše; dřív rozhodovala jen dohoda příjemce a zákazníka místnosti.
it('zpráva zákaznici, která je i kontaktní osobou zákazníka s „zeptej se“, jde na kartu s důvodem', function () {
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->novakova['person']))->ok())->toBeTrue();
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();

    $cards = ($this->approvals)();
    expect(($this->bodies)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith('Napsala bych takhle. Můžu to poslat?'.sprintf(OwnTextCardNote::ASKED, '„Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.“'));
});

// Povolení musí pokrýt všechny lidi úkonu: dohoda jen u příjemkyně zprávu nepustí, když píše i za zákazníka bez dohody.
it('povolení jen u příjemkyně, která píše i za jiného zákazníka, zprávu samo nepustí: jde na kartu', function () {
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->novakova['person']))->ok())->toBeTrue();
    expect(CompanyActions::run($this->scene->company, new EndRule($this->default), actor: Rules::tradesman($this->scene->company))->ok())->toBeTrue();
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->novakova['person'], Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']));

    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();

    $cards = ($this->approvals)();
    expect(($this->bodies)())->toBe([])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]->payload['text'])->toEndWith('Napsala bych takhle. Můžu to poslat?');
});

// Schválení karty rozhoduje nad lidmi zprávy jako nástroj: fronta by zákaz zákazníka, za kterého příjemkyně píše, neviděla.
it('schválení karty nic nepustí, když mezitím přibyl zákaz u zákazníka, za kterého příjemkyně píše', function () {
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->novakova['person']))->ok())->toBeTrue();
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
    TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky.', [($this->write)(null), Reply::withText('Připravila jsem ti ji.')]);
    WriteCustomerScene::drain();
    [$card] = ($this->approvals)();
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'person', $this->scene->customerId, Rules::COMPOSED, ['forbids' => true]));

    $approved = ($this->approve)($card);

    expect($approved->outcome)->toBe(SettlementOutcome::Failed)
        ->and(($this->bodies)())->toBe([]);
});
