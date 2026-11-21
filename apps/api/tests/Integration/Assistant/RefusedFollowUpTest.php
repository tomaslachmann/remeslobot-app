<?php

use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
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
use Tests\Support\People;

/*
 * Odpověď řemeslníka zákazníkovi se zákazem kontaktu (#1038 část 2): o tu zprávu si zákazník neřekl, takže ji Bára
 * sama nepředá. Navazující tah nevznikne (ani po zavření předání, ani po ťuknutí na kartu) a řemeslník se dozví, že se
 * má zákazníkovi ozvat sám. Přes šev: tah řemeslníka s `close_handoff`, konzumenti událostí, job tahu pro zákazníka.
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

it('zavření předání u zákazníka se zákazem: tah se nespustí a Bára řekne řemeslníkovi, ať se ozve sám', function () {
    People::create($this->company, 'Jana Nováková', '+420602111222');
    $room = FollowUpTurns::room($this->company);
    $handoff = FollowUpTurns::handoff($this->company, $room);
    refusedFollowUpRoom($this->company, $room);

    $result = FollowUpTurns::close($this->scene, $handoff);

    expect($result)->toBe(CloseHandoffTool::blockedFor('Jana Nováková', CustomerFollowUp::REFUSED))
        ->and(FollowUpTurns::turns($this->company))->toBe([]);
    FollowUpTurns::assertNoJob();
});

it('zákaz až po zavření: tah bez modelu, zákazník nic dalšího nedostane a řemeslník ví, že se k němu nic nedostalo', function () {
    $room = FollowUpTurns::room($this->company);
    FollowUpTurns::close($this->scene, FollowUpTurns::handoff($this->company, $room), FollowUpTurns::PLAIN);
    $job = FollowUpTurns::job();
    refusedFollowUpRoom($this->company, $room);

    $model = FollowUpTurns::run($job, []);

    expect(FollowUpTurns::turns($this->company))->toHaveCount(1)
        ->and(FollowUpTurns::turns($this->company)[0])->state->toBe('failed')->error->toBe('not_started')
        ->and($model->prompts())->toBe([])
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($this->company)[1]['payload']['customer_notified'])->toBeFalse()
        ->and(Queue::pushed(RunFollowUpTurn::class))->toHaveCount(1);
});

it('ťuknutí na kartu u zákazníka se zákazem: žádná zpráva, řemeslník se dozví proč a že mu napsat může sám', function () {
    People::create($this->company, 'Jana Nováková', '+420602111222');
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);
    refusedFollowUpRoom($this->company, $room);

    CardAnswers::answer($this->scene, $card, ['option' => CardAnswers::OPTION]);

    FollowUpTurns::assertNoJob();
    expect(FollowUpTurns::turns($this->company))->toBe([])
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe($before)
        ->and(CardAnswers::notices($this->company))->toBe(['Tvoji odpověď „'.CardAnswers::OPTION.'“ se mi nepodařilo předat. Jana Nováková se to ode mě nedozví: nechce ode mě dostávat zprávy. Ty mu napsat nebo zavolat můžeš.']);
});
