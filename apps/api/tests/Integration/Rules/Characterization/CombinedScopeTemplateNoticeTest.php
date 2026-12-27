<?php

use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Company\Principal\CustomerPersonas;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533): oznámení po zprávě, kterou Bára zahájila sama šablonou
 * (připomenutí nabídky), když se potká dohoda firmy a dohoda člověka s různou úrovní samostatnosti. Dnes o oznámení
 * rozhodne úroveň nejkonkrétnější dohody o oblasti: `alone` mlčí, `do_and_tell` dá vědět. Jednu dohodu na jednom rozsahu
 * drží `QuoteFollowUpTest` („připomenutí odejde samo a řemeslník se o něm dozví podle dohody, ledaže je „sama““).
 *
 * | Firma | Novák | Dnes | Cíl (ADR 0051) | Etapa |
 * |---|---|---|---|---|
 * | `alone` | `do_and_tell` | odejde, oznámení ano | stejně; migrace `alone` to nesmí ztratit (Novák nesmí zdědit firemní `notify: log`) | 2 (#2537) |
 * | `do_and_tell` | `alone` | odejde, oznámení ne | stejně (`act` + `notify: log` u Nováka) | 2 (#2537) |
 * | `alone` | `ask` | karta, nic neodejde | stejně | 2 (#2537) |
 * | `alone` ve všem | `do_and_tell` jen o nabídkách | odejde, oznámení ano | stejně | 2 (#2537) |
 * | `do_and_tell` ve všem | `alone` o penězích (širší oblast) | odejde, oznámení ne | stejně | 2 (#2537) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['company' => $this->company, 'agreed' => $this->agreed, 'novak' => $this->novak, 'room' => $this->room, 'job' => $this->job] = QuoteFollowUps::scene();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

// DNES, změní etapa 2 (#2537): `alone` zaniká, mlčení ponese dohoda `notify`; výsledky níže musí převod zachovat.
it('firma a Novák mají o připomínání nabídek různou úroveň: o zprávě i o oznámení rozhodne dohoda Nováka', function (array $company, array $person, int $sent, ?string $card) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, $company, supersedes: $this->agreed[$company['area'] ?? ''] ?? null));
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, $person));

    QuoteFollowUps::thought($this->company, $this->job, $quote);
    $queued = QuoteFollowUps::sent($this->company, $this->room);
    $notice = $queued === [] ? null : sprintf(app(CustomerPersonas::class)->of($this->company->id)->gender->pick(...TemplateNotice::TEMPLATE_SENT), 'připomenutí nabídky', 'Jan Novák', $queued[0]->body);

    expect($queued)->toHaveCount($sent)
        ->and(QuoteFollowUps::cards($this->company))->toBe(match ($card) {
            'notice' => [['notice', $notice]],
            'approval' => [['approval', 'Zákazníkovi bych poslala tuhle zprávu. Můžu ji poslat?']],
            default => [],
        });
})->with([
    'firma „sama“, Novák „dej vědět“' => [['level' => 'alone', 'area' => 'quote_follow_ups'], ['level' => 'do_and_tell', 'area' => 'quote_follow_ups'], 1, 'notice'],
    'firma „dej vědět“, Novák „sama“' => [['level' => 'do_and_tell', 'area' => 'quote_follow_ups'], ['level' => 'alone', 'area' => 'quote_follow_ups'], 1, null],
    'firma „sama“, Novák „zeptej se“' => [['level' => 'alone', 'area' => 'quote_follow_ups'], ['level' => 'ask', 'area' => 'quote_follow_ups'], 0, 'approval'],
    'firma „sama“ ve všem, Novák „dej vědět“ jen o nabídkách' => [['level' => 'alone'], ['level' => 'do_and_tell', 'area' => 'quote_follow_ups'], 1, 'notice'],
    'firma „dej vědět“ ve všem, Novák „sama“ o penězích' => [['level' => 'do_and_tell'], ['level' => 'alone', 'area' => 'money'], 1, null],
])->group('agreements-today');
