<?php

use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\QuoteFollowUps\QuoteFollowUpsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Judge;
use App\Domain\Rules\Authorization\Judgement;
use App\Domain\Rules\Authorization\Precision;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Group\GroupScopeType;
use App\Domain\Rules\Scopes\Job\JobScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use App\Domain\Rules\Scopes\Role\RoleScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use Carbon\CarbonImmutable;

/*
 * Přesnost dohody a skládání hlasů různých druhů (`Precision`, `Authorization::decide`; ADR 0051, invariant 6, #2537),
 * bez databáze. Zakladatel 27. 12. 2026: „Nemá to být přísnější, ale přesnější. Tzn pravidlo na člověka přebije
 * generické pravidlo na lidi“; k zákazu firmy proti povolení u člověka (scénář 34): „Přesnější vyhraje i tady“.
 *
 * Dohoda je přesnější, když je rozsahem i oblastí uvnitř druhé a aspoň v jednom užší:
 *
 * | Vnitřní | Vnější | Uvnitř? |
 * |---|---|---|
 * | člověk, nabídky | firma, peníze | ano (užší rozsah i oblast) |
 * | člověk, peníze | firma, peníze | ano (užší rozsah, táž oblast) |
 * | člověk, zprávy | firma, bez oblasti | ano |
 * | zakázka, bez oblasti | člověk, bez oblasti | ano |
 * | firma, nabídky (novější) | firma, peníze | ano: týž rozsah, užší oblast a poslední slovo |
 * | firma, nabídky (starší) | firma, peníze | ne: na témž rozsahu platí poslední slovo |
 * | firma, peníze | firma, peníze | ne (stejné) |
 * | člověk, peníze | firma, nabídky | ne (užší rozsah, širší oblast: kříží se) |
 * | člověk, termíny | firma, peníze | ne (oblasti se kříží) |
 * | člověk, bez oblasti | firma, peníze | ne (širší oblast) |
 * | firma, nabídky | člověk, peníze | ne (širší rozsah) |
 * | člověk A, peníze | člověk B, peníze | ne (dva rozsahy téhož typu) |
 * | výchozí věta bez dohody | cokoli | ne |
 *
 * Skládání (úkon o nabídce, téma z kódu, člověk Novák):
 *
 * | Hlasy | Provedení | Přebitá |
 * |---|---|---|
 * | zákaz firmy o penězích × povolení Nováka o nabídkách (scénář 34) | povoleno | zákaz |
 * | zákaz firmy o penězích × „zeptej se“ Nováka o nabídkách | zeptá se | zákaz |
 * | zákaz Nováka o nabídkách × povolení firmy o penězích | zakázáno | povolení |
 * | zákaz Nováka o penězích × povolení firmy o nabídkách (kříží se) | zakázáno, přísnější | žádná |
 * | zákaz firmy o termínech × povolení Nováka o nabídkách (kříží se) | zakázáno, přísnější | žádná |
 * | zákaz firmy o penězích pro jiného z lidí úkonu × povolení Nováka | zakázáno | žádná |
 * | zákaz firmy o penězích pro Nováka i pro dalšího člověka × povolení Nováka | zakázáno: druhý zákaz drží | zákaz u Nováka |
 * | zákaz u možné zakázky × povolení Nováka | zakázáno (invariant 2) | žádná |
 * | zákaz firmy × povolení, které platí jen u možné zakázky | zakázáno (invariant 2) | žádná |
 * | vlastní text (téma od modelu): zákaz firmy o penězích × povolení Nováka o nabídkách | zakázáno (invariant 3) | žádná |
 * | vlastní text: zákaz firmy bez oblasti × povolení Nováka o zprávách (oblast úkonu) | povoleno | zákaz |
 * | vlastní text: zákaz firmy bez oblasti × povolení Nováka o nabídkách (jen přes téma od modelu) | zakázáno (invariant 3) | žádná |
 */

const PRECISION_NOVAK = '019b0000-0000-7000-8000-000000000001';
const PRECISION_OTHER = '019b0000-0000-7000-8000-000000000002';
const PRECISION_COMPANY = '019b0000-0000-7000-8000-0000000000c0';
const PRECISION_JOB = '019b0000-0000-7000-8000-0000000000d0';

function precision(): Precision
{
    return new Precision(
        new ScopeTypes([new CompanyScopeType, new RoleScopeType, new GroupScopeType, new PersonScopeType, new JobScopeType]),
        new TemplateAreas([new AppointmentsArea, new MoneyArea, new MessagesArea, new QuoteFollowUpsArea]),
    );
}

/** Dohoda na rozsahu `$scope` (`company`, `person`, `job`…) s ID `$scopeId` o oblasti `$area`, platná od minuty `$minute`. */
function precisionRule(string $scope, string $scopeId, ?string $area, int $minute = 0): RuleInEffect
{
    static $next = 0;
    $id = sprintf('019b0000-0000-7000-8000-%012d', ++$next);

    return RuleInEffect::agreement('test', "Dohoda {$scope} o ".($area ?? 'všem').'.', $area === null ? [] : ['topic' => $area], $id, $scope, $scopeId, CarbonImmutable::parse('2026-12-01 10:00', 'UTC')->addMinutes($minute), $id, RuleOrigin::Sentence, null);
}

/** @param  list<Reason>  $reasons první je hlas druhu */
function precisionJudge(array $reasons): Judge
{
    return new readonly class($reasons) implements Judge
    {
        /** @param  list<Reason>  $reasons */
        public function __construct(private array $reasons) {}

        public function judge(Act $act): Judgement
        {
            return new Judgement($this->reasons[0], others: array_slice($this->reasons, 1));
        }
    };
}

/**
 * @param  list<list<Reason>>  $voices  důvody každého druhu
 * @return array{Execution, list<string>} provedení a věty přebitých dohod
 */
function precisionDecide(array $voices, ?Act $act = null): array
{
    $act ??= Act::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, PRECISION_NOVAK);
    $decide = fn (array $each): Decision => new Authorization(array_map(precisionJudge(...), $each), precision())->decide($act);
    $decision = $decide($voices);
    // Na pořadí druhů nezáleží.
    expect($decide(array_reverse($voices))->execution)->toBe($decision->execution);

    return [$decision->execution, array_values(array_map(fn (Reason $reason): string => $reason->rule->sentence, array_filter($decision->reasons, fn (Reason $reason): bool => $reason->overruled)))];
}

it('dohoda je přesnější, když je rozsahem i oblastí uvnitř druhé', function (array $inner, array $outer, bool $within) {
    expect(precision()->within(precisionRule(...$inner), precisionRule(...$outer)))->toBe($within);
})->with([
    'člověk a nabídky ve firmě a penězích' => [['person', PRECISION_NOVAK, 'quote_follow_ups'], ['company', PRECISION_COMPANY, 'money'], true],
    'člověk ve firmě, táž oblast' => [['person', PRECISION_NOVAK, 'money'], ['company', PRECISION_COMPANY, 'money'], true],
    'člověk a zprávy ve firmě bez oblasti' => [['person', PRECISION_NOVAK, 'messages'], ['company', PRECISION_COMPANY, null], true],
    'zakázka v člověku, obě bez oblasti' => [['job', PRECISION_JOB, null], ['person', PRECISION_NOVAK, null], true],
    'týž rozsah, užší oblast, novější' => [['company', PRECISION_COMPANY, 'quote_follow_ups', 5], ['company', PRECISION_COMPANY, 'money'], true],
    'týž rozsah, užší oblast, starší: poslední slovo má širší' => [['company', PRECISION_COMPANY, 'quote_follow_ups'], ['company', PRECISION_COMPANY, 'money', 5], false],
    'týž rozsah a oblast' => [['company', PRECISION_COMPANY, 'money', 5], ['company', PRECISION_COMPANY, 'money'], false],
    'užší rozsah, širší oblast' => [['person', PRECISION_NOVAK, 'money'], ['company', PRECISION_COMPANY, 'quote_follow_ups'], false],
    'oblasti se kříží' => [['person', PRECISION_NOVAK, 'appointments'], ['company', PRECISION_COMPANY, 'money'], false],
    'užší rozsah bez oblasti proti oblasti' => [['person', PRECISION_NOVAK, null], ['company', PRECISION_COMPANY, 'money'], false],
    'širší rozsah' => [['company', PRECISION_COMPANY, 'quote_follow_ups'], ['person', PRECISION_NOVAK, 'money'], false],
    'dva lidé' => [['person', PRECISION_NOVAK, 'money'], ['person', PRECISION_OTHER, 'money'], false],
]);

it('na témž rozsahu ve stejný okamžik je novější dohoda s vyšším ID verze, jako ve vrstvách dohod', function () {
    $first = precisionRule('company', PRECISION_COMPANY, 'money');
    $second = precisionRule('company', PRECISION_COMPANY, 'quote_follow_ups');
    $third = precisionRule('company', PRECISION_COMPANY, 'money');

    expect(precision()->within($second, $first))->toBeTrue()
        ->and(precision()->within($second, $third))->toBeFalse();
});

it('výchozí věta bez dohody rozsah nemá: nic nepřebije a nic ji nepřebije', function () {
    $fallback = RuleInEffect::fallback('test', 'Výchozí věta.');
    $rule = precisionRule('person', PRECISION_NOVAK, null);

    expect(precision()->within($rule, $fallback))->toBeFalse()
        ->and(precision()->within($fallback, $rule))->toBeFalse();
});

it('scénář 34: přesnější povolení u člověka přebije zákaz firmy a zpráva smí odejít; „zeptej se“ u člověka dá kartu', function (Execution $says, Execution $expected) {
    $ban = new Reason(Execution::Deny, precisionRule('company', PRECISION_COMPANY, 'money'), PRECISION_NOVAK);
    $precise = new Reason($says, precisionRule('person', PRECISION_NOVAK, 'quote_follow_ups'), PRECISION_NOVAK);

    expect(precisionDecide([[$ban], [$precise]]))->toBe([$expected, [$ban->rule->sentence]]);
})->with(['„jednej sama“' => [Execution::Allow, Execution::Allow], '„zeptej se“' => [Execution::RequireApproval, Execution::RequireApproval]]);

it('přesnější zákaz u člověka přebije povolení firmy', function () {
    $ban = new Reason(Execution::Deny, precisionRule('person', PRECISION_NOVAK, 'quote_follow_ups'), PRECISION_NOVAK);
    $allow = new Reason(Execution::Allow, precisionRule('company', PRECISION_COMPANY, 'money'), PRECISION_NOVAK);

    expect(precisionDecide([[$ban], [$allow]]))->toBe([Execution::Deny, [$allow->rule->sentence]]);
});

it('kde se dohody kříží, platí přísnější a žádná přebitá není', function (array $ban, array $allow) {
    $voices = [[new Reason(Execution::Deny, precisionRule(...$ban), PRECISION_NOVAK)], [new Reason(Execution::Allow, precisionRule(...$allow), PRECISION_NOVAK)]];

    expect(precisionDecide($voices))->toBe([Execution::Deny, []]);
})->with([
    'zákaz u člověka o penězích × povolení firmy o nabídkách' => [['person', PRECISION_NOVAK, 'money'], ['company', PRECISION_COMPANY, 'quote_follow_ups']],
    'zákaz firmy o termínech × povolení u člověka o nabídkách' => [['company', PRECISION_COMPANY, 'appointments'], ['person', PRECISION_NOVAK, 'quote_follow_ups']],
    'zákaz firmy o penězích řečený po povolení firmy o nabídkách' => [['company', PRECISION_COMPANY, 'money', 5], ['company', PRECISION_COMPANY, 'quote_follow_ups']],
    'zákaz a povolení firmy o téže oblasti' => [['company', PRECISION_COMPANY, 'money'], ['company', PRECISION_COMPANY, 'money', 5]],
]);

it('mezi různými lidmi úkonu platí přísnější: povolení jednoho nepřebije zákaz, který drží zprávu u druhého', function () {
    $firm = precisionRule('company', PRECISION_COMPANY, 'money');
    $allow = new Reason(Execution::Allow, precisionRule('person', PRECISION_NOVAK, 'quote_follow_ups'), PRECISION_NOVAK);
    $other = new Reason(Execution::Deny, $firm, PRECISION_OTHER);
    $novak = new Reason(Execution::Deny, $firm, PRECISION_NOVAK);

    expect(precisionDecide([[$other], [$allow]]))->toBe([Execution::Deny, []])
        // Zákaz u Nováka přebitý je, u druhého člověka drží dál a rozhodne.
        ->and(precisionDecide([[$novak, $other], [$allow]]))->toBe([Execution::Deny, [$firm->sentence]])
        ->and(precisionDecide([[$other, $novak], [$allow]]))->toBe([Execution::Deny, [$firm->sentence]]);
});

it('dohodu u možné zakázky přesnější nepřebije a sama nic nepřebije (invariant 2)', function () {
    $ban = precisionRule('company', PRECISION_COMPANY, 'money');
    $allow = precisionRule('person', PRECISION_NOVAK, 'quote_follow_ups');

    expect(precisionDecide([[new Reason(Execution::Deny, $ban, PRECISION_NOVAK, scopeUncertain: true)], [new Reason(Execution::Allow, $allow, PRECISION_NOVAK)]]))->toBe([Execution::Deny, []])
        ->and(precisionDecide([[new Reason(Execution::Deny, $ban, PRECISION_NOVAK)], [new Reason(Execution::Allow, $allow, PRECISION_NOVAK, scopeUncertain: true)]]))->toBe([Execution::Deny, []]);
});

it('vlastní text s tématem od modelu: dohodu, která se ho týká jen přes to téma, přesnost nečte (invariant 3)', function (array $ban, array $allow, Execution $expected, bool $overruled) {
    $act = Act::initiatedMessage('messages', 'quote_follow_ups', false, PRECISION_NOVAK);
    $ban = new Reason(Execution::Deny, precisionRule(...$ban), PRECISION_NOVAK);
    $voices = [[$ban], [new Reason(Execution::Allow, precisionRule(...$allow), PRECISION_NOVAK)]];

    expect(precisionDecide($voices, $act))->toBe([$expected, $overruled ? [$ban->rule->sentence] : []]);
})->with([
    'zákaz o penězích drží i proti povolení nabídek u člověka' => [['company', PRECISION_COMPANY, 'money'], ['person', PRECISION_NOVAK, 'quote_follow_ups'], Execution::Deny, false],
    'zákaz bez oblasti: přebije ho povolení zpráv u člověka (oblast úkonu)' => [['company', PRECISION_COMPANY, null], ['person', PRECISION_NOVAK, 'messages'], Execution::Allow, true],
    'zákaz bez oblasti: povolení nabídek u člověka ho nepřebije (týká se zprávy jen přes téma od modelu)' => [['company', PRECISION_COMPANY, null], ['person', PRECISION_NOVAK, 'quote_follow_ups'], Execution::Deny, false],
]);

it('dohoda, kterou přebila konkrétnější dohoda téhož druhu, ani dohoda bez hlasu o provedení nic nepřebije', function () {
    $ban = new Reason(Execution::Deny, precisionRule('company', PRECISION_COMPANY, 'money'), PRECISION_NOVAK);
    $precise = precisionRule('person', PRECISION_NOVAK, 'quote_follow_ups');

    expect(precisionDecide([[$ban], [new Reason(Execution::Allow, $precise, PRECISION_NOVAK, overruled: true)]]))->toBe([Execution::Deny, [$precise->sentence]])
        ->and(precisionDecide([[$ban], [new Reason(null, $precise, PRECISION_NOVAK)]]))->toBe([Execution::Deny, []]);
});
