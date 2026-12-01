<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredCustomerQuestions\AnsweredCustomerQuestions;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Types\Question\Contents\Learning\LearningContent;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * „Děláte i malování?“ (#1201, rozhodnutí zakladatele 18. 11. 2026: „Zeptat se ‚Mám si to pamatovat?‘“; co vznikne po
 * ano: „Dohoda, poznámka = paměť“, #1207). Celá cesta přes šev tahu s fake modelem (šev 3):
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník se ptá, co firma v profilu ani ceníku nemá | otázka řemeslníkovi (`ask_tradesman`) |
 * | řemeslník odpoví | podnět nad místností (#1218) a navazující tah zákazníka; myšlení počká, než navazující tah skončí |
 * | Hlídač se nad místností zamyslí z toho podnětu | ve složce předaná otázka s odpovědí a odkazem na kartu; z ní karta `learning`, žádná dohoda |
 * | další zamyšlení, karta čeká | karta je ve složce mezi čekajícími: podruhé se neptá |
 * | řemeslník vybere rozsah | volná dohoda s původem `proposal` |
 * | jiný zákazník se ptá na totéž | dohoda je v jeho kontextu, odpověď o ni opřená odejde, řemeslníka se Bára neptá |
 * | řemeslník na kartě řekne „Ne“ | dohoda nevznikne a další zákazník ji v kontextu nemá |
 *
 * Že Bára nabídne zapamatování jen u odpovědi, co firma dělá, a příště se neptá, měří eval (TODO(#746), případ
 * v komentáři #1201). Předání odpovědi Horákové testuje `CardAnswerFollowUpTest`, tady navazující tah jen proběhne s fake modelem.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    // Tahy, které spouští zpráva nebo odpověď na kartu, tu pouští test sám.
    Queue::fake();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
});

const SERVICES_QUESTION = 'Paní Horáková se ptá, jestli byste jí po podlaze vymaloval i obývák.';

const SERVICES_ANSWER = 'Jo, ale jen po svých podlahách.';

const SERVICES_SENTENCE = 'Malování dělám jen po svých podlahách.';

const SERVICES_CHANGE = 'Příště zákazníkům řeknu, že malujete jen po svých podlahách.';

const SERVICES_REPLY = 'Pan Hájek maluje jen po svých podlahách.';

/** Zákazník scény se zeptá na malování a Bára se zeptá řemeslníka; vrátí ID místnosti a karty. */
function servicesAsked(Appointments $scene): array
{
    $room = (string) Rooms::sms($scene->company, '777123456', 'A vymalovali byste mi potom i obývák?')->roomId;
    FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => SERVICES_QUESTION, 'topic_kind' => 'other'], id: 'call_ask'),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);
    Turns::run($scene->company, $room);
    $card = CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('subject_id', $room)->where('type', 'question')->sole()->id);
    Proposals::answer($scene->company, $scene->workerId, $card, ['text' => SERVICES_ANSWER]);
    Turns::drainEvents();

    return [$room, $card];
}

/** Myslící tah nad místností: Hlídač odpoví `$replies`; vrátí fake model. */
function servicesThinking(Company $company, string $room, array $replies): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap($replies);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/**
 * Navazující tah předá odpověď Horákové; plánovač pak pustí podnět z odpovědi (stráž `follow_up_pending`) a Hlídač se
 * zamyslí (#1218) a nabídne zapamatování; vrátí model a kartu `learning`.
 */
function servicesOffered(Appointments $scene, string $room, string $card): array
{
    FollowUpTurns::run(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $card)->sole(), [ReplyTurns::call('Pan Hájek maluje, ale jen po svých podlahách.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    test()->travel(1)->minutes();
    test()->artisan('assistant:cues')->assertSuccessful();
    expect(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->subjectId === $room))->toHaveCount(1);
    BlindFake::knows($scene->customerId, 'zákazník místnosti z přípravy testu; složka místnosti ho nese bez ID, Hlídač by ho dohledal přes search_records, test ten krok vynechává');
    $model = FakeModel::swap([Reply::withToolCall(ProposeRuleTool::NAME, [
        'kind' => 'free', 'sentence' => SERVICES_SENTENCE, 'about_price_or_discount' => false, 'basis' => 'answer', 'change' => SERVICES_CHANGE,
        'evidence' => ["proposals/{$card}"], 'scopes' => [['scope' => 'company'], ['scope' => 'person', 'scope_id' => $scene->customerId]],
    ], id: 'call_learning'), Reply::withText('Zeptala jsem se.')]);
    Turns::run($scene->company, $room, AssistantMode::Watcher);
    Turns::drainEvents();
    // Zpátky na čas databáze: dohoda platí od času aplikace a tah dalšího zákazníka začíná časem databáze.
    test()->travelBack();
    $learning = CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->>'kind' = ?", [LearningContent::NAME])->get()->all());

    return [$model, $learning];
}

/** @return list<array{string, ?string}> rozhodnutí zamyšlení firmy (druh, návrh) v pořadí */
function servicesDecisions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_decisions')->orderBy('created_at')->get()->map(fn (object $d) => [$d->kind, $d->proposal_id])->all());
}

/** Jiný zákazník se zeptá na malování a Bára odpoví `$replies`; vrátí model a ID jeho místnosti. */
function servicesNextCustomer(Company $company, array $replies): array
{
    $room = (string) Rooms::sms($company, '602111222', 'Dobrý den, děláte i malování?')->roomId;
    $model = FakeModel::swap($replies);
    Turns::run($company, $room);

    return [$model, $room];
}

it('odpověď řemeslníka: Hlídač ji ve složce vidí a nabídne kartu learning; dohoda vznikne až po volbě a další zákazník dostane odpověď bez otázky', function () {
    [$room, $card] = servicesAsked($this->scene);

    // Odpověď založí podnět nad místností a navazující tah zákazníka; myšlení zatím ne, počká na konec navazujícího tahu.
    [$cue, $source] = CompanyContext::run($this->scene->company->id, function () use ($room): array {
        $cue = AssistantCue::query()->where('subject_id', $room)->sole();

        return [$cue->only(['subject_type', 'kind']), app(EventLog::class)->findById($cue->source_ref)?->aggregateId];
    });
    expect($cue)->toBe(['subject_type' => 'room', 'kind' => CueKind::Event])
        ->and($source)->toBe($card)
        ->and(Queue::pushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->mode === AssistantMode::Watcher && $job->subjectId === $room))->toHaveCount(0)
        ->and(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $card))->toHaveCount(1);

    [$model, $learning] = servicesOffered($this->scene, $room, $card);

    expect($model->prompts()[0]->system)->toContain('"'.AnsweredCustomerQuestions::NAME.'"')->toContain(SERVICES_ANSWER)->toContain("proposals/{$card}")
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and($learning)->toHaveCount(1)
        ->and(json_decode($learning[0]->payload, true))->toMatchArray(['change' => SERVICES_CHANGE, 'sentence' => SERVICES_SENTENCE, 'evidence' => ["proposals/{$card}"]])
        ->and(Rules::count($this->scene->company))->toBe(0)
        // Karta je krok tahu: zamyšlení skončilo rozhodnutím „udělala jsem“ s tou kartou, ne mlčením.
        ->and(servicesDecisions($this->scene->company))->toBe([['acted', $learning[0]->id]]);

    // Jednou: další zamyšlení vidí kartu mezi čekajícími.
    $again = servicesThinking($this->scene->company, $room, [ReplyTurns::silent()]);
    expect($again->prompts()[0]->system)->toContain($learning[0]->id);

    Proposals::answer($this->scene->company, $this->scene->workerId, $learning[0]->id, ['option' => 'company']);
    Turns::drainEvents();
    $rule = CompanyContext::run($this->scene->company->id, fn () => (array) DB::table('rule_versions')->sole());

    expect($rule)->toMatchArray(['kind' => 'free', 'scope_type' => 'company', 'canonical_sentence' => SERVICES_SENTENCE, 'origin' => 'proposal', 'origin_ref' => $learning[0]->id]);

    [$next, $nextRoom] = servicesNextCustomer($this->scene->company, [
        ReplyTurns::call(SERVICES_REPLY, [['kind' => 'agreement', 'agreement_id' => $rule['id']]]),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    expect($next->prompts()[0]->stablePrefix[2]->text)->toContain("- id {$rule['id']} ")->toContain(SERVICES_SENTENCE)
        ->and(Turns::outbound($this->scene->company, $nextRoom))->toBe([['channel' => 'sms', 'body' => SERVICES_REPLY]])
        ->and(Turns::handoffs($this->scene->company))->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('subject_id', $nextRoom)->count()))->toBe(0);
});

it('„Ne“ na kartě: dohoda nevznikne a další zákazník ji v kontextu nemá', function () {
    [$room, $card] = servicesAsked($this->scene);
    [, $learning] = servicesOffered($this->scene, $room, $card);

    Proposals::answer($this->scene->company, $this->scene->workerId, $learning[0]->id, ['option' => LearningContent::DISCARD]);
    Turns::drainEvents();
    [$next] = servicesNextCustomer($this->scene->company, [Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);

    expect(Rules::count($this->scene->company))->toBe(0)
        ->and($next->prompts()[0]->stablePrefix[2]->text.$next->prompts()[0]->system)->not->toContain(SERVICES_SENTENCE);
});
