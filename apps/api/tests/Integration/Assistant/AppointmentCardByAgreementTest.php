<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\Subjects\Conversation\CardAnswers;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Kartu z pokynu řemeslníka schválí dohoda (#1613 část C, story #1819; zakladatel 8. 12. 2026: úkony termínů z pokynu
 * řemeslníka „Vše do termínů (Doporučeno)“, cesta „Kartu schválí dohoda (Doporučeno)“). Bára založí stejnou kartu jako
 * dnes; s platnou dohodou o termínech ji hned schválí dohoda a vykonavatel provede tentýž řetěz jako po ťuknutí. Výchozí
 * dohody nové firmy (`DefaultAgreements`) s produkční vazbou povolení (`AutonomyRules`), přes šev tahu řemeslníka s fake
 * modelem; vykonavatel doběhne během čekání nástroje ({@see CardOutcomeWaits}). „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | situace | výsledek |
 * |---|---|
 * | „zeptej se jí na středu v 9“ / „zruš mu středu“ s výchozí dohodou | karta vyřízená dohodou, řetěz jako po ťuknutí, výsledek dostane tentýž tah, další tah nevznikne |
 * | totéž bez výchozích dohod, s ukončenou dohodou, s dohodou změněnou na „zeptej se“ | karta čeká na řemeslníka, beze změny |
 * | provedení po schválení dohodou selže (čas mezitím obsazený) | neprovedení jako po ťuknutí, zákazníkovi nic |
 * | možnost karty zapsaná dohodou | výsledek od systému není jeho výrok (`said_on_card`), `answered_via` je dohoda |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

/**
 * Scéna tahu řemeslníka; firma s výchozími dohodami (`$agreements` = 'defaults'), bez nich ('none'), s ukončenými ('ended'),
 * nebo s dohodou o termínech, kterou řemeslník změnil na „zeptej se“ ('forbidden').
 */
function byAgreementScene(string $agreements = 'defaults'): Appointments
{
    $scene = Appointments::scene();
    $agreed = [];
    foreach ($agreements === 'none' ? [] : app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        $agreed[Rules::id(CompanyActions::run($scene->company, $agreement, actor: $scene->tradesman()))] = $agreement;
    }
    // Dohoda platí aspoň chvíli: ukončení ani nahrazení ve stejném okamžiku verze dohody nedovolí.
    test()->travel(1)->minutes();
    foreach ($agreements === 'ended' || $agreements === 'forbidden' ? $agreed : [] as $id => $agreement) {
        Appointments::ok($agreements === 'ended'
            ? CompanyActions::run($scene->company, new EndRule($id), actor: $scene->tradesman())
            : Rules::agree($scene->company, $agreement->kind, 'company', null, Rules::COMPOSED, [...$agreement->params, 'level' => AutonomyKind::ASK], supersedes: $id));
    }
    Turns::drainEvents();
    BlindFake::knows($scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');

    return $scene;
}

/**
 * Pokyn řemeslníka a volání nástroje: `offer` nabídne středu 9:00, `cancel` zruší domluvený termín ve středu 9:00 (vznikne
 * tady). Vrátí text pokynu, jméno nástroje a vstup bez tvrzení.
 *
 * @return array{string, string, array<string, mixed>}
 */
function byAgreementCall(Appointments $scene, string $action): array
{
    if ($action === 'offer') {
        return ['Dej Horákové středu v 9 na zaměření, zeptej se jí.', OfferAppointmentTool::NAME, ['said' => 'zeptej se jí', 'job_id' => $scene->jobId, 'kind' => 'survey',
            'parts' => [['date' => '2026-11-11', 'from_time' => '09:00', 'to_time' => null]], 'text' => 'Dobrý den, hodilo by se vám zaměření {time:1}?']];
    }
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($id, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');

    return ['Nováka ve středu zruš, nestihnu to.', CancelAppointmentTool::NAME, ['said' => 'zruš', 'appointment_id' => $id, 'text' => 'Dobrý den, {time:1} to bohužel nestihnu, termín ruším. Omlouvám se.']];
}

/** Řemeslník dá pokyn `$action`, Bára zavolá nástroj a odpoví; vrátí model tahu. */
function byAgreementTurn(Appointments $scene, string $action): FakeModel
{
    [$text, $tool, $input] = byAgreementCall($scene, $action);
    $call = fn () => Reply::withToolCall($tool, [...$input, 'claims' => TradesmanTurns::saidClaims($scene)], id: 'call_by_agreement');
    $model = TradesmanTurns::ask($scene, $text, [$call, ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    return $model;
}

/** První odstavec výsledku nástroje. */
function byAgreementResult(FakeModel $model): string
{
    [[$result]] = ReplyTurns::results($model);

    return explode("\n\n", $result)[0];
}

/** Vstupy, které tah dostal za běhu po výsledku nástroje (#844); `[]`, když žádné. */
function byAgreementArrived(FakeModel $model): array
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $messages = end($turn)->messages;
    $block = $messages[array_key_last($messages)]->content[0];

    return $block instanceof Text && str_starts_with($block->text, '[') ? json_decode($block->text, true, flags: JSON_THROW_ON_ERROR) : [];
}

function byAgreementCard(Appointments $scene): Proposal
{
    return CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'approval')->sole());
}

/** Další job tahu nad jeho rozhovorem: kolikrát zavolá model (výsledek už dostal tah, který kartu založil). */
function byAgreementNextTurn(Appointments $scene): int
{
    $model = FakeModel::swap([]);
    TradesmanTurns::run($scene);

    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
}

it('řemeslník: s výchozí dohodou kartu nabídky času i zrušení hned schválí dohoda, řetěz proběhne jako po ťuknutí a výsledek dostane tentýž tah', function (string $action, AppointmentState $state) {
    $scene = byAgreementScene();

    $model = byAgreementTurn($scene, $action);
    $arrived = byAgreementArrived($model);
    $card = byAgreementCard($scene);

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and($card->status)->toBe(ProposalStatus::Answered)
        ->and($card->answered_by)->toBe(strtolower($scene->workerId))
        ->and($card->answer)->toMatchArray(['decision' => 'approve', 'by_agreement' => true, 'awaited_in_turn' => true])
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe($state)
        ->and(TradesmanTurns::outbound($scene->company))->toBe(1)
        ->and($arrived)->toHaveCount(1)
        ->and($arrived[0])->not->toHaveKeys(['id', 'from'])
        ->and($arrived[0]['outcome'])->toMatchArray(['answered_via' => 'agreement', 'result' => 'approved'])
        ->and(byAgreementNextTurn($scene))->toBe(0);
})->with(['nabídka času' => ['offer', AppointmentState::AwaitingCustomer], 'zrušení termínu' => ['cancel', AppointmentState::Cancelled]]);

it('bez platné dohody o termínech (firma bez výchozích dohod, ukončená dohoda) karta čeká na řemeslníka jako dnes', function (string $action, string $agreements, string $ready, int $appointments) {
    $scene = byAgreementScene($agreements);

    $model = byAgreementTurn($scene, $action);

    expect(byAgreementResult($model))->toBe($ready)
        ->and(byAgreementCard($scene)->status)->toBe(ProposalStatus::Pending)
        ->and(byAgreementArrived($model))->toBe([])
        ->and(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($scene)))->toBe(array_fill(0, $appointments, AppointmentState::Agreed))
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
})->with([
    'nabídka, bez výchozích dohod' => ['offer', 'none', OfferAppointmentTool::READY, 0],
    'nabídka, ukončená dohoda' => ['offer', 'ended', OfferAppointmentTool::READY, 0],
    'nabídka, dohoda změněná na „zeptej se“' => ['offer', 'forbidden', OfferAppointmentTool::READY, 0],
    'zrušení, bez výchozích dohod' => ['cancel', 'none', CancelAppointmentTool::READY, 1],
    'zrušení, ukončená dohoda' => ['cancel', 'ended', CancelAppointmentTool::READY, 1],
    'zrušení, dohoda změněná na „zeptej se“' => ['cancel', 'forbidden', CancelAppointmentTool::READY, 1],
]);

it('provedení po schválení dohodou selže (čas mezitím zabral jiný domluvený termín): neprovedení jako po ťuknutí a zákazníkovi nic', function () {
    $scene = byAgreementScene();
    $other = $scene->otherCustomer();
    CardOutcomeWaits::worker(fn () => $other->agreed(Appointments::slot('2026-11-11 09:00')));

    $model = byAgreementTurn($scene, 'offer');
    $arrived = byAgreementArrived($model);

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and($arrived)->toHaveCount(1)
        ->and($arrived[0]['outcome'])->toMatchArray(['answered_via' => 'agreement', 'result' => 'failed'])
        ->and(array_filter(HoldTurns::appointments($scene), fn ($appointment) => $appointment->job_id === $scene->jobId))->toBe([])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

it('možnost karty zapsaná dohodou není jeho výrok, i když kartu vyřídila za něj (#1613 část C)', function () {
    $scene = byAgreementScene();
    $card = Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'text', 'text' => 'Co s tím čtvrtečním termínem?', 'options' => ['Ano, zrušit', 'Ne']], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();

    Appointments::ok(CompanyActions::run($scene->company, new AnswerCardByAgreement($card, ['option' => 'Ano, zrušit'], HoldAppointment::class, $scene->customerId), actor: Actor::assistantFor($scene->company->id, $scene->workerId)));
    Turns::drainEvents();
    [$answer, $outcome] = UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, function () use ($card): array {
        $entry = ConversationEntry::query()->where('proposal_id', $card)->where('kind', 'proposal_outcome')->sole();

        return [app(CardAnswers::class)->answers([$entry])[$entry->id], app(CardAnswers::class)->systemOutcomes([$entry])[$entry->id]];
    }));

    expect($answer['said_on_card'])->toBeNull()
        ->and($outcome['answered_via'])->toBe('agreement');
});
