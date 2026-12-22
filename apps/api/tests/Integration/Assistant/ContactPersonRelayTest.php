<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Person;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Slova řemeslníka pro kontaktní osobu (#137; zakladatel 22. 12. 2026: „Sloučit a opravit hned v dalším dílu
 * (Doporučeno)“): Bára jí je napíše z rozhovoru s ním nástrojem `write_customer` pod dohodou o zprávách.
 *
 * | Řemeslník k její zprávě | Výsledek |
 * |---|---|
 * | „řekni jí…“, dohoda „sama“ | výsledek zavření řekne, komu napsat; zpráva odejde jí, zákazníkovi nic, navazující tah nevznikne |
 * | totéž, dohoda „zeptej se“ | nic neodejde, zpráva pro ni čeká na jeho ano a po něm odejde jí |
 * | „nic jí nepiš“ | věc se zavře, nikomu nic |
 * | zákazník místnosti je „mluvím jen já“ | jako dřív: Bára řekne, že nepíše |
 */

uses(CleanDatabase::class);

const RELAY_CONTACT = '+420602111222';

const RELAY_SAID = 'Řekni jí, že přijedu ve čtvrtek v osm.';

const RELAY_TEXT = 'Pan Hájek přijede ve čtvrtek v osm.';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::bindOutbound();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->contact = People::create($this->scene->company, 'Jana Nováková', RELAY_CONTACT, roles: []);
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->contact))->ok())->toBeTrue();
    app(EventConsumers::class)->run();

    // Kontaktní osoba napíše a řemeslník dostane předání; vrátí jeho ID.
    $this->handoff = function (): string {
        $this->room = (string) Rooms::sms($this->scene->company, RELAY_CONTACT, 'Kdy přijedete?')->roomId;
        FakeModel::swap([]);
        Turns::run($this->scene->company, $this->room);
        Outbound::dispatch('2026-11-09 10:05');

        return CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('subject_id', $this->room)->where('type', 'question')->sole()->id);
    };
    // Bára předání zavře a napíše jí. Komu ještě nepsala, u toho první volání vrátí větu o představení.
    $this->relay = function (string $handoff): FakeModel {
        $write = fn (string $id) => WriteCustomerScene::write($this->scene, ['person_id' => $this->contact, 'text' => RELAY_TEXT, 'topic' => 'appointments'], $id);
        $model = TradesmanTurns::ask($this->scene, RELAY_SAID, [
            Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => RELAY_SAID, 'tell_customer' => true], id: 'call_close'),
            $write('call_opening'), $write('call_write'), ReplyTurns::checkPasses(), Reply::withText('Hotovo.'),
        ]);
        app(EventConsumers::class)->run();

        return $model;
    };
    $this->person = fn (string $id): Person => CompanyContext::run($this->scene->company->id, fn () => Person::query()->with('identifiers')->findOrFail($id));
    $this->closed = fn (string $obstacle): string => CloseHandoffTool::blockedFor(($this->person)($this->scene->customerId)->display_name, $obstacle);
    $this->phones = fn (): array => array_column(Outbound::sms(), 'phone');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('Bára ví, že psala kontaktní osoba, a slova řemeslníka jí napíše sama: odejdou jí, ne zákazníkovi', function () {
    Rules::messagesDefault($this->scene->company);
    $handoff = ($this->handoff)();

    $model = ($this->relay)($handoff);
    $open = TradesmanTurns::subject(FollowUpTurns::turnPrompt($model)->system)['conversation']['open_proposals'][0]['customer_message'];
    $results = ReplyTurns::results($model);
    Outbound::dispatch('2026-11-09 10:10');

    expect(CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::of($this->room)))->toBe($this->scene->customerId)
        ->and($open['written_by'])->toBe(['name' => 'Jana Nováková', 'person_id' => $this->contact])
        ->and(explode("\n\n", $results[0][0])[0])->toBe(($this->closed)(CustomerFollowUp::CONTACT_PERSON).CloseHandoffTool::contactIs(($this->person)($this->contact)))
        ->and($results[0][0])->toContain("Jana Nováková, person_id: {$this->contact}")
        ->and($results[2][0])->toStartWith(TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'))
        // Šablona předání a potom slova řemeslníka, obojí na její číslo.
        ->and(($this->phones)())->toBe([RELAY_CONTACT, RELAY_CONTACT])
        ->and(Outbound::sms()[1]['text'])->toContain(RELAY_TEXT)
        ->and(WriteCustomerScene::sent($this->scene)[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and(Turns::handoffs($this->scene->company))->toHaveCount(1);
    FollowUpTurns::assertNoJob();
});

it('s dohodou „zeptej se“ zpráva pro ni počká na ano řemeslníka a pak odejde jí', function () {
    WriteCustomerScene::asks($this->scene);
    $handoff = ($this->handoff)();

    $results = ReplyTurns::results(($this->relay)($handoff));
    WriteCustomerScene::drain();
    Outbound::dispatch('2026-11-09 10:10');
    [$card] = array_values(array_filter(WriteCustomerScene::cards($this->scene), fn (array $card) => $card['type'] === 'approval'));

    expect($results[2][0])->toStartWith(CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková'))
        ->and(WriteCustomerScene::cardText($card))->toContain('Jana Nováková')
        ->and(($this->phones)())->toBe([RELAY_CONTACT]);

    Proposals::answer($this->scene->company, $this->scene->workerId, (string) $card['id'], ['decision' => 'approve']);
    WriteCustomerScene::drain();
    Outbound::dispatch('2026-11-09 10:15');

    expect(($this->phones)())->toBe([RELAY_CONTACT, RELAY_CONTACT])
        ->and(Outbound::sms()[1]['text'])->toContain(RELAY_TEXT);
});

it('když řemeslník nic posílat nechce, věc se jen zavře', function () {
    $handoff = ($this->handoff)();

    $result = FollowUpTurns::close($this->scene, $handoff, said: 'Nic jí nepiš, zavolám.', tell: false);
    Outbound::dispatch('2026-11-09 10:10');

    expect($result)->toBe(CloseHandoffTool::keptFor(($this->person)($this->scene->customerId)->display_name))
        ->and(($this->phones)())->toBe([RELAY_CONTACT]);
    FollowUpTurns::assertNoJob();
});

it('u zákazníka v režimu „mluvím jen já“ platí režim, ani kontaktní osobě psát nenabídne', function () {
    $handoff = ($this->handoff)();
    Outbound::silent($this->scene->company, $this->scene->customerId);

    expect(FollowUpTurns::close($this->scene, $handoff, said: RELAY_SAID))->toBe(($this->closed)(CustomerFollowUp::SILENT));
    FollowUpTurns::assertNoJob();
});
