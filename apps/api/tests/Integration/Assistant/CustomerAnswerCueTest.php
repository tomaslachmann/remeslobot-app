<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Sources\Cue\CueSource;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Odpověď na předanou otázku od zákazníka probudí myšlení (#1218; návrh #1207 oddíl 2.2 bod 2, U5), šev 3
 * s konzumenty podnětů. Navazující tah zákazníka odpověď předá, ale učit se nesmí; nad místností se proto zamyslí
 * Hlídač. Celou cestu až ke kartě `learning` testuje `LearnCompanyServicesTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | otázka z tahu zákazníka, odpověď se předává | podnět `event` k místnosti; myšlení až po navazujícím tahu (níž, celá cesta `LearnCompanyServicesTest`) |
 * | poznámka od zákazníka z jeho tahu, i o penězích | podnět ne, myšlení ne (odpověď se nepředává, připomínky neovlivňuje, #1522) |
 * | otázka na platbu: „Nezaplatil, připomeň“, „Zaplatil“ bez faktury, vlastní slova | podnět `event` k místnosti (#1522) |
 * | otázka na platbu: „Zatím nepřipomínat“ | podnět ne: není co dělat |
 * | oznámení z tahu zákazníka | podnět ne, myšlení ne |
 * | žádost o termín z tahu zákazníka: prosté potvrzení / jiný čas (`propose`) | potvrzení podnět z vyřízení karty nezaloží (odpověď se nepředává), jiný čas ano |
 * | myšlení probuzené odpovědí z tahu zákazníka | podklad `tradesman_words` dostane taky: slova řemeslníka smí Bára zopakovat kdykoli (#1989) |
 * | myšlení probuzené odpovědí na otázku myšlení | podklad `tradesman_words` dostane (#1281 A3, beze změny) |
 * | navazující tah ještě neběžel (stráž `follow_up_pending`) | podnět čeká: žádný job myšlení, myslící tah ho nevezme ani po minutě |
 * | navazující tah skončil (odpovědí i selháním) | plánovač podnět pustí a myšlení ho vezme |
 * | měkký strop útraty | podnět odčeká dávku jako každý jiný, stráž ho posoudí až po ní |
 * | navazující tah nevznikl (zákazníkovi nejde odpovědět) | podnět čeká jen do stropu (`assistant.cues.follow_up_wait_minutes`), pak ho plánovač pustí |
 *
 * Konzumenti vidí jen commitnuté události, proto čistá databáze. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class, RunFollowUpTurn::class]);
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
    $this->tradesman = Proposals::tradesman($this->company);
});

/** Předání z tahu se zákazníkem bez tématu; test si téma doplní. */
const CUSTOMER_ANSWER_HANDOFF = ['kind' => 'handoff', 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => '0190a0a0-0000-7000-8000-000000000001', 'pending_tools' => [], 'customer_notified' => true];

/** Karta `$type` s obsahem `$payload` z tahu `$mode` nad místností, zodpovězená `$answer`; vrátí ID karty. */
function customerAnswered(Company $company, string $room, string $tradesman, AssistantMode $mode, string $type, array $payload, array $answer): string
{
    $card = Proposals::id(Proposals::send($company, Proposals::make($type, $payload, $room, turnId: Turns::finished($company, $mode, $room))));
    Turns::drainEvents();
    expect(Proposals::answer($company, $tradesman, $card, $answer)->ok())->toBeTrue();
    Turns::drainEvents();

    return $card;
}

/** @return list<array{string, string}> subjekty jobů myslícího tahu */
function customerAnswerThoughts(Company $company): array
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->companyId === $company->id)
        ->map(fn (RunAssistantTurn $job) => [$job->subjectType, $job->subjectId])->values()->all();
}

it('odpověď na předanou otázku z tahu zákazníka: podnět nad místností, myšlení počká na navazující tah', function () {
    $card = customerAnswered($this->company, $this->room, $this->tradesman, AssistantMode::Customer, 'question', ['kind' => 'text', 'text' => 'Děláte i malování?'], ['text' => 'Jo, ale jen po svých podlahách.']);

    expect(Proposals::settledCue($this->company, $card)?->only(['subject_type', 'subject_id', 'kind']))->toBe(['subject_type' => 'room', 'subject_id' => $this->room, 'kind' => CueKind::Event])
        ->and(customerAnswerThoughts($this->company))->toBe([]);
});

it('odpověď z tahu zákazníka, která se nepředává, myšlení nebudí', function (string $type, array $payload, array $answer) {
    $card = customerAnswered($this->company, $this->room, $this->tradesman, AssistantMode::Customer, $type, $payload, $answer);

    expect(array_column(array_column(CompanyActions::events($this->company, 'proposal.settled'), 'payload'), 'outcome'))->toBe(['answered'])
        ->and(Proposals::settledCue($this->company, $card))->toBeNull()
        ->and(customerAnswerThoughts($this->company))->toBe([]);
})->with([
    'poznámka od zákazníka, Zahodit' => ['question', ['kind' => 'customer_note', 'text' => 'Zvoňte dvakrát, máme psa.', 'about_money' => false], ['option' => 'discard']],
    'poznámka od zákazníka, vlastní slova' => ['question', ['kind' => 'customer_note', 'text' => 'Zvoňte dvakrát, máme psa.', 'about_money' => false], ['text' => 'Nezaplatil.']],
    'oznámení' => ['notice', ['text' => 'Novák poslal fotky koupelny.'], ['acknowledged' => true]],
]);

it('odpověď na otázku na platbu budí myšlení nad místností, jen když po ní zbývá co udělat (#1522)', function (array $answer, bool $cues) {
    $payload = [...CUSTOMER_ANSWER_HANDOFF, 'topic_kind' => 'payment', 'payment' => ['said_at' => '2026-11-18T09:00:00+00:00']];
    $card = customerAnswered($this->company, $this->room, $this->tradesman, AssistantMode::Customer, 'question', $payload, $answer);

    expect(Proposals::settledCue($this->company, $card)?->only(['subject_type', 'subject_id', 'kind']))->toBe($cues ? ['subject_type' => 'room', 'subject_id' => $this->room, 'kind' => CueKind::Event] : null);
})->with([
    'Nezaplatil, připomeň' => [['option' => PaymentChoices::REMIND], true],
    'Zaplatil bez faktury na kartě' => [['option' => PaymentChoices::PAID], true],
    'vlastní slova' => [['text' => 'Pošle to v pátek, do té doby ho nech.'], true],
    'Zatím nepřipomínat' => [['option' => PaymentChoices::HOLD], false],
]);

it('odpověď na poznámku zákazníka o penězích myšlení nebudí: připomínky neovlivňuje (#1522)', function (array $answer) {
    $card = customerAnswered($this->company, $this->room, $this->tradesman, AssistantMode::Customer, 'question', ['kind' => 'customer_note', 'text' => 'Platil jsem hotově.', 'about_money' => true], $answer);

    expect(Proposals::settledCue($this->company, $card))->toBeNull();
})->with([
    'vlastní slova' => [['text' => 'Nezaplatil, připomeň mu to.']],
    'Zahodit' => [['option' => 'discard']],
]);

it('žádost o termín z tahu zákazníka: prosté potvrzení myšlení nebudí, jiný čas ano', function (string $option, bool $cues) {
    $scene = Appointments::scene($this->company, '602333444', $this->tradesman);
    $room = (string) CompanyContext::run($this->company->id, fn () => JobCustomerRoom::of($scene->jobId));
    $appointment = $scene->held($scene->assistant(), Appointments::slot('2026-11-12 09:00'));
    $version = CompanyContext::run($this->company->id, fn () => $scene->load($appointment)->version);
    $card = customerAnswered($this->company, $room, $this->tradesman, AssistantMode::Customer, 'question', ['kind' => 'appointment_request', 'appointment_id' => $appointment, 'version' => $version], ['option' => $option]);

    expect(array_column(array_column(CompanyActions::events($this->company, 'proposal.settled'), 'payload'), 'outcome'))->toBe(['answered'])
        // Jen podnět z vyřízení karty: potvrzený termín budí myšlení sám (`appointment.agreed`), to je jiný podnět.
        ->and(Proposals::settledCue($this->company, $card)?->only(['subject_type', 'subject_id']))->toBe($cues ? ['subject_type' => 'room', 'subject_id' => $room] : null);
})->with([
    'potvrzení' => ['confirm', false],
    'jiný čas' => ['propose', true],
]);

it('podklad slov řemeslníka dostane myšlení po odpovědi na otázku myšlení i po předané otázce od zákazníka (#1989)', function (AssistantMode $mode, bool $words) {
    $card = customerAnswered($this->company, $this->room, $this->tradesman, $mode, 'question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], ['option' => 'v pátek']);
    $asking = Proposals::load($this->company, $card)->turn_id;
    // Navazující tah tu nevznikne (tah bez zprávy zákazníka): stráž `follow_up_pending` podnět pustí až po svém stropu.
    $this->travel(Config::integer('assistant.cues.follow_up_wait_minutes'))->minutes();
    FakeModel::swap([ReplyTurns::silent()]);
    Turns::run($this->company, $this->room, AssistantMode::Watcher);

    [$cues, $facts] = CompanyContext::run($this->company->id, function () use ($asking): array {
        $turn = TurnRecord::query()->where('subject_id', $this->room)->where('mode', AssistantMode::Watcher)->whereKeyNot($asking)->sole()->turn();

        return [AssistantCue::query()->where('turn_id', $turn->id)->count(), app(CueSource::class)->checkFacts($turn)];
    });

    expect($cues)->toBe(1)
        ->and(array_column($facts, 'kind'))->toBe($words ? ['tradesman_words'] : []);
})->with([
    'otázka myšlení' => [AssistantMode::Watcher, true],
    // Zakladatel 13. 12. 2026: „Ano, vždy (Doporučeno)“; dřív podklad nedostala, aby zprávu neposlala podruhé.
    'předaná otázka od zákazníka' => [AssistantMode::Customer, true],
]);

/** Scéna s řemeslníkem a zákazníkem, odchozí zprávy do fronty, tah řemeslníka nainstalovaný (navazující tah). */
function followUpScene(): Appointments
{
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $scene = Appointments::scene();
    Turns::drainEvents();

    return $scene;
}

/** @return list<string> místnosti, nad kterými je ve frontě job myšlení */
function pendingThoughts(Company $company): array
{
    return Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->companyId === $company->id)
        ->map(fn (RunAssistantTurn $job) => $job->subjectId)->values()->all();
}

/** Myslící tah nad místností; vrátí, kolikrát se volal model. */
function thoughtCalls(Company $company, string $room): int
{
    $model = FakeModel::swap([ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return count($model->prompts());
}

/** Plánovač podnětů o `$minutes` minut později. */
function cuesAfter(int $minutes): void
{
    test()->travel($minutes)->minutes();
    test()->artisan('assistant:cues')->assertSuccessful();
}

/**
 * Zákazník se zeptal, Bára otázku předala a řemeslník odpověděl; navazující tah je ve frontě a neběžel.
 *
 * @return array{Company, string, string} firma, místnost a karta
 */
function relayedAnswer(Appointments $scene): array
{
    $company = $scene->company;
    $room = (string) Rooms::sms($company, '777123456', 'A vymalovali byste mi potom i obývák?')->roomId;
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Paní se ptá, jestli byste jí vymaloval i obývák.', 'topic_kind' => 'other'], id: 'call_ask'),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);
    Turns::run($company, $room);
    $card = CompanyContext::run($company->id, fn () => DB::table('proposals')->where('subject_id', $room)->where('type', 'question')->sole()->id);
    Proposals::answer($company, $scene->workerId, $card, ['text' => 'Jo, ale jen po svých podlahách.']);
    Turns::drainEvents();

    return [$company, $room, $card];
}

/**
 * Navazující tah ke kartě `$card` s odpověďmi `$replies`; vrátí jeho konečný stav.
 *
 * @param  list<Reply|Closure>  $replies
 */
function followUpEnded(Company $company, string $card, array $replies): TurnState
{
    $job = Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $card)->sole();
    try {
        FollowUpTurns::run($job, $replies);
    } catch (TurnFailed $failed) {
        // Výpadek modelu: fronta zavolá `failed()` a úklid tah ukončí `failed` (jako po vyčerpaných pokusech).
        $job->failed($failed);
    }
    Turns::drainEvents();
    expect(app(TurnFollowUps::class)->ended($company->id, $card))->toBeTrue();

    return CompanyContext::run($company->id, fn () => TurnRecord::query()->where('trigger', TurnFollowUps::TRIGGER)->sole()->state);
}

it('myšlení po předané odpovědi neproběhne dřív než navazující tah, po jeho konci ano', function (Closure $replies, TurnState $ended) {
    [$company, $room, $card] = relayedAnswer(followUpScene());

    // Navazující tah je ve frontě, ale neběžel: podnět je založený a čeká.
    expect(CompanyContext::run($company->id, fn () => AssistantCue::query()->where('subject_id', $room)->count()))->toBe(1)
        ->and(pendingThoughts($company))->toBe([])
        ->and(thoughtCalls($company, $room))->toBe(0);
    cuesAfter(1);
    expect(pendingThoughts($company))->toBe([])
        ->and(thoughtCalls($company, $room))->toBe(0);

    expect(followUpEnded($company, $card, $replies()))->toBe($ended);
    cuesAfter(1);
    expect(pendingThoughts($company))->toBe([$room])
        ->and(thoughtCalls($company, $room))->toBe(1)
        ->and(CompanyContext::run($company->id, fn () => TurnRecord::query()->where('mode', AssistantMode::Watcher)->count()))->toBe(1);
})->with([
    'tah odpoví' => [fn () => [ReplyTurns::call('Pan Hájek maluje, ale jen po svých podlahách.'), ReplyTurns::checkPasses()], TurnState::Done],
    'tah selže (výpadek modelu)' => [fn () => [fn () => throw ModelFailed::because('Výpadek poskytovatele.')], TurnState::Failed],
]);

it('měkký strop: podnět po předané odpovědi odčeká dávku i po skončeném navazujícím tahu', function () {
    $scene = followUpScene();
    CompanySpends::spentToday($scene->company, 100);
    [$company, $room, $card] = relayedAnswer($scene);
    $settledAt = now();
    followUpEnded($company, $card, [ReplyTurns::call('Pan Hájek maluje, ale jen po svých podlahách.'), ReplyTurns::checkPasses()]);
    $batch = Config::integer('assistant.cues.batch_minutes');

    cuesAfter(1);
    expect(pendingThoughts($company))->toBe([])
        ->and(CompanyContext::run($company->id, fn () => AssistantCue::query()->where('subject_id', $room)->sole()->due_at->equalTo($settledAt->addMinutes($batch))))->toBeTrue();
    cuesAfter($batch - 1);
    expect(pendingThoughts($company))->toBe([$room])
        ->and(thoughtCalls($company, $room))->toBe(1);
});

it('navazující tah nevznikl: podnět čeká jen do stropu, pak myšlení proběhne', function () {
    $scene = followUpScene();
    $company = $scene->company;
    $room = Proposals::room($company, '+420602555666');
    $turn = Turns::finished($company, AssistantMode::Customer, $room);
    $card = Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => 'Děláte i malování?'], $room, turnId: $turn)));
    Turns::drainEvents();
    Proposals::answer($company, $scene->workerId, $card, ['text' => 'Jo, ale jen po svých podlahách.']);
    Turns::drainEvents();
    $wait = Config::integer('assistant.cues.follow_up_wait_minutes');

    expect(app(TurnFollowUps::class)->exists($company->id, $card))->toBeFalse();
    cuesAfter($wait - 1);
    expect(pendingThoughts($company))->toBe([]);
    cuesAfter(1);
    expect(pendingThoughts($company))->toBe([$room])
        ->and(thoughtCalls($company, $room))->toBe(1);
});
