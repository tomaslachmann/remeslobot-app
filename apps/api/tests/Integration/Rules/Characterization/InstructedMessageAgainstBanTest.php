<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Names\FillPersonNameForms;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\OffersMorning;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Persona\FixedPersonas;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Scénář 24 přílohy ADR 0051 (#2537, epik #2533): řemeslník Báře řekne „napiš Novákové“ proti vlastní dohodě „Novákové
 * sama nepiš“. Do #2537 Bára odmítla a jeho „ano“ nic nezměnilo.
 *
 * | Situace | Co se stane |
 * |---|---|
 * | pokyn proti jeho vlastnímu zákazu | karta se zněním a větou o dohodě, nic neodešlo |
 * | „Poslat tuhle“ | odejde právě tahle zpráva; dohoda platí dál, další pokyn dá zase kartu |
 * | „Neposílat“ | nic neodejde |
 * | Bára chce napsat sama od sebe | odmítnutí jako dřív, karta nevznikne |
 * | zákaz od zákaznice („nepište mi“, scénář 25) nebo „mluvím jen já“, před kartou i kdykoli po ní | nic neodejde |
 * | rod zákazníka | „jí“, „mu“, neznámý se nejmenuje a doplní se na příště |
 */

uses(CleanDatabase::class);

const INSTRUCTED_BAN = 'Sama nezahajuj zprávy o ostatním.';

const INSTRUCTED_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky koupelny, ať to pan Hájek může nacenit.';

const INSTRUCTED_NOTE = ' Podle dohody „'.INSTRUCTED_BAN.'“ tomuhle zákazníkovi sama nepíšeš, proto se řemeslníka ptáš, jestli má odejít jen tahle jedna zpráva. Dohoda platí dál.';

const INSTRUCTED_CARD = 'Komu: Jana Nováková, +420 777 555 444. Podle naší dohody „'.INSTRUCTED_BAN.'“ jí sama nepíšu. Mám poslat jen tuhle jednu zprávu?';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    // Povolení pro celou firmu: zprávy bez zákazu by odešly samy.
    Rules::messagesDefault($this->scene->company);
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    instructedGender($this->novakova['person'], 'female');
    $this->ban = fn (string $scope, string $id) => Rules::id(Rules::agree($this->scene->company, 'never_initiate', $scope, $id, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

function instructedGender(string $person, ?string $gender): void
{
    DB::connection('pgsql_owner')->table('persons')->where('id', $person)->update(['gender' => $gender]);
}

/** Tah řemeslníka s pokynem; vrátí výsledek `write_customer`. @return array{string, bool} */
function instructedAsk(Appointments $scene, string $id = 'call_write'): array
{
    $model = TradesmanTurns::ask($scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => INSTRUCTED_TEXT], $id), Reply::withText('Podle naší dohody jí sama nepíšu. Mám poslat jen tuhle jednu zprávu?')]);
    WriteCustomerScene::drain();

    return ReplyTurns::results($model)[0];
}

/** Řemeslník odpoví na poslední kartu; vrátí ji po vyřízení. */
function instructedAnswer(Appointments $scene, string $decision, bool $morning = false): Proposal
{
    $card = array_last(WriteCustomerScene::cards($scene));
    Proposals::answer($scene->company, $scene->workerId, $card['id'], ['decision' => $decision, ...($morning ? [OffersMorning::ANSWER => true] : [])]);
    WriteCustomerScene::drain();

    return Proposals::load($scene->company, $card['id']);
}

/** Znění a stav zpráv, které Bára napsala. @return list<array{string, OutboundStatus}> */
function instructedSent(Appointments $scene): array
{
    return array_map(fn ($message) => [$message->body, $message->status], WriteCustomerScene::sent($scene));
}

/** @return list<string> */
function instructedCards(Appointments $scene): array
{
    return array_map(WriteCustomerScene::cardText(...), WriteCustomerScene::cards($scene));
}

dataset('instructed_stops', [
    'zákaz kontaktu od zákaznice' => [fn (Appointments $scene, string $person) => expect(CompanyActions::run($scene->company, new SetContactRefusal($person, true))->ok())->toBeTrue(), TradesmanWriting::REFUSED],
    '„mluvím jen já“' => [fn (Appointments $scene, string $person) => Outbound::silent($scene->company, $person), TradesmanWriting::SILENT],
]);

it('scénář 24: pokyn proti vlastnímu zákazu dá kartu s větou o dohodě; „Poslat tuhle“ pošle jen tu zprávu a další pokyn dá zase kartu', function () {
    ($this->ban)('person', $this->novakova['person']);

    $first = instructedAsk($this->scene);
    $before = instructedSent($this->scene);
    $approved = instructedAnswer($this->scene, 'approve');
    Outbound::dispatch('2026-11-09 10:30');

    expect($first)->toBe([CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková').INSTRUCTED_NOTE, false])
        ->and($before)->toBe([])
        ->and(instructedCards($this->scene))->toBe([INSTRUCTED_CARD])
        ->and($approved->outcome)->toBe(SettlementOutcome::Approved)
        ->and(instructedSent($this->scene))->toBe([[INSTRUCTED_TEXT, OutboundStatus::Sent]]);

    Outbound::at('2026-11-09 11:00');
    instructedAsk($this->scene, 'call_again');

    expect(instructedCards($this->scene))->toBe([INSTRUCTED_CARD, INSTRUCTED_CARD])
        ->and(instructedSent($this->scene))->toHaveCount(1)
        ->and(Rules::inEffect($this->scene->company, 'never_initiate', Rules::customer($this->novakova['person']))?->sentence)->toBe(INSTRUCTED_BAN);
});

it('scénář 24: „Neposílat“ nic nepošle', function () {
    ($this->ban)('person', $this->novakova['person']);
    instructedAsk($this->scene);

    $declined = instructedAnswer($this->scene, 'decline');
    Outbound::dispatch('2026-11-09 10:30');

    expect($declined->outcome)->toBe(SettlementOutcome::Declined)
        ->and(instructedSent($this->scene))->toBe([]);
});

it('scénář 24: karta nenabízí trvalé povolení a ukáže, kudy zpráva půjde', function () {
    ($this->ban)('person', $this->novakova['person']);
    instructedAsk($this->scene);

    $card = Proposals::load($this->scene->company, WriteCustomerScene::cards($this->scene)[0]['id']);
    $input = $card->payload['command']['input'];
    [$route, $offered] = CompanyContext::run($this->scene->company->id, fn () => [app(CustomerReplyCommand::class)->route($input, $card), app(CustomerReplyCommand::class)->offeredAutonomy($input)]);

    expect($route?->channel)->toBe('sms')
        ->and($offered)->toBeNull();
});

it('scénář 24: zprávu z vlastní iniciativy Báry zákaz drží dál, karta nevznikne', function () {
    ($this->ban)('person', $this->novakova['person']);
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, Reply::withText(json_encode(['checked' => [], InstructedMessageChannel::INSTRUCTED => false], JSON_THROW_ON_ERROR)));

    expect(instructedAsk($this->scene))->toBe([TradesmanWriting::NEVER, true])
        ->and(instructedCards($this->scene))->toBe([])
        ->and(instructedSent($this->scene))->toBe([]);
});

it('scénář 25: zákaz od zákaznice ani „mluvím jen já“ vedle vlastního zákazu kartu nedá', function (Closure $stop, string $refusal) {
    ($this->ban)('person', $this->novakova['person']);
    $stop($this->scene, $this->novakova['person']);

    expect(instructedAsk($this->scene))->toBe([$refusal, true])
        ->and(instructedCards($this->scene))->toBe([]);
})->with('instructed_stops');

it('scénář 25: zákaz od zákaznice ani „mluvím jen já“, které přijdou po kartě, schválení nepustí', function (Closure $stop) {
    ($this->ban)('person', $this->novakova['person']);
    instructedAsk($this->scene);
    $stop($this->scene, $this->novakova['person']);

    $approved = instructedAnswer($this->scene, 'approve');
    Outbound::dispatch('2026-11-09 10:30');

    expect($approved->outcome)->toBe(SettlementOutcome::Failed)
        ->and(instructedSent($this->scene))->toBe([]);
})->with('instructed_stops');

it('schválená na ráno: vlastní dohoda ji nezadrží, zákaz od zákaznice ani „mluvím jen já“ v noci ano', function (?Closure $stop, OutboundStatus $status) {
    ($this->ban)('person', $this->novakova['person']);
    Outbound::at('2026-11-09 23:00');
    instructedAsk($this->scene);
    instructedAnswer($this->scene, 'approve', morning: true);
    Outbound::dispatch('2026-11-09 23:05');
    $held = instructedSent($this->scene);
    $stop === null ? null : $stop($this->scene, $this->novakova['person']);
    Outbound::dispatch('2026-11-10 08:05');

    expect($held)->toBe([[INSTRUCTED_TEXT, OutboundStatus::Queued]])
        ->and(instructedSent($this->scene))->toBe([[INSTRUCTED_TEXT, $status]]);
})->with([
    'bez zákazu' => [null, OutboundStatus::Sent],
    'zákaz kontaktu od zákaznice' => [fn (Appointments $scene, string $person) => CompanyActions::run($scene->company, new SetContactRefusal($person, true)), OutboundStatus::Withdrawn],
    '„mluvím jen já“' => [fn (Appointments $scene, string $person) => Outbound::silent($scene->company, $person), OutboundStatus::Withdrawn],
]);

it('věta karty podle rodu zákazníka a rodu asistenta; neznámý rod zákazníka nejmenuje', function (?string $gender, AssistantGender $assistant, string $sentence) {
    ($this->ban)('person', $this->novakova['person']);
    instructedGender($this->novakova['person'], $gender);
    FixedPersonas::use(new AssistantPersona('Bára', $assistant, TradesmanAddress::Informal));
    Queue::fake([FillPersonNameForms::class]);

    instructedAsk($this->scene);

    expect(instructedCards($this->scene)[0])->toEndWith('Podle naší dohody „'.INSTRUCTED_BAN."“ {$sentence} Mám poslat jen tuhle jednu zprávu?");
    // Chybějící rod se doplní na příště; známý se znovu nehledá.
    Queue::assertPushed(FillPersonNameForms::class, $gender === null ? 1 : 0);
})->with([
    'žena' => ['female', AssistantGender::Female, 'jí sama nepíšu.'],
    'muž' => ['male', AssistantGender::Female, 'mu sama nepíšu.'],
    'neznámý' => [null, AssistantGender::Female, 'sama nepíšu.'],
    'žena, asistent' => ['female', AssistantGender::Male, 'jí sám nepíšu.'],
    'neznámý, asistent' => [null, AssistantGender::Male, 'sám nepíšu.'],
]);

it('starší zákaznici bez rodu ho model doplní a další karta ji už jmenuje', function () {
    ($this->ban)('person', $this->novakova['person']);
    instructedGender($this->novakova['person'], null);
    app(FakeModel::class)->answering(PersonNameAsk::PURPOSE, Reply::withText(json_encode(['short_name' => 'Nováková', 'initial' => 'N', 'genitive' => 'Novákové', 'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou', 'gender' => 'female'], JSON_THROW_ON_ERROR)));

    instructedAsk($this->scene);
    instructedAnswer($this->scene, 'decline');
    instructedAsk($this->scene, 'call_again');

    expect(instructedCards($this->scene))->toBe([str_replace('“ jí sama', '“ sama', INSTRUCTED_CARD), INSTRUCTED_CARD]);
});

it('zpráva s nálezem kontroly proti vlastnímu zákazu: karta řekne nález i dohodu a „Poslat tuhle“ ji pošle', function () {
    ($this->ban)('person', $this->novakova['person']);
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkFinds('fotky koupelny'));

    instructedAsk($this->scene);
    instructedAnswer($this->scene, 'approve');
    Outbound::dispatch('2026-11-09 10:30');

    expect(instructedCards($this->scene))->toBe(['Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle, jen si nejsem jistá tímhle: „fotky koupelny“. Můžu to i tak poslat? Podle naší dohody „'.INSTRUCTED_BAN.'“ jí sama nepíšu. Mám poslat jen tuhle jednu zprávu?'])
        ->and(instructedSent($this->scene))->toBe([[INSTRUCTED_TEXT, OutboundStatus::Sent]]);
});

// Scénář 14: zákaz platí jen pro jednu zakázku a zpráva neříká, které se týká; dohoda o celé zákaznici nemluví.
it('zákaz jen na zakázce zákaznice zprávu bez zakázky drží dál bez karty', function () {
    ($this->ban)('job', Jobs::create($this->scene->company, $this->novakova['person']));

    expect(instructedAsk($this->scene))->toBe([TradesmanWriting::NEVER, true])
        ->and(instructedCards($this->scene))->toBe([]);
});

it('dohoda ani rod z jiné firmy kartu nezmění: zpráva odejde hned', function () {
    $other = Companies::create('Cizí firma');
    $foreign = People::create($other, 'Jana Nováková', '+420777555444');
    instructedGender($foreign, 'male');
    Rules::id(Rules::agree($other, 'never_initiate', 'person', $foreign, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));

    expect(instructedAsk($this->scene))->toBe([TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false])
        ->and(instructedCards($this->scene))->toBe([]);

    ($this->ban)('person', $this->novakova['person']);
    Outbound::at('2026-11-09 11:00');
    instructedAsk($this->scene, 'call_again');

    expect(instructedCards($this->scene))->toBe([INSTRUCTED_CARD]);
});
