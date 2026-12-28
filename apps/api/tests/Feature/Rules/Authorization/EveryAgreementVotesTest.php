<?php

use App\Domain\Rules\Authorization\Execution;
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
