<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;
use App\Domain\Geocoding\AddressCandidate;
use App\Domain\Geocoding\Drivers\Fake\FakeGeocoding;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Risk\GrantedAreas;

/*
 * Průchod nástroji zákazníka s pamětí nástrojů (#1668): id z bloku paměti v dalším tahu bez nového čtení, a když
 * záznam mezi tahy zastaral, rada se jménem čtecího nástroje místo konce tahu. Odvozený fake: id bere jen z bloku
 * paměti v promptu. Volné okno a nabídku míst bez změny mezi tahy hlídá `CustomerToolMemoryTest`, hranice mezi
 * zákazníky a režimy `CustomerToolMemoryBoundaryTest`. „Teď“ je pondělí 9. 11. 2026 10:00 (`Appointments`).
 */

uses(CleanDatabase::class);

const CUSTOMER_TOOLS_PHONE = '603456789';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    TimeTravel::to($this, '2026-11-09 10:00');
    $this->scene = Appointments::scene(phone: CUSTOMER_TOOLS_PHONE);
    Turns::drainEvents();
    $this->says = fn (string $said, Reply|Closure ...$replies) => ToolMemories::customerSays($this->scene->company, CUSTOMER_TOOLS_PHONE, $said, ...$replies);
    $this->sent = fn (): array => array_column(Turns::outbound($this->scene->company, HoldTurns::room($this->scene)), 'body');
});

afterEach(fn () => Turns::repairInserts());

/** Odeslaná nabídka u zakázky scény. */
function customerToolsQuote(Appointments $scene): string
{
    $id = CompanyActions::run($scene->company, new CreateQuote($scene->jobId, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($scene->company, SendQuote::direct($id, 1))->ok())->toBeTrue();

    return $id;
}

/** Id první nabídky z výsledku `get_job_details` v bloku paměti promptu. */
function customerToolsRememberedQuote(Prompt $prompt): string
{
    return json_decode(ToolMemories::remembered($prompt, JobDetailsTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['quotes'][0]['id'];
}

it('„platí ta nabídka?“: tvrzení quote s quote_id z bloku, bez nového čtení zakázky', function () {
    customerToolsQuote($this->scene);
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: QuoteClaim::class);
    ($this->says)('Přišla mi od vás nabídka na podlahu.', Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => $this->scene->jobId], id: 'call_job'));
    TimeTravel::to($this, '2026-11-09 10:04');

    ($this->says)('Platí ta nabídka ještě?',
        fn (Prompt $prompt) => ReplyTurns::call('Ano, nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => customerToolsRememberedQuote($prompt)]]),
        ReplyTurns::checkPasses(),
    );

    expect(array_column(ToolMemories::records($this->scene->company), 'tool_name'))->toBe([JobDetailsTool::NAME])
        ->and(($this->sent)())->toContain('Ano, nabídka vychází na 7 000 Kč s platností do 5. prosince.');
});

it('nabídka z paměti mezitím odmítnutá: rada se jménem get_job_details, tah pokračuje a zákazník dostane odpověď', function () {
    $quote = customerToolsQuote($this->scene);
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: QuoteClaim::class);
    ($this->says)('Přišla mi od vás nabídka na podlahu.', Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => $this->scene->jobId], id: 'call_job'));
    Quotes::setState($this->scene->company, $quote, Quote::DECLINED);
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ($this->says)('Platí ta nabídka ještě?',
        fn (Prompt $prompt) => ReplyTurns::call('Ano, nabídka vychází na {claim:1}.', [['kind' => 'quote', 'quote_id' => customerToolsRememberedQuote($prompt)]]),
        ReplyTurns::call('Kterou nabídku myslíte?', [], 'call_second'),
        ReplyTurns::checkPasses(),
    );

    expect(ReplyTurns::results($model)[0])->toBe([QuoteClaim::UNKNOWN, true])
        ->and(array_slice(($this->sent)(), -1))->toBe(['Kterou nabídku myslíte?']);
});

it('okno z paměti se mezi tahy obsadilo: rada se jménem list_free_slots, tah pokračuje a zákazník dostane odpověď', function () {
    ToolMemories::customerSays($this->scene->company, CUSTOMER_TOOLS_PHONE, 'Kdy byste mohli přijít na zaměření?',
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'));
    $this->scene->calendarRow('busy_times', ['source' => 'said', 'during' => '[2026-11-11 09:30+01,2026-11-11 11:00+01)']);
    TimeTravel::to($this, '2026-11-09 10:04');
    GrantedAreas::install(true);

    $model = ($this->says)('A šlo by to ve středu v 10?',
        function (Prompt $prompt) {
            $windows = json_decode(ToolMemories::remembered($prompt, FreeSlotsTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['windows'];

            return ReplyTurns::call('Ano, {claim:1}.', [['kind' => 'free_window', 'window_id' => $windows[0]['id'], 'starts_at' => ['2026-11-11T10:00:00+01:00']]]);
        },
        ReplyTurns::call('Který jiný den by se vám hodil?', [], 'call_second'),
        ReplyTurns::checkPasses(),
    );

    expect(ReplyTurns::results($model)[0][0])->toContain(FreeWindowClaim::TAKEN)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(array_slice(($this->sent)(), -1))->toBe(['Který jiný den by se vám hodil?']);
});

it('nabídka míst z paměti mezitím nahrazená jinou adresou: place_id neprojde, chyba řekne, jak dostat aktuální nabídku', function () {
    app(FakeGeocoding::class)->offer('Lipová 4', new AddressCandidate('ChIJplaceLipova4Pardubice', 'Lipová 4, 530 02 Pardubice, Česko'), new AddressCandidate('ChIJplaceLipova4Chrudim', 'Lipová 4, 537 01 Chrudim, Česko'));
    ($this->says)('Bydlím v Lipové 4.', Reply::withToolCall(SaveJobAddressTool::NAME, ['address' => 'Lipová 4'], id: 'call_address'));
    CompanyActions::run($this->scene->company, new SetJobSite($this->scene->jobId, 'Topolová 9', offeredPlaceIds: ['ChIJplaceTopolova9Hradec']));
    TimeTravel::to($this, '2026-11-09 10:04');

    $model = ($this->says)('Ta druhá.',
        function (Prompt $prompt) {
            $result = ToolMemories::remembered($prompt, SaveJobAddressTool::NAME)['result'];
            preg_match_all('~\(place_id ([^)]+)\)~', $result, $places);

            return Reply::withToolCall(SaveJobAddressTool::NAME, ['place_id' => $places[1][1]], id: 'call_confirm');
        },
        ReplyTurns::call('Pošlete mi prosím adresu ještě jednou celou?', [], 'call_reply'),
        ReplyTurns::checkPasses(),
    );

    expect(ReplyTurns::results($model)[0][0])->toContain('nikdo nenabídl')->toContain(SaveJobAddressTool::CONFIRM_ONLY_OFFERED)
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(Jobs::load($this->scene->company, $this->scene->jobId)->site()?->placeId)->toBeNull()
        ->and(array_slice(($this->sent)(), -1))->toBe(['Pošlete mi prosím adresu ještě jednou celou?']);
});
