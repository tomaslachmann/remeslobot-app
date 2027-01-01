<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Company\BankAccounts\AccountNumberMentions;
use App\Domain\Exports\MonthlyPack\MonthlyPackActivity;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\AgreeRules\AgreeRulesCommand;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Preview\CrossingDecision;
use App\Domain\Steps\Steps;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Rules;
use Tests\Support\Rules\AgreementCards;

/*
 * Víc dohod z jedné věty na jedné kartě (#2538, ADR 0051; zakladatel 31. 12. 2026: „jedna věta → jedna srozumitelná
 * karta → jedno potvrzení“). Větu na dohody dělí model (tady falešný), kód ověří každou zvlášť, řekne, co nahradí, co už
 * platí a na co je potřeba upozornit, a zapíše všechny vybrané, nebo žádnou.
 */

uses(CleanDatabase::class);

const COMBINED_PREPARE = 'Každý měsíc připravím podklady pro účetní.';
const COMBINED_SEND = 'Balík jí pošlu bez tvého potvrzení.';
const COMBINED_SILENT = 'Ozvu se ti jen tehdy, když balík nepůjde připravit nebo odeslat, nedorazí nebo v něm bude něco chybět.';
const COMBINED_STAYS_OFF = 'Podklady pro účetní ale dál chystat nebudu. Máme domluveno, že je nepřipravuju.';
const COMBINED_CHANGED = 'Naše dohody se mezitím změnily, tak jsem tuhle neuložila. Podívej se na ni prosím znovu.';

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Jedna část věty tak, jak ji model pošle. */
function combinedPart(string $kind, array $params, string $scope = 'company', ?string $id = null, string $sentence = 'Věta dohody.'): array
{
    return ['kind' => $kind, 'sentence' => $sentence, 'scope' => $scope, ...($id === null ? [] : ['scope_id' => $id]), ...($params === [] ? [] : ['params' => $params])];
}

/** „Odteď to účetní posílej sama a vůbec mě s tím neotravuj.“ */
function combinedPack(): array
{
    return [combinedPart('activity', ['activity' => 'accountant_pack', 'enabled' => true]), combinedPart('autonomy', ['level' => 'act', 'area' => 'accountant_pack']), combinedPart('notify', ['mode' => 'log', 'about' => 'accountant_pack'])];
}

/** Bára po větě řemeslníka zavolá `propose_rule` s dohodami `$parts`; vrátí výsledek pro ni. */
function combinedCall(mixed $test, array $parts, array $more = []): string
{
    $first = array_shift($parts);
    $input = ['about_price_or_discount' => false, ...$first, ...($parts === [] ? [] : ['also' => $parts]), ...$more];
    $model = TradesmanTurns::ask($test->scene, 'Moje věta.', [Reply::withToolCall(ProposeRuleTool::NAME, $input, id: 'call_rule'), Reply::withText('Potvrď to na kartě.')]);
    Turns::drainEvents();

    return explode("\n\nV tomto tahu", ReplyTurns::results($model)[0][0])[0];
}

/** @return list<array{id: string, status: string, text: string, input: array<string, mixed>, signed: bool}> karty dohod od nejstarší */
function combinedCards(mixed $test, string $command = AgreeRulesCommand::NAME): array
{
    return CompanyContext::run($test->company->id, fn (): array => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [$command])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card): array => ['id' => $card->id, 'status' => $card->status, 'text' => json_decode($card->payload, true)['text'], 'input' => json_decode($card->payload, true)['command']['input'], 'signed' => $card->requires_signature])->all());
}

/** Řemeslník kartu potvrdí a u střetů s `$with` řekne `$choice`. @param  list<int>|null  $chosen */
function combinedApprove(mixed $test, string $card, ?array $chosen = null, ?string $with = null, string $choice = 'act'): ?string
{
    return combinedAnswer($test, $card, AgreementCards::approval($test->company, $card, $with, $choice, $chosen));
}

/** Odpověď telefonu, podepsaná, když to karta chce. @param  array<string, mixed>  $answer */
function combinedAnswer(mixed $test, string $card, array $answer): ?string
{
    $result = Proposals::load($test->company, $card)->requires_signature
        ? Proposals::approveSigned($test->company, $test->scene->workerId, $card, $answer)
        : Proposals::answer($test->company, $test->scene->workerId, $card, $answer);
    Turns::drainEvents();

    return $result->ok() ? null : $result->rejectionCode('');
}

/** Proč se schválená karta neprovedla. */
function combinedFailure(mixed $test, string $card): ?string
{
    return CompanyContext::run($test->company->id, fn (): ?string => FailedSteps::reason(app(Steps::class)->discardedResult($card)));
}

/** @return list<string> platné dohody řemeslníka jako „druh: věta“ */
function combinedInForce(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn (): array => DB::table('rule_versions')->whereRaw('upper_inf(valid_during)')->orderBy('kind')->orderBy('canonical_sentence')->get()
        ->map(fn (object $rule): string => "{$rule->kind}: {$rule->canonical_sentence}")->all());
}

function combinedAgree(mixed $test, string $kind, array $params, string $scope = 'company', ?string $id = null): string
{
    return Rules::id(Rules::agree($test->company, $kind, $scope, $id, Rules::COMPOSED, $params));
}

function combinedEnd(mixed $test, string $version): void
{
    expect(CompanyActions::run($test->company, new EndRule($version), actor: Rules::tradesman($test->company))->ok())->toBeTrue();
}

it('scénář 11: jedna věta, jedna karta s chováním, jedno „ano“ a tři dohody s kartou jako původem', function () {
    $result = combinedCall($this, combinedPack());
    [$card] = combinedCards($this);

    expect($card['text'])->toBe("Mám se tím řídit?\n• ".COMBINED_PREPARE."\n• ".COMBINED_SEND."\n• ".COMBINED_SILENT)
        ->and($result)->toBe(CardInResults::said($card['text']))
        ->and($card['signed'])->toBeFalse()
        ->and(combinedInForce($this))->toBe([]);

    combinedApprove($this, $card['id']);

    expect(combinedInForce($this))->toBe([
        'activity: Podklady pro účetní chystej každý měsíc.',
        'autonomy: Ve věcech o podkladech pro účetní jednej sama.',
        'notify: O podkladech pro účetní mi nedávej vědět.',
    ])->and(CompanyContext::run($this->company->id, fn () => DB::table('rule_versions')->distinct()->pluck('origin_ref')->all()))->toBe([$card['id']]);
});

it('střet na téže úrovni je nahrazení na téže kartě a server ho pozná sám', function () {
    combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => false]);
    combinedCall($this, combinedPack());
    [$card] = combinedCards($this);

    expect(AgreementCards::view($this->company, $card['id'])['parts'][0])->toBe(['says' => COMBINED_PREPARE, 'details' => ['Nahradí dosavadní dohodu „Podklady pro účetní nechystej.“'], 'holds' => false])
        ->and($card['text'])->not->toContain(COMBINED_STAYS_OFF);
    combinedApprove($this, $card['id']);

    expect(combinedInForce($this))->toHaveCount(3)->not->toContain('activity: Podklady pro účetní nechystej.');
});

it('závislost: upozornění, že se nic chystat nebude, se řídí tím, co je vybrané', function () {
    combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => false]);
    combinedCall($this, combinedPack());
    [$card] = combinedCards($this);
    $notes = fn (?array $chosen): array => AgreementCards::view($this->company, $card['id'], $chosen)['notes'];

    expect([$notes(null), $notes([0, 1]), $notes([1, 2]), $notes([2]), $notes([])])->toBe([[], [], [COMBINED_STAYS_OFF], [], []]);
    combinedApprove($this, $card['id'], [1, 2]);
    expect(combinedInForce($this))->toContain('activity: Podklady pro účetní nechystej.')->toHaveCount(3);
});

it('závislost obráceně: vypnutí činnosti vedle posílání, které už platí, na to upozorní', function () {
    combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => true]);
    combinedAgree($this, 'autonomy', ['level' => 'act', 'area' => 'accountant_pack']);
    combinedCall($this, [combinedPart('activity', ['activity' => 'accountant_pack', 'enabled' => false]), combinedPart('autonomy', ['level' => 'act', 'area' => 'accountant_pack'])]);

    expect(combinedCards($this)[0]['text'])->toEndWith("(už platí)\n".COMBINED_STAYS_OFF);
});

it('co karta slíbí o balíku, Bára po zápisu udělá, a co neslíbí, neudělá', function (?string $level, ?string $mode, ?array $earlier) {
    if ($earlier !== null) {
        combinedAgree($this, ...$earlier);
        $this->travel(1)->minutes();
    }
    combinedCall($this, array_values(array_filter([
        combinedPack()[0],
        $level === null ? null : combinedPart('autonomy', ['level' => $level, 'area' => 'accountant_pack']),
        $mode === null ? null : combinedPart('notify', ['mode' => $mode, 'about' => 'accountant_pack']),
    ])));
    [$card] = combinedCards($this);
    combinedApprove($this, $card['id'], null, null, 'ask');
    [$alone, $silent] = CompanyContext::run($this->company->id, function (): array {
        $decisions = array_map(fn (Act $act): Decision => app(Authorization::class)->decide($act), app(MonthlyPackActivity::class)->acts());

        return [array_all($decisions, fn (Decision $decision): bool => $decision->allowed()), array_all($decisions, fn (Decision $decision): bool => $decision->inform === Inform::Log)];
    });

    expect(str_contains($card['text'], COMBINED_SEND))->toBe($level === 'act' && $alone)
        ->and(str_contains($card['text'], COMBINED_SILENT))->toBe($mode === 'log' && $alone && $silent);
})->with([
    'sama, bez hlášení' => ['act', 'log'], 'sama a hlásit' => ['act', 'alert'], 'ptát se, bez hlášení' => ['ask', 'log'],
    'ptát se a hlásit' => ['ask', 'alert'], 'jen sama' => ['act', null], 'jen bez hlášení' => [null, 'log'],
])->with([
    'nic neplatí' => null,
    'sama už platí' => [['autonomy', ['level' => 'act', 'area' => 'accountant_pack']]],
    'ptát se už platí' => [['autonomy', ['level' => 'ask', 'area' => 'accountant_pack']]],
    'zákaz papírů' => [['never_initiate', ['forbids' => true, 'topic' => 'papers']]],
    'hlásit všechno' => [['notify', ['mode' => 'alert']]],
]);

it('výjimka pro jednoho člověka neslíbí totéž co dohoda pro celou firmu', function (array $exception, string $promise) {
    combinedCall($this, [...combinedPack(), combinedPart(...$exception, scope: 'person', id: Rules::knownPerson($this->scene->customerId))]);
    [$card] = combinedCards($this);
    $says = array_column(AgreementCards::view($this->company, $card['id'])['parts'], 'says');

    expect($says)->toHaveCount(4)
        ->and(array_keys($says, $promise, true))->toBe([$promise === COMBINED_SEND ? 1 : 2]);
})->with([
    'u něj se ptej' => [['autonomy', ['level' => 'ask', 'area' => 'accountant_pack']], COMBINED_SEND],
    'u něj dávej vědět' => [['notify', ['mode' => 'alert', 'about' => 'accountant_pack']], COMBINED_SILENT],
    'u něj nedávej vědět jen o tom, co zahájíš sama' => [['notify', ['mode' => 'log', 'about' => 'accountant_pack', 'initiated_only' => true]], COMBINED_SILENT],
]);

it('odpověď na střet, která nesedí k tomu, co karta po ní ukázala, se odmítne', function () {
    $ban = combinedAgree($this, 'never_initiate', ['forbids' => true, 'topic' => 'messages']);
    combinedCall($this, [combinedPart('autonomy', ['level' => 'act'], 'person', Rules::knownPerson($this->scene->customerId)), combinedPart('free', [], sentence: 'Piš stručně.')]);
    [$card] = combinedCards($this);
    $answer = AgreementCards::approval($this->company, $card['id'], $ban, 'act');
    $answer['crossings'][0]['decision'] = 'ask';

    expect(combinedAnswer($this, $card['id'], $answer))->toBe('rule_crossing_changed');
});

it('zopakované dohody, které zápis píše znovu, nesou i to, jak řemeslník rozhodl jejich dřívější střet', function () {
    $ban = combinedAgree($this, 'never_initiate', ['forbids' => true, 'topic' => 'messages']);
    $this->travel(1)->minutes();
    expect(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'messages'], settles: [$ban])->ok())->toBeTrue();
    $this->travel(1)->minutes();
    // „Ve všem se ptej“ a „zákazníkům psát můžeš“ obě dřívější dohody ukončí, proto se zapíšou znovu.
    combinedCall($this, [
        combinedPart('autonomy', ['level' => 'ask']), combinedPart('autonomy', ['level' => 'act', 'area' => 'messages']),
        combinedPart('never_initiate', ['forbids' => false]), combinedPart('never_initiate', ['forbids' => true, 'topic' => 'messages']),
    ]);
    [$card] = combinedCards($this);
    $view = AgreementCards::view($this->company, $card['id']);

    expect(array_column($view['parts'], 'holds'))->toBe([false, false, false, false])
        ->and(array_column($view['crossings'], 'between'))->not->toContain(['1', '3']);
});

it('část, která už platí, karta ukáže a znovu nezapíše', function () {
    $on = combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => true]);
    combinedCall($this, combinedPack());
    [$card] = combinedCards($this);

    expect(array_column(AgreementCards::view($this->company, $card['id'])['parts'], 'holds'))->toBe([true, false, false])
        ->and($card['text'])->toContain('• '.COMBINED_PREPARE.' (už platí)')
        ->and(combinedApprove($this, $card['id']))->toBeNull()
        ->and(combinedInForce($this))->toHaveCount(3)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('rule_versions')->where('kind', 'activity')->pluck('id')->all()))->toBe([$on]);
});

it('když už platí všechno, karta nevznikne', function () {
    foreach (combinedPack() as $part) {
        combinedAgree($this, $part['kind'], $part['params']);
    }

    expect(combinedCall($this, combinedPack()))->toStartWith('Nic se nenavrhlo, protože by se nic nezměnilo: všechno z toho už platí')->and(combinedCards($this))->toBe([]);
});

it('změna dotčené dohody po zobrazení karty: souhlas se odmítne a nezapíše se nic; po souhlasu ji pozná zápis pod zámkem', function (Closure $given, Closure $meanwhile, bool $afterAnswer) {
    $id = $given($this);
    combinedCall($this, combinedPack());
    [$card] = combinedCards($this);
    $answer = AgreementCards::approval($this->company, $card['id']);
    if ($afterAnswer) {
        // Souhlas prošel, ale úkon karty se ještě neprovedl: řemeslník mezitím změnil dohodu v Šuplíku.
        expect(Proposals::answer($this->company, $this->scene->workerId, $card['id'], $answer)->ok())->toBeTrue();
    }
    $meanwhile($this, $id);
    $before = combinedInForce($this);

    if ($afterAnswer) {
        Turns::drainEvents();
        expect(combinedFailure($this, $card['id']))->toBe(COMBINED_CHANGED);
    } else {
        expect(combinedAnswer($this, $card['id'], $answer))->toBe('rule_crossing_changed')->and(combinedCards($this)[0]['status'])->toBe('pending');
    }
    expect(combinedInForce($this))->toBe($before);
})->with([
    'nahrazovaná skončila' => [fn ($test) => combinedAgree($test, 'notify', ['mode' => 'alert', 'about' => 'accountant_pack']), fn ($test, $id) => combinedEnd($test, $id)],
    'co už platí, skončilo' => [fn ($test) => combinedAgree($test, 'activity', ['activity' => 'accountant_pack', 'enabled' => true]), fn ($test, $id) => combinedEnd($test, $id)],
    'nová dohoda téhož druhu a tématu' => [fn () => '', fn ($test) => combinedAgree($test, 'autonomy', ['level' => 'ask', 'area' => 'accountant_pack'])],
])->with(['před souhlasem' => false, 'po souhlasu' => true]);

it('potvrzení pozná i změnu dohody, na které stojí jen upozornění', function () {
    $on = combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => true]);
    combinedCall($this, array_slice(combinedPack(), 1));
    [$card] = combinedCards($this);
    $answer = AgreementCards::approval($this->company, $card['id']);
    combinedEnd($this, $on);

    expect(combinedAnswer($this, $card['id'], $answer))->toBe('rule_crossing_changed')->and(combinedInForce($this))->toBe([]);
});

it('bez části o chystání mluví karta kanonickými větami: „jí“ by nemělo na co odkázat', function () {
    combinedCall($this, array_slice(combinedPack(), 1));

    expect(array_column(AgreementCards::view($this->company, combinedCards($this)[0]['id'])['parts'], 'says'))->toBe(['Ve věcech o podkladech pro účetní jednej sama.', 'O podkladech pro účetní mi nedávej vědět.']);
});

it('souhlas jmenuje aspoň jednu dohodu z karty a každou jednou', function (array $answer) {
    combinedCall($this, combinedPack());

    expect(Proposals::answer($this->company, $this->scene->workerId, combinedCards($this)[0]['id'], $answer)->rejectionCode(''))->toBe('invalid_answer')
        ->and(combinedCards($this)[0]['status'])->toBe('pending');
})->with([
    'žádná' => [['decision' => 'approve', 'parts' => []]],
    'dvakrát' => [['decision' => 'approve', 'parts' => [1, 1]]],
    'text' => [['decision' => 'approve', 'parts' => ['1']]],
    'odmítnutí s částmi' => [['decision' => 'decline', 'parts' => [1]]],
]);

it('„Termíny si domlouvej sama a večer mi je shrň.“: co druh nemá, je volná dohoda', function () {
    combinedCall($this, [combinedPart('autonomy', ['level' => 'act', 'area' => 'appointments']), combinedPart('free', [], sentence: 'Večer mi shrň domluvené termíny.')]);
    [$card] = combinedCards($this);
    combinedApprove($this, $card['id']);

    expect($card['text'])->toBe("Mám se tím řídit?\n• Ve věcech o termínech jednej sama.\n• Večer mi shrň domluvené termíny. Budu se tím řídit, ale zatím to nedokážu zaručit.")
        ->and(combinedInForce($this))->toBe(['autonomy: Ve věcech o termínech jednej sama.', 'free: Večer mi shrň domluvené termíny.']);
});

it('„Upomínky neposílej a vždycky se mě nejdřív zeptej.“: zákaz a „zeptej se“ na jedné kartě', function () {
    combinedAgree($this, 'autonomy', ['level' => 'act', 'area' => 'money']);
    combinedCall($this, [combinedPart('never_initiate', ['topic' => 'money', 'forbids' => true]), combinedPart('autonomy', ['level' => 'ask', 'area' => 'money'])]);
    [$card] = combinedCards($this);
    $details = AgreementCards::view($this->company, $card['id'])['parts'][1]['details'];
    combinedApprove($this, $card['id']);

    expect($details)->toHaveCount(1)
        ->and(array_map(fn (string $rule): string => explode(':', $rule)[0], combinedInForce($this)))->toBe(['autonomy', 'never_initiate']);
});

it('„Novákovi můžeš psát sama, ale ceny se mnou vždycky prober.“: každá část má svůj rozsah', function () {
    $novak = Rules::knownPerson($this->scene->customerId);
    combinedAgree($this, 'autonomy', ['level' => 'act', 'area' => 'money']);
    combinedCall($this, [combinedPart('autonomy', ['level' => 'act', 'area' => 'messages'], 'person', $novak), combinedPart('autonomy', ['level' => 'ask', 'area' => 'money'])]);
    [$card] = combinedCards($this);
    $details = array_column(AgreementCards::view($this->company, $card['id'])['parts'], 'details');
    combinedApprove($this, $card['id']);
    $scopes = CompanyContext::run($this->company->id, fn () => DB::table('rule_versions')->whereRaw('upper_inf(valid_during)')->orderBy('scope_type')->get(['scope_type', 'scope_id'])->map(fn (object $row) => (array) $row)->all());

    expect($details[0][0])->toStartWith('Platí pro: ')
        ->and($details[1])->toHaveCount(1)
        ->and($scopes)->toBe([['scope_type' => 'company', 'scope_id' => $this->company->id], ['scope_type' => 'person', 'scope_id' => $novak]]);
});

it('„Ve všem jednej sama, ale u peněz se ptej.“: širší část užší neukončí, dřívější jinou ano; podpis chce celá karta', function (array $order) {
    combinedAgree($this, 'autonomy', ['level' => 'ask', 'area' => 'papers']);
    $all = combinedPart('autonomy', ['level' => 'act']);
    $money = combinedPart('autonomy', ['level' => 'ask', 'area' => 'money']);
    combinedCall($this, $order === [0, 1] ? [$all, $money] : [$money, $all]);
    [$card] = combinedCards($this);

    expect($card['signed'])->toBeTrue()->and($card['text'])->toContain('Ukončí dohodu „')
        ->and(Proposals::answer($this->company, $this->scene->workerId, $card['id'], AgreementCards::approval($this->company, $card['id']))->rejectionCode(''))->toBe('signature_required');

    expect(combinedApprove($this, $card['id']))->toBeNull()->and(combinedFailure($this, $card['id']))->toBeNull()
        ->and(combinedInForce($this))->toHaveCount(2)->toContain('autonomy: Ve všem jednej sama.');
})->with([[[0, 1]], [[1, 0]]]);

it('přímý rozpor na téže kartě ji nezaloží a Bára se má doptat', function () {
    $result = combinedCall($this, [combinedPart('autonomy', ['level' => 'act', 'area' => 'money']), combinedPart('autonomy', ['level' => 'ask', 'area' => 'money'])]);

    expect($result)->toContain('mluví o tomtéž')->toContain('zeptej se ho')->and(combinedCards($this))->toBe([]);
});

it('část karty se kříží s platnou dohodou: otázka je na téže kartě a odpověď platí', function (string $choice, bool $free) {
    $ban = combinedAgree($this, 'never_initiate', ['forbids' => true, 'topic' => 'messages']);
    combinedCall($this, [combinedPart('notify', ['mode' => 'log', 'about' => 'messages']), combinedPart('autonomy', ['level' => 'act'], 'person', Rules::knownPerson($this->scene->customerId), 'U Nováka jednej ve všem sama.')]);
    [$card] = combinedCards($this);
    [$crossing] = AgreementCards::view($this->company, $card['id'])['crossings'];

    expect($crossing['between'])->toBe(['1', $ban])->and($crossing['question'])->toEndWith('Máme ale domluveno, že běžné zprávy zákazníkům sama nepíšu. Mám u běžných zpráv jednat sama, nebo se ptát dál?')
        ->and(combinedAnswer($this, $card['id'], ['decision' => 'approve']))->toBe('rule_crossing_changed')
        ->and(combinedApprove($this, $card['id'], null, $ban, $choice))->toBeNull()
        ->and(combinedInForce($this))->toHaveCount(3)
        ->and(Rules::decide($this->company, Rules::initiatedMessage('messages', 'messages', true, $this->scene->customerId))->allowed())->toBe($free);
})->with(['„Jednej sama“' => ['act', true], '„Ptej se dál“' => ['ask', false]]);

it('tři střety na jedné kartě: Bára má nabídnout projít je jednu po druhé', function () {
    combinedAgree($this, 'autonomy', ['level' => 'act'], 'person', $this->scene->customerId);
    $ban = fn (string $topic): array => combinedPart('never_initiate', ['forbids' => true, 'topic' => $topic]);

    expect(combinedCall($this, [$ban('money'), $ban('messages')]))->not->toContain('jednu po druhé')
        ->and(combinedCall($this, [$ban('money'), $ban('messages'), $ban('papers')]))->toContain('celkem 3')->toContain('nebo je spolu projdeme jednu po druhé')
        ->and(combinedCards($this)[1]['status'])->toBe('pending');
});

/** „Novákovi odpovídej sama, nabídky připomínej automaticky a o penězích nikomu nepiš.“ @return list<array<string, mixed>> */
function combinedNovak(mixed $test): array
{
    return [
        combinedPart('customer_replies', ['show_first' => false], 'person', Rules::knownPerson($test->scene->customerId)),
        combinedPart('autonomy', ['level' => 'act', 'area' => 'quote_follow_ups']),
        combinedPart('never_initiate', ['forbids' => true, 'topic' => 'money']),
    ];
}

it('příklad návrhu 1: užší „nabídky připomínej“ a „o penězích nepiš“ na jedné kartě střet nejsou, v žádném pořadí', function (bool $reversed) {
    combinedCall($this, $reversed ? array_reverse(combinedNovak($this)) : combinedNovak($this));
    [$card] = combinedCards($this);
    expect(AgreementCards::view($this->company, $card['id'])['crossings'])->toBe([])
        ->and(combinedApprove($this, $card['id']))->toBeNull();

    $novak = $this->scene->customerId;
    expect(Rules::decide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $novak))->allowed())->toBeTrue()
        ->and(Rules::ban($this->company, $novak, 'money'))->not->toBeNull();
})->with(['jak to řekl' => false, 'obráceně' => true]);

it('příklad návrhu 2 a 3: dva nezávislé střety mají dvě otázky; odškrtnutí jednu zruší i s odpovědí a druhá zůstane', function () {
    $novak = combinedAgree($this, 'autonomy', ['level' => 'act'], 'person', $this->scene->customerId);
    $this->travel(1)->minutes();
    $ban = combinedAgree($this, 'never_initiate', ['forbids' => true], 'role', 'customer');
    $this->travel(1)->minutes();
    combinedCall($this, combinedNovak($this));
    [$card] = combinedCards($this);
    $between = fn (?array $chosen = null, array $decisions = []): array => array_map(fn (array $crossing): array => [...$crossing['between'], $crossing['decision']], AgreementCards::view($this->company, $card['id'], $chosen, $decisions)['crossings']);

    expect($between())->toBe([['1', $ban, null], ['2', $novak, null]])
        ->and($between(null, [new CrossingDecision(['2', $novak], true)]))->toBe([['1', $ban, null], ['2', $novak, 'act']])
        ->and($between([0, 1], [new CrossingDecision(['2', $novak], true)]))->toBe([['1', $ban, null]]);

    expect(combinedApprove($this, $card['id'], [0, 1], $ban))->toBeNull()
        ->and(Rules::decide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $this->scene->otherCustomer()->customerId))->allowed())->toBeTrue()
        ->and(combinedInForce($this))->toHaveCount(4);
});

it('tři stejně široké části: různé oblasti se nepotkají, zákaz a povolení téže oblasti mají jednu otázku mezi sebou', function (array $parts, array $crossings) {
    combinedCall($this, $parts);
    [$card] = combinedCards($this);

    expect(array_column(AgreementCards::view($this->company, $card['id'])['crossings'], 'between'))->toBe($crossings)
        ->and(combinedApprove($this, $card['id'], null, '0'))->toBeNull()
        ->and(combinedInForce($this))->toHaveCount(3)
        ->and($crossings === [] || Rules::ban($this->company, $this->scene->customerId, 'money') === null)->toBeTrue();
})->with([
    'různé oblasti' => [fn () => [combinedPart('autonomy', ['level' => 'act', 'area' => 'quote_follow_ups']), combinedPart('autonomy', ['level' => 'ask', 'area' => 'money']), combinedPart('never_initiate', ['forbids' => true, 'topic' => 'appointments'])], []],
    'táž oblast' => [fn () => [combinedPart('autonomy', ['level' => 'act', 'area' => 'money']), combinedPart('notify', ['mode' => 'log', 'about' => 'money']), combinedPart('never_initiate', ['forbids' => true, 'topic' => 'money'])], [['0', '2']]],
]);

it('„Ve všem se ptej, termíny dál sama.“: platné „termíny sama“ neskončí a platí obojí, v jakémkoli pořadí', function (bool $already, bool $reversed) {
    if ($already) {
        combinedAgree($this, 'autonomy', ['level' => 'act', 'area' => 'appointments']);
        $this->travel(1)->minutes();
    }
    $parts = [combinedPart('autonomy', ['level' => 'ask']), combinedPart('autonomy', ['level' => 'act', 'area' => 'appointments'])];
    combinedCall($this, $reversed ? array_reverse($parts) : $parts);
    [$card] = combinedCards($this);

    expect($card['text'])->not->toContain('Ukončí')->not->toContain('Nahradí')->and(combinedApprove($this, $card['id']))->toBeNull()
        ->and(combinedInForce($this))->toBe(['autonomy: Ve věcech o termínech jednej sama.', 'autonomy: Ve všem se nejdřív zeptej.'])
        ->and(Rules::decide($this->company, Rules::ofArea('appointments', $this->scene->customerId))->allowed())->toBeTrue()
        ->and(Rules::decide($this->company, Rules::ofArea('papers', $this->scene->customerId))->allowed())->toBeFalse();
})->with(['termíny už platí' => true, 'neplatí' => false])->with(['jak to řekl' => false, 'obráceně' => true]);

it('vstup, který se nedá přečíst, chce podpis', function (array $parts) {
    expect(app(AgreeRulesCommand::class)->requiresSignatureFor(['parts' => $parts]))->toBeTrue();
})->with(['prázdný' => [[]], 'neznámý druh' => [[['kind' => 'nesmysl', 'scope_type' => 'company', 'sentence' => 'Cokoli.']]]]);

it('větou nebo hlasem jde potvrdit jen celá karta; na část z ní je nová karta', function (?array $chosen, array $kinds) {
    combinedCall($this, combinedPack());
    [$card] = combinedCards($this);
    $this->travel(1)->minutes(); // na kartu ze stejné vteřiny odpovídat nemohl
    TradesmanTurns::ask($this->scene, 'Ano, platí.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card['id'], 'said' => 'Ano, platí.', 'answer' => ['decision' => 'approve', ...($chosen === null ? [] : ['parts' => $chosen])]], id: 'call_answer'),
        Reply::withText('Platí.'),
    ]);
    Turns::drainEvents();

    expect(array_map(fn (string $rule): string => explode(':', $rule)[0], combinedInForce($this)))->toBe($kinds);
})->with([
    'celou' => [null, ['activity', 'autonomy', 'notify']],
    'jen část' => [[0, 1], []],
]);

it('změna větou nahradí čekající kartu; jediná část ji nezahodí', function () {
    combinedCall($this, combinedPack());
    $changed = combinedPack();
    $changed[2]['params']['mode'] = 'alert';
    combinedAgree($this, 'notify', ['mode' => 'log', 'about' => 'accountant_pack']);
    $result = combinedCall($this, $changed);

    expect(array_column(combinedCards($this), 'status'))->toBe(['withdrawn', 'pending'])->and($result)->toContain(CommandCards::REPLACED)
        ->and(combinedCall($this, [$changed[2]]))->toContain('už čeká karta, na které je víc dohod')
        ->and(combinedCards($this, AgreeRuleCommand::NAME))->toBe([]);
});

it('hranice platí pro každou část: číslo účtu, ceny, neznámý druh, důkaz', function (array $also, array $more, string $said) {
    expect(combinedCall($this, [combinedPack()[0], $also], $more))->toContain($said)->and(combinedCards($this))->toBe([]);
})->with([
    'číslo účtu' => [combinedPart('free', [], sentence: 'Peníze chci na 19-2000145399/0800.'), [], AccountNumberMentions::REFUSAL],
    'ceny' => [combinedPart('free', []), ['about_price_or_discount' => true], ProposeRuleTool::NO_PRICE_RULES],
    'neplatné parametry' => [combinedPart('autonomy', ['level' => 'nevím']), [], 'Dohoda o samostatnosti potřebuje'],
    'neumí' => [combinedPart('notify', ['mode' => 'quiet']), [], 'ztišit oznámení'],
]);
