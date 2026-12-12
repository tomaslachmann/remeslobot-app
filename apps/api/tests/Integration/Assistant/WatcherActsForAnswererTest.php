<?php

use App\Domain\Actions\ActorKind;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Answer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\AnswerFollowingTool;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\ChangePriceList;
use Tests\Support\Risk\RiskTool;
use Tests\Support\Rooms;

/*
 * Volání Hlídače po odpovědi řemeslníka jedná za něj (#1927, jádro pro #1914; zakladatel 11. 12. 2026: „ty asi
 * nechapes ze watcher je "vedomi" bary co pracuje kdyz ona spi - je to porad bara“). Šev 3: fake model, myslící tah
 * z podnětů, testovací nástroj se značkou `FollowsTradesmanAnswer`, který skutečnou akcí `OverrideJobStatus`
 * (`CustomerNever` + `FreeForUser`) přepíše stav zakázky. Hranice: text zákazníka nikdy nedá volání práva řemeslníka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | otázka Hlídače nad místností zákazníka, řemeslník odpověděl, tah z té odpovědi volá nástroj nad jeho zakázkou | volání jedná za toho, kdo odpověděl; stav je přepsaný |
 * | otázka Hlídače nad zakázkou, tah nad zakázkou | totéž |
 * | (7) volání bez odkazu na kartu | jedná jako Hlídač (`Actor::assistant`), `CustomerNever` ho odmítne |
 * | (1) podnět karty vzal dřívější tah, tenhle tah je z jiného podnětu | odmítnuto |
 * | (2) karta z tahu zákazníka, karta Hlídače bez čekání na odpověď (oznámení) | odmítnuto |
 * | (3) kartu vyřídila dohoda, karta bez `answered_by` | odmítnuto |
 * | (4) karta jiné zakázky téhož zákazníka, místnost jiného zákazníka, ID karty, které tah nemá | odmítnuto |
 * | (5) kdo odpověděl, mezitím z firmy odešel | brána pustí, `Actions::run` odmítne `not_a_member`, stav beze změny |
 * | (6) další volání téhož tahu bez značky (`remember`, nástroj `CustomerNever`) | jedná dál jako Hlídač |
 *
 * Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

const FOLLOW_FORBIDDEN = 'Zákazník tohle změnit nesmí';

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class]);
    Proposals::registerTestModules();
    $this->company = Companies::create('Hájek podlahy');
    $this->room = ReplyTurns::room($this->company);
    $this->person = (string) Rooms::room($this->company, $this->room)->person_id;
    $this->job = Jobs::create($this->company, $this->person);
    $this->tradesman = Proposals::tradesman($this->company);
    AnswerFollowingTool::register();
    BlindFake::knows($this->job, 'zakázku zákazníka místnosti test založil sám; složka ji ukáže, ale test ji nečte');
});

// Test (6) mění statiky testovacího nástroje; vrátit, ať nepřežijí do dalšího souboru (review #1937 S2).
afterEach(fn () => RiskTool::reset());

/** Otázka Hlídače (nebo tahu `$mode`) nad subjektem; vrátí ID karty. */
function answerFollowQuestion(Company $company, string $subjectId, string $subjectType = 'room', AssistantMode $mode = AssistantMode::Watcher, string $type = 'question'): string
{
    $turn = Turns::finished($company, $mode, $subjectId, $subjectType);
    $payload = $type === 'question' ? ['kind' => 'text', 'text' => 'Zakázka padla?', 'options' => ['ano', 'ne']] : ['text' => 'Zakázka Novákových padla.'];
    $card = Proposals::id(Proposals::send($company, Proposals::make($type, $payload, $subjectId, subjectType: $subjectType, turnId: $turn)));
    BlindFake::knows($card, 'karta, na kterou model v testu odkazuje, je vstup tahu jen přes podnět');
    Turns::drainEvents();

    return $card;
}

/** Řemeslník na kartu odpoví a konzumenti doběhnou (podnět, když ho odpověď budí). */
function answerFollowAnswer(Company $company, string $tradesman, string $card, array $answer = ['option' => 'ano']): void
{
    expect(Proposals::answer($company, $tradesman, $card, $answer)->ok())->toBeTrue();
    Turns::drainEvents();
}

/** Myslící tah nad subjektem; odpovědi modelu v pořadí volání. @param list<Reply> $replies */
function answerFollowThought(Company $company, string $subjectId, array $replies, string $subjectType = 'room'): FakeModel
{
    $model = FakeModel::swap($replies);
    app(AssistantTurns::class)->run($company->id, $subjectType, $subjectId, AssistantMode::Watcher);

    return $model;
}

function answerFollowCall(string $job, ?string $card, string $id = 'call_follow'): Reply
{
    return Reply::withToolCall(AnswerFollowingTool::NAME, AnswerFollowingTool::input($job, $card), id: $id);
}

/** Podnět nad subjektem ze zdroje `$sourceRef` (událost), který s odpovědí na kartu Hlídače nesouvisí. */
function answerFollowCue(Company $company, string $subjectId, ?string $sourceRef = null, string $subjectType = 'room'): void
{
    CompanyActions::run($company, new RecordCue($subjectType, $subjectId, CueKind::Event, $sourceRef ?? (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
}

/** ID události vyřízení karty (`proposal.settled`). */
function answerFollowSettled(Company $company, string $card): string
{
    return (string) CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $card)->value('id'));
}

function answerFollowStatus(Company $company, string $job): JobStatus
{
    return Jobs::load($company, $job)->status;
}

/** Volání se značkou odmítla brána: nástroj neběžel, stav zakázky zůstal. */
function answerFollowRefused(FakeModel $model, Company $company, string $job): void
{
    expect(ReplyTurns::results($model)[0][0])->toContain(FOLLOW_FORBIDDEN)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(AnswerFollowingTool::$actors)->toBe([])
        ->and(answerFollowStatus($company, $job))->not->toBe(JobStatus::Agreed);
}

it('otázka Hlídače nad místností zákazníka: volání po odpovědi jedná za toho, kdo odpověděl, a stav přepíše', function () {
    $card = answerFollowQuestion($this->company, $this->room);
    answerFollowAnswer($this->company, $this->tradesman, $card);

    $model = answerFollowThought($this->company, $this->room, [answerFollowCall($this->job, $card), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe(['Hotovo.', false])
        ->and(AnswerFollowingTool::$actors)->toHaveCount(1)
        ->and(AnswerFollowingTool::$actors[0]->kind)->toBe(ActorKind::Assistant)
        ->and(AnswerFollowingTool::$actors[0]->id)->toBe($this->tradesman)
        ->and(AnswerFollowingTool::$actors[0]->companyId)->toBe($this->company->id)
        ->and(answerFollowStatus($this->company, $this->job))->toBe(JobStatus::Agreed);
});

it('otázka Hlídače nad zakázkou: tah nad zakázkou jedná za toho, kdo odpověděl', function () {
    $card = answerFollowQuestion($this->company, $this->job, 'job');
    answerFollowAnswer($this->company, $this->tradesman, $card);

    $model = answerFollowThought($this->company, $this->job, [answerFollowCall($this->job, $card), ReplyTurns::silent()], 'job');

    expect(ReplyTurns::results($model)[0])->toBe(['Hotovo.', false])
        ->and(AnswerFollowingTool::$actors[0]->id)->toBe($this->tradesman)
        ->and(answerFollowStatus($this->company, $this->job))->toBe(JobStatus::Agreed);
});

it('(7) volání bez odkazu na kartu jedná jako Hlídač: CustomerNever ho odmítne', function () {
    $card = answerFollowQuestion($this->company, $this->room);
    answerFollowAnswer($this->company, $this->tradesman, $card);

    $model = answerFollowThought($this->company, $this->room, [answerFollowCall($this->job, null), ReplyTurns::silent()]);

    answerFollowRefused($model, $this->company, $this->job);
});

it('(1) podnět karty vzal dřívější tah: tah z jiného podnětu za řemeslníka nejedná', function () {
    $card = answerFollowQuestion($this->company, $this->room);
    answerFollowAnswer($this->company, $this->tradesman, $card);
    answerFollowThought($this->company, $this->room, [ReplyTurns::silent()]);
    // Zpráva nebo jiná událost nad místností (třeba zákazník napsal „zakázka padla“) probudí další tah.
    answerFollowCue($this->company, $this->room);

    $model = answerFollowThought($this->company, $this->room, [answerFollowCall($this->job, $card), ReplyTurns::silent()]);

    answerFollowRefused($model, $this->company, $this->job);
});

it('(2) karta, kterou nezaložil myslící tah, nebo karta bez čekání na odpověď: za řemeslníka se nejedná', function (AssistantMode $mode, string $type) {
    // Odpověď na předanou otázku od zákazníka čeká na navazující tah; tady na něj čekat nemá.
    Config::set('assistant.cues.follow_up_wait_minutes', 0);
    $card = answerFollowQuestion($this->company, $this->room, mode: $mode, type: $type);
    answerFollowAnswer($this->company, $this->tradesman, $card, $type === 'question' ? ['option' => 'ano'] : ['acknowledged' => true]);
    // Podnět z vyřízení té karty tah vezme, i kdyby ho samo vyřízení nezaložilo.
    answerFollowCue($this->company, $this->room, answerFollowSettled($this->company, $card));

    $model = answerFollowThought($this->company, $this->room, [answerFollowCall($this->job, $card), ReplyTurns::silent()]);

    answerFollowRefused($model, $this->company, $this->job);
})->with([
    'otázka z tahu zákazníka' => [AssistantMode::Customer, 'question'],
    'oznámení Hlídače' => [AssistantMode::Watcher, 'notice'],
]);

it('(3) kartu vyřídila dohoda, nebo u odpovědi chybí, kdo odpověděl: za nikoho se nejedná', function (Closure $change) {
    $card = answerFollowQuestion($this->company, $this->room);
    answerFollowAnswer($this->company, $this->tradesman, $card);
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update($change());

    $model = answerFollowThought($this->company, $this->room, [answerFollowCall($this->job, $card), ReplyTurns::silent()]);

    answerFollowRefused($model, $this->company, $this->job);
})->with([
    'dohodou' => [fn () => ['answer' => json_encode(['option' => 'ano', Answer::BY_AGREEMENT => true])]],
    'bez answered_by' => [fn () => ['answered_by' => null]],
]);

it('(4) karta jiné zakázky nebo jiného zákazníka, nebo karta, kterou tah nemá: odmítnuto', function (string $case) {
    $other = match ($case) {
        'jiná zakázka téhož zákazníka' => ['job', Jobs::create($this->company, $this->person, 'Kuchyň Nováková')],
        'místnost jiného zákazníka' => ['room', (string) Rooms::sms($this->company, '+420777999888', 'Dobrý den, chci nový sprchový kout.')->roomId],
        'cizí ID karty' => ['room', $this->room],
    };
    $card = answerFollowQuestion($this->company, $other[1], $other[0]);
    answerFollowAnswer($this->company, $this->tradesman, $card);
    $ref = $case === 'cizí ID karty' ? (string) Str::uuid7() : $card;
    BlindFake::knows($ref, 'ID karty, kterou tah nemá, si test vymyslel');

    $model = answerFollowThought($this->company, $other[1], [answerFollowCall($this->job, $ref), ReplyTurns::silent()], $other[0]);

    answerFollowRefused($model, $this->company, $this->job);
})->with(['jiná zakázka téhož zákazníka', 'místnost jiného zákazníka', 'cizí ID karty']);

it('(5) kdo odpověděl, mezitím z firmy odešel: Actions::run odmítne not_a_member a stav zůstane', function () {
    $card = answerFollowQuestion($this->company, $this->room);
    answerFollowAnswer($this->company, $this->tradesman, $card);
    // Odebrání člena v aplikaci zatím není a řádek členství drží jeho záznamy v rozhovoru: člen, který není aktivní.
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->tradesman)->update(['state' => 'pending']);

    $model = answerFollowThought($this->company, $this->room, [answerFollowCall($this->job, $card), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(AnswerFollowingTool::$actors[0]->id)->toBe($this->tradesman)
        ->and(ReplyTurns::results($model)[0][0])->toContain('Parťák jedná jen za aktivního člena firmy.')
        ->and(answerFollowStatus($this->company, $this->job))->not->toBe(JobStatus::Agreed);
});

it('(6) aktér neprosákne na další volání téhož tahu: remember i nástroj CustomerNever jednají jako Hlídač', function () {
    RiskTool::register(['price_list' => ChangePriceList::class]);
    RiskTool::$modes = [AssistantMode::Watcher];
    RiskTool::$person = $this->person;
    $card = answerFollowQuestion($this->company, $this->room);
    answerFollowAnswer($this->company, $this->tradesman, $card);
    $remember = ['subject' => 'none', 'kind' => 'fact', 'text' => 'Novákovi zakázku zrušili.', 'affects_customer_or_money' => false, 'about_money' => false, 'origin' => 'said'];

    $model = answerFollowThought($this->company, $this->room, [
        answerFollowCall($this->job, $card),
        Reply::withToolCall(RememberTool::NAME, $remember, id: 'call_remember'),
        Reply::withToolCall('price_list', [], id: 'call_price_list'),
        ReplyTurns::silent(),
    ]);

    [$follow, $remembered, $priceList] = ReplyTurns::results($model);
    expect($follow)->toBe(['Hotovo.', false])
        ->and($remembered[1])->toBeTrue()
        ->and($remembered[0])->toStartWith(RememberTool::OBSERVED_ONLY)
        ->and($priceList[0])->toContain(FOLLOW_FORBIDDEN)
        ->and(CompanyContext::run($this->company->id, fn () => Proposal::query()->where('type', 'approval')->count()))->toBe(0);
});
