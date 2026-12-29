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
 * (připomenutí nabídky), když se potká dohoda firmy a dohoda člověka s různou úrovní samostatnosti. Před etapou 2 o oznámení
 * rozhodla úroveň nejkonkrétnější dohody o oblasti: `alone` mlčela, `do_and_tell` dala vědět. Jednu dohodu na jednom rozsahu
 * drží `QuoteFollowUpTest` („připomenutí odejde samo a řemeslník se o něm dozví podle dohody, ledaže je „sama““).
 *
 * Převod `alone` (ADR 0051, scénář 50) musí každý řádek zachovat, včetně push: konkrétnější dohoda dostane výslovné
 * `notify` `alert`, aby nezdědila firemní `log`.
 *
 * | Firma před etapou 2 | Novák před etapou 2 | Před etapou 2 | Po převodu (etapa 2, #2537) |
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

// DRŽÍ i po etapě 2 (#2537): vstupy jsou dohody po převodu (`alone` je `act` a zúžené `notify` `log`; ostatní dohody
// firmy s `alone` mají výslovné `notify` `alert`), výsledky jsou stejné jako před ní.
it('firma a Novák mají o připomínání nabídek různou dohodu: o zprávě i o oznámení rozhodne dohoda Nováka', function (array $company, string $companyNotify, array $person, string $personNotify, int $sent, ?string $card) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, $company, supersedes: $this->agreed[$company['area'] ?? ''] ?? null));
    Rules::agreeInitiatedNotify($this->company, $companyNotify, $company['area'] ?? null);
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $this->novak, Rules::COMPOSED, $person));
    Rules::agreeInitiatedNotify($this->company, $personNotify, $person['area'] ?? null, 'person', $this->novak);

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
    'firma „sama“ a „nedávej vědět“, Novák „sama“ a „dávej vědět“' => [['level' => 'act', 'area' => 'quote_follow_ups'], 'log', ['level' => 'act', 'area' => 'quote_follow_ups'], 'alert', 1, 'notice'],
    'firma „sama“ a „dávej vědět“, Novák „sama“ a „nedávej vědět“' => [['level' => 'act', 'area' => 'quote_follow_ups'], 'alert', ['level' => 'act', 'area' => 'quote_follow_ups'], 'log', 1, null],
    'firma „sama“ a „nedávej vědět“, Novák „zeptej se“' => [['level' => 'act', 'area' => 'quote_follow_ups'], 'log', ['level' => 'ask', 'area' => 'quote_follow_ups'], 'alert', 0, 'approval'],
    'firma „sama“ a „nedávej vědět“ ve všem, Novák „dávej vědět“ jen o nabídkách' => [['level' => 'act'], 'log', ['level' => 'act', 'area' => 'quote_follow_ups'], 'alert', 1, 'notice'],
    'firma „sama“ a „dávej vědět“ ve všem, Novák „nedávej vědět“ o penězích' => [['level' => 'act'], 'alert', ['level' => 'act', 'area' => 'money'], 'log', 1, null],
])->group('agreements-kept');
