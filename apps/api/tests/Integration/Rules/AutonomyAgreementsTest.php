<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Actions\Targets\Certainty;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Documents\Actions\DeleteDocumentDraft;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\InAppointmentsArea;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\RuleTargets;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Samostatnost jako dohoda (#1446): druh `autonomy` a brána, která povolení čte z dohod. Zakladatel 5. 12. 2026:
 * „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel zakazat“, „vse je dohoda my jen dodame
 * defaulty“.
 *
 * | situace | výsledek |
 * |---|---|
 * | „U Horákové se vždycky zeptej“ (člověk, všechny oblasti), firma má termíny `act` | podržení Horákové čeká s kartou |
 * | žádná dohoda; zákazník vybere volný čas | termín čeká na řemeslníka s kartou |
 * | firma má termíny `act` | termín rovnou domluvený, řemeslník oznámení |
 * | firma má termíny `act`, Horáková `ask` | podržení Horákové čeká s kartou |
 * | firma má termíny `act`, zákazník „mluvím jen já“ | podržení čeká s kartou |
 * | firma má jen peníze `act` | podržení čeká (jiná oblast) |
 * | řemeslník řekne Báře, ať termíny sama nepotvrzuje | karta dohody; po schválení podržení zase čeká |
 * | firma má všechno `act` | změna ceny v ceníku ani smazání konceptu dokladu povolení nedostanou |
 * | firma má peníze `act`, nebo všechno `act` | zápis platby i změna ceny jdou dál na kartu (#1613); vystavení faktury podepsaná dohoda povolí (#1617) |
 * | zákazník, který ve firmě není (cizí nebo neznámé ID) | povolení se nedá |
 * | akce bez zákazníka | platí jen dohoda firmy |
 * | akce s podpisem v povolené oblasti | povolení se nedá, když podpis nahradit nesmí, ani podle podepsané dohody |
 * | přehled pro složku a Šuplík | jako brána: u „mluvím jen já“ nic; oblast bez úkonu nic nepovolí (`allows`) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
});

afterEach(fn () => HoldTurns::repair());

/** Dohoda o samostatnosti s úrovní `$level` (a oblastí `$area`) na rozsahu `$scope`. */
function autonomyAgreed(Appointments $scene, string $level, ?string $area = null, string $scope = 'company', ?string $scopeId = null): string
{
    return Rules::id(Rules::agree($scene->company, AutonomyKind::NAME, $scope, $scopeId, Rules::COMPOSED, ['level' => $level, ...($area === null ? [] : ['area' => $area])]));
}

/** Zákazník scény si vybere středu v devět; stav jeho termínu. Testovací moduly tahu nahradí režim řemeslníka. */
function autonomyHeld(Appointments $scene): AppointmentState
{
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Queue::fake();
    HoldTurns::turn($scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId));

    return HoldTurns::appointments($scene)[0]->state;
}

it('parametry: úroveň a volitelná oblast, uložená jako téma; věta je složená z nich', function (array $params, array $stored, string $sentence) {
    $kind = app(AutonomyKind::class);

    expect($kind->params($params))->toBe($stored)
        ->and($kind->sentence($stored))->toBe($sentence);
})->with([
    'termíny: sama' => [['level' => 'act', 'area' => 'appointments'], ['level' => 'act', 'topic' => 'appointments'], 'Ve věcech o termínech jednej sama.'],
    'uložený tvar' => [['level' => 'ask', 'topic' => 'money'], ['level' => 'ask', 'topic' => 'money'], 'Ve věcech o vystavení faktur, jejich odeslání zákazníkovi, připomínání nabídek a zprávách o penězích vlastními slovy se nejdřív zeptej.'],
    // Povolení zprávy o penězích nepouští, věta je proto neslibuje (#1617).
    'peníze: sama' => [['level' => 'act', 'area' => 'money'], ['level' => 'act', 'topic' => 'money'], 'Ve věcech o vystavení faktur, jejich odeslání zákazníkovi a připomínání nabídek jednej sama.'],
    'připomínání nabídek: zeptej se' => [['level' => 'ask', 'area' => 'quote_follow_ups'], ['level' => 'ask', 'topic' => 'quote_follow_ups'], 'Ve věcech o připomínání odeslaných nabídek zákazníkům se nejdřív zeptej.'],
    'potvrzení přijetí: sama' => [['level' => 'act', 'area' => 'message_receipts'], ['level' => 'act', 'topic' => 'message_receipts'], 'Ve věcech o potvrzení, že jsi zprávu od zákazníka předala, jednej sama.'],
    'potvrzení přijetí: zeptej se' => [['level' => 'ask', 'area' => 'message_receipts'], ['level' => 'ask', 'topic' => 'message_receipts'], 'Ve věcech o potvrzení, že jsi zprávu od zákazníka předala, se nejdřív zeptej.'],
    'zprávy: zeptej se' => [['level' => 'ask', 'area' => 'messages'], ['level' => 'ask', 'topic' => 'messages'], 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv se nejdřív zeptej.'],
    'všechny oblasti sama' => [['level' => 'act'], ['level' => 'act'], 'Ve všem jednej sama.'],
]);

it('parametry, které druh nepřijme, odmítne', function (array $params) {
    expect(fn () => app(AutonomyKind::class)->params($params))->toThrow(Rejection::class);
})->with([
    'bez úrovně' => [['area' => 'appointments']],
    'neznámá úroveň' => [['level' => 'sometimes']],
    'neznámá oblast' => [['level' => 'ask', 'area' => 'warranty']],
    'oblast dvakrát' => [['level' => 'ask', 'area' => 'money', 'topic' => 'money']],
    'cizí parametr' => [['level' => 'ask', 'forbids' => true]],
]);

it('stejná oblast se nahrazuje, dohoda bez oblasti s jinou úrovní odporuje, jiné oblasti platí vedle sebe', function (array $new, array $old, ?AgreementRelation $relation) {
    expect(app(AutonomyKind::class)->relation($new, $old))->toBe($relation);
})->with([
    'stejná oblast' => [['level' => 'ask', 'topic' => 'appointments'], ['level' => 'act', 'topic' => 'appointments'], AgreementRelation::Replaces],
    'jiná oblast' => [['level' => 'ask', 'topic' => 'money'], ['level' => 'act', 'topic' => 'appointments'], null],
    'bez oblasti, jiná úroveň' => [['level' => 'ask'], ['level' => 'act', 'topic' => 'appointments'], AgreementRelation::Contradicts],
    'bez oblasti, stejná úroveň' => [['level' => 'act'], ['level' => 'act', 'topic' => 'appointments'], null],
]);

it('„U Horákové se vždycky zeptej“ (bez oblasti) přebije firemní termíny act: podržení Horákové čeká s kartou', function () {
    autonomyAgreed($this->scene, 'act', 'appointments');
    autonomyAgreed($this->scene, 'ask', scope: 'person', scopeId: $this->scene->customerId);

    expect(autonomyHeld($this->scene))->toBe(AppointmentState::AwaitingTradesman)
        ->and(HoldTurns::questions($this->scene))->toContain('appointment_request');
});

it('podržení podle dohod: rovnou domluvené jen s termíny act pro zákazníka', function (Closure $agree, AppointmentState $state) {
    $agree($this->scene);

    expect(autonomyHeld($this->scene))->toBe($state)
        ->and(in_array('appointment_request', HoldTurns::questions($this->scene), true))->toBe($state === AppointmentState::AwaitingTradesman);
})->with([
    'žádná dohoda' => [fn () => null, AppointmentState::AwaitingTradesman],
    'firma: termíny act' => [fn (Appointments $scene) => autonomyAgreed($scene, 'act', 'appointments'), AppointmentState::Agreed],
    'firma: termíny act, Horáková ask' => [function (Appointments $scene) {
        autonomyAgreed($scene, 'act', 'appointments');
        autonomyAgreed($scene, 'ask', 'appointments', 'person', $scene->customerId);
    }, AppointmentState::AwaitingTradesman],
    'firma: termíny act, zákazník „mluvím jen já“' => [function (Appointments $scene) {
        autonomyAgreed($scene, 'act', 'appointments');
        Appointments::ok(CompanyActions::run($scene->company, new SetReplyMode($scene->customerId, ReplyMode::Silent)));
    }, AppointmentState::AwaitingTradesman],
    'firma: jen peníze act' => [fn (Appointments $scene) => autonomyAgreed($scene, 'act', 'money'), AppointmentState::AwaitingTradesman],
]);

it('řemeslník řekne Báře, ať termíny sama nepotvrzuje: karta dohody, po schválení podržení zase čeká', function () {
    autonomyAgreed($this->scene, 'act', 'appointments');
    $input = ['about_price_or_discount' => false, 'kind' => AutonomyKind::NAME, 'sentence' => 'Termíny sama nepotvrzuj, vždycky se mě zeptej.', 'scope' => 'company', 'params' => ['level' => 'ask', 'area' => 'appointments']];
    TradesmanTurns::ask($this->scene, 'Termíny sama nepotvrzuj, vždycky se mě zeptej.', [
        Reply::withToolCall(ProposeRuleTool::NAME, $input, id: 'call_rule'),
        fn (Prompt $prompt) => Reply::withToolCall(ProposeRuleTool::NAME, [...$input, 'supersedes' => Rules::listed(ReplyTurns::lastResult($prompt))[0]], id: 'call_rule_again'),
        Reply::withText('Potvrď to na kartě.'),
    ]);
    Turns::drainEvents();
    $cards = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])->get());

    expect($cards)->toHaveCount(1)
        ->and(json_decode($cards[0]->payload, true)['text'])->toContain('„Ve věcech o termínech se nejdřív zeptej.“');

    // Nová verze začne později než nahrazovaná.
    $this->travelTo(Appointments::at('2026-11-09 10:05'));
    Proposals::answer($this->scene->company, $this->scene->workerId, $cards[0]->id, ['decision' => 'approve']);
    Turns::drainEvents();

    expect(autonomyHeld($this->scene))->toBe(AppointmentState::AwaitingTradesman);
});

it('ceník, mazání a zákazník mimo firmu povolení nedostanou ani se samostatností ve všem', function (string $type, Closure $person, bool $granted) {
    autonomyAgreed($this->scene, 'act');
    $id = $person($this->scene);

    expect(app(AreaPermissions::class)->granted(Actor::assistant($this->scene->company->id), $type, $id === null ? [] : [new Target(Person::ref($id), Relation::Subject)]))->toBe($granted);
})->with([
    'podržení termínu zákazníka' => [HoldAppointment::class, fn (Appointments $scene) => $scene->customerId, true],
    'podržení bez zákazníka: dohoda firmy' => [HoldAppointment::class, fn () => null, true],
    'změna ceny v ceníku' => [ChangePriceListItemPrice::class, fn (Appointments $scene) => $scene->customerId, false],
    'smazání konceptu dokladu' => [DeleteDocumentDraft::class, fn () => null, false],
    // Zakladatel 8. 12. 2026: ruční platba „Vždy kartou (Doporučeno)“, i po dohodě „ve všem jednej sama“.
    'ruční platba' => [RecordManualPayment::class, fn (Appointments $scene) => $scene->customerId, false],
    // Dohoda „ve všem“ je podepsaná (#1617).
    'vystavení faktury' => [IssueDocument::class, fn (Appointments $scene) => $scene->customerId, true],
    'neznámý zákazník' => [HoldAppointment::class, fn () => (string) Str::uuid7(), false],
    'zákazník jiné firmy' => [HoldAppointment::class, fn () => Appointments::scene()->customerId, false],
]);

it('akce bez zákazníka: dohoda jen pro zákazníka povolení nedá', function () {
    autonomyAgreed($this->scene, 'act', 'appointments', 'person', $this->scene->customerId);

    expect(app(AreaPermissions::class)->granted(Actor::assistant($this->scene->company->id), HoldAppointment::class, []))->toBeFalse()
        ->and(app(AreaPermissions::class)->granted(Actor::assistant($this->scene->company->id), HoldAppointment::class, [new Target(Person::ref($this->scene->customerId), Relation::Subject)]))->toBeTrue();
});

it('akce s podpisem, který povolení nahradit nesmí, povolení nedostane ani z podepsané dohody (review #1804 S2)', function () {
    autonomyAgreed($this->scene, 'act');
    $signed = new class implements InAppointmentsArea, RequiresSignature
    {
        public function handle(ActionContext $context): array
        {
            return [];
        }

        public function signedMessage(Actor $actor): string
        {
            return '';
        }
    };

    expect(app(AreaPermissions::class)->granted(Actor::assistant($this->scene->company->id), $signed::class, [new Target(Person::ref($this->scene->customerId), Relation::Subject)]))->toBeFalse()
        ->and(app(AreaPermissions::class)->granted(Actor::assistant($this->scene->company->id), HoldAppointment::class, [new Target(Person::ref($this->scene->customerId), Relation::Subject)]))->toBeTrue();
});

it('přehled pro Šuplík: povolení, které se kříží se zákazem, dnes nic nepovolí, dokud řemeslník neřekne „Jednej sama“', function (bool $settled) {
    $remind = Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money'], settles: $settled ? [$remind] : []));

    $overview = CompanyContext::run($this->scene->company->id, fn () => app(AutonomyRules::class)->overviewWithVersions(app(RuleTargets::class)->company()));

    expect(array_values(array_filter($overview, fn (array $item): bool => $item['area'] === 'quote_follow_ups')))
        ->toBe([['area' => 'quote_follow_ups', 'level' => 'act', 'allows' => $settled, 'version_id' => $remind]]);
})->with(['střet bez rozhodnutí' => [false], '„Jednej sama“' => [true]]);

it('přehled pro Šuplík: oblast ve střetu se zákazem zpráv povolí, co Bára dělá bez zprávy; oblast jen se zprávami nic', function () {
    foreach (['appointments', 'quote_follow_ups'] as $area) {
        Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => $area]));
    }
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true]));

    $overview = CompanyContext::run($this->scene->company->id, fn () => app(AutonomyRules::class)->overviewWithVersions(app(RuleTargets::class)->company()));

    expect(app(AreaPermissions::class)->granted(Actor::assistant($this->scene->company->id), HoldAppointment::class, [new Target(Person::ref($this->scene->customerId), Relation::Subject)]))->toBeTrue()
        ->and(array_column($overview, 'allows', 'area'))->toMatchArray(['appointments' => true, 'quote_follow_ups' => false]);
});

it('přehled pro Šuplík: všechny oblasti, bez dohody „zeptá se“, úroveň a jestli dnes něco povolí; nejkonkrétnější vyhrává', function () {
    autonomyAgreed($this->scene, 'act', 'appointments');
    autonomyAgreed($this->scene, 'act', 'money');
    autonomyAgreed($this->scene, 'act', 'invoice_facts');
    autonomyAgreed($this->scene, 'ask', scope: 'person', scopeId: $this->scene->customerId);
    $allowed = fn (RuleTarget $target) => CompanyContext::run($this->scene->company->id, fn () => app(AutonomyRules::class)->forModel($target)['autonomy']);

    $withVersions = CompanyContext::run($this->scene->company->id, fn () => app(AutonomyRules::class)->overviewWithVersions(app(RuleTargets::class)->company()));

    // Oblast bez dohody nemá ID verze, ostatní ano.
    expect($withVersions[0]['version_id'])->not->toBeNull()
        ->and($withVersions[1]['version_id'])->not->toBeNull()
        ->and($withVersions[2]['version_id'])->not->toBeNull()
        ->and($withVersions[3]['version_id'])->toBeNull()
        ->and(AutonomyRules::withoutVersions($withVersions))->toBe([
            ['area' => 'appointments', 'level' => 'act', 'allows' => true],
            // Oblast peněz deklaruje vystavení faktury (#1617).
            ['area' => 'money', 'level' => 'act', 'allows' => true],
            // Oblast faktury deklaruje tvrzení o vystavené faktuře (#1930), dohoda ho povolí.
            ['area' => 'invoice_facts', 'level' => 'act', 'allows' => true],
            ['area' => 'messages', 'level' => 'ask', 'allows' => false],
            ['area' => 'message_receipts', 'level' => 'ask', 'allows' => false],
            ['area' => 'accountant_pack', 'level' => 'ask', 'allows' => false],
            // Připomínání nabídek patří do peněz a vlastní dohodu tu nemá (#56).
            ['area' => 'quote_follow_ups', 'level' => 'act', 'allows' => true],
            ['area' => 'papers', 'level' => 'ask', 'allows' => false],
        ])
        // Model dostane jen, co smí sama; „zeptej se“ (ani jen u zákazníka) v tom není (#56).
        ->and($allowed(Rules::target($this->scene->company)))->toBe([
            ['area' => 'appointments', 'level' => 'act'],
            ['area' => 'money', 'level' => 'act'],
            ['area' => 'invoice_facts', 'level' => 'act'],
            ['area' => 'quote_follow_ups', 'level' => 'act'],
        ])
        ->and($allowed(Rules::target($this->scene->company, Rules::customer($this->scene->customerId))))->toBe([]);
});

// #56: připomínání nabídek patří do peněz. Zakladatel 25. 12. 2026: „Ano, platí i pro připomenutí (Doporučeno)“.
// O zprávě vlastními slovy zakladatel 25. 12. 2026: „Platí nejkonkrétnější dohoda“. Dohody o zprávách a o tématu mimo ně
// (termíny, nabídky, peníze) se kříží, konkrétnější z nich není žádná: platí přísnější (orchestrátor 14. 12. 2026).
// Dohoda „ve všem“ se s dohodou o zprávách nekříží, je obecnější (zakladatel 27. 12. 2026 k „ve všem se ptej“ a „zprávy
// piš sama“ u zprávy o penězích: „Zprávy piš sama (Recommended)“).
it('o vlastním textu rozhoduje nejkonkrétnější dohoda, která se tématu týká; z dohod o zprávách a o tématu mimo ně přísnější, „ve všem“ je obecnější', function (array $levels, ?string $expected, string $topic = 'quote_follow_ups') {
    foreach ($levels as $area => $level) {
        $this->travel(1)->minutes();
        autonomyAgreed($this->scene, $level, $area === '' ? null : $area);
    }

    $decision = Rules::decide($this->scene->company, Rules::initiatedMessage('messages', $topic, false, $this->scene->customerId, certainty: Certainty::Within));

    expect($decision->allowed())->toBe($expected === 'act')
        // Samostatnost o informování nemluví (ADR 0051): bez dohody o komunikaci se řemeslník dozví.
        ->and($decision->inform)->toBe(Inform::Alert);
})->with([
    'peníze „zeptej se“' => [['messages' => 'act', 'quote_follow_ups' => 'act', 'money' => 'ask'], 'ask'],
    'peníze „zeptej se“, potom nabídky „sama“' => [['messages' => 'act', 'money' => 'ask', 'quote_follow_ups' => 'act'], 'act'],
    'nabídky „zeptej se“, potom peníze „sama“' => [['messages' => 'act', 'quote_follow_ups' => 'ask', 'money' => 'act'], 'act'],
    'nabídky „zeptej se“' => [['messages' => 'act', 'quote_follow_ups' => 'ask'], 'ask'],
    'nabídky „sama“' => [['messages' => 'act', 'quote_follow_ups' => 'act'], 'act'],
    'jiná oblast „zeptej se“' => [['messages' => 'act', 'quote_follow_ups' => 'act', 'appointments' => 'ask'], 'act'],
    'kříží se: zprávy „zeptej se“, potom nabídky „sama“' => [['messages' => 'ask', 'quote_follow_ups' => 'act'], 'ask'],
    'kříží se: termíny „sama“, potom zprávy „zeptej se“' => [['appointments' => 'act', 'messages' => 'ask'], 'ask', 'appointments'],
    'zprávy „zeptej se“, peníze „sama“, text o nabídce' => [['messages' => 'ask', 'money' => 'act'], 'ask'],
    'jen zprávy' => [['messages' => 'act'], 'act'],
    'text o penězích, peníze „sama“: jejich věta zprávy nejmenuje' => [['messages' => 'ask', 'money' => 'act'], 'ask', 'money'],
    'text o penězích, peníze „zeptej se“' => [['messages' => 'act', 'money' => 'ask'], 'ask', 'money'],
    'potvrzení přijetí, zprávy „zeptej se“' => [['message_receipts' => 'act', 'messages' => 'ask'], 'ask', 'message_receipts'],
    'potvrzení přijetí, zprávy „zeptej se“, potom potvrzení „sama“' => [['messages' => 'ask', 'message_receipts' => 'act'], 'act', 'message_receipts'],
    // „Ve všem“ je obecnější než dohoda o zprávách: rozhodne dohoda o zprávách, ať je text o čemkoli (#2537).
    've všem „zeptej se“, potom zprávy „sama“, text o termínu' => [['' => 'ask', 'messages' => 'act'], 'act', 'appointments'],
    've všem „zeptej se“, potom zprávy „sama“, text o penězích' => [['' => 'ask', 'messages' => 'act'], 'act', 'money'],
    've všem „sama“, potom zprávy „zeptej se“, text o penězích' => [['' => 'act', 'messages' => 'ask'], 'ask', 'money'],
    've všem „zeptej se“, potom zprávy „sama“, text o ostatním' => [['' => 'ask', 'messages' => 'act'], 'act', 'messages'],
    've všem „zeptej se“, potom zprávy „sama“, potvrzení přijetí' => [['' => 'ask', 'messages' => 'act'], 'act', 'message_receipts'],
    've všem „zeptej se“, potom termíny „sama“' => [['' => 'ask', 'appointments' => 'act'], 'ask', 'appointments'],
    've všem „zeptej se“, potom peníze „sama“' => [['' => 'ask', 'money' => 'act'], 'ask', 'money'],
    've všem „sama“, potom peníze „sama“' => [['' => 'act', 'money' => 'act'], 'act', 'money'],
    'o zprávách nic, termíny „sama“' => [['appointments' => 'act'], null, 'appointments'],
    'o zprávách nic, nabídky „sama“' => [['quote_follow_ups' => 'act'], null],
    'o zprávách nic, peníze „sama“, text o nabídce' => [['money' => 'act'], null],
    'o zprávách nic, potvrzení přijetí „sama“' => [['message_receipts' => 'act'], 'act', 'message_receipts'],
    'jen ve všem „zeptej se“' => [['' => 'ask'], 'ask', 'appointments'],
]);

it('„zeptej se“ něco mění, i když Bára jedná sama jen v užší nebo širší oblasti; v cizí ne', function (string $asks, string $alone, bool $changes) {
    $reason = app(AutonomyKind::class)->unchanged(['level' => 'ask', 'topic' => $asks], 30, [['params' => ['level' => 'act', 'topic' => $alone], 'specificity' => 10]]);

    expect($reason === null)->toBe($changes);
})->with([
    'peníze, sama v nabídkách' => ['money', 'quote_follow_ups', true],
    'nabídky, sama v penězích' => ['quote_follow_ups', 'money', true],
    'termíny, sama v nabídkách' => ['appointments', 'quote_follow_ups', false],
]);

// Zakladatel 25. 11. 2026 (#1613): ceník a mazání „Vždy kartou s Face ID“, i po povolení peněz.
// Zakladatel 8. 12. 2026: ruční platba „Vždy kartou (Doporučeno)“, i po dohodě o penězích nebo „ve všem jednej sama“.
it('s dohodou o penězích, o faktuře i „ve všem sama“ jdou zápis platby a změna ceny dál na kartu', function (?string $area, string $type) {
    autonomyAgreed($this->scene, 'act', $area);
    $forUser = Actor::assistantFor($this->scene->company->id, $this->scene->workerId);

    expect(app(RiskPolicy::class)->decideFor($forUser, $type, [new Target(Person::ref($this->scene->customerId), Relation::Subject)])->verdict)->toBe(Verdict::Propose);
})->with([
    'peníze: ruční platba' => ['money', RecordManualPayment::class],
    've všem: ruční platba' => [null, RecordManualPayment::class],
    'peníze: změna ceny v ceníku' => ['money', ChangePriceListItemPrice::class],
    // Úzká oblast faktury (#1930) pustí jen tvrzení o vystavené faktuře, ne akce s penězi.
    'faktura: ruční platba' => ['invoice_facts', RecordManualPayment::class],
    'faktura: vystavení dokladu' => ['invoice_facts', IssueDocument::class],
]);

it('přehled u zákazníka „mluvím jen já“ je prázdný jako brána (review #1804 L3)', function () {
    autonomyAgreed($this->scene, 'act', 'appointments');
    Appointments::ok(CompanyActions::run($this->scene->company, new SetReplyMode($this->scene->customerId, ReplyMode::Silent)));

    expect(CompanyContext::run($this->scene->company->id, fn () => app(AutonomyRules::class)->overviewWithVersions(app(RuleTargets::class)->of(Rules::customer($this->scene->customerId)))))->toBe([]);
});

// Přehled pro model je rozhodnutí o zprávě, ne vlastní čtení dohod: Bára jinak povolení nepoužije, nebo o zákazu neví (#2537).
it('model o Novákovi ví totéž, co mu dovolí brána: přesnější povolení i zákaz platí místo firemního, střet není ani povolení, ani zákaz', function (array $firm, array $novak, array $autonomy, array $banned) {
    $company = $this->scene->company;
    foreach ([['company', $company->id, $firm], ['person', $this->scene->customerId, $novak]] as [$scope, $id, [$kind, $params]]) {
        Rules::written($company, $kind, $scope, $id, $params);
    }

    $told = CompanyContext::run($company->id, fn () => app(AutonomyRules::class)->forModel(app(RuleTargets::class)->of(Person::ref($this->scene->customerId))));

    expect(in_array('messages', array_column($told['autonomy'], 'area'), true))->toBe($autonomy !== [])
        ->and(in_array('messages', $told['never_initiate'] ?? [], true))->toBe($banned !== []);
})->with([
    'firma nikdy nepiš, Novák zprávy piš sama' => [['never_initiate', ['forbids' => true]], ['autonomy', ['level' => 'act', 'topic' => 'messages']], ['messages'], []],
    'firma zprávy piš sama, Novák sama nepiš' => [['autonomy', ['level' => 'act', 'topic' => 'messages']], ['never_initiate', ['forbids' => true]], [], ['messages']],
    'firma o zprávách nepiš, Novák ve všem jednej sama' => [['never_initiate', ['forbids' => true, 'topic' => 'messages']], ['autonomy', ['level' => 'act']], [], []],
]);
