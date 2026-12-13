<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Internal\ToolStepJournal;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Outgoing\CustomerReply\CustomerReplyChannel;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\WatcherMessage\WatcherMessageChannel;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\CheckedText\CheckedTextScope;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\CheckedReply;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Šev sdíleného jádra textu po kontrole (#1281 A1): místnost dává volající, ne subjekt tahu. Tah je nad místností
 * zákaznice A a text jde do místnosti zákazníka B (jako v A2 z myšlení). Opora tvrzení, rozsah povolení oblasti
 * u stropu brány i zprávy zákazníka pro kontrolu jsou z místnosti B. „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * A2a: tah z podnětů vstup ze zpráv nemá, takže kanál scénáře, druh kontroly i to, jak textu říká, dává volající:
 *
 * | Situace | Výsledek |
 * |---|---|
 * | tah z podnětů, kanál od volajícího, text bez tvrzení | projde kontrolou zahajované zprávy se zprávami zákazníka místnosti |
 * | tah z podnětů bez kanálu od volajícího | chyba programu (`LogicException`), kontrola se nevolá |
 * | kontrola najde slib bez opory | text neprojde, výsledek začíná slovy volajícího |
 * | text po kontrole jako zahajovaná zpráva | není odpovědí tahu v rozhovoru |
 * | strop brány u textu s jinými slovy volajícího | výsledek začíná jeho slovy |
 * | strop brány, pak nález kontroly | strop brány je nález (#1716): druhý nález končí tah zálohou |
 */

uses(CleanDatabase::class);

const CHECKED_TEXT_B_PHONE = '602111222';

beforeEach(function () {
    Turns::registerTestModules();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->a = Appointments::scene();
    $this->b = $this->a->otherCustomer(CHECKED_TEXT_B_PHONE);
    // Čas, který čeká na odpověď zákazníka: domluvený termín zákazník zná a brána by se na něj neptala (#1990).
    $this->appointment = $this->b->held($this->b->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Rooms::sms($this->b->company, CHECKED_TEXT_B_PHONE, 'Tady zákazník B.');
    $this->roomA = HoldTurns::room($this->a);
    $this->roomB = HoldTurns::room($this->b);
    $last = (string) Rooms::sms($this->a->company, '777123456', 'Tady zákaznice A.')->messageId;
    $this->turn = app(TurnJournal::class)->start($this->a->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $this->roomA, null, $last, 'test')
        ?? throw new LogicException('Tah místnosti nevznikl.');
});

afterEach(fn () => Turns::repairInserts());

/** Volání s tvrzením termínu zákazníka B. */
function checkedTextCall(string $appointment): ToolCall
{
    return new ToolCall('call_reply', ReplyCustomerTool::NAME, json_encode([
        'text' => 'Přijedeme {claim:1}.',
        'claims' => [['kind' => AppointmentClaim::NAME, 'appointment_id' => $appointment]],
    ], JSON_THROW_ON_ERROR));
}

/** Strop brány „proveď a oznam“ s povolenou oblastí v rozsahu zákazníka `$person`. */
function checkedTextGranted(string $person): VerdictCeiling
{
    return VerdictCeiling::gate(Verdict::ExecuteAndNotify, $person, true);
}

/**
 * Jádro s místností `$room` za asistenta pod stropem `$ceiling`; bez `$ceiling` za asistenta bez stropu z brány. Volání
 * je první v odpovědi `$reply`: volání pod klíčem, který už výsledek má, šev bere jako přehrávané obnoveným tahem.
 */
function checkedTextOf(AssistantTurn $turn, string $room, ?VerdictCeiling $ceiling, bool $sends, string $appointment, string $channel = CustomerReplyChannel::NAME, int $reply = 1): mixed
{
    $actor = Actor::assistant($turn->companyId);
    $actor = $ceiling === null ? $actor : $actor->under($ceiling);

    return checkedTextJudged($channel, checkedTextCall($appointment), new ToolRun($turn, "turn:{$turn->id}:{$reply}:0", $actor), new CheckedTextScope($room, $sends));
}

/**
 * Návrh jádra textu zákazníkovi a verdikt švu kanálem `$channel`: hotový text jako pole, jinak výsledek pro model.
 *
 * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
 */
function checkedTextJudged(string $channel, ToolCall $call, ToolRun $run, CheckedTextScope $scope): array|ToolOutcome
{
    $verdict = app(OutgoingText::class)->judge(app(OutgoingChannels::class)->get($channel), $run, fn () => app(CheckedText::class)->of($call, $run, $scope));

    return $verdict->draft === null ? $verdict->outcome() : ['text' => $verdict->draft->text, 'draft' => $verdict->draft->written, 'claims' => $verdict->draft->claims];
}

it('tvrzení ověří scénář zákazníka místnosti, kterou dá volající, ne subjektu tahu', function () {
    $claims = app(ReplyClaims::class);
    $call = checkedTextCall($this->appointment);

    expect($claims->inRoom($call, $this->turn, $this->roomB)[1][0]['support'])->not->toBeNull()
        ->and($claims->of($call, $this->turn)[1][0]['support'])->toBeNull();
});

it('scénář tvrzení se čte pro kanál od volajícího, bez něj pro kanál vstupu tahu', function () {
    $claims = app(ReplyClaims::class);
    $call = checkedTextCall($this->appointment);
    $phone = Outbound::customer($this->a->company, 'phone', '+420603555666');
    $phoneTurn = app(TurnJournal::class)->start($this->a->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $phone['room'], null, $phone['input'], 'test')
        ?? throw new LogicException('Tah po hovoru nevznikl.');

    // „Radši zavolám“ scénář nabízí jen mimo hovor: podle něj je vidět, pro který kanál se četl.
    expect($claims->inRoom($call, $this->turn, $this->roomB)[0]->quickChoices)->toContain('Radši zavolám')
        ->and($claims->inRoom($call, $this->turn, $this->roomB, 'phone')[0]->quickChoices)->not->toContain('Radši zavolám')
        ->and($claims->inRoom($call, $phoneTurn, $phone['room'])[0]->quickChoices)->not->toContain('Radši zavolám')
        ->and($claims->inRoom($call, $phoneTurn, $phone['room'], 'sms')[0]->quickChoices)->toContain('Radši zavolám');
});

it('zprávy zákazníka pro kontrolu jsou z místnosti, kterou dá volající', function () {
    $facts = app(CheckFacts::class);

    expect(array_column($facts->customerSaidIn($this->turn, $this->roomB), 'body'))->toBe(['Dobrý den, kape mi baterie.', 'Tady zákazník B.'])
        ->and(array_column($facts->customerSaidIn($this->turn, $this->roomA), 'body'))->toBe(['Dobrý den, kape mi baterie.', 'Tady zákaznice A.']);
});

it('jádro složí text z tvrzení zákazníka B a kontrola dostane jeho zprávy', function () {
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, checkedTextGranted($this->b->customerId), false, $this->appointment);

    expect($text)->toBeArray()
        ->and($text['text'])->toStartWith('Přijedeme ve středu 11. listopadu')
        ->and(array_column(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['customer_said'], 'body'))->toBe(['Dobrý den, kape mi baterie.', 'Tady zákazník B.']);
});

it('strop brány se u textu, který odejde hned, počítá v rozsahu zákazníka místnosti, kterou dá volající', function () {
    GrantedAreas::install(true, onlyFor: $this->b->customerId);
    FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, checkedTextGranted($this->b->customerId), true, $this->appointment);

    expect(GrantedAreas::$scopes)->toBe([$this->b->customerId])
        ->and($text)->toBeArray();
});

it('text, který odejde hned, bez stropu z brány neodejde ani s povolenou oblastí: platí nejpřísnější strop', function () {
    GrantedAreas::install(true, onlyFor: $this->b->customerId);
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, null, true, $this->appointment);

    expect($text)->toBeInstanceOf(ToolOutcome::class)
        ->and($text->text)->toStartWith(ReplyCustomerTool::NOT_SENT)
        ->and($text->failure)->toBe(AttemptFailure::Finding)
        ->and(ReplyTurns::checkCalls($model))->toBe([]);
});

it('nález stropu brány začíná slovy volajícího, ne slovy odpovědi', function () {
    GrantedAreas::install(true, onlyFor: $this->b->customerId);
    FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, null, true, $this->appointment, WatcherMessageChannel::NAME);

    expect($text)->toBeInstanceOf(ToolOutcome::class)
        ->and($text->text)->toStartWith('Zpráva neodešla, přepiš ji');
});

it('text, který odejde hned, pod stropem brány nižším než rozhodnutí o tvrzení neodejde ani s povolenou oblastí', function () {
    GrantedAreas::install(true, onlyFor: $this->b->customerId);
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = checkedTextOf($this->turn, $this->roomB, VerdictCeiling::gate(Verdict::Execute, $this->b->customerId, false), true, $this->appointment);

    expect($text)->toBeInstanceOf(ToolOutcome::class)
        ->and($text->text)->toStartWith(ReplyCustomerTool::NOT_SENT)
        ->and($text->failure)->toBe(AttemptFailure::Finding)
        ->and(ReplyTurns::checkCalls($model))->toBe([]);
});

it('strop brány je nález (#1716): po něm stačí jeden nález kontroly a tah končí zálohou, pokus navíc nedostane', function () {
    GrantedAreas::install(true, onlyFor: $this->b->customerId);
    $model = FakeModel::swap([ReplyTurns::checkFinds('Přijedeme')]);
    $call = checkedTextCall($this->appointment);

    $above = checkedTextOf($this->turn, $this->roomB, null, true, $this->appointment);
    $steps = app(ToolStepJournal::class);
    $steps->recordVerdict($this->turn, 1, 0, $call, new GateVerdict(ExecuteDecision::NAME));
    $steps->recordResult($this->turn, 1, 0, $call, $above, 0);
    $found = checkedTextOf($this->turn, $this->roomB, checkedTextGranted($this->b->customerId), true, $this->appointment, reply: 2);

    expect($found)->toBeInstanceOf(ToolOutcome::class)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and($found->failure)->toBe(AttemptFailure::Finding)
        ->and($found->endsTurn)->toBeTrue()
        ->and($found->text)->toStartWith(ReplyCustomerTool::NO_ATTEMPTS);
});

/** Jádro nad tahem z podnětů (bez vstupu ze zpráv) s textem bez tvrzení do místnosti `$room`, kontrolou zahajované zprávy. */
function initiatedTextOf(string $companyId, string $room, ?string $channel): mixed
{
    $turn = app(TurnJournal::class)->start($companyId, AssistantMode::Watcher, RoomTurnSubject::NAME, $room, null, null, 'test', CueStart::TRIGGER)
        ?? throw new LogicException('Tah z podnětů nevznikl.');
    $call = new ToolCall('call_write', 'write_customer', json_encode(['text' => 'Poslal jste už ty fotky?'], JSON_THROW_ON_ERROR));
    $scope = new CheckedTextScope($room, true, $channel);

    return checkedTextJudged(WatcherMessageChannel::NAME, $call, new ToolRun($turn, "turn:{$turn->id}:1:0", Actor::assistant($companyId)), $scope);
}

/** @return list<Prompt> kontrolní volání zahajované zprávy */
function initiatedChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

it('tah z podnětů s kanálem od volajícího: text bez tvrzení projde kontrolou zahajované zprávy', function () {
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $text = initiatedTextOf($this->b->company->id, $this->roomB, 'sms');

    $checks = initiatedChecks($model);
    expect($text)->toBe(['text' => 'Poslal jste už ty fotky?', 'draft' => 'Poslal jste už ty fotky?', 'claims' => []])
        ->and($checks)->toHaveCount(1)
        ->and(ReplyTurns::checkInput($checks[0])['reply'])->toBe('Poslal jste už ty fotky?')
        ->and(ReplyTurns::checkInput($checks[0])['claims'])->toBe([])
        ->and(array_column(ReplyTurns::checkInput($checks[0])['customer_said'], 'body'))->toBe(['Dobrý den, kape mi baterie.', 'Tady zákazník B.']);
});

it('tah z podnětů bez kanálu od volajícího je chyba programu a kontrola se nevolá', function () {
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    expect(fn () => initiatedTextOf($this->b->company->id, $this->roomB, null))->toThrow(LogicException::class, 'nebere vstupy ze zpráv')
        ->and($model->prompts())->toBe([]);
});

it('nález kontroly zahajované zprávy: text neprojde a výsledek začíná slovy volajícího', function () {
    FakeModel::swap([ReplyTurns::checkFinds('Poslal jste už ty fotky?')]);

    $text = initiatedTextOf($this->b->company->id, $this->roomB, 'sms');

    expect($text)->toBeInstanceOf(ToolOutcome::class)
        ->and($text->isError)->toBeTrue()
        ->and($text->text)->toStartWith('Zpráva neodešla, tohle v ní nemá oporu: „Poslal jste už ty fotky?“');
});

it('text po kontrole jako zahajovaná zpráva není odpovědí tahu v rozhovoru a tvrzení si nese dál', function () {
    $reply = new CheckedReply('Poslal jste už ty fotky?', [['kind' => 'info']]);

    expect($reply->partOfConversation())->toBeTrue()
        ->and($reply->initiated()->partOfConversation())->toBeFalse()
        ->and($reply->initiated()->claims)->toBe($reply->claims)
        ->and($reply->initiated()->allowedWhenSilent())->toBeFalse();
});
