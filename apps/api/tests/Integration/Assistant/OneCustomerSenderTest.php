<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredCustomerQuestions\AnsweredCustomerQuestions;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RecoverAssistantTurn;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WriteCustomer\Waiting\WaitingOwnText;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Jedna odpověď řemeslníka, jeden odesílatel k zákazníkovi (#1819; zakladatel 24. 12. 2026: „Ano, opravit hned jako jádro
 * (Doporučeno)“). Odpověď na otázku položenou kvůli zákazníkovi předává navazující tah; dokud se předává, nebo dokud z ní
 * čeká zpráva na řemeslníka, `write_customer` témuž zákazníkovi nic nepřipraví ani nepošle (živé přehrání #2336, K4a:
 * k jedné slevě čekaly dvě skoro stejné zprávy). Po slevě ťuknutím (K4c, K4d) je odesílatelem karta „Poslat nabídku?“
 * z provedení: co drží a co vidí tah zákazníka, je i v `DiscountQuoteVersionTest`.
 *
 * | Situace | `write_customer` témuž zákazníkovi |
 * |---|---|
 * | odpověď větou na kartu a zpráva v témž tahu (K4a) | nic, fakt „předáváš v samostatné zprávě“; kontrola se neplatí; navazující tah jeden |
 * | ťuknutí na kartu, navazující tah ještě neběžel | nic, týž fakt |
 * | předání zavřené v rozhovoru se vzkazem a zpráva v témž tahu | nic, týž fakt |
 * | navazující tah dal zprávu řemeslníkovi ke schválení, i když čeká déle než hodinu | nic, fakt se zněním čekající zprávy a jejím id |
 * | tu zprávu řemeslník schválil | odejde |
 * | navazující tah odpověď poslal rovnou | odejde |
 * | předání zavřené bez vzkazu | odejde |
 * | jiný zákazník | odejde |
 * | odpověď starší než hodina, tah k ní nevznikl ani neskončil | odejde |
 * | po slevě ťuknutím čeká karta „Poslat nabídku?“ (review #2361 S1) | nic z tahu řemeslníka ani Hlídače, fakt se zněním nabídky a id karty |
 * | tu kartu řemeslník odmítl | odejde |
 * | tichá zákaznice (navazující tah nevznikne), karta vymazaného člověka | nic se nepředává |
 * | karta z místnosti, která se k zákaznici přiřadila | předává se i pro dotaz starou místností; zpráva, která z ní čeká, taky drží |
 * | čeká zpráva z odpovědi na kartu vymazaného člověka | odejde |
 * | navazující tah selhal a řemeslník na jeho záložní předání řekne „pošli jí to“ (živé přehrání #2361) | nic, týž fakt; odpověď předá nový navazující tah |
 *
 * Výsledek zápisu odpovědi větou tahu řekne, kdo je odesílatel: „napíšeš sama hned po tomhle“, jen když navazující tah
 * vznikne. Fakt o čekající zprávě z odpovědi nese i slova té odpovědi.
 *
 * Zprávu navazujícího tahu, která čeká na řemeslníka, vidí tah zákaznice jako `waiting_reply` a vedle ní fakt, že řemeslník
 * už odpověděl a na co (`answers_waiting_to_send`), bez znění.
 *
 * Po živém přehrání PR #2361 (zakladatel 24. 12. 2026: „Ano, obě v tomto PR (Doporučeno)“, „Ano, ať to vidí (Doporučeno)“):
 * větu, kterou Bára zapsala jako odpověď na kartu, dostane kontrola pozdější zprávy se zněním té karty, ne s poslední
 * zprávou Báry o něčem jiném; Hlídač u odpovědi ve složce vidí, jestli zákaznice zprávu dostala, čeká se na souhlas
 * řemeslníka, nebo nedostala nic; zprávu, kterou s odpovědí nespojuje žádná vazba, za odpověď nevydává. Víc vět a karet
 * v jednom tahu: každá věta nese jen svou kartu (review celku #2361 S1, S2).
 */

uses(CleanDatabase::class);

const OCS_YES = 'Ano, dám slevu 10 %';

const OCS_TEXT = 'Pan Hájek souhlasí se slevou 10 %.';

const OCS_RELAYED = 'Řemeslník vám dá slevu 10 %.';

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    app(EventConsumers::class)->run();
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444', 'Dostanu slevu?');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Zákaznice se ptala na slevu a Bára se kvůli ní zeptala řemeslníka; vrátí ID karty. */
function ocsAsked(mixed $test): string
{
    $card = CardAnswers::ask($test->scene->company, $test->novakova['room'], [OCS_YES, 'Ne']);
    // Píše aspoň sekundu po vzniku karty: na kartu ze stejné sekundy odpovídat nemohl a hodiny testu stojí.
    $test->travel(1)->seconds();

    return $card;
}

/** Volání `write_customer` zákaznici (nebo jinému jménu). @return Closure(Prompt): Reply */
function ocsWrite(mixed $test, string $name = 'Jana Nováková'): Closure
{
    return WriteCustomerScene::write($test->scene, ['name' => $name, 'text' => OCS_TEXT]);
}

/** Řemeslník napíše a Bára zkusí zákaznici napsat sama; vrátí výsledek volání, doslova i s id. */
function ocsWrites(mixed $test, string $said = 'Napiš jí, že tu slevu dostane.'): string
{
    $model = TradesmanTurns::ask($test->scene, $said, [ocsWrite($test), ReplyTurns::checkPasses(), Reply::withText('Dobře.')]);

    return ocsResult($model);
}

/** Výsledek posledního volání nástroje v tahu (vždy `write_customer`), doslova i s id. */
function ocsResult(FakeModel $model): string
{
    return explode("\n\n", ReplyTurns::lastResult(array_last(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))))[0];
}

/** Předává se zákaznici (nebo zákazníkovi místnosti `$room`) právě odpověď řemeslníka, jak to říká jediné místo rozhodnutí? */
function ocsRelaying(mixed $test, ?string $room = null): bool
{
    $company = $test->scene->company->id;

    return CompanyContext::run($company, fn () => app(AnswerRelay::class)->running($company, $room ?? $test->novakova['room'], AssistantMode::Customer));
}

/** @return list<string> ID karet se zprávou z odpovědi řemeslníka, které čekají na něj, jak je vidí jediné místo rozhodnutí */
function ocsWaiting(mixed $test, ?string $room = null): array
{
    $company = $test->scene->company->id;

    return CompanyContext::run($company, fn () => array_map(fn (array $waiting) => $waiting['card']->id, app(AnswerRelay::class)->waiting($company, $room ?? $test->novakova['room'])));
}

/** Řemeslník odpoví na kartu `$card` a navazující tah mu dá zprávu zákaznici ke schválení; vrátí ID karty se zprávou. */
function ocsRelayWaits(mixed $test, string $card): string
{
    CardAnswers::answer($test->scene, $card, ['option' => OCS_YES]);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(OCS_RELAYED, [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);
    [$waiting] = ocsApprovals($test);

    return $waiting;
}

/** @return list<string> fakt o předání u odpovědí řemeslníka, jak ho má Hlídač ve složce místnosti zákaznice */
function ocsRelayFacts(mixed $test): array
{
    return array_column(Dossiers::of($test->scene->company, CueSubject::ROOM, $test->novakova['room'])['observations'][AnsweredCustomerQuestions::NAME], 'relay');
}

/** @return list<string> znění zpráv, které Bára zákazníkům napsala */
function ocsBodies(mixed $test): array
{
    return array_map(fn (RoomMessage $message) => $message->body, WriteCustomerScene::sent($test->scene));
}

/**
 * Zákaznice má odeslanou nabídku (`Quotes::content()`, 7 000 Kč), chce slevu a řemeslník ťukl na „Po slevě 5 %“: z provedení
 * čeká karta „Poslat nabídku?“ v jeho rozhovoru. Vrátí tu kartu.
 */
function ocsDiscountTapped(mixed $test): Proposal
{
    $company = $test->scene->company;
    $quote = CompanyActions::run($company, new CreateQuote(Jobs::create($company, $test->novakova['person']), Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    BlindFake::knows($quote, 'nabídka z přípravy testu, tah je jeden; v rozhovoru je id z výsledku get_job_details');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $quote]]), ReplyTurns::checkPasses()]);
    Turns::run($company, $test->novakova['room']);
    $handoff = CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $test->novakova['room'])->where('type', 'question')->sole()->id);
    // Odpověď je pozdější než odeslaná nabídka i na zastavených hodinách databáze.
    Outbound::at('2026-11-09 10:30');
    CardAnswers::answer($test->scene, $handoff, ['option' => 'Po slevě 5 %: 6 650 Kč']);

    return CompanyContext::run($company->id, fn () => Proposal::query()->where('follows_id', $handoff)->sole());
}

/** Fakt, který `write_customer` dostane, když zákaznici čeká zpráva z karty `$card`, která vznikla z odpovědi `$said`. */
function ocsWaits(mixed $test, Proposal $card, string $said): string
{
    $message = CompanyContext::run($test->scene->company->id, fn () => app(RelayedAnswers::class)->messageOf($card));

    return sprintf(WaitingOwnText::WAITS, $message, WaitingStepNote::sentence($card), sprintf(ToolOutcome::CARD_ID, $card->id)).' '.sprintf(WaitingOwnText::FROM_ANSWER, $said);
}

/** Co model dostal jako výsledek prvního volání nástroje v tahu, bez dovětků. */
function ocsFirstResult(FakeModel $model): string
{
    return explode("\n\n", ReplyTurns::results($model)[0][0])[0];
}

/** @return list<string> ID karet schválení firmy */
function ocsApprovals(mixed $test): array
{
    return array_map(fn (object $card) => $card->id, FollowUpTurns::cards($test->scene->company));
}

it('K4a: odpověď větou na kartu a zpráva zákaznici v témž tahu: zpráva nevznikne, odpověď předá jen navazující tah', function () {
    $card = ocsAsked($this);

    $model = TradesmanTurns::ask($this->scene, 'Ano, dej jí těch 10 %.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Ano, dej jí těch 10 %.', 'answer' => ['option' => OCS_YES]], id: 'call_answer'),
        ocsWrite($this), Reply::withText('Slevu jsem zapsala a předám jí to.'),
    ]);
    Turns::drainEvents();

    expect(ocsResult($model))->toBe(WaitingOwnText::RELAYING)
        // Už zápis odpovědi tahu řekl, kdo ji zákaznici předá.
        ->and(ocsFirstResult($model))->toBe(sprintf(AnswerCardTool::SETTLED_RELAYS, json_encode(['option' => OCS_YES], JSON_UNESCAPED_UNICODE)))
        ->and(count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME)))->toBe(0)
        ->and(ocsApprovals($this))->toBe([])
        ->and(ocsBodies($this))->toBe([])
        ->and(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $card))->toHaveCount(1);
});

it('ťuknutí na kartu, navazující tah ještě neběžel: další zpráva zákaznici nevznikne', function () {
    CardAnswers::answer($this->scene, ocsAsked($this), ['option' => OCS_YES]);

    expect(ocsRelaying($this))->toBeTrue()
        ->and(ocsWrites($this))->toBe(WaitingOwnText::RELAYING)
        ->and(ocsApprovals($this))->toBe([])
        ->and(ocsBodies($this))->toBe([]);
});

it('předání zavřené v rozhovoru se vzkazem a zpráva v témž tahu: zpráva nevznikne', function () {
    $handoff = FollowUpTurns::handoff($this->scene->company, $this->novakova['room']);
    $this->travel(1)->seconds();

    $model = TradesmanTurns::ask($this->scene, FollowUpTurns::DISCOUNT, [
        Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => FollowUpTurns::DISCOUNT, 'tell_customer' => true], id: 'call_close'),
        ocsWrite($this), Reply::withText('Předám jí to.'),
    ]);
    Turns::drainEvents();

    expect(ocsResult($model))->toBe(WaitingOwnText::RELAYING)
        ->and(ocsApprovals($this))->toBe([])
        ->and(ocsBodies($this))->toBe([]);
    Queue::assertPushed(RunFollowUpTurn::class, 1);
});

it('navazující tah dal zprávu řemeslníkovi ke schválení: další zpráva nevznikne ani po dvou hodinách, model dostane její znění a id; po jeho ano odejde', function () {
    $card = ocsAsked($this);
    $waiting = ocsRelayWaits($this, $card);
    // Zpráva drží podle stavu karty, ne podle hodin (review #2361 S3): odpověď je dvě hodiny stará a karta pořád čeká.
    DB::connection('pgsql_owner')->table('proposals')->where('id', $card)->update(['answered_at' => DB::raw("answered_at - interval '121 minutes'")]);

    expect(ocsWrites($this))->toBe(sprintf(WaitingOwnText::WAITS, OCS_RELAYED, WaitingStepNote::BY_WORD, sprintf(ToolOutcome::CARD_ID, $waiting)).' '.sprintf(WaitingOwnText::FROM_ANSWER, OCS_YES))
        ->and(ocsApprovals($this))->toBe([$waiting])
        ->and(ocsBodies($this))->toBe([]);

    CardAnswers::answer($this->scene, $waiting, ['decision' => 'approve']);
    ocsWrites($this, 'A napiš jí to ještě jednou.');

    expect(ocsBodies($this))->toBe([OCS_RELAYED, OCS_TEXT]);
});

it('navazující tah odpověď poslal rovnou: další zpráva zákaznici odejde', function () {
    CardAnswers::answer($this->scene, ocsAsked($this), ['option' => OCS_YES]);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Ozveme se vám.'), ReplyTurns::checkPasses()]);

    ocsWrites($this);

    expect(ocsBodies($this))->toBe(['Ozveme se vám.', OCS_TEXT]);
});

it('věta zapsaná jako odpověď na kartu nese v podkladu pozdější kontroly znění té karty, ne poslední zprávu Báry o něčem jiném', function () {
    // Živé přehrání #2361: mezi otázkou na kartě a jeho odpovědí Bára napsala něco jiného a kontrola pak jeho ano četla k tomu.
    TradesmanTurns::ask($this->scene, 'Změň mi sídlo firmy.', [Reply::withText('Změna údajů firmy je hotová.')]);
    $this->travel(1)->seconds();
    $card = ocsAsked($this);
    TradesmanTurns::ask($this->scene, 'Ano, dej jí těch 10 %.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Ano, dej jí těch 10 %.', 'answer' => ['option' => OCS_YES]], id: 'call_answer'), Reply::withText('Zapsala jsem to.'),
    ]);
    Turns::drainEvents();
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Ozveme se vám.'), ReplyTurns::checkPasses()]);

    $model = TradesmanTurns::ask($this->scene, 'Tak jí to pošli znovu.', [ocsWrite($this), ReplyTurns::checkPasses(), Reply::withText('Dobře.')]);
    $check = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME))[0];
    $said = collect(ReplyTurns::checkInput($check)['facts'])->where('kind', ClaimCheck::TRADESMAN_SAID)->pluck('content')->firstWhere('said', 'Ano, dej jí těch 10 %.');

    expect($said['question'])->toBe(CardAnswers::QUESTION)
        ->and($said[TradesmanSaid::CUSTOMER])->toBe(['name' => 'Jana Nováková', 'is_recipient' => true]);
});

/**
 * Podklady se slovy řemeslníka, které dostane kontrola pozdější zprávy zákaznici, podle toho, co řekl.
 *
 * @return array<string, array<string, mixed>>
 */
function ocsSaidLater(mixed $test): array
{
    $model = TradesmanTurns::ask($test->scene, 'Tak Novákové napiš.', [ocsWrite($test), ReplyTurns::checkPasses(), Reply::withText('Dobře.')]);
    $check = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME))[0];

    return collect(ReplyTurns::checkInput($check)['facts'])->where('kind', ClaimCheck::TRADESMAN_SAID)->pluck('content')->keyBy('said')->all();
}

it('dvě věty na karty dvou zákazníků v jednom tahu: každá nese znění své karty a jejího zákazníka, i přes `close_handoff`; věta vedle nenese nic (review celku #2361 S1)', function () {
    // Předání samo znění otázky nemá: věta k němu nesmí dostat otázku druhé karty.
    $handoff = FollowUpTurns::handoff($this->scene->company, WriteCustomerScene::introduced($this->scene, 'Petr Dvořák', '+420777666555', FollowUpTurns::ASKED)['room']);
    $card = ocsAsked($this);
    foreach (['Ano, dej jí těch 10 %.', 'Dvořákovi slevu nedám.'] as $said) {
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
    }
    $model = TradesmanTurns::ask($this->scene, 'Zítra beru volno.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'dej jí těch 10 %', 'answer' => ['option' => OCS_YES]], id: 'call_answer'),
        Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => 'Dvořákovi slevu nedám.', 'tell_customer' => false], id: 'call_close'),
        Reply::withText('Zapsala jsem to.'),
    ]);
    Turns::drainEvents();
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Ozveme se vám.'), ReplyTurns::checkPasses()]);

    $said = ocsSaidLater($this);

    expect(array_column(ReplyTurns::results($model), 1))->toBe([false, false])
        ->and($said['Ano, dej jí těch 10 %.']['question'])->toBe(CardAnswers::QUESTION)
        ->and($said['Ano, dej jí těch 10 %.'][TradesmanSaid::CUSTOMER])->toBe(['name' => 'Jana Nováková', 'is_recipient' => true])
        ->and($said['Dvořákovi slevu nedám.'])->not->toHaveKey('question')
        ->and($said['Dvořákovi slevu nedám.'][TradesmanSaid::CUSTOMER])->toBe(['name' => 'Petr Dvořák', 'is_recipient' => false])
        ->and($said['Zítra beru volno.'])->not->toHaveKey('question')->not->toHaveKey(TradesmanSaid::CUSTOMER);
});

it('jedna věta ke kartám dvou zákazníků nese obě znění a zákazníka žádného: čí je, kód neví', function () {
    $other = CardAnswers::ask($this->scene->company, WriteCustomerScene::introduced($this->scene, 'Petr Dvořák', '+420777666555', FollowUpTurns::ASKED)['room'], [OCS_YES, 'Ne']);
    $card = ocsAsked($this);
    $answer = fn (string $id, string $call) => Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $id, 'said' => 'Ano, oběma.', 'answer' => ['option' => OCS_YES]], id: $call);
    $model = TradesmanTurns::ask($this->scene, 'Ano, oběma.', [$answer($card, 'call_first'), $answer($other, 'call_second'), Reply::withText('Zapsala jsem to.')]);
    Turns::drainEvents();
    FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $card)->sole(), [ReplyTurns::call('Ozveme se vám.'), ReplyTurns::checkPasses()]);

    $said = ocsSaidLater($this)['Ano, oběma.'];

    expect(array_column(ReplyTurns::results($model), 1))->toBe([false, false])
        ->and($said['question'])->toBe(CardAnswers::QUESTION."\n".CardAnswers::QUESTION)
        ->and($said)->not->toHaveKey(TradesmanSaid::CUSTOMER);
});

it('navazující tah selhal a zákaznici odešla odpověď na jiný dotaz: Hlídač ví jen, že něco odešlo, ne že odpověď dostala (review celku #2361 S2)', function () {
    $company = $this->scene->company;
    $card = ocsAsked($this);
    Outbound::at('2026-11-09 10:30');
    CardAnswers::answer($this->scene, $card, ['option' => OCS_YES]);
    FollowUpTurns::run(new RunFollowUpTurn($company->id, 'room', $this->novakova['room'], AssistantMode::Customer, $card, RecoverAssistantTurn::ROUNDS), []);
    $nothing = ocsRelayFacts($this)[0];
    Rooms::sms($company, '+420777555444', 'A máte otevřeno v sobotu?');
    FakeModel::swap([ReplyTurns::call('Na sobotu se zeptám.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $this->novakova['room']);

    expect(ocsBodies($this))->toBe(['Na sobotu se zeptám.'])
        ->and($nothing)->toBe(AnswerRelay::FACTS[AnswerRelay::NOTHING])
        ->and(ocsRelayFacts($this)[0])->toBe(AnswerRelay::FACTS[AnswerRelay::UNLINKED]);
});

it('navazující tah odpověď poslal rovnou: Hlídač ví, že ji zákaznice dostala', function () {
    CardAnswers::answer($this->scene, ocsAsked($this), ['option' => OCS_YES]);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Ozveme se vám.'), ReplyTurns::checkPasses()]);

    expect(ocsRelayFacts($this))->toBe([AnswerRelay::FACTS[AnswerRelay::SENT]]);
});

it('Hlídač u odpovědi řemeslníka vidí, jestli zákaznice zprávu dostala, čeká se na jeho souhlas, nebo nedostala nic', function () {
    $card = ocsAsked($this);
    // Odpověď je pozdější než dřívější zprávy zákaznici i na zastavených hodinách databáze.
    Outbound::at('2026-11-09 10:30');
    CardAnswers::answer($this->scene, $card, ['option' => OCS_YES]);
    $nothing = ocsRelayFacts($this);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(OCS_RELAYED, [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);
    $waits = ocsRelayFacts($this);
    CardAnswers::answer($this->scene, ocsApprovals($this)[0], ['decision' => 'approve']);

    expect([$nothing, $waits, ocsRelayFacts($this)])->toBe([
        [AnswerRelay::FACTS[AnswerRelay::NOTHING]], [AnswerRelay::FACTS[AnswerRelay::WAITS]], [AnswerRelay::FACTS[AnswerRelay::SENT]],
    ]);
});

it('předání zavřené bez vzkazu nic nepředává: zpráva zákaznici odejde', function () {
    $handoff = FollowUpTurns::handoff($this->scene->company, $this->novakova['room']);
    $this->travel(1)->seconds();

    TradesmanTurns::ask($this->scene, 'Tu slevu jí dám, napíšu jí sám. A napiš jí, že souhlasím.', [
        Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => 'Tu slevu jí dám, napíšu jí sám.', 'tell_customer' => false], id: 'call_close'),
        ocsWrite($this), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.'),
    ]);

    expect(ocsBodies($this))->toBe([OCS_TEXT]);
    FollowUpTurns::assertNoJob();
});

it('jinému zákazníkovi zpráva odejde, i když se zákaznici odpověď předává', function () {
    WriteCustomerScene::introduced($this->scene, 'Petr Dvořák', '+420777666555');
    CardAnswers::answer($this->scene, ocsAsked($this), ['option' => OCS_YES]);

    TradesmanTurns::ask($this->scene, 'Dvořákovi napiš, že slevu dostane.', [ocsWrite($this, 'Petr Dvořák'), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem mu to.')]);

    expect(ocsBodies($this))->toBe([OCS_TEXT]);
});

it('odpověď starší než hodina, ke které navazující tah neskončil, další zprávu nedrží', function () {
    $card = ocsAsked($this);
    CardAnswers::answer($this->scene, $card, ['option' => OCS_YES]);
    // Hodiny testu stojí: odpověď se posune do minulosti místo skoku času, který by v tahu přidal další volání modelu.
    DB::connection('pgsql_owner')->table('proposals')->where('id', $card)->update(['answered_at' => DB::raw("answered_at - interval '61 minutes'")]);

    ocsWrites($this);

    expect(ocsBodies($this))->toBe([OCS_TEXT]);
});

it('tichá zákaznice: navazující tah nevznikne, takže se jí odpověď nepředává a nic nedrží', function () {
    $card = ocsAsked($this);
    Outbound::silent($this->scene->company, $this->novakova['person']);

    CardAnswers::answer($this->scene, $card, ['option' => OCS_YES]);

    expect(ocsRelaying($this))->toBeFalse();
    FollowUpTurns::assertNoJob();
});

it('tichá zákaznice a odpověď větou: zápis odpovědi Báře neřekne, že ji zákaznici předá sama', function () {
    $card = ocsAsked($this);
    Outbound::silent($this->scene->company, $this->novakova['person']);

    $model = TradesmanTurns::ask($this->scene, 'Ano, dej jí těch 10 %.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Ano, dej jí těch 10 %.', 'answer' => ['option' => OCS_YES]], id: 'call_answer'),
        Reply::withText('Slevu jsem zapsala.'),
    ]);

    expect(ocsFirstResult($model))->toBe(sprintf(AnswerCardTool::SETTLED_RELAYED, json_encode(['option' => OCS_YES], JSON_UNESCAPED_UNICODE)));
});

it('navazující tah selhal a řemeslník na jeho záložní předání řekne „pošli jí to“: odpověď předá nový navazující tah a do té doby zákaznici nic jiného neodejde', function () {
    $company = $this->scene->company;
    $card = ocsAsked($this);
    CardAnswers::answer($this->scene, $card, ['option' => OCS_YES]);
    // Navazující tah došel na strop kol: skončí zálohou a řemeslník dostane předání, které založil ten tah sám.
    FollowUpTurns::run(new RunFollowUpTurn($company->id, 'room', $this->novakova['room'], AssistantMode::Customer, $card, RecoverAssistantTurn::ROUNDS), []);
    [$failed] = FollowUpTurns::turns($company);
    $fallback = CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'question')->where('turn_id', $failed->id)->sole()->id);
    $this->travel(1)->seconds();

    expect(ocsRelaying($this))->toBeFalse();

    $model = TradesmanTurns::ask($this->scene, 'Ano, pošli jí to.', [
        Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $fallback, 'said' => 'Ano, pošli jí to.', 'tell_customer' => true], id: 'call_close'),
        ocsWrite($this), Reply::withText('Předám jí to.'),
    ]);
    Turns::drainEvents();
    $jobs = Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $fallback);

    expect($jobs)->toHaveCount(1)
        ->and(ocsResult($model))->toBe(WaitingOwnText::RELAYING)
        ->and(ocsRelaying($this))->toBeTrue()
        ->and(ocsBodies($this))->toBe([]);

    FollowUpTurns::run($jobs->sole(), [ReplyTurns::call('Slevu 10 % máte.'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::turns($company))->toHaveCount(2)
        ->and(FollowUpTurns::turns($company)[1]->state)->toBe('done')
        ->and(ocsBodies($this))->toBe(['Slevu 10 % máte.'])
        ->and(ocsRelaying($this))->toBeFalse();
});

it('slíbené předání vymazaného člověka se nepředává', function () {
    $handoff = FollowUpTurns::handoff($this->scene->company, $this->novakova['room']);
    $this->travel(1)->seconds();
    FollowUpTurns::close($this->scene, $handoff);

    expect(ocsRelaying($this))->toBeTrue();
    DB::connection('pgsql_owner')->table('proposals')->where('id', $handoff)->update(['erased_at' => now()]);

    expect(ocsRelaying($this))->toBeFalse();
});

it('karta z místnosti, která se k zákaznici přiřadila: odpověď se předává, i když se na ni ptá stará místnost', function () {
    $other = (string) Rooms::receive($this->scene->company, new IncomingMessage('sms', 'test', 'first', 'Dobrý den, píšu z jiného čísla.', conversationKey: 'other'))->roomId;
    $card = CardAnswers::ask($this->scene->company, $other, [OCS_YES, 'Ne']);
    expect(CompanyActions::run($this->scene->company, new AssignRoom($other, $this->novakova['person']))->ok())->toBeTrue();
    $this->travel(1)->seconds();

    CardAnswers::answer($this->scene, $card, ['option' => OCS_YES]);

    expect(ocsRelaying($this, $other))->toBeTrue()
        ->and(ocsRelaying($this))->toBeTrue();
});

it('zpráva z odpovědi na kartu z přiřazené místnosti čeká: drží, i když se na ni ptá stará místnost', function () {
    $other = (string) Rooms::receive($this->scene->company, new IncomingMessage('sms', 'test', 'first', 'Dobrý den, píšu z jiného čísla.', conversationKey: 'other'))->roomId;
    $card = CardAnswers::ask($this->scene->company, $other, [OCS_YES, 'Ne']);
    expect(CompanyActions::run($this->scene->company, new AssignRoom($other, $this->novakova['person']))->ok())->toBeTrue();
    $this->travel(1)->seconds();

    $waiting = ocsRelayWaits($this, $card);

    expect(ocsWaiting($this, $other))->toBe([$waiting])
        ->and(ocsWaiting($this))->toBe([$waiting]);
});

it('zpráva z odpovědi na kartu vymazaného člověka další zprávu nedrží', function () {
    $card = ocsAsked($this);
    $waiting = ocsRelayWaits($this, $card);

    expect(ocsWaiting($this))->toBe([$waiting]);
    DB::connection('pgsql_owner')->table('proposals')->where('id', $card)->update(['erased_at' => now()]);

    expect(ocsWaiting($this))->toBe([]);
});

it('zpráva navazujícího tahu čeká a zákaznice se ozve: její tah ji má jako čekající odpověď i s faktem, že řemeslník odpověděl; Hlídač ji vidí čekat, i když odpověď na dotaz odešla', function () {
    $waiting = ocsRelayWaits($this, ocsAsked($this));
    Rooms::sms($this->scene->company, '+420777555444', 'Tak co ta sleva?');

    $model = FakeModel::swap([ReplyTurns::call('Pan Hájek o tom ví.', stands: true), ReplyTurns::checkPasses()]);
    Turns::run($this->scene->company, $this->novakova['room']);

    expect(ocsWaiting($this))->toContain($waiting)
        ->and(FollowUpTurns::turnPrompt($model)->system)->toContain('"waiting_reply"')->toContain('answers_waiting_to_send')
        ->and(ocsRelayFacts($this))->toBe([AnswerRelay::FACTS[AnswerRelay::WAITS]]);
});

it('po slevě ťuknutím čeká karta „Poslat nabídku?“: tah řemeslníka zákaznici nic dalšího nepřipraví; po odmítnutí karty zpráva odejde', function () {
    $send = ocsDiscountTapped($this);
    $before = ocsBodies($this);

    expect(ocsWrites($this))->toBe(ocsWaits($this, $send, 'Po slevě 5 %: 6 650 Kč'))
        ->and(ocsApprovals($this))->toBe([$send->id])
        ->and(ocsBodies($this))->toBe($before)
        // Hlídač ve složce vidí, že nabídka se slevou čeká na řemeslníka (v živém přehrání #2361 se na slevu zeptal znovu).
        ->and(ocsRelayFacts($this))->toBe([AnswerRelay::FACTS[AnswerRelay::WAITS]]);
    FollowUpTurns::assertNoJob();

    CardAnswers::answer($this->scene, $send->id, ['decision' => 'decline']);
    expect(ocsRelayFacts($this))->toBe([AnswerRelay::FACTS[AnswerRelay::NOTHING]])
        // Odpověď zákaznici z karty neodešla, i když karta „Poslat nabídku?“ na její zprávu sama neodkazuje, jen na odpověď řemeslníka.
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(RelayedAnswers::class)->answerNotSent(Proposals::load($this->scene->company, $send->id))))->toBeTrue();
    ocsWrites($this, 'Tak jí aspoň napiš, že se jí ozvu.');

    expect(ocsBodies($this))->toBe([...$before, OCS_TEXT]);
});

it('po slevě ťuknutím čeká karta „Poslat nabídku?“: ani Hlídač zákaznici nic dalšího nenapíše', function () {
    $send = ocsDiscountTapped($this);
    $before = ocsBodies($this);
    $company = $this->scene->company;
    CompanyActions::run($company, new RecordCue('room', $this->novakova['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));

    $model = FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => OCS_TEXT, 'topic' => 'messages'], id: 'call_write'), ReplyTurns::silent()]);
    Turns::run($company, $this->novakova['room'], AssistantMode::Watcher);

    expect(ocsResult($model))->toBe(ocsWaits($this, $send, 'Po slevě 5 %: 6 650 Kč'))
        ->and(ocsApprovals($this))->toBe([$send->id])
        ->and(ocsBodies($this))->toBe($before);
});
