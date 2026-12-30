<?php

use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Reason;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * O úkonu hlasuje každá dohoda, která o něm pro cíl mluví, a skládá je jedno pravidlo přesnosti (ADR 0051, #2537).
 * Dohoda, kterou by druh schoval za jinou svou dohodu, se k rozhodování nedostala, a výsledek pak závisel na tom,
 * které další dohody existují: přidaný zákaz zprávu uvolnil a přidané povolení ji zakázalo.
 *
 * | Dohody | Úkon | Rozhodnutí |
 * |---|---|---|
 * | firma: nabídky nepřipomínej; Novák: o penězích jednej sama; k tomu firma: o penězích nepiš | připomenutí nabídky Novákovi | stejné jako bez druhého zákazu; jinému zákazníkovi zakázáno |
 * | firma: nabídky nepřipomínej; Novák: u peněz se ptej; k tomu zákazníci: o penězích nepiš | totéž | stejné jako bez druhého zákazu |
 * | firma: o penězích nepiš, potom nabídky připomínej sama; k tomu Novák: ve všem jednej sama | totéž | povoleno před i potom |
 * | zakázka: o penězích jednej sama; zákazníci: na připomínky se ptej / připomínky nepiš | připomenutí o zakázce | týž vztah dvou dohod, ať jsou stejného druhu, nebo různých |
 * | firma: nabídky nepřipomínej; Novák: o penězích jednej sama | připomenutí nabídky Novákovi | střet: zeptá se; s předností Novákovy dohody povoleno |
 * | firma: zprávy piš sama; Novák: sama nepiš | vlastní text Novákovi | zakázáno, žádný střet; jinému zákazníkovi povoleno |
 * | firma: o penězích nepiš; Novák: o penězích piš | připomínka faktury Novákovi / vlastní text o penězích | povoleno (téma určil kód) / zakázáno (téma určil model) |
 * | náhodné sady dohod | zpráva Novákovi | přidaný zákaz neuvolní, přidané povolení nezpřísní, pořadí cílů nerozhoduje |
 *
 * Zakladatel 28. 12. 2026 ke střetu (konkrétnější rozsah se širší oblastí proti obecnějšímu rozsahu s užší oblastí):
 * „Nebude architektonicky nejjednodussi a i nečistší, když při těhle případech se bára zeptá a my budeme mít nějaké
 * “super” pravidlo na tyto případy mixu? Tzn vzdy kdyz chce provest neco na nejakou domenu. Tzn toto super pravidlo by
 * dostal pouze novak teď“
 */

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420601000001');
    $this->dvorak = People::create($this->company, 'Petr Dvořák', '+420601000002');
    $this->reminder = fn (string $person, ?string $jobId = null): Execution => Rules::decide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $person, jobId: $jobId))->execution;
});

it('přidaný zákaz zprávu neuvolní: širší zákaz nezakryje užší, který přesnější dohoda nepřebíjí', function (string $scopeType, ?string $scopeId, string $level) {
    Rules::written($this->company, 'never_initiate', 'company', $this->company->id, ['forbids' => true, 'topic' => 'quote_follow_ups']);
    Rules::written($this->company, 'autonomy', 'person', $this->novak, ['level' => $level, 'topic' => 'money']);
    $before = ($this->reminder)($this->novak);

    Rules::written($this->company, 'never_initiate', $scopeType, $scopeId ?? $this->company->id, ['forbids' => true, 'topic' => 'money']);

    expect(($this->reminder)($this->novak))->toBe($before)
        ->and(($this->reminder)($this->dvorak))->toBe(Execution::Deny);
})->with(['druhý zákaz firmy, Novák jedná sama' => ['company', null, 'act'], 'zákaz pro zákazníky, Novák „zeptej se“' => ['role', 'customer', 'ask']]);

it('přidané povolení zprávu nezakáže: povolení u člověka nezakryje dohodu firmy, která zákaz přebíjí', function () {
    Rules::written($this->company, 'never_initiate', 'company', $this->company->id, ['forbids' => true, 'topic' => 'money']);
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act', 'topic' => 'quote_follow_ups']);
    expect(($this->reminder)($this->novak))->toBe(Execution::Allow);

    Rules::written($this->company, 'autonomy', 'person', $this->novak, ['level' => 'act']);

    expect(($this->reminder)($this->novak))->toBe(Execution::Allow)
        ->and(($this->reminder)($this->dvorak))->toBe(Execution::Allow);
});

it('týž vztah dvou dohod rozhodne stejně, ať jsou stejného druhu, nebo různých', function () {
    $decided = [];
    foreach (['stejný druh' => ['autonomy', ['level' => 'ask', 'topic' => 'quote_follow_ups']], 'různé druhy' => ['never_initiate', ['forbids' => true, 'topic' => 'quote_follow_ups']]] as $case => [$kind, $params]) {
        $company = Companies::create("Firma {$case}");
        $person = People::create($company, 'Jan Novák', '+420601000001');
        $job = Jobs::create($company, $person, 'Koupelna');
        Rules::written($company, 'autonomy', 'job', $job, ['level' => 'act', 'topic' => 'money']);
        Rules::written($company, $kind, 'role', 'customer', $params);
        $decided[$case] = Rules::decide($company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $person, jobId: $job))->execution === Execution::Allow;
    }

    // Užší dohoda zákazníků buď povolení zakázky drží v obou případech, nebo ho v obou případech nedrží.
    expect($decided['stejný druh'])->toBe($decided['různé druhy']);
});

it('kde žádná dohoda není rozsahem i oblastí uvnitř druhé, Bára se zeptá; „jednej sama“ v tom střetu ho rozhodne', function (string $kind, array $params) {
    Rules::written($this->company, $kind, 'company', $this->company->id, $params);
    Rules::written($this->company, 'autonomy', 'person', $this->novak, ['level' => 'act', 'topic' => 'money']);
    $decision = Rules::decide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $this->novak));

    expect($decision->execution)->toBe(Execution::RequireApproval)
        ->and(array_map(fn (Reason $reason): bool => $reason->conflicts, $decision->reasons))->toBe([true, true]);

    $company = Companies::create('Druhá firma');
    $person = People::create($company, 'Jan Novák', '+420601000001');
    $other = Rules::written($company, $kind, 'company', $company->id, $params);
    Rules::written($company, 'autonomy', 'person', $person, ['level' => 'act', 'topic' => 'money'], settles: [$other]);
    $decision = Rules::decide($company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $person));

    expect($decision->execution)->toBe(Execution::Allow)
        ->and(array_map(fn (Reason $reason): array => [$reason->rule->scopeType, $reason->overruled, $reason->conflicts], $decision->reasons))->toEqualCanonicalizing([['person', false, false], ['company', true, false]]);
})->with(['proti zákazu' => ['never_initiate', ['forbids' => true, 'topic' => 'quote_follow_ups']], 'proti „zeptej se“' => ['autonomy', ['level' => 'ask', 'topic' => 'quote_follow_ups']]]);

it('„jednej sama“ nepřebije dohodu, která je uvnitř ní: o užší věci platí ta užší', function () {
    $job = Jobs::create($this->company, $this->novak, 'Koupelna');
    $narrower = Rules::written($this->company, 'never_initiate', 'job', $job, ['forbids' => true, 'topic' => 'quote_follow_ups']);
    Rules::written($this->company, 'autonomy', 'person', $this->novak, ['level' => 'act', 'topic' => 'quote_follow_ups'], settles: [$narrower]);

    expect(Rules::decide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $this->novak, jobId: $job))->execution)->toBe(Execution::Deny);
});

it('o střetu dvou dohod mluví rozhodnutí, jen když se Bára ptá; zákaz odjinud ho nezakryje střetem', function () {
    Rules::written($this->company, 'never_initiate', 'company', $this->company->id, ['forbids' => true, 'topic' => 'messages']);
    Rules::written($this->company, 'autonomy', 'person', $this->novak, ['level' => 'act']);
    $decide = fn () => Rules::decide($this->company, Rules::initiatedMessage('messages', 'quote_follow_ups', false, $this->novak));
    $scopes = array_map(fn (Reason $reason): ?string => $reason->rule->scopeType, $decide()->crossing() ?? []);

    // Téma určil model: zákaz „o penězích“ zprávu drží, i když je nejisté.
    Rules::written($this->company, 'never_initiate', 'company', $this->company->id, ['forbids' => true, 'topic' => 'money']);

    expect($scopes)->toEqualCanonicalizing(['company', 'person'])
        ->and($decide()->execution)->toBe(Execution::Deny)
        ->and($decide()->crossing())->toBeNull();
});

it('„u peněz se ptej“ u Nováka je přesnější než firemní „ve všem jednej sama“: vlastní text o penězích drží beze střetu', function () {
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act']);
    Rules::written($this->company, 'autonomy', 'person', $this->novak, ['level' => 'ask', 'topic' => 'money']);
    $decision = Rules::decide($this->company, Rules::initiatedMessage('messages', 'money', false, $this->novak));

    expect($decision->execution)->toBe(Execution::RequireApproval)->and($decision->crossing())->toBeNull();
});

it('vyřešený střet karta nejmenuje, když vlastní text drží třetí dohoda', function (string $scopeType, ?array $named) {
    $third = Rules::written($this->company, 'autonomy', $scopeType, $scopeType === 'company' ? $this->company->id : $this->novak, ['level' => 'ask']);
    $ask = Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'ask', 'topic' => 'messages']);
    $allow = Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act', 'topic' => 'appointments'], [$ask]);
    $decision = Rules::decide($this->company, Rules::initiatedMessage('messages', 'appointments', false, $this->novak));
    $ids = ['třetí' => $third, 'povolení' => $allow];

    expect($decision->execution)->toBe(Execution::RequireApproval)
        ->and($decision->crossing() === null ? null : array_map(fn (Reason $reason): string => (string) array_search($reason->rule->versionId, $ids, true), $decision->crossing()))->toEqualCanonicalizing($named);
})->with(['třetí je širší, střet není' => ['company', null], 'třetí se s povolením kříží sama' => ['person', ['povolení', 'třetí']]]);

it('střet dvou dohod jmenuje vždycky povolení a to, co ho drží, ne zákaz a „zeptej se“', function () {
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act', 'topic' => 'quote_follow_ups']);
    Rules::written($this->company, 'never_initiate', 'role', 'customer', ['forbids' => true, 'topic' => 'money']);
    Rules::written($this->company, 'autonomy', 'group', 'new', ['level' => 'ask']);
    $crossing = Rules::decide($this->company, Rules::initiatedMessage('quote_follow_ups', 'quote_follow_ups', true, $this->novak))->crossing() ?? [];

    expect(array_map(fn (Reason $reason): ?string => $reason->rule->scopeType, $crossing))->toBe(['role', 'company']);
});

it('„sama nepiš“ u člověka není širší než firemní „zprávy piš sama“: zakáže zprávu, neptá se', function () {
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act', 'topic' => 'messages']);
    Rules::written($this->company, 'never_initiate', 'person', $this->novak, ['forbids' => true]);
    $decide = fn (string $person) => Rules::decide($this->company, Rules::initiatedMessage('messages', null, false, $person));

    expect($decide($this->novak)->execution)->toBe(Execution::Deny)
        ->and($decide($this->novak)->denial())->not->toBeNull()
        ->and($decide($this->dvorak)->execution)->toBe(Execution::Allow);
});

it('vlastnosti skládání nad náhodnými sadami dohod: zákaz neuvolní, povolení nezpřísní, pořadí cílů nerozhoduje', function () {
    $strictness = fn (Execution $execution): int => (int) array_search($execution, [Execution::Allow, Execution::RequireApproval, Execution::Deny], true);
    $areas = [null, 'money', 'quote_follow_ups', 'messages', 'appointments'];
    mt_srand(2537);
    foreach (range(1, 60) as $case) {
        $company = Companies::create("Firma {$case}");
        $person = People::create($company, 'Jan Novák', '+420601000001');
        $contact = People::create($company, 'Eva Malá', '+420601000002');
        $job = Jobs::create($company, $person, 'Koupelna');
        $scopes = [['company', $company->id], ['role', 'customer'], ['person', $person], ['person', $contact], ['job', $job]];
        $taken = [];
        $write = function (string $kind, array $params) use ($company, $scopes, $areas, &$taken): bool {
            [$scopeType, $scopeId] = $scopes[mt_rand(0, count($scopes) - 1)];
            $area = $areas[mt_rand(0, count($areas) - 1)];
            if (isset($taken["{$kind}:{$scopeType}:{$scopeId}:{$area}"])) {
                return false;
            }
            $taken["{$kind}:{$scopeType}:{$scopeId}:{$area}"] = true;
            Rules::written($company, $kind, $scopeType, $scopeId, [...$params, ...($area === null ? [] : ['topic' => $area])]);

            return true;
        };
        $any = [['never_initiate', ['forbids' => true]], ['never_initiate', ['forbids' => false]], ['autonomy', ['level' => 'act']], ['autonomy', ['level' => 'ask']]];
        foreach (range(1, mt_rand(0, 4)) as $ignored) {
            $write(...$any[mt_rand(0, 3)]);
        }
        [$area, $topic, $trusted] = [['quote_follow_ups', 'quote_follow_ups', true], ['money', 'money', true], ['messages', 'money', false], ['messages', null, false], ['appointments', 'appointments', true]][mt_rand(0, 4)];
        $others = mt_rand(0, 1) === 1 ? [$contact] : [];
        $jobId = mt_rand(0, 1) === 1 ? $job : null;
        $decide = fn (bool $reversed = false): Execution => Rules::decide($company, (function () use ($area, $topic, $trusted, $person, $others, $jobId, $reversed) {
            $act = Rules::initiatedMessage($area, $topic, $trusted, $person, $others, $jobId);

            return $reversed ? new Act($act->effect, $act->initiator, $act->area, $act->topics, array_reverse($act->targets), $act->requiresSignedAgreement) : $act;
        })())->execution;
        $before = $decide();
        $label = "sada {$case}";

        expect($decide(reversed: true))->toBe($before, "{$label}: pořadí cílů");
        if ($case % 2 === 0) {
            if ($write('never_initiate', ['forbids' => true])) {
                expect($strictness($decide()))->toBeGreaterThanOrEqual($strictness($before), "{$label}: přidaný zákaz uvolnil");
            }
        } elseif ($write(...$any[mt_rand(1, 2)])) {
            expect($strictness($decide()))->toBeLessThanOrEqual($strictness($before), "{$label}: přidané povolení zpřísnilo");
        }
    }
});

it('téma, které určil kód, je jisté: „Novákovi o penězích piš“ přebije firemní „o penězích nepiš“; téma od modelu ne', function (bool $trusted, Execution $expected) {
    Rules::written($this->company, 'autonomy', 'company', $this->company->id, ['level' => 'act', 'topic' => 'messages']);
    Rules::written($this->company, 'never_initiate', 'company', $this->company->id, ['forbids' => true, 'topic' => 'money']);
    Rules::written($this->company, 'never_initiate', 'person', $this->novak, ['forbids' => false, 'topic' => 'money']);
    $decide = fn (string $person): Execution => Rules::decide($this->company, Rules::initiatedMessage('messages', 'money', $trusted, $person))->execution;

    expect($decide($this->novak))->toBe($expected)
        ->and($decide($this->dvorak))->toBe(Execution::Deny);
})->with(['připomínka faktury' => [true, Execution::Allow], 'vlastní text' => [false, Execution::Deny]]);
