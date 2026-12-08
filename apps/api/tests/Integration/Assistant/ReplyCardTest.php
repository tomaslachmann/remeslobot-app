<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Replies\ReplyPendingTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\CustomerReply\ApprovedClaims;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Karta s odpovědí přes šev tahu s fake modelem (#630). Zakladatel 7. 11. 2026: „Bez ceny a termínu
 * sama (Recommended)“ (cena jde na kartu, dokud není #58); 8. 11. 2026: „„Ověřím to a ozvu se“
 * (Recommended)“ (zákazník hned krátkou šablonu bez ceny, řemeslník jen kartu, po schválení odpověď
 * s cenou). Manažer 7. 11. 2026: po kartě tah končí, zákazník v tahu nejvýš jednu odpověď.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    GrantedAreas::install(false);
});

afterEach(fn () => Turns::repairInserts());

/** Místnost se zákazníkem, který se ptá na cenu vinylu (vyzkoušení člověkem z #630). */
function replyCardRoom(Company $company): string
{
    return (string) Rooms::sms($company, '+420777123456', 'Kolik stojí vinyl na 12 m²?')->roomId;
}

/** Odpověď modelu s cenou položky `$id` za 12 m². */
function replyCardCall(string $id, string $callId = 'call_reply'): Reply
{
    return ReplyTurns::call('Pokládka vinylu na 12 m² vyjde orientačně {claim:1}.', [['kind' => 'price', 'price_item_id' => $id, 'quantity' => 12]], $callId);
}

/** @return list<object> karty schválení firmy */
function replyCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->all());
}

/** @return list<string> texty zpráv řemeslníkovi (oznámení) */
function replyCardNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->pluck('payload')
        ->map(fn (string $payload) => (string) (json_decode($payload, true)['text'] ?? ''))->all());
}

/** Karta s cenou za firmu `$company`; vrátí místnost a ID karty. */
function replyCardRaised(Company $company, string $id): array
{
    $room = replyCardRoom($company);
    FakeModel::swap([replyCardCall($id), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);

    return [$room, replyCards($company)[0]->id];
}

function replyCardApprove(Company $company, string $card): string
{
    $userId = Proposals::tradesman($company);
    Proposals::answer($company, $userId, $card, ['decision' => 'approve']);
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);

    return $userId;
}

it('bez povolení oblasti: karta s orientační cenou, zákazník hned „ověřím a ozvu se“, tah končí bez předání', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = replyCardRoom($company);
    $model = FakeModel::swap([replyCardCall($id), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $card = replyCards($company)[0];
    $payload = json_decode($card->payload, true);

    expect(Turns::steps($company))->toContain('gate_decision:propose')
        ->and($model->remaining())->toBe(1)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(replyCards($company))->toHaveCount(1)
        ->and($payload['text'])->toBe('Zákazníkovi bych odpověděla takhle. Můžu to poslat?')
        ->and($payload['command']['type'])->toBe('customer_reply')
        ->and($payload['command']['input']['reply']['text'])->toBe('Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.')
        ->and($payload['command']['input']['initiated_by'])->toBe('reply')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT])
        ->and(Turns::handoffs($company))->toBe([])
        ->and(replyCardNotices($company))->toBe([])
        ->and(Turns::all($company)[0]->state)->toBe('done');
});

it('karta z tahu ukáže zprávu zákazníka, na kterou odpovídá (#801)', function () {
    $company = Companies::create('Hájek podlahy');

    [, $card] = replyCardRaised($company, PriceList::confirmedItem($company));
    $messages = CompanyContext::run($company->id, fn () => app(DomainProposals::class)->customerMessagesOf([Proposal::query()->findOrFail($card)]));

    expect($messages[$card]->text)->toBe('Kolik stojí vinyl na 12 m²?')
        ->and($messages[$card]->channel)->toBe('sms');
});

it('šablona i věta karty jsou v rodě persony', function () {
    app()->instance(AssistantPersonas::class, new class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal);
        }
    });
    $company = Companies::create('Hájek podlahy');

    [$room, $card] = replyCardRaised($company, PriceList::confirmedItem($company));

    expect(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Rád to pro vás ověřím a ozvu se vám.'])
        ->and(json_decode(replyCards($company)[0]->payload, true)['text'])->toBe('Zákazníkovi bych odpověděl takhle. Můžu to poslat?');
});

it('po schválení odejde odpověď s cenou, kterou řemeslník na kartě viděl', function () {
    $company = Companies::create('Hájek podlahy');
    [$room, $card] = replyCardRaised($company, PriceList::confirmedItem($company));

    replyCardApprove($company, $card);
    Queue::assertNotPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation');

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT, 'Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.'])
        // Původ dává skutečný tah návrhu (režim zákazník dovolí `reply`), ne obsah karty.
        ->and(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $room)->where('body', 'Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.')->value('initiated_by')))->toBe('reply');
});

it('cena se po přípravě karty změnila: Bára dostane důvod, schválený text a příjemce', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    [$room, $card] = replyCardRaised($company, $id);
    expect(PriceList::changePrice($company, $id, 90000)->ok())->toBeTrue();

    $approver = replyCardApprove($company, $card);
    $settled = CompanyContext::run($company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', 'discarded')->first());

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settled?->result['reason'])->toBe(ReplyClaims::CHANGED)
        ->and(replyCardNotices($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);

    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->companyId === $company->id
        && $job->subjectType === 'conversation' && $job->subjectId === $approver);
    TradesmanTurns::install();
    $model = FakeModel::swap([Reply::withText('Odpověď jsem neposlala, protože údaj v ní už neplatí. Mám ji upravit?')]);
    TradesmanTurns::run(new Appointments($company, $approver, '', ''));
    $input = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR)[0];

    // Výsledek karty od systému (#1820): důvod, schválený text a příjemce jsou fakta, ne věta za řemeslníka.
    expect($input['body'])->toBe('')
        ->and($input)->not->toHaveKey('id')
        ->and($input['from'])->toBe('failed_decision')
        ->and($input['in_reply_to'])->toMatchArray([
            'failure_reason' => 'Údaj ve schválené odpovědi už neplatí.',
            'customer' => '+420 777 123 456',
            'approved_message' => 'Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.',
        ]);
});

it('neprovedená karta z místnosti: zprávu zákazníka nese výtah karty v historii, vstup tahu od systému ne (#1820, #1717)', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    [, $card] = replyCardRaised($company, $id);
    expect(PriceList::changePrice($company, $id, 90000)->ok())->toBeTrue();
    $approver = replyCardApprove($company, $card);
    TradesmanTurns::install();
    $model = FakeModel::swap([Reply::withText('Odpověď neodešla.')]);
    TradesmanTurns::run(new Appointments($company, $approver, '', ''));

    $input = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR)[0];
    $history = UserContext::run($approver, fn () => CompanyContext::run($company->id, fn () => app(EntryDigest::class)->briefs(
        array_values(ConversationEntry::query()->orderBy('seq')->get()->all()), 'Europe/Prague',
    )));

    // Obal vstupu je opora částek (#1717): slova zákazníka do něj nepatří, v historii je výtah karty má jako dřív.
    expect($input['outcome'])->toMatchArray(['result' => 'failed'])->not->toHaveKey('customer_message')
        ->and(collect($history)->firstWhere('proposal_id', $card)['outcome']['customer_message']['text'] ?? null)->toBe('Kolik stojí vinyl na 12 m²?');
});

it('opakované odmítnutí odpovědi z karty nezaloží vedle rozhovoru oznámení', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    [, $card] = replyCardRaised($company, $id);
    expect(PriceList::changePrice($company, $id, 90000)->ok())->toBeTrue();
    replyCardApprove($company, $card);
    $proposal = Proposals::load($company, $card);
    $approved = new ApprovedCommand($company->id, (string) $proposal->answered_by, $card, $proposal->payload_hash, new SubjectRef($proposal->subject_type, $proposal->subject_id), $proposal->payload['command']['input'], [], "proposal:{$card}:command");

    $repeated = CompanyContext::run($company->id, fn () => app(CustomerReplyCommand::class)->execute(Actor::assistant($company->id)->under(VerdictCeiling::explicit()), $approved));

    expect($repeated->data['code'])->toBe(CustomerReplyCommand::CLAIMS_CHANGED)
        ->and(replyCardNotices($company))->toBe([]);
});

it('kontrola u karty najde slib bez tvrzení: karta nevznikne, model má další pokus, druhý projde na kartu', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = replyCardRoom($company);
    $model = FakeModel::swap([
        ReplyTurns::call('Vyjde to orientačně {claim:1} a sleva 20 % je jistá.', [['kind' => 'price', 'price_item_id' => $id, 'quantity' => 12]]),
        ReplyTurns::checkFinds('sleva 20 %'),
        replyCardCall($id, 'call_second'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Odpověď neodešla, tohle v ní nemá oporu: „sleva 20 %“: nemá oporu.')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(replyCards($company))->toHaveCount(1)
        ->and(json_decode(replyCards($company)[0]->payload, true)['command']['input']['reply']['text'])->toBe('Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.')
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);
});

it('dva neúspěšné pokusy o kartu spotřebují pokusy jako odeslání: tah skončí předáním bez karty', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = replyCardRoom($company);
    $model = FakeModel::swap([
        replyCardCall($id), ReplyTurns::checkFinds('sleva'),
        replyCardCall($id, 'call_second'), ReplyTurns::checkFinds('sleva'),
        Reply::withText('Tohle se už nezavolá.'),
    ]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];

    expect($model->remaining())->toBe(1)
        ->and(replyCards($company))->toBe([])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', true)]);
});

it('obnova tahu po kartě: druhá karta, druhá šablona ani druhá kontrola nevzniknou', function () {
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = replyCardRoom($company);
    $model = FakeModel::swap([replyCardCall($id), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($company, $room);

    expect(replyCards($company))->toHaveCount(1)
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT])
        ->and(Turns::handoffs($company))->toBe([])
        ->and(Turns::all($company)[0]->state)->toBe('done');
});

it('odchozí zprávy šablonu odmítnou: karta se stáhne, řemeslník má jen předání a zákazník jen šablonu předání (#796)', function () {
    app()->bind(OutboundMessages::class, RecordingOutbound::class);
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    RecordingOutbound::$rejectOnly = ReplyPendingTemplate::NAME;
    $company = Companies::create('Hájek podlahy');
    $id = PriceList::confirmedItem($company);
    $room = replyCardRoom($company);
    $model = FakeModel::swap([replyCardCall($id), ReplyTurns::checkPasses(), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];
    $card = replyCards($company)[0];
    $open = CompanyContext::run($company->id, fn () => DB::table('proposals')->whereIn('status', ['pending', 'cancel_offered'])->pluck('id')->all());
    $outbound = Turns::outbound($company, $room);

    expect($model->remaining())->toBe(1)
        ->and($card->status)->toBe('withdrawn')
        ->and(array_map(fn (array $sent) => RecordingOutbound::template($sent['message']), RecordingOutbound::$sent))->toBe([ReplyPendingTemplate::NAME, HandoffTemplate::NAME])
        ->and($outbound)->toHaveCount(1)
        ->and($outbound[0]['body'])->toEndWith(ReplyTurns::HANDOFF_TEXT)
        ->and(Turns::handoffs($company))->toEqual([Turns::handoff($turn, 'no_customer_reply', true)])
        ->and($open)->toHaveCount(1)
        ->and($open)->not->toContain($card->id)
        ->and($turn->state)->toBe('done');
});

it('izolace firem: karta firmy A se ověří proti scénáři A a firma B ji ověřit neumí', function () {
    $a = Companies::create('Hájek podlahy');
    $b = Companies::create('Malíři');
    PriceList::confirmedItem($b, 'Pokládka vinylu', 90000);
    [$room, $card] = replyCardRaised($a, PriceList::confirmedItem($a));
    $input = json_decode(replyCards($a)[0]->payload, true)['command']['input'];

    expect(app(ApprovedClaims::class)->refusal($b->id, $room, $input['reply_to_input_id'], $input['reply']))->toBeNull()
        ->and(Turns::outbound($b, $room))->toBe([]);
    replyCardApprove($a, $card);

    expect(array_column(Turns::outbound($a, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT, 'Pokládka vinylu na 12 m² vyjde orientačně 4–5 tisíc.']);
});
