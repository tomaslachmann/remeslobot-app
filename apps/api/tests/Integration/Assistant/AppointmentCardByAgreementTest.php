<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Assistant\Approvals\ApprovalStreaks;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Subjects\Conversation\CardAnswers;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CardByAgreement\CardByAgreement;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Commands\CancelWithoutMessage\CancelWithoutMessageCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\AnswerOptions;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\ApprovalWords;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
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
 * | „zeptej se jí na středu v 9“ / „zruš mu středu“ / „přesuň ho na čtvrtek v 10“ (#1601) s výchozí dohodou nebo s dohodou jen pro tohoto zákazníka | karta vyřízená dohodou, řetěz jako po ťuknutí, výsledek dostane tentýž tah, další tah nevznikne |
 * | totéž bez výchozích dohod, s ukončenou dohodou, s dohodou změněnou na „zeptej se“, s dohodou jen pro jiného zákazníka | karta čeká na řemeslníka, beze změny |
 * | nabídka a přesun u zákazníka „mluvím jen já“ s výchozí dohodou | nic nevznikne: karta, úkon ani zpráva, Bára dostane důvod (review #2164 B1) |
 * | zrušení u zákazníka „mluvím jen já“ s výchozí dohodou | karta jen se zrušením čeká na řemeslníka (dohoda u „mluvím jen já“ neplatí, `AutonomyRules`), nic neodešlo, otázka na zprávu až po zrušení (zakladatel 21. a 22. 12. 2026) |
 * | zrušení u zákazníka „nikdy mu sama nepiš“ s výchozí dohodou | termín zrušený hned, nic neodešlo, tentýž tah to ví a otázka na jednu zprávu čeká (zakladatel 22. 12. 2026) |
 * | provedení po schválení dohodou selže (čas mezitím obsazený) | neprovedení jako po ťuknutí, zákazníkovi nic |
 * | vykonavatel do stropu čekání nedoběhne; obnovený tah | „vyřizuji“, karta zodpovězená jednou, výsledek spustí jeden další tah; druhá odpověď nevznikne |
 * | odpověď zapsaná dohodou | výsledek od systému není jeho výrok (`said_on_card`), `answered_via` je dohoda |
 * | další zpráva po kartě vyřízené dohodou | výsledek toho volání je v paměti nástrojů dřívější stav: kartu provedl vykonavatel mimo volání (#2373) |
 * | dohoda schválí kartu mimo dobu zpráv (úterý 20:00, 7:00) | úkon hned, zpráva zákazníkovi čeká na začátek doby zpráv a výsledek to říká (#2549) |
 * | řemeslník zahajování zpráv vypnul, nebo doba zpráv začne až po čase, o kterém zpráva mluví | karta čeká na řemeslníka, nic neproběhne; po jeho souhlasu úkon i zpráva jako dnes (#2549) |
 * | dohoda schválí kartu v noci (úterý 23:00) | úkon hned, zpráva zákazníkovi čeká do středy 8:00 a výsledek to říká (zakladatel 9. 12. 2026) |
 *
 * Pojistky samotné akce (kterou kartu a jakou odpovědí dohoda vyřídit smí) jsou v `AnswerCardByAgreementGuardsTest`.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    Queue::fake();
    // I hodiny databáze: podle nich se dohoda ptá, jestli se to zákazník dozví včas.
    Outbound::at('2026-11-09 10:00');
});

/**
 * Scéna tahu řemeslníka; firma s výchozími dohodami (`$agreements` = 'defaults'), bez nich ('none'), s ukončenými ('ended'),
 * s dohodou o termínech, kterou řemeslník změnil na „zeptej se“ ('forbidden'), s výchozími dohodami a zákazníkem
 * „mluvím jen já“ ('silent') nebo s „nikdy mu sama nepiš“ ('never'), nebo s ukončenými dohodami firmy a dohodou o termínech jen pro jiného zákazníka
 * ('other_customer') či jen pro zákazníka scény ('this_customer').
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
    $ended = in_array($agreements, ['ended', 'other_customer', 'this_customer'], true);
    foreach ($ended || $agreements === 'forbidden' ? $agreed : [] as $id => $agreement) {
        // Úroveň mají jen dohody o samostatnosti, dohoda o odpovědích zákazníkům (#1446) ne.
        // Nahrazení dohody o širší oblasti ukončí i dohodu o užší s jinou úrovní (`message_receipts` uvnitř zpráv, #56).
        if (! $ended && ($agreement->kind !== AutonomyKind::NAME || Rules::version($scene->company, $id)->valid_until !== null)) {
            continue;
        }
        Appointments::ok($ended
            ? CompanyActions::run($scene->company, new EndRule($id), actor: $scene->tradesman())
            : Rules::agree($scene->company, $agreement->kind, 'company', null, Rules::COMPOSED, [...$agreement->params, 'level' => AutonomyKind::ASK], supersedes: $id));
    }
    $person = ['other_customer' => fn () => $scene->otherCustomer()->customerId, 'this_customer' => fn () => $scene->customerId][$agreements] ?? null;
    if ($person !== null) {
        Appointments::ok(Rules::agree($scene->company, AutonomyKind::NAME, Person::ENTITY, $person(), Rules::COMPOSED, ['level' => AutonomyKind::ACT, 'area' => 'appointments']));
    }
    if ($agreements === 'never') {
        Appointments::ok(Rules::agree($scene->company, 'never_initiate', Person::ENTITY, $scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));
    }
    if ($agreements === 'silent') {
        Outbound::silent($scene->company, $scene->customerId);
    }
    Turns::drainEvents();
    BlindFake::knows($scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');

    return $scene;
}

/**
 * Pokyn řemeslníka a volání nástroje: `offer` nabídne čas `$start` (středa 9:00), `cancel` zruší domluvený termín v tom
 * čase (vznikne tady), `reschedule` ho přesune na čtvrtek 10:00 (#1601). Vrátí text pokynu, jméno nástroje a vstup bez tvrzení.
 *
 * @return array{string, string, array<string, mixed>}
 */
function byAgreementCall(Appointments $scene, string $action, string $start = '2026-11-11 09:00', string $to = '2026-11-12 10:00'): array
{
    [$date, $time] = explode(' ', $start);
    if ($action === 'offer') {
        return ['Dej Horákové středu v 9 na zaměření, zeptej se jí.', OfferAppointmentTool::NAME, ['said' => 'zeptej se jí', 'job_id' => $scene->jobId, 'kind' => 'survey',
            'parts' => [['date' => $date, 'from_time' => $time, 'to_time' => null]], 'text' => 'Pan Hájek by mohl přijet na zaměření {time:1}. Hodilo by se vám to?']];
    }
    $id = $scene->agreed(Appointments::slot($start));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($id, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');

    if ($action === 'reschedule') {
        return ['Nováka přesuň na čtvrtek na deset.', RescheduleAppointmentTool::NAME, ['said' => 'přesuň', 'appointment_id' => $id,
            'parts' => [['date' => explode(' ', $to)[0], 'from_time' => explode(' ', $to)[1], 'to_time' => null]], 'text' => 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?']];
    }

    return ['Nováka ve středu zruš, nestihnu to.', CancelAppointmentTool::NAME, ['said' => 'zruš', 'appointment_id' => $id, 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší. Omlouvá se.']];
}

/** Kolik karet termínů doloží nabídku samostatnosti pro celou firmu (#264). */
function byAgreementProof(Appointments $scene): int
{
    return CompanyContext::run($scene->company->id, fn () => count(app(ApprovalStreaks::class)
        ->of(app(RuleKinds::class)->get(AutonomyKind::NAME), 'appointments', app(CompanyScopeType::class), $scene->company->id)));
}

/** Řemeslník dá pokyn `$action`, Bára zavolá nástroj a odpoví; vrátí model tahu. */
function byAgreementTurn(Appointments $scene, string $action, string $start = '2026-11-11 09:00', string $to = '2026-11-12 10:00'): FakeModel
{
    [$text, $tool, $input] = byAgreementCall($scene, $action, $start, $to);
    $call = fn () => Reply::withToolCall($tool, $input, id: 'call_by_agreement');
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

it('řemeslník: s platnou dohodou kartu nabídky času, přesunu i zrušení hned schválí dohoda, řetěz proběhne jako po ťuknutí a výsledek dostane tentýž tah', function (string $action, AppointmentState $state, string $agreements) {
    $scene = byAgreementScene($agreements);

    $model = byAgreementTurn($scene, $action);
    $arrived = byAgreementArrived($model);
    $card = byAgreementCard($scene);
    // Přesun: původní termín platí a poslední je nový čas čekající na zákazníka.
    $appointments = HoldTurns::appointments($scene);

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and($card->status)->toBe(ProposalStatus::Answered)
        ->and($appointments[0]->state)->toBe($action === 'reschedule' ? AppointmentState::Agreed : $state)
        ->and($card->answered_by)->toBe(strtolower($scene->workerId))
        ->and($card->answer)->toMatchArray(['decision' => 'approve', 'by_agreement' => true, 'awaited_in_turn' => true])
        ->and(end($appointments)->state)->toBe($state)
        ->and(TradesmanTurns::outbound($scene->company))->toBe(1)
        ->and($arrived)->toHaveCount(1)
        ->and($arrived[0])->not->toHaveKeys(['id', 'from'])
        ->and($arrived[0]['outcome'])->toMatchArray(['answered_via' => 'agreement', 'result' => 'approved'])
        ->and(byAgreementNextTurn($scene))->toBe(0);
})->with(['nabídka času' => ['offer', AppointmentState::AwaitingCustomer], 'zrušení termínu' => ['cancel', AppointmentState::Cancelled], 'přesun termínu' => ['reschedule', AppointmentState::AwaitingCustomer]])
    ->with(['výchozí dohoda firmy' => 'defaults', 'dohoda jen pro tohoto zákazníka, dohoda firmy ukončená' => 'this_customer']);

it('bez platné dohody o termínech pro tohoto zákazníka karta čeká na řemeslníka jako dnes', function (string $action, string $agreements, string $ready, int $appointments) {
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
    'nabídka, dohoda jen pro jiného zákazníka a dohoda firmy ukončená' => ['offer', 'other_customer', OfferAppointmentTool::READY, 0],
    'zrušení, dohoda jen pro jiného zákazníka a dohoda firmy ukončená' => ['cancel', 'other_customer', CancelAppointmentTool::READY, 1],
    'přesun, bez výchozích dohod' => ['reschedule', 'none', RescheduleAppointmentTool::READY, 1],
    'přesun, dohoda změněná na „zeptej se“' => ['reschedule', 'forbidden', RescheduleAppointmentTool::READY, 1],
    'přesun, dohoda jen pro jiného zákazníka a dohoda firmy ukončená' => ['reschedule', 'other_customer', RescheduleAppointmentTool::READY, 1],
]);

it('dohoda „sama“ u zákazníka „mluvím jen já“: nabídka ani přesun nevzniknou, termíny beze změny a Bára dostane důvod', function (string $action, string $refusal, int $appointments) {
    $scene = byAgreementScene('silent');

    $model = byAgreementTurn($scene, $action);

    expect(byAgreementResult($model))->toBe($refusal.CustomerBans::SILENT)
        ->and(CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'approval')->count()))->toBe(0)
        ->and(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($scene)))->toBe(array_fill(0, $appointments, AppointmentState::Agreed))
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
})->with([
    'nabídka' => ['offer', OfferAppointmentTool::NOT_RAISED, 0],
    'přesun' => ['reschedule', OfferAppointmentTool::NOT_RAISED, 1],
]);

it('dohoda „sama“ u zákazníka „mluvím jen já“: karta zrušení bez zprávy čeká na řemeslníka (dohoda u „mluvím jen já“ neplatí), nic neodešlo a Bára dostane důvod', function () {
    $scene = byAgreementScene('silent');

    $model = byAgreementTurn($scene, 'cancel');

    expect(byAgreementResult($model))->toBe(CancelAppointmentTool::READY_SILENT)
        ->and(byAgreementCard($scene)->status)->toBe(ProposalStatus::Pending)
        ->and(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($scene)))->toBe([AppointmentState::Agreed])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

it('dohoda „sama“ u „nikdy mu sama nepiš“: termín se zruší hned bez zprávy, tentýž tah se dozví, že nic neodešlo, a otázka na zprávu čeká na řemeslníka', function () {
    $scene = byAgreementScene('never');

    $model = byAgreementTurn($scene, 'cancel');
    $cards = CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderBy('created_at')->orderBy('id')->get()->all());

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and(byAgreementArrived($model)[0]['outcome']['answer'])->toContain(CancelWithoutMessageCommand::NOTE)
        ->and(array_map(fn (Proposal $card) => $card->status, $cards))->toBe([ProposalStatus::Answered, ProposalStatus::Pending])
        ->and(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($scene)))->toBe([AppointmentState::Cancelled])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

// Zakázku nabídky vybral model: kartu schválí dohoda, jen když ji pouští jistý cíl (zákazník, firma) a zakázka ani jiná
// otevřená zakázka zákazníka nic nezpřísňuje (#2537).
it('nabídka času a dohoda na zakázce: zakázka od modelu úkon jen zpřísní, sama ho nepustí', function (string $company, array $jobs, ProposalStatus $status) {
    $scene = byAgreementScene($company);
    foreach ($jobs as $which => $level) {
        $job = $which === 'offered' ? $scene->jobId : Jobs::create($scene->company, $scene->customerId, 'Kuchyň');
        Appointments::ok(Rules::agree($scene->company, AutonomyKind::NAME, 'job', $job, Rules::COMPOSED, ['level' => $level, 'area' => 'appointments']));
    }

    byAgreementTurn($scene, 'offer');
    $card = byAgreementCard($scene);
    $sent = TradesmanTurns::outbound($scene->company);
    if ($status === ProposalStatus::Pending) {
        // Řemeslník kartu viděl a schválil: zakázku tím potvrdil a dohod se nikdo neptá.
        Proposals::answer($scene->company, $scene->workerId, $card->id, ['decision' => 'approve']);
        Turns::drainEvents();
    }

    expect($card->status)->toBe($status)
        ->and($sent)->toBe($status === ProposalStatus::Pending ? 0 : 1)
        ->and(TradesmanTurns::outbound($scene->company))->toBe(1);
})->with([
    'firma „zeptej se“, navržená „jednej sama“' => ['forbidden', ['offered' => 'act'], ProposalStatus::Pending],
    'jen navržená „jednej sama“' => ['none', ['offered' => 'act'], ProposalStatus::Pending],
    'firma „jednej sama“, jiná „zeptej se“' => ['defaults', ['other' => 'ask'], ProposalStatus::Pending],
    'firma „jednej sama“, navržená „zeptej se“' => ['defaults', ['offered' => 'ask'], ProposalStatus::Pending],
    'jen jiná „jednej sama“' => ['none', ['other' => 'act'], ProposalStatus::Pending],
    'firma i navržená „jednej sama“' => ['defaults', ['offered' => 'act'], ProposalStatus::Answered],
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
        // Ani neprovedenou kartu z dohody výsledek nepopisuje jako jeho schválení.
        ->and($arrived[0]['outcome']['answer'])->toStartWith(ApprovalWords::BY_AGREEMENT.' Nešlo to: ')
        ->and(array_filter(HoldTurns::appointments($scene), fn ($appointment) => $appointment->job_id === $scene->jobId))->toBe([])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(0);
});

it('vykonavatel do stropu čekání nedoběhne: „vyřizuji“, karta zodpovězená jednou a výsledek spustí právě jeden další tah', function () {
    $scene = byAgreementScene();
    CardOutcomeWaits::stalled();

    $model = byAgreementTurn($scene, 'offer');
    $card = byAgreementCard($scene);
    $next = FakeModel::swap([Reply::withText('Nabídla jsem jí středu.')]);
    TradesmanTurns::run($scene);
    $input = json_decode(Turns::inputsOf($next->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    expect(byAgreementResult($model))->toBe(CardByAgreement::PENDING)
        ->and(byAgreementArrived($model))->toBe([])
        ->and(byAgreementAnswers($scene, $card->id))->toBe(1)
        ->and($card->answer)->toMatchArray(['by_agreement' => true, 'awaited_in_turn' => true])
        ->and($input[0]['outcome'] ?? [])->toMatchArray(['answered_via' => 'agreement', 'result' => 'approved'])
        ->and(TradesmanTurns::outbound($scene->company))->toBe(1)
        ->and(byAgreementNextTurn($scene))->toBe(0);
});

it('obnovený tah se stejným klíčem: druhou odpověď dohodou nezapíše a jen znovu počká na výsledek', function () {
    $scene = byAgreementScene();
    [$text, $tool, $input] = byAgreementCall($scene, 'offer');
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => $text]);
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_by_agreement'), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => TradesmanTurns::run($scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    CardOutcomeWaits::$waits = 0;
    TradesmanTurns::run($scene);
    Turns::drainEvents();
    $card = byAgreementCard($scene);

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and(CardOutcomeWaits::$waits)->toBeGreaterThan(0)
        ->and(byAgreementAnswers($scene, $card->id))->toBe(1)
        ->and(CompanyContext::run($scene->company->id, fn () => DB::table('action_invocations')->where('command_type', AnswerCardByAgreement::class)->count()))->toBe(1)
        ->and(byAgreementArrived($model))->toHaveCount(1)
        ->and(TradesmanTurns::outbound($scene->company))->toBe(1)
        ->and(byAgreementNextTurn($scene))->toBe(0);
});

it('odpověď zapsaná dohodou není jeho výrok, i když kartu vyřídila za něj (#1613 část C)', function (bool $byAgreement, ?string $said, string $via) {
    $scene = byAgreementScene();
    $card = Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'text', 'text' => 'Co s tím čtvrtečním termínem?', 'options' => ['Ano, zrušit', 'Ne']], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    Appointments::ok(Proposals::answer($scene->company, $scene->workerId, $card, ['option' => 'Ano, zrušit']));
    Turns::drainEvents();
    // Dohoda kartu otázky schválit nesmí (test výše); podmínku výroku proto zkouší uložená odpověď se znakem dohody.
    if ($byAgreement) {
        $stored = Proposals::load($scene->company, $card)->answer;
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['answer' => json_encode([...$stored, 'by_agreement' => true], JSON_THROW_ON_ERROR)]);
    }
    [$answer, $outcome] = UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, function () use ($card): array {
        $entry = ConversationEntry::query()->where('proposal_id', $card)->where('kind', 'proposal_outcome')->sole();

        return [app(CardAnswers::class)->answers([$entry])[$entry->id], app(CardAnswers::class)->systemOutcomes([$entry])[$entry->id]];
    }));

    expect($answer['said_on_card'])->toBe($said)
        ->and($outcome['answered_via'])->toBe($via);
})->with([
    'odpověď dohodou' => [true, null, 'agreement'],
    'jeho ťuknutí (kontrola, že test umí selhat)' => [false, 'Ano, zrušit', 'card'],
]);

it('dohoda schválí kartu v noci: úkon proběhne hned, zpráva zákazníkovi počká na ráno a výsledek tahu to říká', function (string $action, AppointmentState $state) {
    $scene = byAgreementScene();
    // Skutečná fronta odchozích zpráv: čekání na ráno je `held_until` zařazené zprávy.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-10 23:00');

    $model = byAgreementTurn($scene, $action);
    $arrived = byAgreementArrived($model);
    $sent = Outbound::outgoing($scene->company, HoldTurns::room($scene));

    expect(byAgreementCard($scene)->status)->toBe(ProposalStatus::Answered)
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe($state)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->held_until?->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'))->toBe('2026-11-11 08:00')
        ->and($arrived[0]['outcome'])->toMatchArray(['answered_via' => 'agreement', 'result' => 'approved', 'answer' => ApprovalWords::BY_AGREEMENT.' Zpráva zákazníkovi čeká a odejde ve středu 11. listopadu v 8:00.']);
})->with(['nabídka času' => ['offer', AppointmentState::AwaitingCustomer], 'zrušení termínu' => ['cancel', AppointmentState::Cancelled]]);

// Č10 (#2549, ADR 0051, Čas odeslání; zakladatel 27. 12. 2026: „Čeká vždy“): kartu vyřídila dohoda, takže zpráva čeká na dobu
// zpráv jako od Báry samé, i ve dne a o víkendu; nahrazuje charakterizaci „odejde hned“ (#2536).
it('dohoda schválí kartu mimo dobu zpráv: úkon proběhne hned, zpráva zákazníkovi počká na její začátek a výsledek řekne kdy', function (string $at, string $opens, string $spoken) {
    $scene = byAgreementScene();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at($at);

    $arrived = byAgreementArrived(byAgreementTurn($scene, 'offer'));
    [$queued] = Outbound::outgoing($scene->company, HoldTurns::room($scene));
    Outbound::dispatch(Outbound::at($at)->addMinutes(5)->format('Y-m-d H:i'));
    $soon = Outbound::message($scene->company, $queued->id)->status;
    Outbound::dispatch($opens);

    expect(byAgreementCard($scene)->status)->toBe(ProposalStatus::Answered)
        // „Hned“ dohoda neřekla: uložená odpověď čas nenese, i když ho karta nabízí.
        ->and(byAgreementCard($scene)->answer)->not->toHaveKey(SendTimeOffer::ANSWER)
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::AwaitingCustomer)
        ->and($queued->held_until?->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'))->toBe($opens)
        ->and($soon)->toBe(OutboundStatus::Queued)
        ->and($arrived[0]['outcome']['answer'])->toBe(ApprovalWords::BY_AGREEMENT." Zpráva zákazníkovi čeká a odejde {$spoken}.")
        ->and(Outbound::message($scene->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->with([
    'úterý 20:00' => ['2026-11-10 20:00', '2026-11-11 08:00', 've středu 11. listopadu v 8:00'],
    'úterý 7:00' => ['2026-11-10 07:00', '2026-11-10 08:00', 'v úterý 10. listopadu v 8:00'],
]);

it('termín, který mezitím zmizel, výpis karet neshodí: karta jen nenabízí čas odeslání', function (string $action) {
    $scene = byAgreementScene('none');
    Outbound::at('2026-11-10 20:00');
    byAgreementTurn($scene, $action);
    $card = byAgreementCard($scene);
    $options = fn (): AnswerOptions => CompanyContext::run($scene->company->id, fn (): AnswerOptions => app(ApprovalType::class)->answerOptions($card));
    $before = $options()->sendTime;
    $id = $card->payload['command']['input']['steps'][0]['input']['appointment_id'];
    $card->payload = json_decode(str_replace($id, (string) Str::uuid7(), json_encode($card->payload, JSON_THROW_ON_ERROR)), true, flags: JSON_THROW_ON_ERROR);

    expect($before)->not->toBeNull()
        ->and($options()->choices)->toBe([['decision' => 'approve'], ['decision' => 'decline']]);
})->with(['přesun' => 'reschedule', 'zrušení' => 'cancel']);

/** Karta `$action` nad termínem v `$start` čeká, úkon neproběhl a zákazníkovi nic neodešlo; po souhlasu řemeslníka proběhne úkon i zpráva jako dnes. */
function byAgreementWaits(Appointments $scene, string $action, string $start = '2026-11-11 09:00', string $to = '2026-11-12 10:00'): void
{
    $ready = ['offer' => OfferAppointmentTool::READY, 'cancel' => CancelAppointmentTool::READY, 'reschedule' => RescheduleAppointmentTool::READY][$action];
    $before = $action === 'offer' ? [] : [AppointmentState::Agreed];
    $after = ['offer' => [AppointmentState::AwaitingCustomer], 'cancel' => [AppointmentState::Cancelled], 'reschedule' => [AppointmentState::Agreed, AppointmentState::AwaitingCustomer]][$action];
    $states = fn (): array => array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($scene));
    $sent = fn (): array => array_filter(Outbound::outgoing($scene->company, HoldTurns::room($scene)), fn ($message) => $message->initiated_by === InitiatedBy::Tradesman);

    $model = byAgreementTurn($scene, $action, $start, $to);

    expect(byAgreementResult($model))->toBe($ready)
        ->and(byAgreementArrived($model))->toBe([])
        ->and(byAgreementCard($scene)->status)->toBe(ProposalStatus::Pending)
        ->and($states())->toBe($before)
        ->and($sent())->toBe([]);

    Appointments::ok(Proposals::answer($scene->company, $scene->workerId, byAgreementCard($scene)->id, ['decision' => 'approve']));
    Turns::drainEvents();

    expect(byAgreementCard($scene)->outcome)->toBe(SettlementOutcome::Approved)
        ->and($states())->toBe($after)
        ->and(array_map(fn ($message) => [$message->status, $message->held_until], array_values($sent())))->toBe([[OutboundStatus::Queued, null]]);
}

// Review #2573 B1: doba zpráv nikdy nezačne, takže by termín skončil a zákazník se to nedozvěděl.
it('řemeslník zahajování zpráv vypnul: dohoda kartu nevyřídí, termín se nezmění a po jeho souhlasu proběhne úkon i zpráva', function (string $action) {
    $scene = byAgreementScene();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    expect(Outbound::window($scene->company, [])->ok())->toBeTrue();
    Outbound::at('2026-11-10 10:00');

    byAgreementWaits($scene, $action);
})->with(['nabídka času' => 'offer', 'zrušení termínu' => 'cancel', 'přesun termínu' => 'reschedule']);

// Review #2573 S1: zpráva by zákazníkovi přišla, až když čas, o kterém mluví, začal.
it('doba zpráv začne až po čase, o kterém zpráva mluví, nebo po lhůtě na potvrzení: dohoda kartu nevyřídí a rozhodne řemeslník', function (string $action, string $at, string $start, string $to = '2026-11-12 10:00') {
    $scene = byAgreementScene();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at($at);

    byAgreementWaits($scene, $action, $start, $to);
})->with([
    'nabídka na středu 7:00 v úterý večer' => ['offer', '2026-11-10 20:00', '2026-11-11 07:00'],
    'zrušení středy 7:00 v úterý večer' => ['cancel', '2026-11-10 20:00', '2026-11-11 07:00'],
    'přesun ze středy 7:00 na čtvrtek v úterý večer' => ['reschedule', '2026-11-10 20:00', '2026-11-11 07:00'],
    'zrušení přesně na začátku doby zpráv' => ['cancel', '2026-11-10 20:00', '2026-11-11 08:00'],
    // Review #2573 B2: lhůta na potvrzení pondělí končí v neděli 18:00, zpráva by přišla až v pondělí 8:00.
    'nabídka na pondělí 9:00 v pátek večer' => ['offer', '2026-11-13 19:00', '2026-11-16 09:00'],
    'přesun ze čtvrtka na pondělí 9:00 v pátek večer' => ['reschedule', '2026-11-13 19:00', '2026-11-19 09:00', '2026-11-16 09:00'],
    'doba zpráv skončí dřív než okno na vrácení' => ['cancel', '2026-11-10 17:59:30', '2026-11-11 07:00'],
]);

it('termín začne až po začátku doby zpráv, nebo doba zpráv právě je: kartu vyřídí dohoda', function (string $action, string $at, string $start, ?string $held, string $to = '2026-11-12 10:00') {
    $scene = byAgreementScene();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at($at);

    $model = byAgreementTurn($scene, $action, $start, $to);
    $sent = array_values(array_filter(Outbound::outgoing($scene->company, HoldTurns::room($scene)), fn ($message) => $message->initiated_by === InitiatedBy::Tradesman));

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and(byAgreementCard($scene)->outcome)->toBe(SettlementOutcome::Approved)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->held_until?->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'))->toBe($held);
})->with([
    'zrušení středy 8:30 v úterý večer' => ['cancel', '2026-11-10 20:00', '2026-11-11 08:30', '2026-11-11 08:00'],
    'přesun ze středy 8:30 v úterý večer' => ['reschedule', '2026-11-10 20:00', '2026-11-11 08:30', '2026-11-11 08:00'],
    'nabídka na středu 9:00 v pátek večer, lhůta v pondělí 12:00' => ['offer', '2026-11-13 19:00', '2026-11-18 09:00', '2026-11-16 08:00'],
    'přesun ze čtvrtka na středu 9:00 v pátek večer' => ['reschedule', '2026-11-13 19:00', '2026-11-19 09:00', '2026-11-16 08:00', '2026-11-18 09:00'],
    'zrušení středy 7:00 v úterý odpoledne' => ['cancel', '2026-11-10 15:00', '2026-11-11 07:00', null],
]);

it('lhůtu na potvrzení nejde určit, firma nemá žádný pracovní den: dohoda kartu nevyřídí a rozhodne řemeslník', function () {
    $scene = byAgreementScene();
    DB::connection(Connections::OWNER)->table('calendar_settings')->where('company_id', $scene->company->id)->update(['working_hours' => '{}']);

    $model = byAgreementTurn($scene, 'offer');

    expect(byAgreementResult($model))->toBe(OfferAppointmentTool::READY)
        ->and(byAgreementCard($scene)->status)->toBe(ProposalStatus::Pending)
        ->and(HoldTurns::appointments($scene))->toBe([]);
});

// Strop přesunu je začátek termínu, který teď platí, ne toho, který kdysi nahradil (ten už mohl uplynout).
it('termín, který už jednou přesunutý byl, přesune dohoda znovu, i když jeho původní čas uplynul', function () {
    $scene = byAgreementScene();
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->tradesman(), $scene->agreed(Appointments::slot('2026-11-10 09:00')), Appointments::slot('2026-11-19 09:00'))));
    Appointments::ok($scene->confirm($scene->customer(), $moved));
    HoldTurns::consumers();
    Turns::drainEvents();
    BlindFake::knows($moved, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Outbound::at('2026-11-12 10:00');

    $model = TradesmanTurns::ask($scene, 'Nováka přesuň na středu na devět.', [
        Reply::withToolCall(RescheduleAppointmentTool::NAME, ['said' => 'přesuň', 'appointment_id' => $moved,
            'parts' => [['date' => '2026-11-18', 'from_time' => '09:00', 'to_time' => null]], 'text' => 'Pan Hájek potřebuje termín přesunout. Hodilo by se vám {time:1}?'], id: 'call_by_agreement'),
        ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);
    Turns::drainEvents();

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and(byAgreementCard($scene)->outcome)->toBe(SettlementOutcome::Approved);
});

/** Kolikrát byla karta `$card` zodpovězena. */
function byAgreementAnswers(Appointments $scene, string $card): int
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('domain_events')->where('aggregate_id', $card)->where('type', 'proposal.answered')->count());
}

it('důkaz pro nabídku samostatnosti (#264): kartu řetězu termínu doloží jen souhlas řemeslníka, ne dohoda', function (string $agreements, int $proves) {
    $scene = byAgreementScene($agreements);
    byAgreementTurn($scene, 'offer');
    $card = byAgreementCard($scene);
    if ($card->status === ProposalStatus::Pending) {
        Proposals::answer($scene->company, $scene->workerId, $card->id, ['decision' => 'approve']);
        Turns::drainEvents();
    }

    expect(byAgreementCard($scene)->status)->toBe(ProposalStatus::Answered)
        ->and(byAgreementProof($scene))->toBe($proves);
})->with(['schválil ji sám' => ['none', 1], 'schválila ji výchozí dohoda' => ['defaults', 0]]);

it('výsledek volání, jehož kartu vyřídila dohoda, je v další zprávě dřívější stav: kartu provedl vykonavatel, ne volání (#2373)', function () {
    $scene = byAgreementScene();
    TimeTravel::to($this, '2026-11-09 10:05');
    $model = byAgreementTurn($scene, 'offer');
    TimeTravel::to($this, '2026-11-09 10:10');

    $next = TradesmanTurns::ask($scene, 'A jak to dopadlo?', [Reply::withText('Podívám se.')]);
    Turns::repairInserts();

    expect(byAgreementResult($model))->toBe(CardByAgreement::REPORTED)
        ->and(ToolMemories::remembered($next->prompts()[0], OfferAppointmentTool::NAME)['result'])->toStartWith(ToolMemoryBlock::STALE.CardByAgreement::REPORTED);
});
