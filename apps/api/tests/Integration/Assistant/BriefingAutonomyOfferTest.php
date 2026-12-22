<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Approvals\ApprovalStreaks;
use App\Domain\Assistant\Context\Dossier\Observations\ApprovedInRow\ApprovedInRow;
use App\Domain\Assistant\Context\Dossier\Observations\DeclinedOffers\DeclinedOffers;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\ProposeRule\Learning\ApprovalProof;
use App\Domain\Assistant\Tools\ProposeRule\Learning\LearningOffer;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\InMoneyArea;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\BriefingTurns;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Rules;

/*
 * Porada: nabídka vyšší samostatnosti s důkazem (#264; zakladatel: „Po oblastech, Bára si řekne s důkazem“, třetí cesta
 * k povolení peněz „5 z 5 karet schválených beze změny“). Šev 3 s fake modelem nad večerní poradou: fakt ve složce
 * (`approved_in_row`) → `propose_rule` s druhem `autonomy` a důkazem → karta dohody (u peněz s podpisem) → dohoda.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník schválil 5 z 5 návrhů v oblasti peněz | ve složce řádek `approved_in_row` (oblast, počet, odkazy); nabídka = čekající karta dohody v rozhovoru vlastníka, žádná dohoda |
 * | souhlas s kartou bez podpisu / s podpisem zařízení | `signature_required`, karta čeká / dohoda `autonomy` s původem `proposal` a odkazem na kartu |
 * | oblast termínů (podpis nechce) | karta dohody bez podpisu, po „ano“ dohoda |
 * | 4 schválení; 5 schválení a zamítnutí mezi nimi; nejnovější je zamítnutí | řádek ve složce není, nabídku s těmi kartami kód nepustí, karta nevznikne |
 * | důkaz z jiné oblasti; méně než 5 adres z řady; „ve všem“; návrat na „zeptej se“ | nic se nenavrhne |
 * | karty jiné firmy | řada firmy je nevidí, jako důkaz neplatí |
 * | řemeslník kartu zamítne | měsíc se nabídka téže oblasti na rozsahu nezopakuje (odmítnutí je v `declined_offers`), jiná oblast ano; po měsíci s novou řadou znovu |
 * | tah spadne po položení karty a běží znovu | karta je jedna |
 *
 * Že si Bára řady všimne a kdy se ozve, je její úsudek (pokyn porady o vzorech, eval TODO(#746)); tady se hlídá fakt
 * a pojistky kódu. Karty oblastí jsou testovací příkaz `test_area_step` (akce se značkou oblasti), ať test nezávisí na
 * fakturách a termínech. „Teď“ je pondělí 9. 11. 2026 18:00, čas večerní porady.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TimeTravel::to($this, '2026-11-09 18:00:00');
    Proposals::registerTestModules();
    autonomyOfferModules();
    // Tahy, které vyřízení karet spustí, tu neběží: test pouští jen poradu.
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
});

afterEach(fn () => Turns::repairInserts());

/** Příkaz `test_area_step`: po souhlasu by provedl akci v oblasti ze vstupu (`money`, `appointments`), o které rozhoduje dohoda. */
function autonomyOfferModules(): void
{
    $command = new class implements DeferredCommand, GrantedByAgreement
    {
        public function name(): string
        {
            return 'test_area_step';
        }

        public function validate(array $input, SubjectRef $subject): void {}

        public function requiresSignature(): bool
        {
            return false;
        }

        public function actor(ApprovedCommand $command): Actor
        {
            return Actor::tradesman($command->companyId, $command->approvedBy);
        }

        public function execute(Actor $actor, ApprovedCommand $command): Result
        {
            return new Result(Outcome::Ok, null);
        }

        public function grantedActions(array $input): array
        {
            return [($input['area'] ?? null) === 'money'
                ? new class implements Action, InMoneyArea
                {
                    public function handle(ActionContext $context): array
                    {
                        return [];
                    }
                }
            : new class implements Action, InAppointmentsArea
            {
                public function handle(ActionContext $context): array
                {
                    return [];
                }
            }];
        }
    };
    app()->instance('test.area_step', $command);
    app()->tag(['test.area_step'], ProposalsServiceProvider::COMMANDS);
    foreach ([DeferredCommands::class, ProposalTypes::class] as $registry) {
        app()->forgetInstance($registry);
    }
}

/**
 * Karty v oblasti `$area`, které řemeslník postupně vyřídil podle `$decisions` (`approve`, `decline`), od nejstarší;
 * vrátí jejich adresy.
 *
 * @param  list<string>  $decisions
 * @return list<string>
 */
function autonomyDecided(Company $company, string $userId, string $room, string $area, array $decisions): array
{
    $refs = [];
    foreach ($decisions as $decision) {
        $card = Proposals::id(Proposals::raise($company, 'approval', ['text' => 'Udělat to?', 'command' => ['type' => 'test_area_step', 'input' => ['area' => $area]]], $room));
        Turns::drainEvents();
        Proposals::answer($company, $userId, $card, ['decision' => $decision]);
        Turns::drainEvents();
        $refs[] = "proposals/{$card}";
    }

    return $refs;
}

/**
 * Část `$part` postřehů ve složce, kterou model v poradě dostal.
 *
 * @return list<array<string, mixed>>
 */
function autonomyObserved(Prompt $prompt, string $part = ApprovedInRow::NAME): array
{
    foreach (explode("\n", $prompt->system) as $line) {
        $data = json_decode($line, true);
        if (is_array($data) && isset($data['observations'])) {
            return $data['observations'][$part] ?? [];
        }
    }

    return [];
}

/** Vstup nabídky samostatnosti „udělej a dej vědět“ v oblasti `$area` pro celou firmu s důkazem `$evidence`. */
function autonomyInput(string $area, array $evidence, array $input = []): array
{
    return ['kind' => AutonomyKind::NAME, 'sentence' => 'Dělej to sama.', 'about_price_or_discount' => false, 'scope' => 'company',
        'params' => ['level' => AutonomyKind::DO_AND_TELL, 'area' => $area], 'evidence' => $evidence, ...$input];
}

/**
 * Večerní porada, ve které Bára po uzávěrce zavolá `propose_rule` se vstupem z `$input` (dostane prompt porady);
 * vrátí postřehy `approved_in_row`, `declined_offers` a výsledek nabídky `[text, chyba]`.
 *
 * @param  Closure(Prompt): array<string, mixed>  $input
 * @return array{list<array<string, mixed>>, list<array<string, mixed>>, array{string, bool}}
 */
function autonomyBriefing(Company $company, Closure $input): array
{
    $model = FakeModel::swap([
        Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Uzávěrka '.now()->format('j. n.').': všechno je vyřízené.'], id: 'call_closing_'.Str::random(6)),
        fn (Prompt $prompt) => Reply::withToolCall(ProposeRuleTool::NAME, $input($prompt), id: 'call_offer_'.Str::random(6)),
        Reply::withText('Hotovo.'),
    ]);
    BriefingTurns::start($company, 'evening');
    BriefingTurns::run($company);
    Turns::drainEvents();
    [$text, $error] = ReplyTurns::results($model)[1];

    return [autonomyObserved($model->prompts()[0]), autonomyObserved($model->prompts()[0], DeclinedOffers::NAME), [explode("\n\nV tomto tahu", $text)[0], $error]];
}

/** Nabídka z řádku `approved_in_row` oblasti `$area`, jak ji Bára složí z toho, co ve složce dostala. */
function autonomyFromRow(string $area): Closure
{
    return fn (Prompt $prompt) => autonomyInput($area, array_find(autonomyObserved($prompt), fn (array $row) => $row['area'] === $area)['refs'] ?? []);
}

/** @return list<object> karty dohody firmy, od nejstarší */
function autonomyCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = 'agree_rule'")->orderBy('created_at')->orderBy('id')->get()->all());
}

/** Adresy, které slepý fake v promptu nemá: test hlídá pojistku kódu proti důkazu, který složka nenabídla. */
function autonomyKnown(array $refs): array
{
    array_map(fn (string $ref) => BlindFake::knows(Str::after($ref, '/'), 'pojistka #264: důkaz, který řádek approved_in_row nenese, kód nesmí přijmout; test ho posílá záměrně'), $refs);

    return $refs;
}

it('po 5 z 5 schválení v penězích je ve složce řada a nabídka je karta dohody s podpisem; dohoda vznikne až podepsaným souhlasem', function () {
    $approved = autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'money', array_fill(0, 5, 'approve'));

    [$rows, , $result] = autonomyBriefing($this->scene->company, autonomyFromRow('money'));
    $cards = autonomyCards($this->scene->company);
    $payload = json_decode($cards[0]->payload ?? '{}', true);

    expect($rows)->toHaveCount(1)
        ->and(array_intersect_key($rows[0], ['area' => 1, 'approved_in_row' => 1, 'result' => 1]))->toBe(['area' => 'money', 'approved_in_row' => 5, 'result' => 'approved'])
        ->and($rows[0]['refs'])->toBe(array_reverse($approved))
        ->and($result[1])->toBeFalse()
        ->and($cards)->toHaveCount(1)
        ->and([$cards[0]->type, $cards[0]->subject_type, $cards[0]->subject_id, $cards[0]->status, $cards[0]->requires_signature])->toBe(['approval', 'conversation', $this->scene->workerId, 'pending', true])
        ->and($payload['text'])->toBe('Posledních 5 takových návrhů jsi schválil beze změny. Mám je dělat sama? „Ve věcech o vystavení faktur a jejich odeslání zákazníkovi jednej sama a dej vědět.“ Platí pro: celá firma.')
        ->and($payload['command']['input'])->toMatchArray(['kind' => 'autonomy', 'scope_type' => 'company', 'origin' => 'proposal', 'params' => ['level' => 'do_and_tell', 'area' => 'money']])
        ->and($payload['command']['input']['evidence'])->toEqualCanonicalizing($approved)
        ->and(Rules::count($this->scene->company))->toBe(0)
        ->and(RecordingOutbound::$sent)->toBe([]);

    $unsigned = Proposals::answer($this->scene->company, $this->scene->workerId, $cards[0]->id, ['decision' => 'approve']);

    expect($unsigned->rejectionCode(''))->toBe('signature_required')
        ->and(Proposals::load($this->scene->company, $cards[0]->id)->status)->toBe(ProposalStatus::Pending);

    Proposals::approveSigned($this->scene->company, $this->scene->workerId, $cards[0]->id);
    Turns::drainEvents();
    $rule = CompanyContext::run($this->scene->company->id, fn () => (array) DB::table('rule_versions')->sole());

    expect($rule)->toMatchArray([
        'kind' => 'autonomy', 'scope_type' => 'company', 'origin' => 'proposal', 'origin_ref' => $cards[0]->id, 'confirmed_by' => $this->scene->workerId,
        'canonical_sentence' => 'Ve věcech o vystavení faktur a jejich odeslání zákazníkovi jednej sama a dej vědět.',
    ])->and(json_decode($rule['params'], true))->toBe(['level' => 'do_and_tell', 'topic' => 'money']);
});

it('v oblasti termínů karta podpis nechce a po „ano“ dohoda platí', function () {
    autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'appointments', array_fill(0, 6, 'approve'));

    [$rows, , $result] = autonomyBriefing($this->scene->company, autonomyFromRow('appointments'));
    [$card] = autonomyCards($this->scene->company);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
    Turns::drainEvents();

    expect([$rows[0]['area'], $rows[0]['approved_in_row'], count($rows[0]['refs'])])->toBe(['appointments', 6, 6])
        ->and($result[1])->toBeFalse()
        ->and($card->requires_signature)->toBeFalse()
        ->and(json_decode($card->payload, true)['text'])->toStartWith('Posledních 6 takových návrhů jsi schválil beze změny. Mám je dělat sama? „Ve věcech o termínech jednej sama a dej vědět.“')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('rule_versions')->sole()->origin))->toBe('proposal');
});

it('bez pěti schválení za sebou řádek ve složce není a nabídku kód nepustí', function (array $decisions) {
    $decided = autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'money', $decisions);
    $approved = autonomyKnown(array_values(array_filter($decided, fn (string $ref, int $at) => $decisions[$at] === 'approve', ARRAY_FILTER_USE_BOTH)));

    [$rows, , $result] = autonomyBriefing($this->scene->company, fn () => autonomyInput('money', $approved));

    expect($rows)->toBe([])
        ->and($result)->toBe([sprintf(ApprovalProof::NOT_PROVEN, 'autonomy', ApprovalStreaks::MINIMUM), true])
        ->and(autonomyCards($this->scene->company))->toBe([]);
})->with([
    'čtyři schválení' => [['approve', 'approve', 'approve', 'approve']],
    'zamítnutí mezi pěti schváleními' => [['approve', 'approve', 'decline', 'approve', 'approve', 'approve']],
    'nejnovější je zamítnutí' => [['approve', 'approve', 'approve', 'approve', 'approve', 'decline']],
]);

it('řadu doloží jen karty té oblasti, aspoň pět, a jen povolení v jedné oblasti', function (Closure $input, string $error) {
    $money = autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'money', array_fill(0, 5, 'approve'));
    $appointments = autonomyKnown(autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'appointments', array_fill(0, 5, 'approve')));

    [, , $result] = autonomyBriefing($this->scene->company, fn () => $input($money, $appointments));

    expect($result)->toBe([$error, true])
        ->and(autonomyCards($this->scene->company))->toBe([]);
})->with([
    'důkaz z jiné oblasti' => [fn (array $money, array $appointments) => autonomyInput('money', $appointments), sprintf(ApprovalProof::NOT_PROVEN, 'autonomy', 5)],
    'čtyři adresy z řady' => [fn (array $money) => autonomyInput('money', array_slice($money, 0, 4)), sprintf(ApprovalProof::NOT_PROVEN, 'autonomy', 5)],
    've všem' => [fn (array $money) => autonomyInput('money', $money, ['params' => ['level' => 'do_and_tell']]), sprintf(LearningOffer::FROM_SENTENCE_ONLY, 'autonomy')],
    'návrat na „zeptej se“' => [fn (array $money) => autonomyInput('money', $money, ['params' => ['level' => 'ask', 'area' => 'money']]), sprintf(LearningOffer::FROM_SENTENCE_ONLY, 'autonomy')],
]);

it('karty jiné firmy do řady nepatří a jako důkaz neplatí', function () {
    $other = Appointments::scene(phone: '602333444');
    $foreign = autonomyKnown(autonomyDecided($other->company, $other->workerId, Dossiers::room($other->company, $other->customerId), 'money', array_fill(0, 5, 'approve')));

    [$rows, , $result] = autonomyBriefing($this->scene->company, fn () => autonomyInput('money', $foreign));

    expect($rows)->toBe([])
        ->and($result)->toBe([sprintf(ApprovalProof::NOT_PROVEN, 'autonomy', 5), true])
        ->and(autonomyCards($this->scene->company))->toBe([])
        ->and(CompanyContext::run($other->company->id, fn () => count(app(ApprovalStreaks::class)->of('money'))))->toBe(5);
});

it('zamítnutou nabídku měsíc neopakuje, jinou oblast nabídne; po měsíci s novou řadou znovu', function () {
    autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'money', array_fill(0, 5, 'approve'));
    autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'appointments', array_fill(0, 5, 'approve'));
    autonomyBriefing($this->scene->company, autonomyFromRow('money'));
    [$card] = autonomyCards($this->scene->company);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'decline']);
    Turns::drainEvents();

    TimeTravel::to($this, '2026-11-10 18:00:00');
    [$rows, $declined, $again] = autonomyBriefing($this->scene->company, autonomyFromRow('money'));

    expect(array_column($rows, 'area'))->toEqualCanonicalizing(['money', 'appointments'])
        ->and(array_map(fn (array $row) => [$row['ref'], $row['rule_kind'], $row['scopes'], $row['result']], $declined))->toBe([["proposals/{$card->id}", 'autonomy', ['company'], 'declined']])
        ->and($again)->toBe([sprintf(LearningOffer::DECLINED, "proposals/{$card->id}"), true])
        ->and(autonomyCards($this->scene->company))->toHaveCount(1)
        ->and(Rules::count($this->scene->company))->toBe(0);

    TimeTravel::to($this, '2026-11-11 18:00:00');
    [, , $appointments] = autonomyBriefing($this->scene->company, autonomyFromRow('appointments'));

    expect($appointments[1])->toBeFalse()
        ->and(autonomyCards($this->scene->company))->toHaveCount(2);

    TimeTravel::to($this, '2026-12-11 18:00:00');
    autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'money', array_fill(0, 5, 'approve'));
    [$rows, $declined, $afterMonth] = autonomyBriefing($this->scene->company, autonomyFromRow('money'));

    expect(array_column($rows, 'approved_in_row', 'area'))->toBe(['money' => 5])
        ->and($declined)->toBe([])
        ->and($afterMonth[1])->toBeFalse()
        ->and(autonomyCards($this->scene->company))->toHaveCount(3);
});

it('obnovený tah po pádu před výsledkem nástroje kartu dohody nezdvojí', function () {
    autonomyDecided($this->scene->company, $this->scene->workerId, $this->room, 'money', array_fill(0, 5, 'approve'));
    Turns::breakInserts('assistant_turn_steps', 'tool_result');
    FakeModel::swap([fn (Prompt $prompt) => Reply::withToolCall(ProposeRuleTool::NAME, autonomyFromRow('money')($prompt), id: 'call_offer'), Reply::withText('Hotovo.')]);
    BriefingTurns::start($this->scene->company, 'evening');

    expect(fn () => BriefingTurns::run($this->scene->company))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    BriefingTurns::run($this->scene->company);
    Turns::drainEvents();

    expect(autonomyCards($this->scene->company))->toHaveCount(1);
});
