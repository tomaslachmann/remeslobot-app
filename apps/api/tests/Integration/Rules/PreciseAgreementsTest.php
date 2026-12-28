<?php

use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Assistant\Tools\WriteCustomer\InitiatedText;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Přesnější dohoda vyhraje i mezi druhy (#2537, ADR 0051 invariant 6) mimo samotné rozhodnutí: co o tom ví model
 * a že vlastní text nese stejnou oblast na každé cestě. Rozhodnutí samo drží `PrecisionTest` (bez databáze) a
 * `CrossingAgreementsTest` (scénář 34 přes nástroj, kartu i frontu).
 *
 * | situace | výsledek |
 * |---|---|
 * | firma „o penězích sama nepiš“, u Nováka „nabídky připomínej sama“ | přehled pro model u Nováka: nabídky smí sama a zakázané nejsou, peníze zakázané jsou; u jiného zákazníka zakázané obojí |
 * | totéž, obě dohody pro celou firmu a zákaz řečený později | zakázané obojí (poslední slovo) |
 * | oblast vlastního textu ve frontě a na kartě | táž, kterou typ zprávy deklaruje pro nástroj |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->forModel = fn (RuleTarget $target): array => CompanyContext::run($this->scene->company->id, fn (): array => app(AutonomyRules::class)->forModel($target));
});

afterEach(fn () => HoldTurns::repair());

it('přehled pro model: oblast, kde zákaz pro celou firmu přebíjí přesnější dohoda zákazníka, zakázaná není; jinde a u jiných zákazníků zákaz platí', function () {
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));
    $other = People::create($this->scene->company, 'Jana Dvořáková', '+420777000222');

    $novak = ($this->forModel)(Rules::customer($this->scene->customerId));
    $dvorakova = ($this->forModel)(Rules::customer($other));

    expect($novak['never_initiate'] ?? [])->toContain('money')->not->toContain('quote_follow_ups')
        ->and(array_column($novak['autonomy'], 'area'))->toContain('quote_follow_ups')
        ->and($dvorakova['never_initiate'] ?? [])->toContain('money')->toContain('quote_follow_ups')
        ->and(array_column($dvorakova['autonomy'], 'area'))->not->toContain('quote_follow_ups');
});

it('přehled pro model: na témž rozsahu platí poslední slovo, zákaz řečený po povolení užší oblasti ji drží', function () {
    Rules::id(Rules::agree($this->scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups']));
    $this->travel(1)->minutes();
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money']));

    $overview = ($this->forModel)(new RuleTarget);

    expect($overview['never_initiate'] ?? [])->toContain('money')->toContain('quote_follow_ups')
        ->and(array_column($overview['autonomy'], 'area'))->not->toContain('quote_follow_ups');
});

// Fronta a schválení karty skládají úkon vlastního textu bez typu zprávy: oblast musí být táž, kterou typ deklaruje
// pro nástroj, jinak by přesnější dohoda zprávu v nástroji pustila a fronta ji zastavila (nebo obráceně).
it('vlastní text má ve frontě a na kartě tutéž oblast, kterou jeho typ deklaruje pro nástroj', function () {
    expect(app(ActionAreas::class)->of(InitiatedText::class)?->name())->toBe(app(TemplateAreas::class)->ownTexts())->not->toBeNull();
});
