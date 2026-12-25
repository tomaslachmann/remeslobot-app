<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\OutboundMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * „Proveď a oznam“ u šablony z myšlení (#227 část 2b): slibující šablona v povolené oblasti odejde a řemeslník
 * dostane oznámení s textem zprávy až po předání režimem (rozhodnutí orchestrátora 21. 11. 2026: rozhoduje jen to,
 * jestli výsledek nese odložené oznámení; obnovený tah oznámení nezdvojí; v režimu zákazník se mění jen pořadí).
 * Šev 3 s fake modelem nad podnětem místnosti zákazníka, který si podržel termín (`still_confirming`).
 *
 * | Situace | Zákazník | Řemeslník |
 * |---|---|---|
 * | oblast povolená, zpráva přijatá | zpráva „ozvu se do …“ | jedno oznámení, co a komu šlo, s textem uložené zprávy, založené až po předání (#56) |
 * | oblast povolená, odchozí zprávy zprávu odmítnou | nic | žádné oznámení, model dostane chybu |
 * | pád po zařazení zprávy, před oznámením | jedna zpráva | jedno oznámení s textem uložené zprávy (obnova zprávu neskládá, review #1286 L1) |
 * | pád po oznámení, před výsledkem | jedna zpráva | jedno oznámení s textem |
 * | režim zákazník, `reply_customer` s povolenou cenou | odpověď | oznámení založené až po předání, stejně (#1614) |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake([RunAssistantTurn::class]);
    RecordingOutbound::reset();
});

/** Firma, místnost zákazníka a termín, který si zákazník podržel a čeká na řemeslníka. @return array{Company, string, string} */
function noticeScene(): array
{
    $scene = Appointments::scene();
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    $room = (string) CompanyContext::run($scene->company->id, fn () => RoomCustomer::roomIdOfPerson($scene->customerId));
    GrantedAreas::install(true, onlyType: AppointmentsArea::class);

    return [$scene->company, $room, $appointment];
}

/** Myslící tah nad místností, který pošle „ozvu se do …“ k termínu `$appointment`; vrátí model tahu. */
function noticeTurn(Company $company, string $room, string $appointment): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => StillConfirmingTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_notice'), ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** Oznámení o jediné zprávě místnosti `$room`: co Bára poslala, komu a celý text uložené zprávy (zakladatel 17. 12. 2026: „Jméno a co udělala (Doporučeno)“). */
function noticeOf(Company $company, string $room): string
{
    $name = CompanyContext::run($company->id, fn () => Person::query()->with('identifiers')->findOrFail(Outbound::roomPerson($company, $room))->shownName());

    return sprintf(TemplateNotice::TEMPLATE_SENT[0], app(MessageTemplates::class)->get(StillConfirmingTemplate::NAME)->noticeLabel(), $name, Turns::outbound($company, $room)[0]['body']);
}

/** @return list<string> texty oznámení řemeslníkovi */
function templateNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->where('type', NoticeType::NAME)->orderBy('created_at')->pluck('payload')->map(fn (array $payload) => (string) $payload['text'])->all());
}

/**
 * Odchozí zprávy, které si při každém odeslání zapamatují, kolik oznámení řemeslníkovi už ve firmě je; zprávu pak
 * zapíšou jako {@see RecordingOutbound}.
 *
 * @return ArrayObject<int, int>
 */
function noticesAtSend(Company $company): ArrayObject
{
    /** @var ArrayObject<int, int> $seen */
    $seen = new ArrayObject;
    app()->instance(OutboundMessages::class, new class($company, $seen) implements OutboundMessages
    {
        /** @param ArrayObject<int, int> $seen */
        public function __construct(private Company $company, private ArrayObject $seen) {}

        public function send(Actor $actor, OutboundMessage $message, string $idempotencyKey): Result
        {
            $this->seen[] = count(templateNotices($this->company));

            return (new RecordingOutbound)->send($actor, $message, $idempotencyKey);
        }

        public function stored(Actor $actor, array $roomIds, string $body, ?string $channel, string $idempotencyKey, bool $waitsForWindow): ?Result
        {
            return null;
        }
    });

    return $seen;
}

it('oblast povolená: zpráva odejde a řemeslník dostane jedno oznámení s jejím textem, až po předání', function () {
    [$company, $room, $appointment] = noticeScene();
    $seen = noticesAtSend($company);

    noticeTurn($company, $room, $appointment);

    expect(Turns::steps($company))->toContain('gate_decision:execute_and_notify')
        ->and(Turns::steps($company))->toContain('tool_result')
        ->and(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(RecordingOutbound::template(RecordingOutbound::$sent[0]['message']))->toBe(StillConfirmingTemplate::NAME)
        ->and($seen->getArrayCopy())->toBe([0]);
    expect(templateNotices($company))->toBe([noticeOf($company, $room)]);
});

it('odchozí zprávy šablonu odmítnou: řemeslník oznámení nedostane a model chybu', function () {
    [$company, $room, $appointment] = noticeScene();
    RecordingOutbound::$rejectWith = 'limit';

    $model = noticeTurn($company, $room, $appointment);

    expect(Turns::steps($company))->toContain('gate_decision:execute_and_notify')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Turns::outbound($company, $room))->toBe([])
        ->and(templateNotices($company))->toBe([]);
});

it('obnovený tah oznámení nezdvojí: pád kolem oznámení, nový běh, jedna zpráva a jedno oznámení', function (string $table, ?string $step) {
    [$company, $room, $appointment] = noticeScene();
    Turns::breakInserts($table, $step);

    expect(fn () => noticeTurn($company, $room, $appointment))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($company, $room, AssistantMode::Watcher);

    expect(RecordingOutbound::$sent)->toHaveCount(1)
        ->and(Turns::outbound($company, $room))->toHaveCount(1)
        ->and(templateNotices($company))->toBe([noticeOf($company, $room)]);
})->with([
    'pád po zařazení zprávy, před oznámením' => ['proposals', null],
    'pád po oznámení, před výsledkem nástroje' => ['assistant_turn_steps', 'tool_result'],
]);

it('režim zákazník stejně: oznámení „rovnou odpověděla“ vznikne až po předání odpovědi (#1614)', function () {
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
    $company = Companies::create('Hájek podlahy');
    $item = PriceList::confirmedItem($company);
    $room = ReplyTurns::room($company);
    GrantedAreas::install(true, onlyType: PriceClaim::class);
    $seen = noticesAtSend($company);
    FakeModel::swap([ReplyTurns::call('Pokládka vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(Turns::steps($company))->toContain('gate_decision:execute_and_notify')
        ->and($seen->getArrayCopy())->toBe([0])
        ->and(templateNotices($company))->toHaveCount(1);
});
