<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\Decisions\ExecuteAndNotify\NoticeAgreement;
use App\Domain\Assistant\Gate\CallTargets;
use App\Domain\Assistant\Tools\CallRiskTypes;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Actions\ChooseAssistantPair;
use App\Domain\Company\Company;
use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Kinds\Notify\NotifyKind;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Domain\Users\Gender\AccountGender;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Dohoda o komunikaci `notify` (ADR 0051, #2537): má Bára o úkonu dát vědět? Druh, jeho věty a co o úkonu říká
 * v rozhodnutí dohod (`Authorization::decide`). Oznámení, která se podle rozhodnutí řídí, drží testy brány, šablony
 * a vlastního textu.
 *
 * | Úkon | Dohody o komunikaci | Informování |
 * |---|---|---|
 * | úkon z brány o termínech | žádná | oznámení |
 * | úkon z brány o termínech | firma: o termínech nedávej vědět / neruš | jen deník / potichu |
 * | úkon z brány o termínech | firma: o penězích nedávej vědět | oznámení (jiná oblast) |
 * | úkon z brány o termínech | firma: o ničem nedávej vědět | jen deník |
 * | úkon z brány o termínech | firma: o zprávách o termínech, které píšeš sama, nedávej vědět | oznámení (zúžená dohoda se úkonu z brány netýká) |
 * | zpráva o termínu, kterou Bára zahájila | tatáž zúžená dohoda | jen deník |
 * | úkon z brány o termínech | firma nedávej vědět, Novák dávej vědět | u Nováka oznámení, u jiného jen deník |
 * | připomenutí nabídky | o penězích nedávej vědět, potom o nabídkách dávej vědět / obráceně | poslední slovo na témž rozsahu |
 * | vlastní text o termínu (oblast zpráv, téma termíny) | zprávy jen deník, termíny dávej vědět | oznámení: kde se kříží, hlasitější |
 * | vlastní text o termínu | zprávy i termíny jen deník | jen deník |
 * | vlastní text o termínu | jen zprávy jen deník | jen deník |
 * | vlastní text o termínu | jen termíny jen deník | oznámení (o zprávách dohoda není) |
 * | odpověď zákazníkovi (bez oblasti) | firma: o ničem nedávej vědět | oznámení: dohoda mluví jen o úkonu s oblastí |
 *
 * Dohoda o komunikaci o provedení nemluví: úkon bez dohody o samostatnosti se zeptá dál a v důvodech je bez provedení.
 */

function notifyDecide(Company $company, Act $act): Decision
{
    return CompanyContext::run($company->id, fn (): Decision => app(Authorization::class)->decide($act));
}

/** @param array<string, mixed> $params */
function notifyAgree(Company $company, array $params, string $scope = 'company', ?string $scopeId = null): string
{
    return Rules::id(Rules::agree($company, 'notify', $scope, $scopeId, Rules::COMPOSED, $params));
}

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420601000001');
});

it('větu dohody skládá kód z parametrů a oblast ukládá jako topic', function (array $params, array $stored, string $sentence) {
    $version = Rules::stored($this->company, notifyAgree($this->company, $params));

    expect(json_decode((string) $version['params'], true))->toEqual($stored)
        ->and($version['canonical_sentence'])->toBe($sentence);
})->with([
    'dávej vědět' => [['mode' => 'alert', 'about' => 'appointments'], ['mode' => 'alert', 'topic' => 'appointments'], 'O termínech mi dávej vědět.'],
    'neruš' => [['mode' => 'quiet', 'about' => 'money'], ['mode' => 'quiet', 'topic' => 'money'], 'O penězích mě neruš, podívám se sám.'],
    'nedávej vědět' => [['mode' => 'log', 'about' => 'appointments'], ['mode' => 'log', 'topic' => 'appointments'], 'O termínech mi nedávej vědět.'],
    'zúžená na zprávy, které Bára zahajuje' => [['mode' => 'log', 'about' => 'appointments', 'initiated_only' => true], ['mode' => 'log', 'topic' => 'appointments', 'initiated_only' => true], 'O zprávách o termínech, které zákazníkům píšeš sama, mi nedávej vědět.'],
    'zúžená, dávej vědět' => [['mode' => 'alert', 'about' => 'money', 'initiated_only' => true], ['mode' => 'alert', 'topic' => 'money', 'initiated_only' => true], 'O zprávách o penězích, které zákazníkům píšeš sama, mi dávej vědět.'],
    'zúžená bez oblasti' => [['mode' => 'log', 'initiated_only' => true], ['mode' => 'log', 'initiated_only' => true], 'O zprávách, které zákazníkům píšeš sama, mi nedávej vědět.'],
    'zúžení false se neukládá' => [['mode' => 'log', 'about' => 'money', 'initiated_only' => false], ['mode' => 'log', 'topic' => 'money'], 'O penězích mi nedávej vědět.'],
    // Tři oblasti říkají vlastní tvar (zakladatel 28. 12. 2026: „Schvaluji (Recommended)“; review #2562 B1).
    'oblast zpráv' => [['mode' => 'log', 'about' => 'messages'], ['mode' => 'log', 'topic' => 'messages'], 'O ostatních zprávách zákazníkům mi nedávej vědět.'],
    'oblast zpráv, zúžená' => [['mode' => 'log', 'about' => 'messages', 'initiated_only' => true], ['mode' => 'log', 'topic' => 'messages', 'initiated_only' => true], 'O ostatních zprávách, které zákazníkům píšeš sama, mi nedávej vědět.'],
    'podklady pro účetní' => [['mode' => 'log', 'about' => 'accountant_pack'], ['mode' => 'log', 'topic' => 'accountant_pack'], 'O podkladech pro účetní mi nedávej vědět.'],
    'podklady pro účetní, zúžená' => [['mode' => 'alert', 'about' => 'accountant_pack', 'initiated_only' => true], ['mode' => 'alert', 'topic' => 'accountant_pack', 'initiated_only' => true], 'O zprávách s podklady, které účetní píšeš sama, mi dávej vědět.'],
    'připomínání nabídek' => [['mode' => 'log', 'about' => 'quote_follow_ups'], ['mode' => 'log', 'topic' => 'quote_follow_ups'], 'O připomínání odeslaných nabídek zákazníkům mi nedávej vědět.'],
    'připomínání nabídek, zúžená' => [['mode' => 'log', 'about' => 'quote_follow_ups', 'initiated_only' => true], ['mode' => 'log', 'topic' => 'quote_follow_ups', 'initiated_only' => true], 'O připomínkách nabídek, které zákazníkům píšeš sama, mi nedávej vědět.'],
    'zúžená, neruš' => [['mode' => 'quiet', 'about' => 'quote_follow_ups', 'initiated_only' => true], ['mode' => 'quiet', 'topic' => 'quote_follow_ups', 'initiated_only' => true], 'O připomínkách nabídek, které zákazníkům píšeš sama, mě neruš, podívám se sám.'],
    'o všem dávej vědět' => [['mode' => 'alert'], ['mode' => 'alert'], 'O všem mi dávej vědět.'],
    'ničím neruš' => [['mode' => 'quiet'], ['mode' => 'quiet'], 'Ničím mě neruš, podívám se sám.'],
    'o ničem nedávej vědět' => [['mode' => 'log'], ['mode' => 'log'], 'O ničem mi nedávej vědět.'],
]);

it('popis druhu pro model jmenuje každou oblast tím, o čem dohoda o komunikaci v ní je', function () {
    expect(app(NotifyKind::class)->guide())->toBe('Jestli máš řemeslníkovi dávat vědět o tom, co jsi udělala sama (mode), v jedné oblasti (about: appointments = o termínech, money = o penězích, invoice_facts = o částce, splatnosti a položkách vystavené faktury, messages = o ostatních zprávách zákazníkům, message_receipts = o potvrzení přijetí, accountant_pack = o podkladech pro účetní, quote_follow_ups = o připomínání odeslaných nabídek zákazníkům, papers = o dokumentech) nebo ve všem. Neříká, co smíš udělat sama: to řídí autonomy.');
});

it('zúžená věta mluví o parťákovi v jeho rodě', function () {
    CompanyActions::run($this->company, new ChooseAssistantPair('tomas'), actor: Rules::tradesman($this->company));

    $version = Rules::stored($this->company, notifyAgree($this->company, ['mode' => 'log', 'about' => 'appointments', 'initiated_only' => true]));

    expect($version['canonical_sentence'])->toBe('O zprávách o termínech, které zákazníkům píšeš sám, mi nedávej vědět.');
});

it('parametry mimo tvar dohody odmítne', function (array $params) {
    expect(fn () => app(NotifyKind::class)->params($params))->toThrow(Rejection::class);
})->with([
    'bez hodnoty' => [['about' => 'appointments']],
    'neznámá hodnota' => [['mode' => 'silent']],
    'neznámá oblast' => [['mode' => 'log', 'about' => 'weather']],
    'oblast dvakrát' => [['mode' => 'log', 'about' => 'money', 'topic' => 'money']],
    'zúžení není ano/ne' => [['mode' => 'log', 'initiated_only' => 'yes']],
    'parametr navíc' => [['mode' => 'log', 'level' => 'act']],
]);

it('je druh vynucený kódem a na rozsahu drží v každé oblasti jednu dohodu', function () {
    $old = notifyAgree($this->company, ['mode' => 'log', 'about' => 'appointments']);
    notifyAgree($this->company, ['mode' => 'quiet', 'about' => 'money']);

    $conflict = Rules::agree($this->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'alert', 'about' => 'appointments']);

    expect(app(NotifyKind::class)->enforced())->toBeTrue()
        ->and($conflict->data)->toMatchArray(['code' => 'rule_conflict', 'conflicting_rule_version_id' => $old]);
});

it('úkon z brány: informování říká dohoda o jeho oblasti nebo o všem, jiná oblast ne', function (array $params, Inform $inform) {
    notifyAgree($this->company, $params);

    expect(notifyDecide($this->company, Rules::ofArea('appointments', $this->novak))->inform)->toBe($inform);
})->with([
    'o termínech nedávej vědět' => [['mode' => 'log', 'about' => 'appointments'], Inform::Log],
    'o termínech neruš' => [['mode' => 'quiet', 'about' => 'appointments'], Inform::Quiet],
    'o termínech dávej vědět' => [['mode' => 'alert', 'about' => 'appointments'], Inform::Alert],
    'o penězích nedávej vědět' => [['mode' => 'log', 'about' => 'money'], Inform::Alert],
    'o ničem nedávej vědět' => [['mode' => 'log'], Inform::Log],
]);

it('bez dohody o komunikaci se řemeslník o úkonu dozví', function () {
    expect(notifyDecide($this->company, Rules::ofArea('appointments', $this->novak))->inform)->toBe(Inform::Alert);
});

it('zúžená dohoda platí jen pro zprávu, kterou Bára zahájila sama; úkonu z brány se netýká', function () {
    notifyAgree($this->company, ['mode' => 'log', 'about' => 'appointments', 'initiated_only' => true]);

    expect(notifyDecide($this->company, Rules::ofArea('appointments', $this->novak))->inform)->toBe(Inform::Alert)
        ->and(notifyDecide($this->company, Rules::initiatedMessage('appointments', null, false, $this->novak))->inform)->toBe(Inform::Log);
});

// Review kolo 1, S1: komunikace platí pro téhož člověka jako samostatnost. U těchhle lidí se Bára ptá
// vždy; kdyby o nich dohoda firmy mluvila, etapa 4 (#2539) by ztišila i kartu.
it('u zákazníka „mluvím jen já“ a u člověka mimo firmu dohoda nemluví: řemeslník se o úkonu dozví', function () {
    notifyAgree($this->company, ['mode' => 'log', 'about' => 'appointments']);
    $silent = People::create($this->company, 'Petr Dvořák', '+420601000002');
    CompanyActions::run($this->company, new SetReplyMode($silent, ReplyMode::Silent));
    $outside = People::create(Companies::create('Svoboda stavby'), 'Petr Svoboda', '+420602111222');

    expect(notifyDecide($this->company, Rules::ofArea('appointments', $silent))->inform)->toBe(Inform::Alert)
        ->and(notifyDecide($this->company, Rules::ofArea('appointments', $outside))->inform)->toBe(Inform::Alert)
        ->and(notifyDecide($this->company, Rules::ofArea('appointments', $this->novak))->inform)->toBe(Inform::Log);
});

it('nepodepsaná zúžená dohoda o úkonu s podpisem neříká nic; nezúžená platí', function () {
    notifyAgree($this->company, ['mode' => 'log', 'about' => 'appointments', 'initiated_only' => true]);
    notifyAgree($this->company, ['mode' => 'log', 'about' => 'money']);
    $message = fn (string $area, bool $signature): Decision => notifyDecide($this->company, Rules::initiatedMessage($area, null, false, $this->novak, needsSignedAgreement: $signature));

    expect($message('appointments', true)->inform)->toBe(Inform::Alert)
        ->and($message('appointments', true)->reasons)->toBe([])
        ->and($message('appointments', false)->inform)->toBe(Inform::Log)
        ->and($message('money', true)->inform)->toBe(Inform::Log);
});

it('konkrétnější dohoda u člověka přebije dohodu firmy', function () {
    notifyAgree($this->company, ['mode' => 'log', 'about' => 'appointments']);
    notifyAgree($this->company, ['mode' => 'alert', 'about' => 'appointments'], 'person', $this->novak);
    $other = People::create($this->company, 'Petr Dvořák', '+420601000002');

    expect(notifyDecide($this->company, Rules::ofArea('appointments', $this->novak))->inform)->toBe(Inform::Alert)
        ->and(notifyDecide($this->company, Rules::ofArea('appointments', $other))->inform)->toBe(Inform::Log)
        ->and(notifyDecide($this->company, Rules::ofArea('appointments', null))->inform)->toBe(Inform::Log);
});

it('užší a širší oblast na témž rozsahu: platí poslední slovo', function (array $first, array $second, Inform $inform) {
    notifyAgree($this->company, $first);
    notifyAgree($this->company, $second);

    expect(notifyDecide($this->company, Rules::initiatedMessage('quote_follow_ups', null, false, $this->novak))->inform)->toBe($inform);
})->with([
    'o penězích nedávej vědět, potom o nabídkách dávej' => [['mode' => 'log', 'about' => 'money'], ['mode' => 'alert', 'about' => 'quote_follow_ups'], Inform::Alert],
    'o nabídkách dávej, potom o penězích nedávej vědět' => [['mode' => 'alert', 'about' => 'quote_follow_ups'], ['mode' => 'log', 'about' => 'money'], Inform::Log],
]);

it('vlastní text s tématem jiné oblasti: kde se dohody kříží, platí hlasitější', function (array $agreements, Inform $inform) {
    foreach ($agreements as $params) {
        notifyAgree($this->company, $params);
    }

    expect(notifyDecide($this->company, Rules::initiatedMessage('messages', 'appointments', false, $this->novak))->inform)->toBe($inform);
})->with([
    'zprávy jen deník, termíny dávej vědět' => [[['mode' => 'log', 'about' => 'messages'], ['mode' => 'alert', 'about' => 'appointments']], Inform::Alert],
    'zprávy dávej vědět, termíny jen deník' => [[['mode' => 'alert', 'about' => 'messages'], ['mode' => 'log', 'about' => 'appointments']], Inform::Alert],
    'zprávy jen deník, termíny neruš' => [[['mode' => 'log', 'about' => 'messages'], ['mode' => 'quiet', 'about' => 'appointments']], Inform::Quiet],
    'zprávy i termíny jen deník' => [[['mode' => 'log', 'about' => 'messages'], ['mode' => 'log', 'about' => 'appointments']], Inform::Log],
    'jen zprávy jen deník' => [[['mode' => 'log', 'about' => 'messages']], Inform::Log],
    'jen termíny jen deník' => [[['mode' => 'log', 'about' => 'appointments']], Inform::Alert],
]);

it('o úkonu bez oblasti dohoda o komunikaci nemluví', function () {
    notifyAgree($this->company, ['mode' => 'log']);

    $decision = notifyDecide($this->company, Rules::reply($this->novak));

    expect([$decision->inform, $decision->reasons])->toBe([Inform::Alert, []]);
});

it('o provedení nemluví: bez dohody o samostatnosti se Bára zeptá dál a dohoda je v důvodech bez provedení', function () {
    notifyAgree($this->company, ['mode' => 'log', 'about' => 'money']);

    $decision = notifyDecide($this->company, Rules::ofArea('money', $this->novak));

    expect([$decision->execution, $decision->inform])->toBe([Execution::RequireApproval, Inform::Log])
        ->and($decision->reasons)->toHaveCount(1)
        ->and([$decision->reasons[0]->says, $decision->reasons[0]->rule->sentence, Rules::person($decision->reasons[0])])->toBe([null, 'O penězích mi nedávej vědět.', $this->novak])
        ->and($decision->reason(Execution::Allow))->toBeNull();
});

it('„dávej vědět“ nic nezmění, dokud nic neztišuje; s tišší dohodou ano', function () {
    $kind = app(NotifyKind::class);
    $quiet = [['params' => ['mode' => 'log', 'topic' => 'money'], 'specificity' => 0]];

    expect($kind->unchanged(['mode' => 'alert', 'topic' => 'appointments'], 0, []))->toBe('vědět o tom dáváš už teď')
        ->and($kind->unchanged(['mode' => 'alert', 'topic' => 'appointments'], 0, $quiet))->toBe('vědět o tom dáváš už teď')
        ->and($kind->unchanged(['mode' => 'alert', 'topic' => 'quote_follow_ups'], 0, $quiet))->toBeNull()
        ->and($kind->unchanged(['mode' => 'alert'], 0, $quiet))->toBeNull()
        // „Neruš“ (z doby před etapou 4 nebo zapsané mimo návrh Báry) taky ztišuje: „dávej vědět“ ji změní.
        ->and($kind->unchanged(['mode' => 'alert', 'topic' => 'money'], 0, [['params' => ['mode' => 'quiet', 'topic' => 'money'], 'specificity' => 0]]))->toBeNull()
        ->and($kind->unchanged(['mode' => 'alert', 'topic' => 'money'], 0, [['params' => ['mode' => 'alert', 'topic' => 'money'], 'specificity' => 0]]))->toBe('vědět o tom dáváš už teď')
        ->and($kind->unchanged(['mode' => 'log', 'topic' => 'appointments'], 0, []))->toBeNull();
});

it('hodnota, kterou kód nezná, je „dávej vědět“: ticho nevznikne omylem', function (array $params) {
    expect(NotifyKind::modeOf($params))->toBe(Inform::Alert);
})->with(['neznámá' => [['mode' => 'silent']], 'chybí' => [[]], 'není text' => [['mode' => 1]]]);

it('oznámení po úkonu z brány: mluví jen typ, který dohoda povolila; bez takového oznámení vznikne', function (bool $acts, string $mode, bool $alerts) {
    if ($acts) {
        Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    }
    notifyAgree($this->company, ['mode' => $mode, 'about' => 'appointments']);
    $tool = app(TurnTools::class)->get(CreateAppointmentTool::NAME);

    expect(app(NoticeAgreement::class)->alerts(Actor::assistant($this->company->id), $tool, new ToolCall('call_hold', CreateAppointmentTool::NAME, '{}'), CallTargets::concerning($this->novak)))->toBe($alerts);
})->with([
    'termíny „sama“, o termínech „nedávej vědět“' => [true, 'log', false],
    'termíny „sama“, o termínech „dávej vědět“' => [true, 'alert', true],
    'termíny bez dohody o samostatnosti, o termínech „nedávej vědět“' => [false, 'log', true],
]);

// Volání, které brána rozhoduje za víc typů (šablona, místo zakázky): oznámení stačí chtít dohodě jednoho z povolených.
it('oznámení po úkonu z brány s více typy: platí hlasitější z dohod, které typy povolily', function (string $appointments, string $papers, bool $alerts) {
    foreach (['appointments' => $appointments, 'papers' => $papers] as $area => $mode) {
        Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => $area]));
        notifyAgree($this->company, ['mode' => $mode, 'about' => $area]);
    }
    $tool = Mockery::mock(CallRiskTypes::class);
    $tool->shouldReceive('riskType')->andReturn(HoldAppointment::class);
    $tool->shouldReceive('callRiskTypes')->andReturn([ReleasePaper::class]);

    expect(app(NoticeAgreement::class)->alerts(Actor::assistant($this->company->id), $tool, new ToolCall('call_two', 'two_types', '{}'), CallTargets::concerning($this->novak)))->toBe($alerts);
})->with([
    'termíny „nedávej vědět“, dokumenty „dávej vědět“' => ['log', 'alert', true],
    'termíny „dávej vědět“, dokumenty „nedávej vědět“' => ['alert', 'log', true],
    'obojí „nedávej vědět“' => ['log', 'log', false],
]);

// Zakladatel 27. 12. 2026: „Mame gender u accountu“. Věta je řemeslníkova, rod je rod účtů firmy.
it('„podívám se sám“ mluví v rodě účtů firmy: „sama“, jen když jsou všechny účty ženy', function (array $genders, string $sentence) {
    foreach ($genders as $gender) {
        Companies::addMember($this->company, Companies::user(['gender' => $gender]));
    }

    expect(Rules::stored($this->company, notifyAgree($this->company, ['mode' => 'quiet', 'about' => 'appointments']))['canonical_sentence'])->toBe($sentence);
})->with([
    'firma bez účtu' => [[], 'O termínech mě neruš, podívám se sám.'],
    'řemeslnice' => [[AccountGender::Female], 'O termínech mě neruš, podívám se sama.'],
    'řemeslník' => [[AccountGender::Male], 'O termínech mě neruš, podívám se sám.'],
    'účet bez rodu' => [[null], 'O termínech mě neruš, podívám se sám.'],
    'dvě řemeslnice' => [[AccountGender::Female, AccountGender::Female], 'O termínech mě neruš, podívám se sama.'],
    'řemeslnice a řemeslník' => [[AccountGender::Female, AccountGender::Male], 'O termínech mě neruš, podívám se sám.'],
    'řemeslnice a účet bez rodu' => [[AccountGender::Female, null], 'O termínech mě neruš, podívám se sám.'],
]);

// Zakladatel 27. 12. 2026: „Nenabízet do etapy 4 (Recommended)“.
it('„neruš mě“ Bára do etapy 4 nenavrhne: hodnota není v nabídce a návrh s ní dostane důvod; druh ji zná dál', function () {
    $kind = app(NotifyKind::class);
    $scope = app(ScopeTypes::class)->get('company');

    expect($kind->paramsSchema()['mode']['enum'])->toBe(['alert', 'log'])
        ->and($kind->paramsSchema()['mode']['description'])->not->toContain('quiet')
        ->and($kind->unproposable(['mode' => 'quiet', 'about' => 'appointments'], $scope))->toBe('ztišit oznámení a nechat si je v aplikaci zatím neumíš. Řekni řemeslníkovi, že o tom buď dáváš vědět, nebo nedáváš vědět, a zeptej se, co z toho chce.')
        ->and($kind->unproposable(['mode' => 'log', 'about' => 'appointments'], $scope))->toBeNull()
        ->and($kind->unproposable(['mode' => 'alert'], $scope))->toBeNull()
        ->and($kind->params(['mode' => 'quiet']))->toBe(['mode' => 'quiet']);
});
