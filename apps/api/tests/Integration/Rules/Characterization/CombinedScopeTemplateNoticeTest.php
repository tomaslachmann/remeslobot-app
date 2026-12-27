<?php

use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Company\Membership;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Push\TradesmanPhone;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533): oznámení po zprávě, kterou Bára zahájila sama šablonou
 * (připomenutí nabídky), když se potká dohoda firmy a dohoda člověka s různou úrovní samostatnosti. Dnes o oznámení
 * rozhodne úroveň nejkonkrétnější dohody o oblasti: `alone` mlčí, `do_and_tell` dá vědět. Jednu dohodu na jednom rozsahu
 * drží `QuoteFollowUpTest` („připomenutí odejde samo a řemeslník se o něm dozví podle dohody, ledaže je „sama““).
 *
 * Převod `alone` (ADR 0051, scénář 50) musí každý řádek zachovat, včetně push: konkrétnější dohoda dostane výslovné
 * `notify` `alert`, aby nezdědila firemní `log`.
 *
 * | Firma | Novák | Dnes | Po převodu (etapa 2, #2537) |
 * |---|---|---|---|
 * | `alone` | `do_and_tell` | odejde, oznámení i push | stejně (u Nováka výslovné `notify` `alert`) |
 * | `do_and_tell` | `alone` | odejde, bez oznámení i push | stejně (`act` + `notify` `log` u Nováka) |
 * | `alone` | `ask` | karta s push, nic neodejde | stejně |
 * | `alone` ve všem | `do_and_tell` jen o nabídkách | odejde, oznámení i push | stejně |
 * | `do_and_tell` ve všem | `alone` o penězích (širší oblast) | odejde, bez oznámení i push | stejně |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['company' => $this->company, 'agreed' => $this->agreed, 'novak' => $this->novak, 'room' => $this->room, 'job' => $this->job] = QuoteFollowUps::scene();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

// DRŽÍ i po etapě 2 (#2537): `alone` zaniká a mlčení ponese dohoda `notify`, výsledky níže se změnit nesmí.
it('firma a Novák mají o připomínání nabídek různou úroveň: o zprávě i o oznámení rozhodne dohoda Nováka', function (array $company, array $person, int $sent, ?string $card) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, $company, supersedes: $this->agreed[$company['area'] ?? ''] ?? null));
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, $person));

    $phone = TradesmanPhone::of($this->company->id, CompanyContext::run($this->company->id, fn () => Membership::activeUserIds())[0]);
    QuoteFollowUps::thought($this->company, $this->job, $quote);
    $queued = QuoteFollowUps::sent($this->company, $this->room);
    $notice = $queued === [] ? null : sprintf(app(CustomerPersonas::class)->of($this->company->id)->gender->pick(...TemplateNotice::TEMPLATE_SENT), 'připomenutí nabídky', 'Jan Novák', $queued[0]->body);

    expect($queued)->toHaveCount($sent)
        ->and(QuoteFollowUps::cards($this->company))->toBe(match ($card) {
            'notice' => [['notice', $notice]],
            'approval' => [['approval', 'Zákazníkovi bych poslala tuhle zprávu. Můžu ji poslat?']],
            default => [],
        })
        ->and($phone->buzzed())->toHaveCount($card === null ? 0 : 1);
})->with([
    'firma „sama“, Novák „dej vědět“' => [['level' => 'alone', 'area' => 'quote_follow_ups'], ['level' => 'do_and_tell', 'area' => 'quote_follow_ups'], 1, 'notice'],
    'firma „dej vědět“, Novák „sama“' => [['level' => 'do_and_tell', 'area' => 'quote_follow_ups'], ['level' => 'alone', 'area' => 'quote_follow_ups'], 1, null],
    'firma „sama“, Novák „zeptej se“' => [['level' => 'alone', 'area' => 'quote_follow_ups'], ['level' => 'ask', 'area' => 'quote_follow_ups'], 0, 'approval'],
    'firma „sama“ ve všem, Novák „dej vědět“ jen o nabídkách' => [['level' => 'alone'], ['level' => 'do_and_tell', 'area' => 'quote_follow_ups'], 1, 'notice'],
    'firma „dej vědět“ ve všem, Novák „sama“ o penězích' => [['level' => 'do_and_tell'], ['level' => 'alone', 'area' => 'money'], 1, null],
])->group('agreements-kept');
