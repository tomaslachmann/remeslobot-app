<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Company\BankAccounts\AccountNumberMentions;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\AgreeRules\AgreeRulesCommand;
use App\Domain\Proposals\Execution\FailedSteps;
use App\Domain\Rules\Actions\EndRule;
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

/*
 * Víc dohod z jedné věty na jedné kartě (#2538, ADR 0051; zakladatel 31. 12. 2026: „jedna věta → jedna srozumitelná
 * karta → jedno potvrzení“). Větu na dohody dělí model (tady falešný), kód ověří každou zvlášť, řekne, co nahradí, co už
 * platí a na co je potřeba upozornit, a zapíše všechny vybrané, nebo žádnou.
 */

uses(CleanDatabase::class);

const COMBINED_PREPARE = 'Každý měsíc připravím podklady pro účetní.';
const COMBINED_SEND = 'Balík jí pošlu bez tvého potvrzení.';
const COMBINED_SILENT = 'Ozvu se ti jen tehdy, když balík nepůjde odeslat, nedorazí nebo v něm bude něco chybět.';
const COMBINED_STAYS_OFF = 'Sama je ale chystat nebudu. Máme domluveno, že podklady pro účetní nechystám.';
const COMBINED_CHANGED = 'Naše dohody se mezitím změnily, tak jsem tuhle neuložila. Podívej se na ni prosím znovu.';

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Jedna část věty tak, jak ji model pošle. */
function part(string $kind, array $params, string $scope = 'company', ?string $id = null, string $sentence = 'Věta dohody.'): array
{
    return ['kind' => $kind, 'sentence' => $sentence, 'scope' => $scope, ...($id === null ? [] : ['scope_id' => $id]), ...($params === [] ? [] : ['params' => $params])];
}

/** „Odteď to účetní posílej sama a vůbec mě s tím neotravuj.“ */
function packParts(): array
{
    return [part('activity', ['activity' => 'accountant_pack', 'enabled' => true]), part('autonomy', ['level' => 'act', 'area' => 'accountant_pack']), part('notify', ['mode' => 'log', 'about' => 'accountant_pack'])];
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

/** @param  list<int>  $chosen */
function combinedApprove(mixed $test, string $card, array $chosen): ?string
{
    $result = Proposals::answer($test->company, $test->scene->workerId, $card, ['decision' => 'approve', 'parts' => $chosen]);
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
    $result = combinedCall($this, packParts());
    [$card] = combinedCards($this);

    expect($card['text'])->toBe("Mám se tím řídit?\n• ".COMBINED_PREPARE."\n• ".COMBINED_SEND."\n• ".COMBINED_SILENT)
        ->and($result)->toBe(CardInResults::said($card['text']))
        ->and($card['signed'])->toBeFalse()
        ->and(combinedInForce($this))->toBe([]);

    combinedApprove($this, $card['id'], [0, 1, 2]);

    expect(combinedInForce($this))->toBe([
        'activity: Podklady pro účetní chystej každý měsíc.',
        'autonomy: Ve věcech o podkladech pro účetní jednej sama.',
        'notify: O podkladech pro účetní mi nedávej vědět.',
    ])->and(CompanyContext::run($this->company->id, fn () => DB::table('rule_versions')->distinct()->pluck('origin_ref')->all()))->toBe([$card['id']]);
});

it('střet na téže úrovni je nahrazení na téže kartě a server ho pozná sám', function () {
    $off = combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => false]);
    combinedCall($this, packParts());
    [$card] = combinedCards($this);

    expect($card['input']['parts'][0])->toMatchArray(['supersedes' => $off, 'details' => ['Nahradí dosavadní dohodu „Podklady pro účetní nechystej.“'], 'holds' => false])
        ->and($card['text'])->not->toContain(COMBINED_STAYS_OFF);
    combinedApprove($this, $card['id'], [0, 1, 2]);

    expect(combinedInForce($this))->toHaveCount(3)->not->toContain('activity: Podklady pro účetní nechystej.');
});

it('závislost: upozornění platí, právě když vybrané posílání nemá vybrané chystání', function () {
    combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => false]);
    combinedCall($this, packParts());
    [$card] = combinedCards($this);

    expect($card['input']['notes'])->toEqual([['text' => COMBINED_STAYS_OFF, 'with' => [1], 'without' => [0]]]);
    combinedApprove($this, $card['id'], [1, 2]);
    expect(combinedInForce($this))->toContain('activity: Podklady pro účetní nechystej.')->toHaveCount(3);
});

it('závislost obráceně: vypnutí činnosti vedle posílání, které už platí, na to upozorní', function () {
    combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => true]);
    combinedAgree($this, 'autonomy', ['level' => 'act', 'area' => 'accountant_pack']);
    combinedCall($this, [part('activity', ['activity' => 'accountant_pack', 'enabled' => false]), part('autonomy', ['level' => 'act', 'area' => 'accountant_pack'])]);
    [$card] = combinedCards($this);

    expect($card['input']['notes'])->toEqual([['text' => COMBINED_STAYS_OFF, 'with' => [0], 'without' => []]])
        ->and($card['text'])->toEndWith("(už platí)\n".COMBINED_STAYS_OFF);
});

it('část, která už platí, karta ukáže, nenabídne a nezapíše', function () {
    $on = combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => true]);
    combinedCall($this, packParts());
    [$card] = combinedCards($this);

    expect(array_column($card['input']['parts'], 'holds'))->toBe([true, false, false])
        ->and($card['text'])->toContain('• '.COMBINED_PREPARE.' (už platí)');
    expect(combinedApprove($this, $card['id'], [0, 1, 2]))->toBe('invalid_answer')
        ->and(combinedApprove($this, $card['id'], [1, 2]))->toBeNull()
        ->and(combinedInForce($this))->toHaveCount(3)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('rule_versions')->where('kind', 'activity')->pluck('id')->all()))->toBe([$on]);
});

it('když už platí všechno, karta nevznikne', function () {
    foreach (packParts() as $part) {
        combinedAgree($this, $part['kind'], $part['params']);
    }

    expect(combinedCall($this, packParts()))->toStartWith('Nic se nenavrhlo, protože by se nic nezměnilo: všechno z toho už platí')->and(combinedCards($this))->toBe([]);
});

it('potvrzení pod zámkem pozná změnu dotčené dohody a nezapíše nic', function (Closure $given, Closure $meanwhile) {
    $id = $given($this);
    combinedCall($this, packParts());
    [$card] = combinedCards($this);
    $meanwhile($this, $id);
    $before = combinedInForce($this);
    combinedApprove($this, $card['id'], array_keys(array_filter($card['input']['parts'], fn (array $part): bool => ! $part['holds'])));

    expect(combinedInForce($this))->toBe($before)
        ->and(combinedFailure($this, $card['id']))->toBe(COMBINED_CHANGED);
})->with([
    'nahrazovaná skončila' => [fn ($test) => combinedAgree($test, 'notify', ['mode' => 'alert', 'about' => 'accountant_pack']), fn ($test, $id) => combinedEnd($test, $id)],
    'co už platí, skončilo' => [fn ($test) => combinedAgree($test, 'activity', ['activity' => 'accountant_pack', 'enabled' => true]), fn ($test, $id) => combinedEnd($test, $id)],
    'nová dohoda téhož druhu a tématu' => [fn () => '', fn ($test) => combinedAgree($test, 'autonomy', ['level' => 'ask', 'area' => 'accountant_pack'])],
]);

it('potvrzení pozná i změnu dohody, na které stojí jen upozornění', function () {
    $on = combinedAgree($this, 'activity', ['activity' => 'accountant_pack', 'enabled' => true]);
    combinedCall($this, [part('autonomy', ['level' => 'act', 'area' => 'accountant_pack']), part('notify', ['mode' => 'log', 'about' => 'accountant_pack'])]);
    [$card] = combinedCards($this);
    expect($card['input']['notes'])->toBe([]);
    combinedEnd($this, $on);
    combinedApprove($this, $card['id'], [0, 1]);

    expect(combinedInForce($this))->toBe([])->and(combinedFailure($this, $card['id']))->toBe(COMBINED_CHANGED);
});

it('bez části o chystání mluví karta kanonickými větami: „jí“ by nemělo na co odkázat', function () {
    combinedCall($this, array_slice(packParts(), 1));

    expect(array_column(combinedCards($this)[0]['input']['parts'], 'says'))->toBe(['Ve věcech o podkladech pro účetní jednej sama.', 'O podkladech pro účetní mi nedávej vědět.']);
});

it('souhlas jmenuje aspoň jednu nabízenou část a každou jednou', function (array $answer) {
    combinedCall($this, packParts());

    expect(Proposals::answer($this->company, $this->scene->workerId, combinedCards($this)[0]['id'], $answer)->rejectionCode(''))->toBe('invalid_answer')
        ->and(combinedCards($this)[0]['status'])->toBe('pending');
})->with([
    'žádná' => [['decision' => 'approve', 'parts' => []]],
    'neřekl které' => [['decision' => 'approve']],
    'cizí' => [['decision' => 'approve', 'parts' => [3]]],
    'dvakrát' => [['decision' => 'approve', 'parts' => [1, 1]]],
    'text' => [['decision' => 'approve', 'parts' => ['1']]],
    'odmítnutí s částmi' => [['decision' => 'decline', 'parts' => [1]]],
]);

it('„Termíny si domlouvej sama a večer mi je shrň.“: co druh nemá, je volná dohoda', function () {
    combinedCall($this, [part('autonomy', ['level' => 'act', 'area' => 'appointments']), part('free', [], sentence: 'Večer mi shrň domluvené termíny.')]);
    [$card] = combinedCards($this);
    combinedApprove($this, $card['id'], [0, 1]);

    expect($card['text'])->toBe("Mám se tím řídit?\n• Ve věcech o termínech jednej sama.\n• Večer mi shrň domluvené termíny.")
        ->and(combinedInForce($this))->toBe(['autonomy: Ve věcech o termínech jednej sama.', 'free: Večer mi shrň domluvené termíny.']);
});

it('„Upomínky neposílej a vždycky se mě nejdřív zeptej.“: zákaz a „zeptej se“ na jedné kartě', function () {
    combinedAgree($this, 'autonomy', ['level' => 'act', 'area' => 'money']);
    combinedCall($this, [part('never_initiate', ['topic' => 'money', 'forbids' => true]), part('autonomy', ['level' => 'ask', 'area' => 'money'])]);
    [$card] = combinedCards($this);
    combinedApprove($this, $card['id'], [0, 1]);

    expect($card['input']['parts'][1]['details'])->toHaveCount(1)
        ->and(array_map(fn (string $rule): string => explode(':', $rule)[0], combinedInForce($this)))->toBe(['autonomy', 'never_initiate']);
});

it('„Novákovi můžeš psát sama, ale ceny se mnou vždycky prober.“: každá část má svůj rozsah', function () {
    $novak = Rules::knownPerson($this->scene->customerId);
    combinedAgree($this, 'autonomy', ['level' => 'act', 'area' => 'money']);
    combinedCall($this, [part('autonomy', ['level' => 'act', 'area' => 'messages'], 'person', $novak), part('autonomy', ['level' => 'ask', 'area' => 'money'])]);
    [$card] = combinedCards($this);
    combinedApprove($this, $card['id'], [0, 1]);
    $scopes = CompanyContext::run($this->company->id, fn () => DB::table('rule_versions')->whereRaw('upper_inf(valid_during)')->orderBy('scope_type')->get(['scope_type', 'scope_id'])->map(fn (object $row) => (array) $row)->all());

    expect($card['input']['parts'][0]['details'][0])->toStartWith('Platí pro: ')
        ->and($card['input']['parts'][1]['details'])->toHaveCount(1)
        ->and($scopes)->toBe([['scope_type' => 'company', 'scope_id' => $this->company->id], ['scope_type' => 'person', 'scope_id' => $novak]]);
});

it('„Ve všem jednej sama, ale u peněz se ptej.“: širší část užší neukončí, dřívější jinou ano; podpis chce celá karta', function (array $order) {
    combinedAgree($this, 'autonomy', ['level' => 'ask', 'area' => 'papers']);
    $all = part('autonomy', ['level' => 'act']);
    $money = part('autonomy', ['level' => 'ask', 'area' => 'money']);
    combinedCall($this, $order === [0, 1] ? [$all, $money] : [$money, $all]);
    [$card] = combinedCards($this);

    expect($card['signed'])->toBeTrue()->and($card['text'])->toContain('Ukončí dohodu „')
        ->and(combinedApprove($this, $card['id'], [0, 1]))->toBe('signature_required');
    $result = Proposals::approveSigned($this->company, $this->scene->workerId, $card['id'], ['parts' => [0, 1]]);
    Turns::drainEvents();

    expect($result->ok())->toBeTrue()->and(combinedFailure($this, $card['id']))->toBeNull()
        ->and(combinedInForce($this))->toHaveCount(2)->toContain('autonomy: Ve všem jednej sama.');
})->with([[[0, 1]], [[1, 0]]]);

it('dvě části o tomtéž odmítne s radou', function () {
    $result = combinedCall($this, [part('autonomy', ['level' => 'act', 'area' => 'money']), part('autonomy', ['level' => 'ask', 'area' => 'money'])]);

    expect($result)->toContain('mluví o tomtéž')->toContain('pošli z nich jen jednu')->and(combinedCards($this))->toBe([]);
});

it('nejednoznačný střet jde na vlastní kartu a na složenou se nedostane', function () {
    combinedAgree($this, 'never_initiate', ['forbids' => true, 'topic' => 'messages']);
    $part = part('autonomy', ['level' => 'act'], 'person', Rules::knownPerson($this->scene->customerId), 'U Nováka jednej ve všem sama.');
    $result = combinedCall($this, [part('notify', ['mode' => 'log', 'about' => 'messages']), $part]);

    expect($result)->toContain('se kříží s jinou platnou')->toContain('bez also')->and(combinedCards($this))->toBe([]);
    combinedCall($this, [$part]);
    expect(combinedCards($this, AgreeRuleCommand::NAME))->toHaveCount(1);
});

it('větou nebo hlasem jde potvrdit jen celá karta; na část z ní je nová karta', function (array $chosen, array $kinds) {
    combinedCall($this, packParts());
    [$card] = combinedCards($this);
    $this->travel(1)->minutes(); // na kartu ze stejné vteřiny odpovídat nemohl
    TradesmanTurns::ask($this->scene, 'Ano, platí.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card['id'], 'said' => 'Ano, platí.', 'answer' => ['decision' => 'approve', 'parts' => $chosen]], id: 'call_answer'),
        Reply::withText('Platí.'),
    ]);
    Turns::drainEvents();

    expect(array_map(fn (string $rule): string => explode(':', $rule)[0], combinedInForce($this)))->toBe($kinds);
})->with([
    'celou' => [[0, 1, 2], ['activity', 'autonomy', 'notify']],
    'jen část' => [[0, 1], []],
]);

it('změna větou nahradí čekající kartu; jediná část ji nezahodí', function () {
    combinedCall($this, packParts());
    $changed = packParts();
    $changed[2]['params']['mode'] = 'alert';
    combinedAgree($this, 'notify', ['mode' => 'log', 'about' => 'accountant_pack']);
    $result = combinedCall($this, $changed);

    expect(array_column(combinedCards($this), 'status'))->toBe(['withdrawn', 'pending'])->and($result)->toContain(CommandCards::REPLACED)
        ->and(combinedCall($this, [$changed[2]]))->toContain('už čeká karta, na které je víc dohod')
        ->and(combinedCards($this, AgreeRuleCommand::NAME))->toBe([]);
});

it('hranice platí pro každou část: číslo účtu, ceny, neznámý druh, důkaz', function (array $also, array $more, string $said) {
    expect(combinedCall($this, [packParts()[0], $also], $more))->toContain($said)->and(combinedCards($this))->toBe([]);
})->with([
    'číslo účtu' => [part('free', [], sentence: 'Peníze chci na 19-2000145399/0800.'), [], AccountNumberMentions::REFUSAL],
    'ceny' => [part('free', []), ['about_price_or_discount' => true], ProposeRuleTool::NO_PRICE_RULES],
    'neplatné parametry' => [part('autonomy', ['level' => 'nevím']), [], 'Dohoda o samostatnosti potřebuje'],
    'neumí' => [part('notify', ['mode' => 'quiet']), [], 'ztišit oznámení'],
]);
