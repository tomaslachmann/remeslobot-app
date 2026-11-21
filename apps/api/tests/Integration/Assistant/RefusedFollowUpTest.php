<?php

use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;

/*
 * Odpověď řemeslníka zákazníkovi se zákazem kontaktu (#1038 část 2; rozhodnutí orchestrátora 21. 11. 2026 podle volby
 * zakladatele z 12. 11. „Bára odpoví, zákaz trvá“): na otázku, kterou zákazník položil sám, mu Bára odpověď řemeslníka
 * předá navazujícím tahem s původem `reply`, po zavření předání i po ťuknutí na kartu. Zahajované zprávy, šablona
 * předání a připomínky se dál neposílají (`ContactRefusalTest`, `RefuseContactToolTest`). Přes šev: tah řemeslníka
 * s `close_handoff`, konzumenti událostí, job tahu pro zákazníka s fake modelem.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->company = $this->scene->company;
});

function refusedFollowUpRoom(Company $company, string $room): void
{
    $person = (string) CompanyContext::run($company->id, fn () => RoomCustomer::of($room));

    expect(CompanyActions::run($company, new SetContactRefusal($person, true))->ok())->toBeTrue();
}

it('zavření předání u zákazníka se zákazem: navazující tah mu odpověď řemeslníka předá', function () {
    $room = FollowUpTurns::room($this->company);
    $handoff = FollowUpTurns::handoff($this->company, $room);
    refusedFollowUpRoom($this->company, $room);

    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Řemeslník si to projde a ozve se vám.'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($this->company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, 'Řemeslník si to projde a ozve se vám.'])
        ->and(array_column(FollowUpTurns::turns($this->company), 'state'))->toBe(['done']);
});

it('ťuknutí na kartu u zákazníka se zákazem: odpověď na jeho otázku odejde a řemeslník žádnou zprávu o nepředání nedostane', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);
    refusedFollowUpRoom($this->company, $room);

    CardAnswers::answer($this->scene, $card, ['option' => CardAnswers::OPTION]);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($this->company, $room))->toBe([...$before, CardAnswers::REPLY])
        ->and(CardAnswers::notices($this->company))->toBe([]);
});
