<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\DocumentsWithoutJob\DocumentsWithoutJobTool;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\SendWhen;
use App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts\InvoiceFactsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Tvrzení `invoice` a nástroj `list_documents_without_job` přes šev tahu s fake modelem (#1919): zákazník se zeptá na
 * svou fakturu a Bára mu řekne částku a splatnost, kterou do věty skládá kód ze zapečetěného dokladu. Tvrzení má vlastní
 * úzkou oblast `invoice_facts` (#1930, zakladatel 11. 12. 2026: „Vlastní úzká dohoda o fakturách (Doporučeno)“), oblast
 * peněz ho nepovolí: s výchozími dohodami nové firmy odpověď odejde rovnou, bez dohody o faktuře jde na kartu a odejde
 * po schválení. Faktura `CreditNotes::INVOICE`
 * je na 15 130 Kč převodem, vystavená 5. 11. 2026; „dnes“ je pondělí 9. 11. 2026. Brána tu jede se skutečnými dohodami,
 * bez náhrady povolení.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | výchozí dohody nové firmy (faktura bez zakázky i u zakázky) | odejde rovnou, řemeslník oznámení, krok v deníku |
 * | faktura po splatnosti, její hlídání vypnuté dohodou (#2540, scénář 38) | odejde rovnou: dohoda drží jen iniciativu Báry |
 * | výchozí dohoda o faktuře ukončená, změněná na „zeptej se“, nebo „zeptej se“ jen u tohoto zákazníka | karta |
 * | výchozí dohoda o faktuře ukončená a „ve věcech o penězích jednej sama“ | karta: peníze tvrzení nepovolí |
 * | řemeslník větou: „o faktuře sama a dej vědět“ bez dohody, „zeptej se“ místo výchozí | karta dohody `autonomy`, po schválení odejde rovnou / karta |
 * | zákazník „mluvím jen já“, i s výchozími dohodami a se známou fakturou | karta |
 * | „kolik mám zaplatit za tu fakturu?“ bez dohod (faktura bez zakázky) | karta; po schválení Bára řekne částku a splatnost |
 * | totéž, ale zpráva s fakturou zákazníkovi už odešla (#1990: „Zopakuje sama“) | odejde rovnou, bez karty a bez oznámení; zpráva, která ještě čeká, ne: karta |
 * | známá faktura, ale s úhradou (část, celá) nebo dobropisem, o kterém zpráva neodešla | karta: známý je doklad, ne stav úhrad (#2030 S1) |
 * | totéž u faktury zakázky | stejně |
 * | část zaplacená nebo dobropisovaná | k částce a splatnosti „; zbývá doplatit X“ (#635: celková částka a zbytek jednoznačně) |
 * | uhrazená, celá dobropisovaná, přeplacená | k částce a splatnosti „; doplatit už nic nezbývá“ |
 * | mezi kartou a schválením přišla platba | odpověď neodejde |
 * | cizí doklad (jiný zákazník, jiná firma), dobropis, koncept, vymyšlené nebo neplatné id | nic: rada zjistit doklady nástrojem |
 * | kontaktní osoba zakázky se ptá na fakturu zakázky, i s výchozími dohodami | nic, stejná rada |
 * | `list_documents_without_job` | jen doklady zákazníka místnosti bez zakázky, i s obsahem jako `get_job_details` (#635) |
 */

uses(CleanDatabase::class);

const INVOICE_CLAIM_AMOUNT = '15 130 Kč, splatná 19. listopadu';

// Fráze je celá věta z kódu i s číslem dokladu; model kolem ní píše jen pozdrav (živá zkouška #2099, rozhodl orchestrátor).
const INVOICE_CLAIM_SENTENCE = 'Faktura 2026000001 je na '.INVOICE_CLAIM_AMOUNT;

const INVOICE_CLAIM_PHRASE = INVOICE_CLAIM_SENTENCE.'.';

const INVOICE_CLAIM_AGREEMENT = 'Ve věcech o částce, splatnosti a položkách vystavené faktury jednej sama.';

// Review #1933 L2: řemeslník z oznámení ví, co přesně odešlo.
const INVOICE_CLAIM_NOTICE = 'Zákazníkovi jsem rovnou odpověděla: „Dobrý den. Faktura 2026000001 je na 15 130 Kč, splatná 19. listopadu.“';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();

    // Vystavená faktura u zakázky `$job` (výchozí zakázka scény `$scene`); `$moved` ji přesune na zákazníka scény bez zakázky.
    $this->invoice = function (?string $job = null, bool $moved = false, ?Appointments $scene = null): string {
        $scene ??= $this->scene;
        $id = DocumentDrafts::create($scene->company, job: $job ?? $scene->jobId);
        GoldenDocuments::billedBuyer($scene->company, $id);
        GoldenDocuments::issue($scene->company, $id, CreditNotes::INVOICE);
        if ($moved) {
            PersonDocuments::move($scene->company, $id, $scene->customerId);
        }
        BlindFake::knows($id, 'doklad z přípravy testu; v rozhovoru je z get_job_details nebo list_documents_without_job');

        return $id;
    };
    // Zákazník z čísla `$phone` napíše a Bára odpoví větou s tvrzením `invoice` na doklad `$id`; vrátí [model, místnost].
    $this->ask = function (string $id, string $phone = '777123456', Reply ...$after): array {
        $room = (string) Rooms::sms($this->scene->company, $phone, 'Kolik mám zaplatit za tu fakturu?')->roomId;
        $model = FakeModel::swap([ReplyTurns::call('Dobrý den. {claim:1}', [['kind' => 'invoice', 'invoice_id' => $id]]), ...($after === [] ? [ReplyTurns::checkPasses()] : $after)]);
        Turns::run($this->scene->company, $room);

        return [$model, $room];
    };
    // Řemeslník schválí kartu s odpovědí; vrátí id karty.
    $this->approve = function (): string {
        $card = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->value('id'));
        Proposals::answer($this->scene->company, Proposals::tradesman($this->scene->company), $card, ['decision' => 'approve']);
        app(EventConsumers::class)->run();

        return $card;
    };
    // Zákazník dostane SMS s vystaveným dokladem `$id`; zpráva čeká v okně na vrácení, dokud ji nepošle dispečer.
    $this->sendDocument = function (string $id): void {
        $document = DocumentDrafts::load($this->scene->company, $id);
        app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($this->scene->company), $document, 'sms', IssuedMessageKey::of($document), SendWhen::ByRules);
    };
    // Zprávy zákazníkovi v místnosti; první do nové místnosti začíná představením Báry.
    $this->bodies = fn (string $room): array => array_column(Turns::outbound($this->scene->company, $room), 'body');
    // Zákazník dostal „ověřím a ozvu se“ a po schválení karty větu končící `$text`.
    $this->sentAfterCard = function (string $room, string $text): void {
        ($this->approve)();
        $bodies = ($this->bodies)($room);
        expect($bodies)->toHaveCount(2)->and($bodies[0])->toEndWith(ReplyTurns::PENDING_TEXT)->and($bodies[1])->toBe($text);
    };
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('faktura bez zakázky i u zakázky: odpověď jde na kartu, po schválení odejde částka a splatnost složená kódem', function (bool $moved) {
    $id = ($this->invoice)(moved: $moved);

    [$model, $room] = ($this->ask)(strtoupper($id));

    expect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe([
        'kind' => 'invoice', 'id' => $id, 'number' => '2026000001', 'state' => 'payable', 'total' => '15 130 Kč', 'outstanding' => '15 130 Kč', 'due_date' => '2026-11-19', 'phrase' => INVOICE_CLAIM_PHRASE,
    ])->and(Turns::steps($this->scene->company))->toContain('gate_decision:propose')
        ->and(Turns::handoffs($this->scene->company))->toBe([]);
    ($this->sentAfterCard)($room, 'Dobrý den. '.INVOICE_CLAIM_PHRASE);
})->with(['bez zakázky' => true, 'u zakázky' => false]);

it('s výchozími dohodami nové firmy odejde částka a splatnost rovnou: bez karty, řemeslník dostane oznámení s textem a krok je v deníku', function (bool $moved) {
    $id = ($this->invoice)(moved: $moved);
    invoiceClaimDefaults($this->scene);

    [, $room] = ($this->ask)($id);
    Turns::drainEvents();
    $bodies = ($this->bodies)($room);
    $steps = CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('kind', StepKind::Did)->get()->map(fn (AssistantStep $step) => $step->result['room_id'] ?? null)->all());

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute_and_notify')->not->toContain('gate_decision:propose')
        ->and($bodies)->toHaveCount(1)
        ->and($bodies[0])->toEndWith('Dobrý den. '.INVOICE_CLAIM_PHRASE)
        ->and(HoldTurns::otherProposals($this->scene))->toBe([['notice', INVOICE_CLAIM_NOTICE]])
        ->and($steps)->toBe([$room]);
})->with(['bez zakázky' => true, 'u zakázky' => false]);

it('38: hlídání faktur vypnuté a zákazník se ptá na dluh: odpověď odejde', function () {
    $id = ($this->invoice)();
    invoiceClaimDefaults($this->scene);
    $this->travelTo(Appointments::at('2026-11-23 10:00'));
    Rules::activity($this->scene->company, false, 'overdue_invoices');

    [, $room] = ($this->ask)($id);
    $bodies = ($this->bodies)($room);

    expect($bodies)->toHaveCount(1)->and($bodies[0])->toEndWith('Dobrý den. '.INVOICE_CLAIM_PHRASE);
});

it('zakázku faktury zná doklad: o odpovědi rozhoduje dohoda na ní, dohoda na jiné zakázce zákazníka ne (#2537)', function (?string $company, array $jobs, bool $free) {
    $id = ($this->invoice)();
    $facts = invoiceClaimDefaults($this->scene);
    $this->travel(1)->minutes();
    $company === null || invoiceClaimEnd($facts);
    $other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň');
    foreach ($jobs as $which => $level) {
        Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'job', $which === 'recorded' ? $this->scene->jobId : $other, Rules::COMPOSED, ['level' => $level, 'area' => InvoiceFactsArea::NAME]));
    }

    ($this->ask)($id);

    expect(in_array('gate_decision:propose', Turns::steps($this->scene->company), true))->toBe(! $free);
})->with([
    'jen zakázka faktury „jednej sama“' => ['ended', ['recorded' => 'act'], true],
    'firma „jednej sama“, jiná „zeptej se“' => [null, ['other' => 'ask'], true],
    'firma „jednej sama“, zakázka faktury „zeptej se“' => [null, ['recorded' => 'ask'], false],
    'jen jiná „jednej sama“' => ['ended', ['other' => 'act'], false],
]);

it('po zákazu dohody o faktuře i s dohodou jen o penězích jde odpověď s fakturou zase na kartu', function (Closure $forbid) {
    $id = ($this->invoice)(moved: true);
    $facts = invoiceClaimDefaults($this->scene);
    // Konec verze dohody musí být po jejím začátku; čas testu stojí.
    $this->travel(1)->minutes();
    $forbid($facts);

    [, $room] = ($this->ask)($id);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:propose')->not->toContain('gate_decision:execute_and_notify');
    ($this->sentAfterCard)($room, 'Dobrý den. '.INVOICE_CLAIM_PHRASE);
})->with([
    'výchozí dohoda o faktuře ukončená' => [fn (string $facts) => invoiceClaimEnd($facts)],
    'firma: o faktuře se nejdřív zeptej' => [fn (string $facts) => Rules::id(Rules::agree(test()->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => AutonomyKind::ASK, 'area' => InvoiceFactsArea::NAME], supersedes: $facts))],
    'jen u tohoto zákazníka: zeptej se' => [fn () => Rules::id(Rules::agree(test()->scene->company, AutonomyKind::NAME, 'person', test()->scene->customerId, Rules::COMPOSED, ['level' => AutonomyKind::ASK]))],
    // Oblast peněz tvrzení nedeklaruje: ani „sama“ v penězích odpověď s fakturou nepustí.
    'o faktuře ukončená, ve věcech o penězích sama' => [function (string $facts) {
        invoiceClaimEnd($facts);
        Rules::id(Rules::agree(test()->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => AutonomyKind::ACT, 'area' => MoneyArea::NAME]));
    }],
]);

// Živé zkoušení 11. 12. 2026: věta řemeslníka o faktuře je dohoda `autonomy` v oblasti `invoice_facts`, ne volná věta;
// jen ta po schválení bránu změní. „Zeptej se“ nahrazuje výchozí dohodu, jak by ji Bára navrhla po výpisu platných.
// Režim `tradesman` tu nahrazuje testovací režim (`Turns::registerTestModules()`), proto volání nástroje z tahu
// rozhovoru s řemeslníkem přímo, se vstupem, který by poslal model.
it('řemeslník dohodu o faktuře řekne větou: karta s větou dohody, po schválení brána odpověď pustí nebo vrátí na kartu', function (bool $defaults, string $level, string $agreement, string $body) {
    $id = ($this->invoice)(moved: true);
    $facts = $defaults ? invoiceClaimDefaults($this->scene) : null;
    $this->travel(1)->minutes();
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $input = ['kind' => AutonomyKind::NAME, 'sentence' => 'Částku a splatnost vystavené faktury říkej zákazníkovi sama.', 'scope' => 'company', 'params' => ['level' => $level, 'area' => InvoiceFactsArea::NAME], 'about_price_or_discount' => false, ...($facts === null ? [] : ['supersedes' => $facts])];
    app(ProposeRuleTool::class)->run(new ToolCall('call_rule', ProposeRuleTool::NAME, json_encode($input, JSON_THROW_ON_ERROR)), new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId)));
    $card = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])->first());
    Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
    Turns::drainEvents();

    [, $room] = ($this->ask)($id);
    $bodies = ($this->bodies)($room);

    expect(json_decode($card->payload, true)['text'])->toStartWith("Mám se tím řídit? „{$agreement}“")->toContain('Platí pro: celá firma')
        ->and(array_column(Rules::allInEffect($this->scene->company, AutonomyKind::NAME, Rules::customer($this->scene->customerId)), 1))->toContain($agreement)
        ->and($bodies)->toHaveCount(1)->and($bodies[0])->toEndWith($body);
})->with([
    'bez dohody: udělej a řekni' => [false, AutonomyKind::ACT, INVOICE_CLAIM_AGREEMENT, 'Dobrý den. '.INVOICE_CLAIM_PHRASE],
    'výchozí dohoda: zeptej se' => [true, AutonomyKind::ASK, 'Ve věcech o částce, splatnosti a položkách vystavené faktury se nejdřív zeptej.', ReplyTurns::PENDING_TEXT],
]);

// Zpráva s fakturou jde skutečnou odchozí frontou: odejde až po okně na vrácení, proto hodiny PHP i databáze (#756 A5).
// Známý je doklad, ne stav úhrad (review #2030 S1): s úhradou nebo dobropisem jde odpověď cestou dohod, tady na kartu.
it('faktura, o které zákazníkovi zpráva odešla, je známý údaj: bez dohody odejde rovnou; zpráva, která ještě čeká, ani změněný zbytek ne (#1990)', function (string $dispatchAt, ?Closure $settle, bool $known) {
    Outbound::at('2026-11-09 10:00');
    // Faktura u zakázky: dobropis jde jen k dokladu u téže zakázky nebo téhož člověka.
    $id = ($this->invoice)();
    ($this->sendDocument)($id);
    Outbound::dispatch($dispatchAt);
    $settle?->__invoke($id);

    [, $room] = ($this->ask)($id);
    $answered = array_filter(($this->bodies)($room), fn (string $body): bool => str_contains($body, INVOICE_CLAIM_PHRASE));

    expect(in_array('gate_decision:propose', Turns::steps($this->scene->company), true))->toBe(! $known)
        ->and(Turns::steps($this->scene->company))->not->toContain('gate_decision:execute_and_notify')
        ->and($answered)->toHaveCount($known ? 1 : 0)
        ->and(array_column(HoldTurns::otherProposals($this->scene), 0))->toBe($known ? [] : ['approval']);
})->with([
    'zpráva odešla' => ['2026-11-09 10:05', null, true],
    'zpráva čeká v okně na vrácení' => ['2026-11-09 10:00', null, false],
    'zpráva odešla, část zaplacená' => ['2026-11-09 10:05', fn (string $id) => invoiceClaimPay($id, 500000), false],
    'zpráva odešla, uhrazená' => ['2026-11-09 10:05', fn (string $id) => invoiceClaimPay($id, null), false],
    'zpráva odešla, dobropis, o kterém zpráva ještě neodešla' => ['2026-11-09 10:05', function (string $id) {
        $credit = CreditNotes::issue(test()->scene->company, $id, [CreditNotes::quantity(2, '1')], -65000);
        expect($credit->ok())->toBeTrue((string) $credit->reason);
        (test()->sendDocument)($credit->data['document_id']);
    }, false],
]);

// Review #1933 L1: „mluvím jen já“ drží obecně `AutonomyRules::customer()`, tabulka ticketu ho jmenuje; platí i pro známou
// fakturu (review #2030 L2).
it('zákazník „mluvím jen já“: i s výchozími dohodami a se známou fakturou jde odpověď s fakturou na kartu a částka neodejde', function (bool $sent) {
    Outbound::at('2026-11-09 10:00');
    $id = ($this->invoice)(moved: true);
    if ($sent) {
        ($this->sendDocument)($id);
        Outbound::dispatch('2026-11-09 10:05');
    }
    invoiceClaimDefaults($this->scene);
    expect(CompanyActions::run($this->scene->company, new SetReplyMode($this->scene->customerId, ReplyMode::Silent))->ok())->toBeTrue();

    [, $room] = ($this->ask)($id);
    // Zpráva s vystavenou fakturou (u známé první v místnosti) nese částku sama; z tahu nesmí odejít nic s částkou.
    $replies = array_slice(($this->bodies)($room), $sent ? 1 : 0);

    // Tah v režimu „mluvím jen já“ jde na kartu sám; brána tvrzení nepovolí ani sama o sobě (mutace AutonomyRules::customer()).
    expect(Turns::steps($this->scene->company))->toContain('gate_decision:propose')->not->toContain('gate_decision:execute_and_notify')
        ->and(implode("\n", $replies))->not->toContain(INVOICE_CLAIM_AMOUNT)
        ->and(app(RiskPolicy::class)->decideFor(Actor::assistant($this->scene->company->id), InvoiceClaim::class, [new Target(Person::ref($this->scene->customerId), Relation::Subject)])->verdict->value)->toBe('propose');
})->with(['faktura bez zprávy' => false, 'známá faktura' => true]);

it('po úhradě nebo dobropisu fráze řekne celou částku a kolik zbývá doplatit, nebo že už nic', function (Closure $settle, string $rest) {
    // Faktura u zakázky: dobropis jde jen k dokladu u téže zakázky nebo téhož člověka.
    $id = ($this->invoice)();
    $settle($id);

    [, $room] = ($this->ask)($id);

    ($this->sentAfterCard)($room, 'Dobrý den. '.INVOICE_CLAIM_SENTENCE.$rest.'.');
})->with([
    'část zaplacená' => [fn (string $id) => invoiceClaimPay($id, 500000), '; zbývá doplatit 10 130 Kč'],
    'část dobropisovaná, bez platby' => [fn (string $id) => invoiceClaimCredit($id, [CreditNotes::quantity(2, '1')], -65000), '; zbývá doplatit 14 480 Kč'],
    'uhrazená' => [fn (string $id) => invoiceClaimPay($id, null), '; doplatit už nic nezbývá'],
    'celá dobropisovaná' => [fn (string $id) => invoiceClaimCredit($id, [CreditNotes::quantity(1, '1'), CreditNotes::quantity(2, '8')], -1513000), '; doplatit už nic nezbývá'],
    'přeplacená (uhrazená a pak dobropisovaná)' => [function (string $id) {
        invoiceClaimPay($id, null);
        invoiceClaimCredit($id, [CreditNotes::quantity(2, '1')], -65000);
    }, '; doplatit už nic nezbývá'],
]);

it('mezi kartou a schválením přišla platba: odpověď neodejde', function () {
    $id = ($this->invoice)(moved: true);
    [, $room] = ($this->ask)($id);
    invoiceClaimPay($id, 500000);

    $card = ($this->approve)();
    $settled = CompanyContext::run($this->scene->company->id, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', 'discarded')->first());

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and($settled?->result['reason'])->toBe(ReplyClaims::CHANGED)
        ->and(($this->bodies)($room))->toHaveCount(1);
});

it('cizí doklad, dobropis, koncept ani vymyšlené id oporu nedají: rada zjistit doklady, o dokladu nic neodejde', function (string $id) {
    [$model, $room] = ($this->ask)($id, '777123456', ReplyTurns::call('Kterou fakturu myslíte?', [], 'call_second'), ReplyTurns::checkPasses());

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceClaim::UNKNOWN)
        ->and(($this->bodies)($room))->toHaveCount(1)
        ->and(($this->bodies)($room)[0])->toEndWith('Kterou fakturu myslíte?');
})->with([
    'faktura jiného zákazníka' => [fn () => ($this->invoice)(DocumentDrafts::job($this->scene->company))],
    'faktura jiné firmy' => [fn () => ($this->invoice)(scene: Appointments::scene(Companies::create('Malíři')))],
    'dobropis zákazníka' => [function () {
        $credit = CreditNotes::issue($this->scene->company, ($this->invoice)(), [CreditNotes::quantity(2, '1')], -65000);
        expect($credit->ok())->toBeTrue((string) $credit->reason);
        BlindFake::knows($credit->data['document_id'], 'dobropis z přípravy testu');

        return $credit->data['document_id'];
    }],
    'koncept faktury zákazníka' => [function () {
        BlindFake::knows($id = DocumentDrafts::create($this->scene->company, job: $this->scene->jobId), 'koncept z přípravy testu');

        return $id;
    }],
    'vymyšlené id' => [function () {
        BlindFake::knows($id = '0193a5f0-0000-7000-8000-000000000000', 'vymyšlené id je záměr testu');

        return $id;
    }],
    'id, které není UUID' => [function () {
        BlindFake::knows($id = 'faktura-2026000001', 'neplatné id je záměr testu');

        return $id;
    }],
]);

it('kontaktní osoba zakázky se ptá na fakturu zakázky: nic, stejná rada, i s výchozími dohodami', function () {
    $id = ($this->invoice)();
    invoiceClaimDefaults($this->scene);
    Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, People::create($this->scene->company, 'Eva Nováková', '777123457')));

    [$model, $room] = ($this->ask)($id, '777123457', ReplyTurns::call('Kterou fakturu myslíte?', [], 'call_second'), ReplyTurns::checkPasses());

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceClaim::UNKNOWN)
        ->and(($this->bodies)($room))->toHaveCount(1)
        ->and(($this->bodies)($room)[0])->toEndWith('Kterou fakturu myslíte?');
});

it('list_documents_without_job vrátí jen doklady zákazníka místnosti bez zakázky, i s obsahem jako get_job_details (#635)', function () {
    $own = ($this->invoice)(moved: true);
    ($this->invoice)();
    $other = $this->scene->otherCustomer();
    ($this->invoice)($other->jobId);
    ($this->invoice)(moved: true, scene: $other);
    $room = (string) Rooms::sms($this->scene->company, '777123456', 'Kolik mám zaplatit za tu fakturu?')->roomId;
    FakeModel::swap([Reply::withToolCall(DocumentsWithoutJobTool::NAME, [], id: 'call_documents'), Reply::withText('Podívám se.'), ReplyTurns::forcedFails()]);

    Turns::run($this->scene->company, $room);
    $outcome = RecordingDecision::output('call_documents');

    expect($outcome->isError)->toBeFalse()
        ->and(json_decode($outcome->text, true, flags: JSON_THROW_ON_ERROR)['body'])->toBe(['documents' => [[
            'id' => $own,
            'doc_type' => 'invoice',
            'number' => '2026000001',
            'state' => 'payable',
            'totals' => ['base' => '15 130 Kč', 'vat' => '0 Kč', 'total' => '15 130 Kč'],
            'payable' => '15 130 Kč',
            'outstanding' => '15 130 Kč',
            'due_date' => '2026-11-19',
            'lines' => [
                ['name' => 'Pokládka podlahy', 'quantity' => '1.000', 'unit' => 'lump_sum', 'unit_price' => '9 930 Kč', 'total' => '9 930 Kč'],
                ['name' => 'Práce', 'quantity' => '8.000', 'unit' => 'hour', 'unit_price' => '650 Kč', 'total' => '5 200 Kč'],
            ],
        ]]])
        ->and($outcome->text)->not->toContain(GoldenDocuments::ACCOUNT['number']);
});

/** Firma scény `$scene` dostane výchozí dohody nové firmy jako při registraci; vrátí ID verze výchozí dohody o faktuře. */
function invoiceClaimDefaults(Appointments $scene): string
{
    $ids = array_map(fn ($agreement) => Rules::id(CompanyActions::run($scene->company, $agreement, actor: $scene->tradesman())), app(DefaultAgreements::class)->forNewCompany());
    Turns::drainEvents();
    $facts = array_values(array_filter($ids, fn (string $id) => Rules::version($scene->company, $id)->canonical_sentence === INVOICE_CLAIM_AGREEMENT));
    expect($facts)->toHaveCount(1);

    return $facts[0];
}

/** Řemeslník ukončí dohodu s verzí `$version`. */
function invoiceClaimEnd(string $version): void
{
    $scene = test()->scene;
    expect(CompanyActions::run($scene->company, new EndRule($version), actor: Rules::tradesman($scene->company))->ok())->toBeTrue();
}

/** Ruční platba řemeslníka k dokladu `$id` (`null` = celý zbytek). */
function invoiceClaimPay(string $id, ?int $amount): void
{
    $scene = test()->scene;
    $paid = CompanyActions::run($scene->company, new RecordManualPayment($id, $amount), actor: $scene->tradesman());
    expect($paid->ok())->toBeTrue((string) $paid->reason);
}

/**
 * Vystavený dobropis k faktuře `$id` s opravami `$corrections` a částkou `$payable`.
 *
 * @param  list<array{line: int, quantity: string|null, amount: int|null}>  $corrections
 */
function invoiceClaimCredit(string $id, array $corrections, int $payable): void
{
    $credit = CreditNotes::issue(test()->scene->company, $id, $corrections, $payable);
    expect($credit->ok())->toBeTrue((string) $credit->reason);
}
