<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\DocumentsWithoutJob\DocumentsWithoutJobTool;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Assistant\Tools\OpenJobs\OpenJobsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Geocoding\GeocodedPlace;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Location\GeoPoint;
use App\Domain\People\Actions\NamePerson;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Routing\Drivers\Fake\FakeRouting;
use App\Domain\Routing\DrivingRoute;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Risk\GrantedAreas;

/*
 * Velikosti běžných výsledků zákazníka proti stropům paměti nástrojů (#1715, rodič #1492): týden volných oken
 * s dojezdem (šest oken, asi 1 900 znaků: za dřívějšího stropu 1 500 značka), detail zakázky s termínem, dvěma nabídkami
 * a dvěma fakturami, otevřené zakázky. Test porovná délku uloženého výsledku s `CustomerToolMemory::policy()`
 * a ve druhé zprávě použije `window_id` z paměti, bez nového čtení kalendáře. „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník si vybírá z volných oken nabídnutých v minulé zprávě | okno z paměti, kalendář se nečte znovu |
 * | detail zakázky, otevřené zakázky | výsledek se vejde do stropu jednoho výsledku |
 * | víc dokladů bez zakázky, než nástroj vypíše | posledních `MAX_LISTED` s větou, výsledek se vejde do stropu (#1919) |
 * | měsíc oken (31 dní) | výsledek je nad stropem, v paměti značka |
 */

uses(CleanDatabase::class);

const CUSTOMER_SIZES_PHONE = '603456789';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    TimeTravel::to($this, '2026-11-09 10:00');
    $scene = Appointments::scene(phone: CUSTOMER_SIZES_PHONE);
    Turns::drainEvents();
    People::run($scene->company, new NamePerson($scene->customerId, 'Jana Nováková', ['short_name' => 'Jana', 'initial' => 'J', 'genitive' => 'Jany', 'dative' => 'Janě', 'accusative' => 'Janu', 'instrumental' => 'Janou']));
    // Zákazník v Praze, ostatní zákazníci v Plzni se zaměřením v několika dnech týdne: okna počítají s dojezdem.
    $prague = new GeoPoint(50.0875, 14.4213);
    $pilsen = new GeoPoint(49.7384, 13.3736);
    $site = function (Appointments $who, string $placeId, GeoPoint $point): void {
        Appointments::ok(Jobs::run($who->company, new SetJobSite($who->jobId, "Adresa {$placeId}", offeredPlaceIds: [$placeId])));
        Appointments::ok(Jobs::run($who->company, new SetJobSite($who->jobId, null, $placeId)));
        app(FakeGeocoding::class)->add(new GeocodedPlace($placeId, "Adresa {$placeId}", null, null, null, null, 'CZ', $point));
    };
    $site($scene, 'place-prague', $prague);
    app(FakeRouting::class)->answer($prague, $pilsen, DrivingRoute::found(3600, 93000));
    app(FakeRouting::class)->answer($pilsen, $prague, DrivingRoute::found(3600, 93000));
    foreach (['2026-11-10 09:00', '2026-11-11 09:00', '2026-11-11 13:00', '2026-11-12 10:00', '2026-11-13 14:00'] as $i => $at) {
        $other = $scene->otherCustomer('60211100'.$i);
        $site($other, 'place-other'.$i, $pilsen);
        $other->agreed(Appointments::slot($at));
    }
    $scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-12 14:00+01,2026-11-12 15:30+01)']);
    // Zakázka zákazníka: termín, dvě odeslané nabídky a dvě vystavené faktury; k tomu dvě další otevřené zakázky.
    foreach (['Pokládka vinylu v obýváku a chodbě včetně lišt', 'Broušení a lakování parket'] as $name) {
        $quote = CompanyActions::run($scene->company, new CreateQuote($scene->jobId, Quotes::content($name)))->data['quote_id'];
        Quotes::run($scene->company, SendQuote::direct($quote, 1));
    }
    $scene->agreed(Appointments::slot('2026-11-16 08:00'));
    foreach ([1, 2] as $ignored) {
        DocumentDrafts::issue($scene->company, DocumentDrafts::create($scene->company, job: $scene->jobId));
    }
    Jobs::create($scene->company, $scene->customerId, 'Kuchyň Nováková', 'Lipová 4, Praha');
    Jobs::create($scene->company, $scene->customerId, 'Schodiště', 'Topolová 9, Hradec Králové');
    TimeTravel::to($this, '2026-11-09 10:00');
    $this->scene = $scene;
    $this->says = fn (string $said, Reply|Closure ...$replies) => ToolMemories::customerSays($scene->company, CUSTOMER_SIZES_PHONE, $said, ...$replies);
    $this->week = fn () => ($this->says)('Kdy můžete přijít?', Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-09', 'to' => '2026-11-15', 'job_id' => $scene->jobId], id: 'call_week'));
});

afterEach(fn () => Turns::repairInserts());

it('týden oken s dojezdem, pak výběr jednoho: tvrzení free_window s window_id z paměti, bez nového čtení kalendáře', function () {
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: FreeWindowClaim::class);
    ($this->week)();
    [$week] = ToolMemories::records($this->scene->company);
    TimeTravel::to($this, '2026-11-09 10:04');
    $picked = null;

    ($this->says)('Ve čtvrtek ráno?',
        function (Prompt $prompt) use (&$picked) {
            $windows = json_decode(ToolMemories::remembered($prompt, FreeSlotsTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['windows'];
            $picked = array_values(array_filter($windows, fn (array $window) => str_starts_with($window['starts_at'], '2026-11-12T08:00')))[0];

            return ReplyTurns::call('Ano, {claim:1}.', [['kind' => 'free_window', 'window_id' => $picked['id'], 'starts_at' => ['2026-11-12T08:00:00+01:00']]]);
        },
        ReplyTurns::checkPasses(),
    );

    expect(mb_strlen($week->result))->toBeGreaterThan(1500)->toBeLessThanOrEqual(customerResultChars())
        ->and($picked)->not->toBeNull()
        ->and(array_column(ToolMemories::records($this->scene->company), 'tool_name'))->toBe([FreeSlotsTool::NAME]);
});

it('detail zakázky a otevřené zakázky se vejdou do stropu jednoho výsledku', function () {
    ($this->says)('Jak to vypadá se zakázkou?', Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => $this->scene->jobId], id: 'call_job'), Reply::withToolCall(OpenJobsTool::NAME, [], id: 'call_open'));

    $records = ToolMemories::records($this->scene->company);

    expect(array_column($records, 'tool_name'))->toBe([JobDetailsTool::NAME, OpenJobsTool::NAME]);
    foreach ($records as $record) {
        expect(mb_strlen($record->result))->toBeLessThanOrEqual(customerResultChars());
    }
});

it('doklady bez zakázky nad mez výpisu: posledních MAX_LISTED s větou a výsledek se vejde do stropu jednoho výsledku', function () {
    $company = $this->scene->company;
    foreach (range(0, DocumentsWithoutJobTool::MAX_LISTED) as $ignored) {
        $id = DocumentDrafts::create($company, job: $this->scene->jobId);
        DocumentDrafts::issue($company, $id);
        PersonDocuments::move($company, $id, $this->scene->customerId);
    }

    ($this->says)('Jaké mám faktury?', Reply::withToolCall(DocumentsWithoutJobTool::NAME, [], id: 'call_documents'));
    [$record] = ToolMemories::records($company);
    $body = json_decode($record->result, true, flags: JSON_THROW_ON_ERROR)['body'];

    expect($record->tool_name)->toBe(DocumentsWithoutJobTool::NAME)
        ->and(mb_strlen($record->result))->toBeLessThanOrEqual(customerResultChars())
        ->and($body['documents'])->toHaveCount(DocumentsWithoutJobTool::MAX_LISTED)
        ->and($body['note'])->toBe(DocumentsWithoutJobTool::MORE);
});

it('měsíc oken je nad stropem jednoho výsledku: v paměti značka', function () {
    ($this->says)('A za celý měsíc?', Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-09', 'to' => '2026-12-09', 'job_id' => $this->scene->jobId], id: 'call_month'));
    [$record] = ToolMemories::records($this->scene->company);
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ($this->says)('A teď?');

    expect(mb_strlen($record->result))->toBeGreaterThan(customerResultChars())
        ->and(ToolMemories::system($model))->toContain('list_free_slots {', 'výsledek už nemáš');
});

/** Strop jednoho výsledku v paměti zákazníka. */
function customerResultChars(): int
{
    return app(TurnModes::class)->of(AssistantMode::Customer)->toolMemory()->resultChars;
}
