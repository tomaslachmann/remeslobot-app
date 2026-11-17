<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\SpendingCap\Cap\SpendingCap;
use App\Domain\SpendingCap\Cap\SpendingCapState;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\CompanySpends;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Stráže myšlení nad stropy útraty (#1137, rodič #196, ADR 0044), šev 3 s fake modelem a skutečným portem
 * stropu nad útratou firmy (měkký strop od 100 Kč, tvrdý od 300 Kč):
 *
 * | Situace | Výsledek |
 * |---|---|
 * | měkký strop, připomínka termínu | zpráva ze šablony zákazníkovi odejde |
 * | měkký strop, podnět místnosti | tah po dávce 30 minut položí otázku řemeslníkovi |
 * | tvrdý strop, podnět místnosti | model se nevolá, podnět čeká na ranní poradu, zákazník nic |
 * | tah přejde přes tvrdý strop | Hlídač nemá žádný nástroj přes odchozí hranici zákazníka, zákazník nic |
 *
 * Seskupení podnětů a večerní poradu nad měkkým stropem hlídá `CueCapsTest`. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/** Podnět `event` nad místností teď. */
function cappedCue(Company $company, string $room): string
{
    return CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())))->data['cue_id'];
}

/** Stav stropu útraty firmy ze skutečného portu: předpoklad testu, ne jen nastavená útrata. */
function capStateOf(Company $company): SpendingCapState
{
    return CompanyContext::run($company->id, fn () => app(SpendingCap::class)->state($company->id));
}

/**
 * Vede modul nástroje (jeho podsložka) přes odchozí hranici zákazníka? Zprávu zákazníkovi skládá jen
 * `CustomerOutbox` z odpovědi po kontrole (`CheckedReply`, jen `reply_customer`) nebo ze schválené
 * odpovědi (`CustomerReplyCommand`); hlídá `OutboundBoundaryTest`.
 */
function reachesCustomer(TurnTool $tool): bool
{
    $dir = dirname((string) (new ReflectionClass($tool))->getFileName());
    $code = implode("\n", PhpFiles::under(substr($dir, strlen(PhpFiles::root()) + 1)));

    return array_filter([CheckedReply::class, CustomerReplyCommand::class, CustomerOutbox::class], fn (string $boundary) => str_contains($code, $boundary)) !== [];
}

function cappedCueOf(Company $company, string $id): AssistantCue
{
    return CompanyContext::run($company->id, fn () => AssistantCue::query()->findOrFail($id));
}

it('měkký strop: připomínka termínu ze šablony zákazníkovi odejde', function () {
    $scene = Appointments::scene();
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    $this->travelTo(Appointments::at('2026-11-10 09:00'));
    CompanySpends::spentToday($scene->company, 100);
    expect(capStateOf($scene->company))->toBe(SpendingCapState::Soft);

    Appointments::timers();
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template(RecordingOutbound::$sent[0]['message']))->toBe(ReminderTemplate::NAME);
});

it('měkký strop: tah po dávce 30 minut položí otázku řemeslníkovi', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    CompanySpends::spentToday($company, 100);
    expect(capStateOf($company))->toBe(SpendingCapState::Soft);
    $cue = cappedCue($company, $room);
    $model = FakeModel::swap([
        Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Zákazník čeká na termín opravy baterie, mám mu nabídnout čtvrtek?'], id: 'call_ask'),
        Reply::withText('Zeptala jsem se.'),
    ]);

    Turns::run($company, $room, AssistantMode::Watcher);
    expect($model->prompts())->toBe([])
        ->and(cappedCueOf($company, $cue)->due_at->equalTo(now()->addMinutes(30)))->toBeTrue();

    $this->travelTo(now()->addMinutes(30));
    Turns::run($company, $room, AssistantMode::Watcher);
    $question = CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->value('payload'));

    expect($model->prompts())->toHaveCount(2)
        ->and(cappedCueOf($company, $cue)->status)->toBe(CueStatus::Thought)
        ->and(json_decode((string) $question, true))->toBe(['kind' => 'text', 'text' => 'Zákazník čeká na termín opravy baterie, mám mu nabídnout čtvrtek?'])
        ->and(RecordingOutbound::$sent)->toBe([]);
});

it('tvrdý strop: myslící tah model nevolá, podnět čeká na ranní poradu a zákazník nic nedostane', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    CompanySpends::spentToday($company, 300);
    expect(capStateOf($company))->toBe(SpendingCapState::Hard);
    $cue = cappedCue($company, $room);
    $model = FakeModel::swap([ReplyTurns::call('Dobrý den, opravu baterie zvládneme ve čtvrtek.')]);

    Turns::run($company, $room, AssistantMode::Watcher);
    $briefing = cappedCueOf($company, (string) cappedCueOf($company, $cue)->merged_into);

    expect($model->prompts())->toBe([])
        ->and($briefing->source_ref)->toBe('briefing:morning:2026-11-10')
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([]);
});

it('Hlídač nemá žádný nástroj přes odchozí hranici zákazníka, takže ani tah, který přejde přes tvrdý strop, zprávu nepošle', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    cappedCue($company, $room);
    $model = FakeModel::swap([
        function (Prompt $prompt) use ($company): Reply {
            CompanySpends::spentToday($company, 300);

            return ReplyTurns::call('Dobrý den, opravu baterie zvládneme ve čtvrtek.');
        },
        ReplyTurns::silent(),
    ]);

    Turns::run($company, $room, AssistantMode::Watcher);
    $customerTools = array_filter(app(TurnTools::class)->forMode(AssistantMode::Watcher), reachesCustomer(...));

    // Kontrola schopnosti umí selhat: nástroje, které zákazníkovi píšou, ji mají.
    expect(reachesCustomer(app(ReplyCustomerTool::class)))->toBeTrue()
        ->and(reachesCustomer(app(DraftCustomerMessageTool::class)))->toBeTrue()
        ->and($customerTools)->toBe([])
        ->and(capStateOf($company))->toBe(SpendingCapState::Hard)
        ->and($model->prompts())->toHaveCount(2)
        ->and(RecordingOutbound::$sent)->toBe([])
        ->and(Turns::outbound($company, $room))->toBe([])
        ->and(Turns::handoffs($company))->toBe([]);
});
