<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Names\FillPersonNameForms;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Domain\Rooms\Channels\Sms\SmsTransport;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Stops\StopFacts;
use App\Domain\Rooms\Outbound\Stops\StoppedQueue;
use App\Domain\Rooms\RoomMessage;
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
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Persona\FixedPersonas;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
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
 * | další vlastní zákaz mezi kartou a „Poslat tuhle“ | nic neodejde, karta ho řekne a zeptá se znovu |
 * | další vlastní zákaz až po „Poslat tuhle“ (člověk, firma, zakázka; scénář 44) | zpráva neodejde pod tím novým zákazem a řemeslník to ví hned, jak ho zadá; „ano“ pustí jen zákazy, které karta řekla |
 * | rod zákazníka | „jí“, „mu“, neznámý se nejmenuje a doplní se na příště |
 */

uses(CleanDatabase::class);

const INSTRUCTED_BAN = 'Běžné zprávy zákazníkům sama nepiš.';

const INSTRUCTED_LATER = 'Sama nezahajuj zprávy.';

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
    Proposals::answer($scene->company, $scene->workerId, $card['id'], $morning ? SendAt::later($scene->company, $card['id']) : ['decision' => $decision]);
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

/** Zpráva proti dohodě u Novákové, kterou řemeslník schválil ve 23:00 na ráno; čeká ve frontě. */
function instructedMorning(mixed $test): RoomMessage
{
    ($test->ban)('person', $test->novakova['person']);
    Outbound::at('2026-11-09 23:00');
    instructedAsk($test->scene);
    instructedAnswer($test->scene, 'approve', morning: true);
    Outbound::at('2026-11-10 01:00');

    return WriteCustomerScene::sent($test->scene)[0];
}

/** Co řemeslník uslyší o čekajících zprávách, když dohodu zadá. */
function instructedNote(Appointments $scene): ?string
{
    return CompanyContext::run($scene->company->id, fn () => app(StoppedQueue::class)->note());
}

dataset('instructed_later_bans', [
    'u zákaznice' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'person', $test->novakova['person'], Rules::COMPOSED, ['forbids' => true])],
    'pro celou firmu' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true])],
    'na její zakázce' => [fn ($test) => Rules::agree($test->scene->company, 'never_initiate', 'job', Jobs::create($test->scene->company, $test->novakova['person']), Rules::COMPOSED, ['forbids' => true])],
]);

it('scénář 44: zákaz přidaný až po schválení zprávu stáhne a řemeslník to ví hned při jeho zadání', function (Closure $ban) {
    $message = instructedMorning($this);
    $before = instructedNote($this->scene);

    expect($ban($this)->ok())->toBeTrue();
    $note = instructedNote($this->scene);
    $stop = CompanyContext::run($this->scene->company->id, fn () => CustomerStop::forbidding($message, app(MessageOrigins::class)->of(InitiatedBy::Tradesman)));
    Outbound::dispatch('2026-11-10 08:05');

    expect($before)->toBeNull()
        ->and((string) $note)->toContain('Jana Nováková', StopFacts::why(ClaimMessage::AGREEMENT_FORBIDS))
        // Důvod je nový zákaz, ne ten, který „ano“ pustilo.
        ->and($stop?->sentence)->toBe(INSTRUCTED_LATER)
        ->and(Outbound::message($this->scene->company, $message->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS);
})->with('instructed_later_bans');

it('druhý zákaz, který přibude před schválením, „ano“ na starou kartu nepustí: karta ho řekne a pustí ho až „ano“, které o něm ví', function (Closure $ban) {
    ($this->ban)('person', $this->novakova['person']);
    Outbound::at('2026-11-09 22:50');
    instructedAsk($this->scene);
    Outbound::at('2026-11-09 23:00');
    expect($ban($this)->ok())->toBeTrue();
    [$card] = WriteCustomerScene::cards($this->scene);
    $answer = [SendTimeOffer::ANSWER => '2026-11-10T07:00:00Z', 'decision' => 'approve'];
    $refused = Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], $answer);
    WriteCustomerScene::drain();
    $nothing = instructedSent($this->scene);
    $options = CompanyContext::run($this->scene->company->id, fn (): AnswerOptions => app(ApprovalType::class)->answerOptions(Proposal::query()->findOrFail($card['id'])));
    $informed = array_find($options->choices, fn (array $option): bool => ($option[SendTimeOffer::ANSWER] ?? null) === '2026-11-10T07:00:00Z');
    expect(Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], $informed)->ok())->toBeTrue();
    WriteCustomerScene::drain();
    Outbound::dispatch('2026-11-10 08:05');

    expect($refused->rejectionCode(''))->toBe('rule_crossing_changed')
        ->and($refused->reason)->toBe('Naše dohody se mezitím změnily, tak jsem tuhle neposlala. Podívej se na ni prosím znovu.')
        ->and($nothing)->toBe([])
        ->and($options->because)->toContain('jsme si řekli: „'.INSTRUCTED_LATER.'“')
        ->and(instructedSent($this->scene))->toBe([[INSTRUCTED_TEXT, OutboundStatus::Sent]]);
})->with('instructed_later_bans');

it('pozdější zákaz, který přebíjí přesnější povolení u zákaznice, ani pozdější „ptej se“ zprávu nezastaví: na tu už řekl „ano“', function (Closure $rule) {
    $message = instructedMorning($this);
    $rule($this);
    Outbound::dispatch('2026-11-10 08:05');

    expect(Outbound::message($this->scene->company, $message->id)->status)->toBe(OutboundStatus::Sent);
})->with([
    'zákaz firmy, u zákaznice „piš sama“' => [function ($test) {
        Rules::agree($test->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
        Rules::agree($test->scene->company, 'autonomy', 'person', $test->novakova['person'], Rules::COMPOSED, ['level' => 'act', 'area' => 'messages']);
    }],
    '„na zprávy se ptej“' => [fn ($test) => Rules::agree($test->scene->company, 'autonomy', 'person', $test->novakova['person'], Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages'])],
]);

it('zákaz zadaný mezi „ano“ a zařazením zprávy platí taky: rozhoduje, kdy řemeslník řekl „ano“', function () {
    ($this->ban)('person', $this->novakova['person']);
    Outbound::at('2026-11-09 23:00');
    instructedAsk($this->scene);
    [$card] = WriteCustomerScene::cards($this->scene);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], SendAt::later($this->scene->company, $card['id']));
    Outbound::at('2026-11-09 23:01');
    Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);
    Outbound::at('2026-11-09 23:02');
    WriteCustomerScene::drain();
    Outbound::dispatch('2026-11-10 08:05');

    expect(instructedSent($this->scene))->toBe([[INSTRUCTED_TEXT, OutboundStatus::Withdrawn]]);
});

it('nový pokus po „Poslat znovu?“: platí okamžik posledního „ano“, ne prvního a ne okamžik pokusu', function (string $banned, OutboundStatus $status) {
    ($this->ban)('person', $this->novakova['person']);
    instructedAsk($this->scene);
    instructedAnswer($this->scene, 'approve');
    app()->bind(SmsTransport::class, fn () => new TestTransport('sms'));
    TestTransport::$send = 'timeout';
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-09 10:%02d', 30 + $minute));
    }
    TestTransport::$send = 'sent';
    expect(instructedSent($this->scene)[0][1])->toBe(OutboundStatus::Unknown);
    $ban = fn () => Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]);

    Outbound::at('2026-11-09 11:00');
    $banned === 'před' ? $ban() : null;
    Outbound::at('2026-11-09 23:00');
    instructedAnswer($this->scene, 'approve', morning: true);
    Outbound::at('2026-11-09 23:30');
    $banned === 'po' ? $ban() : null;
    Outbound::dispatch('2026-11-10 08:05');

    expect(instructedSent($this->scene))->toBe([[INSTRUCTED_TEXT, $status]]);
})->with([
    'zákaz před novým „ano“' => ['před', OutboundStatus::Sent],
    'zákaz po novém „ano“' => ['po', OutboundStatus::Withdrawn],
]);

it('obnovený tah po kartě: Bára ví, že karta jde proti dohodě, a druhá nevznikne', function () {
    ($this->ban)('person', $this->novakova['person']);
    instructedAsk($this->scene);
    $turn = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->sole()->turn());
    [$key] = app(TurnJournal::class)->steps($turn)->callKeys(WriteCustomerTool::NAME);

    $replayed = app(WriteCustomerTool::class)->run(new ToolCall('call_write', WriteCustomerTool::NAME, json_encode(['name' => 'Jana Nováková', 'text' => INSTRUCTED_TEXT, 'topic' => 'messages'], JSON_THROW_ON_ERROR)), new ToolRun($turn, $key, Actor::assistantFor($this->scene->company->id, $this->scene->workerId)));

    expect($replayed->text)->toBe(CustomerCard::PENDING.sprintf(CustomerCard::BAN_REPLAYED, INSTRUCTED_CARD))
        ->and(instructedCards($this->scene))->toHaveCount(1);
});

it('jméno, které rod neprozradí: model se na něj zeptá jednou, další karta už ne', function () {
    ($this->ban)('person', $this->novakova['person']);
    $forms = ['short_name' => 'Nováková', 'initial' => 'N', 'genitive' => 'Novákové', 'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou'];
    DB::connection('pgsql_owner')->table('persons')->where('id', $this->novakova['person'])->update(['short_name' => 'Nováková', 'initial' => 'N', 'name_forms' => json_encode(array_slice($forms, 2), JSON_THROW_ON_ERROR), 'gender' => null]);
    app(FakeModel::class)->answering(PersonNameAsk::PURPOSE, Reply::withText(json_encode([...$forms, 'gender' => 'unknown'], JSON_THROW_ON_ERROR)));

    $asked = fn (): int => DB::connection('pgsql_owner')->table('model_calls')->where('purpose', PersonNameAsk::PURPOSE)->count();
    $before = $asked();

    foreach (['call_write', 'call_again', 'call_third'] as $call) {
        instructedAsk($this->scene, $call);
        instructedAnswer($this->scene, 'decline');
    }

    expect($asked() - $before)->toBe(1);
});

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
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, Reply::withText(json_encode(['checked' => [ReplyTurns::finding('fotky koupelny')]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)));

    instructedAsk($this->scene);
    instructedAnswer($this->scene, 'approve');
    Outbound::dispatch('2026-11-09 10:30');

    expect(instructedCards($this->scene))->toBe(['Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle, jen si nejsem jistá tímhle: „fotky koupelny“. Můžu to i tak poslat? Podle naší dohody „'.INSTRUCTED_BAN.'“ jí sama nepíšu. Mám poslat jen tuhle jednu zprávu?'])
        ->and(instructedSent($this->scene))->toBe([[INSTRUCTED_TEXT, OutboundStatus::Sent]]);
});

// Scénář 14: zákaz platí jen pro jednu zakázku a zpráva neříká, které se týká. Celou cestu drží `OwnTextJobScopeTest`.
it('zákaz jen na zakázce zákaznice zprávu bez zakázky dá na tutéž kartu výjimky, která řekne zakázku a že to není jisté', function () {
    ($this->ban)('job', Jobs::create($this->scene->company, $this->novakova['person'], 'Koupelna'));

    [$told, $error] = instructedAsk($this->scene);

    expect($error)->toBeFalse()
        ->and($told)->toContain(sprintf(CustomerCard::BAN_UNCERTAIN, '„'.INSTRUCTED_BAN.'“'))
        ->and(instructedCards($this->scene))->toBe(['Komu: Jana Nováková, +420 777 555 444. Mám poslat jen tuhle jednu zprávu? U zakázky Koupelna jsme si řekli: „'.INSTRUCTED_BAN.'“ Nevím jistě, jestli se zpráva týká právě jí.']);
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
