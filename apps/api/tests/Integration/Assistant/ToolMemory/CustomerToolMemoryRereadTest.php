<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\CheckedText\CheckedText;
use App\Domain\Assistant\Tools\FreeSlots\FreeSlotsTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Kalendář ve druhé zprávě zákazníka (#1723): opora je jen z tohoto tahu, paměť nástrojů (#1662) ji nedává. Nález
 * vede Báru k novému čtení, ne k vypuštění věty, a po novém čtení odpověď projde. Rozhodnutí zakladatele 1. 12. 2026:
 * „Ano, jako u peněz (Doporučeno)“. Fake je slepý: id oken bere z bloku paměti nebo z výsledku nového čtení.
 * „Teď“ je pondělí 9. 11. 2026 10:00, pracovní doba Po–Pá 8–16 (`Appointments`).
 */

uses(CleanDatabase::class);

const REREAD_PHONE = '777123456';

const REREAD_WEDNESDAY_TEN = '2026-11-11T10:00:00+01:00';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    TimeTravel::to($this, '2026-11-09 10:00');
    $this->scene = Appointments::scene(phone: REREAD_PHONE);
    Turns::drainEvents();
    GrantedAreas::install(true, onlyFor: $this->scene->customerId, onlyType: FreeWindowClaim::class);
    // První zpráva: výpis volných oken na středu a čtvrtek, pak text (tah skončí zálohou předání).
    $first = Rooms::sms($this->scene->company, REREAD_PHONE, 'Šlo by zaměření tento týden?');
    $this->room = (string) $first->roomId;
    ToolMemories::customerWrites($this->scene->company, $first,
        Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-12'], id: 'call_slots'),
    );
    TimeTravel::to($this, '2026-11-09 10:04');
    // Co po první zprávě odešlo a co se předalo (záloha): druhá zpráva přidá jen svou odpověď a žádné předání.
    $this->sentBefore = count(Turns::outbound($this->scene->company, $this->room));
    $this->handoffsBefore = count(Turns::handoffs($this->scene->company));
    // Středu v 10 si mezi zprávami podrží jiný zákazník.
    $other = $this->scene->otherCustomer();
    $other->held($other->customer(), Appointments::slot('2026-11-11 10:00'));
    $this->reread = Reply::withToolCall(FreeSlotsTool::NAME, ['kind' => 'survey', 'from' => '2026-11-11', 'to' => '2026-11-11'], id: 'call_reread');
});

afterEach(fn () => Turns::repairInserts());

/** Okna z výsledku posledního čtení v tahu. */
function rereadWindows(Prompt $prompt): array
{
    return json_decode(ReplyTurns::lastResult($prompt), true, flags: JSON_THROW_ON_ERROR)['body']['windows'];
}

/** Odpověď s prvním oknem nového čtení celým. */
function rereadOffer(string $id): Closure
{
    return fn (Prompt $prompt) => ReplyTurns::call('Ve středu v 10 už to nejde, můžu nabídnout {claim:1}.', [['kind' => 'free_window', 'window_id' => rereadWindows($prompt)[0]['id'], 'starts_at' => []]], $id);
}

it('věta o čase bez čtení v tahu: nález vede k novému čtení, po něm odpověď projde a kontrola má calendar_checked', function () {
    $model = ToolMemories::customerSays($this->scene->company, REREAD_PHONE, 'A ve středu v 10?',
        ReplyTurns::call('Ve středu v 10 už to nejde.'), ReplyTurns::checkFinds('Ve středu v 10 už to nejde'),
        $this->reread, rereadOffer('call_second'), ReplyTurns::checkPasses(),
    );
    $checks = ReplyTurns::checkCalls($model);
    $calendar = fn (Prompt $check) => array_values(array_filter(ReplyTurns::checkInput($check)['facts'], fn (array $fact) => $fact['kind'] === ClaimCheck::CALENDAR_CHECKED));
    $outbound = array_slice(array_column(Turns::outbound($this->scene->company, $this->room), 'body'), $this->sentBefore);

    expect(ReplyTurns::results($model)[0][0])->toEndWith(CheckedText::REREAD)
        ->and($checks)->toHaveCount(2)
        ->and($calendar($checks[0]))->toBe([])
        ->and($calendar($checks[1])[0]['content']['days'])->toBe([['from' => '2026-11-11', 'to' => '2026-11-11']])
        ->and($outbound)->toHaveCount(1)
        ->and($outbound[0])->toStartWith('Ve středu v 10 už to nejde, můžu nabídnout ve středu 11. listopadu')
        ->and(Turns::handoffs($this->scene->company))->toHaveCount($this->handoffsBefore);
});

it('okno z paměti si mezitím podržel jiný zákazník: nové čtení ho nevrátí a z paměti neodejde', function () {
    $windows = null;
    $model = ToolMemories::customerSays($this->scene->company, REREAD_PHONE, 'A ve středu v 10?',
        // Čas z okna v paměti: kód ho ověří proti kalendáři a neodejde.
        fn (Prompt $prompt) => ReplyTurns::call('Ano, {claim:1}.', [['kind' => 'free_window', 'window_id' => json_decode(ToolMemories::remembered($prompt, FreeSlotsTool::NAME)['result'], true, flags: JSON_THROW_ON_ERROR)['body']['windows'][0]['id'], 'starts_at' => [REREAD_WEDNESDAY_TEN]]]),
        $this->reread,
        function (Prompt $prompt) use (&$windows) {
            $windows = rereadWindows($prompt);

            return rereadOffer('call_second')($prompt);
        },
        ReplyTurns::checkPasses(),
    );
    $ten = Appointments::slot('2026-11-11 10:00');
    $covers = array_filter($windows ?? [], fn (array $window) => Appointments::at($window['starts_at'])->lte($ten->start) && Appointments::at($window['ends_at'])->gte($ten->end));
    $outbound = array_slice(array_column(Turns::outbound($this->scene->company, $this->room), 'body'), $this->sentBefore);

    expect(ReplyTurns::results($model)[0][0])->toContain(FreeWindowClaim::TAKEN)
        ->and($windows)->not->toBe([])
        ->and($covers)->toBe([])
        ->and($outbound)->toHaveCount(1)
        ->and($outbound[0])->not->toContain('v 10:00');
});
