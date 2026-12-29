<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\Notify\NotifyKind;
use App\Domain\Rules\RuleTarget;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Dohoda o komunikaci `notify` větou řemeslníka (ADR 0051, #2537; review kolo 1, S3), celá cesta přes šev tahu s fake
 * modelem: řemeslník řekne větu, Bára zavolá `propose_rule` s druhem `notify`, karta nese kanonickou větu z druhu, po
 * „ano“ dohoda platí s oblastí uloženou jako `topic` a oznámení o úkonu z brány se podle ní řídí.
 *
 * | Věta řemeslníka | Parametry od Báry | Karta | Po „ano“ |
 * |---|---|---|---|
 * | „O termínech mi nedávej vědět.“ | `mode` `log`, `about` `appointments` | „O termínech mi nedávej vědět.“ | termín z brány je domluvený bez oznámení |
 * | „O zprávách o termínech, co píšeš sama, mi nedávej vědět.“ | navíc `initiated_only` | „O zprávách o termínech, které zákazníkům píšeš sama, mi nedávej vědět.“ | termín z brány oznámení má; zpráva zahájená Bárou jen deník |
 *
 * Že model větu převede na správné parametry (a zúžení pozná), měří eval (TODO(#746)).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    // Řemeslník řekne `$said`, Bára navrhne dohodu o komunikaci s `$params` a řemeslník kartu schválí; vrátí text karty.
    $this->agree = function (string $said, array $params): string {
        TradesmanTurns::ask($this->scene, $said, [
            Reply::withToolCall(ProposeRuleTool::NAME, ['about_price_or_discount' => false, 'kind' => NotifyKind::NAME, 'sentence' => $said, 'scope' => 'company', 'params' => $params], id: 'call_rule'),
            Reply::withText('Potvrď to na kartě.'),
        ]);
        Turns::drainEvents();
        $card = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [AgreeRuleCommand::NAME])->sole());
        Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
        Turns::drainEvents();

        return json_decode($card->payload, true)['text'];
    };
    // Zákazník si v rozhovoru vybere termín a Bára ho podrží; vrátí oznámení, která z toho řemeslník dostal.
    $this->hold = function (): array {
        Proposals::registerTestModules();
        Turns::registerTestModules();
        Queue::fake();
        HoldTurns::turn($this->scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $this->scene->jobId));

        return array_values(array_filter(HoldTurns::otherProposals($this->scene), fn (array $proposal): bool => $proposal[0] === 'notice'));
    };
    $this->agreed = fn (): array => Rules::inEffect($this->scene->company, NotifyKind::NAME, new RuleTarget)?->params ?? [];
});

afterEach(fn () => HoldTurns::repair());

it('„O termínech mi nedávej vědět“: karta s větou druhu, po „ano“ platí pro oblast a termín z brány se domluví bez oznámení', function () {
    $card = ($this->agree)('O termínech mi nedávej vědět.', ['mode' => 'log', 'about' => 'appointments']);

    $notices = ($this->hold)();

    expect($card)->toBe('Mám se tím řídit? „O termínech mi nedávej vědět.“ Platí pro: celá firma.')
        ->and(($this->agreed)())->toEqual(['mode' => 'log', 'topic' => 'appointments'])
        ->and(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and(Turns::steps($this->scene->company))->toContain('gate_decision:execute_and_notify')
        ->and($notices)->toBe([]);
});

it('zúžení od Báry: dohoda jen o zprávách, které zahajuje sama, termín z brány oznámí dál', function () {
    $card = ($this->agree)('O zprávách o termínech, co píšeš zákazníkům sama, mi nedávej vědět.', ['mode' => 'log', 'about' => 'appointments', 'initiated_only' => true]);

    $notices = ($this->hold)();

    $message = CompanyContext::run($this->scene->company->id, fn () => app(Authorization::class)->decide(Act::initiatedMessage('appointments', null, false, $this->scene->customerId)));
    expect($card)->toBe('Mám se tím řídit? „O zprávách o termínech, které zákazníkům píšeš sama, mi nedávej vědět.“ Platí pro: celá firma.')
        ->and(($this->agreed)())->toEqual(['mode' => 'log', 'topic' => 'appointments', 'initiated_only' => true])
        ->and(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed)
        ->and($notices)->toHaveCount(1)
        ->and($message->inform)->toBe(Inform::Log);
});
