<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\RenameCompany;
use App\Domain\Company\Company;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\Kinds\AppAction\AppActionEntries;
use App\Domain\Events\EventLog;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Events\TellsConversation;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Users\AccessTokens;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Users\SignIns;

/*
 * Registrace a ukázková data jednají za řemeslníka, ale jeho úkon v aplikaci to není (#2201): události nesou
 * `direct = false` a s přihlášeným typem nevznikne záznam v rozhovoru. Požadavek z aplikace je přímý dál.
 */

/** Dvojník skutečného typu, který se k rozhovoru přihlásil a o každé události něco řekne. */
final readonly class ToldRealEvent implements TellsConversation
{
    public function __construct(private string $name) {}

    public function name(): string
    {
        return $this->name;
    }

    public function version(): int
    {
        return 1;
    }

    public function aggregate(): string
    {
        return 'test';
    }

    public function payload(): array
    {
        return [];
    }

    public function toldFacts(array $events): array
    {
        return array_fill_keys(array_map(fn (StoredEvent $event) => $event->id, $events), ['action' => 'told']);
    }
}

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 08:15', 'UTC'));
    $this->phone = SignIns::freshPhone();
});

/** Přihlášení novým telefonem v prostředí `$environment`; `local` založí i ukázková data. */
function registeredIn(mixed $test, string $environment): void
{
    app()->instance('env', $environment);
    $test->token = (string) SignIns::phone($test, $test->phone)->assertCreated()->json('token');
    app()->instance('env', 'testing');
    $test->user = (string) app(AccessTokens::class)->userId($test->token);
    $test->company = (string) $test->withToken($test->token)->getJson('/api/me')->assertOk()->json('companies.0.id');
}

/** @return list<StoredEvent> události firmy, které způsobil řemeslník */
function tradesmanEvents(string $company): array
{
    return CompanyContext::run($company, fn () => array_values(array_map(
        fn (mixed $seq) => app(EventLog::class)->find((int) $seq),
        DB::table('domain_events')->where('actor_kind', 'tradesman')->orderBy('seq')->pluck('seq')->all(),
    )));
}

/**
 * Události projdou konzumentem, jako by se k rozhovoru přihlásily všechny jejich typy.
 *
 * @param  list<StoredEvent>  $events
 * @return int kolik úkonů v aplikaci má pak rozhovor
 */
function appActionsFrom(string $company, array $events): int
{
    $types = new EventTypes(array_map(fn (string $name) => new ToldRealEvent($name), array_values(array_unique(array_column($events, 'type')))));
    $consumer = new AppActionEntries(app(Conversation::class), $types);
    CompanyContext::run($company, function () use ($consumer, $events) {
        foreach ($events as $event) {
            $consumer->handle($event);
        }
    });

    return DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $company)->where('kind', 'app_action')->count();
}

it('registrace ani ukázková data nejsou úkon řemeslníka v aplikaci', function (string $environment, array $expected) {
    registeredIn($this, $environment);
    $events = tradesmanEvents($this->company);

    expect(array_column($events, 'type'))->toContain(...$expected)
        ->and(array_unique(array_column($events, 'actorId')))->toBe([$this->user])
        ->and(array_unique(array_column($events, 'direct')))->toBe([false])
        ->and(appActionsFrom($this->company, $events))->toBe(0);
})->with([
    'skutečná registrace' => ['testing', ['company.created', 'member.added', 'member.accepted', 'subscription.started', 'rule.agreed']],
    'registrace s ukázkou' => ['local', ['company.created', 'rule.agreed', 'company.renamed', 'company.trade_and_region_changed', 'member.home_base_changed', 'price_list_item.added', 'price_list_item.confirmed', 'appointment.agreed']],
]);

it('demo:seed není úkon řemeslníka v aplikaci, ani když doplní výchozí dohody', function () {
    // Firma z doby před výchozími dohodami: registrace jí žádnou nezapíše.
    app()->instance(DefaultAgreements::class, new DefaultAgreements(new RuleKinds([])));
    registeredIn($this, 'testing');
    app()->forgetInstance(DefaultAgreements::class);
    $before = array_column(tradesmanEvents($this->company), 'type');

    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    app()->instance('env', 'testing');
    $events = tradesmanEvents($this->company);

    expect($before)->not->toContain('rule.agreed')
        ->and(array_column($events, 'type'))->toContain('rule.agreed', 'company.renamed', 'appointment.agreed')
        ->and(array_unique(array_column($events, 'direct')))->toBe([false])
        ->and(appActionsFrom($this->company, $events))->toBe(0);
});

it('co po registraci udělá řemeslník sám, je přímý úkon a záznam dostane', function () {
    registeredIn($this, 'testing');
    $registered = count(tradesmanEvents($this->company));
    $version = CompanyContext::run($this->company, fn () => Company::current()->version);
    expect(app(Actions::class)->run(Actor::tradesman($this->company, $this->user), new RenameCompany('Podlahy Hájková', $version))->ok())->toBeTrue();
    $events = tradesmanEvents($this->company);

    expect(array_column(array_slice($events, $registered), 'direct', 'type'))->toBe(['company.renamed' => true])
        ->and(appActionsFrom($this->company, $events))->toBe(1);
});

it('zápis z aplikace přes HTTP zůstává přímý', function () {
    registeredIn($this, 'testing');
    $registered = count(tradesmanEvents($this->company));
    $this->withToken($this->token)->putJson("/api/companies/{$this->company}/conversation/messages/".Str::uuid7(), ['text' => 'Ahoj.'])->assertOk();

    expect(array_column(array_slice(tradesmanEvents($this->company), $registered), 'direct', 'type'))->toBe(['conversation.entry_added' => true]);
});
