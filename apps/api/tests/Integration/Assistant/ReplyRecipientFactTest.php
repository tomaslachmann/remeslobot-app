<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Facts\MessageRecipient;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Person;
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
 * Komu odpověď jde, jako podklad kontroly `reply_customer` (#1819, živé přehrání PR #2361): „Novákovi těch 5 % dej,
 * Dvořákovi ne“ dostala kontrola celé, ale nevěděla, jestli text čte Novák, nebo Dvořák, a správnou zprávu zastavila.
 * Podklad je týž jako u `write_customer` (`MessageRecipient`). Co z něj kontrola posoudí, je tu fake (TODO(#746)).
 *
 * | Situace | Podklad `recipient` |
 * |---|---|
 * | jedna věta řemeslníka rozhodla o dvou zákaznících, každému jde jeho zpráva | v kontrole každé zprávy její zákazník |
 * | příjemce je správce, kontaktní osoba dvou zákazníků, a řemeslník mluvil o jednom z nich | správce i se jmény obou |
 * | odpověď bez slov řemeslníka z karet | není |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    app(EventConsumers::class)->run();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Podklady o příjemci, které dostala první kontrola odpovědi. @return list<array<string, mixed>> */
function replyRecipients(FakeModel $model): array
{
    return array_column(array_values(array_filter(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'], fn (array $fact): bool => $fact['kind'] === ClaimCheck::RECIPIENT)), 'content');
}

it('jedna věta o dvou zákaznících: kontrola každé zprávy dostane svého příjemce vedle celé zprávy řemeslníka', function () {
    $whole = 'Novákovi těch 5 % dej, Dvořákovi ne, tam je cena konečná.';
    $customers = ['Jan Novák' => ['+420777555444', 'Novákovi těch 5 % dej'], 'Petr Dvořák' => ['+420777666555', 'Dvořákovi ne, tam je cena konečná.']];
    $handoffs = [];
    foreach ($customers as $name => [$phone]) {
        $handoffs[$name] = FollowUpTurns::handoff($this->scene->company, WriteCustomerScene::introduced($this->scene, $name, $phone, FollowUpTurns::ASKED)['room']);
    }
    $this->travel(1)->seconds();
    $close = fn (string $name): Reply => Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoffs[$name], 'said' => $customers[$name][1], 'tell_customer' => true], id: "call_{$handoffs[$name]}");
    TradesmanTurns::ask($this->scene, $whole, [$close('Jan Novák'), $close('Petr Dvořák'), Reply::withText('Předám jim to.')]);
    app(EventConsumers::class)->run();

    foreach ($customers as $name => [, $said]) {
        $job = Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job): bool => $job->proposalId === $handoffs[$name])->sole();
        $model = FollowUpTurns::run($job, [ReplyTurns::call('Pan Hájek mi odpověděl.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);
        $words = array_column(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['facts'], 'content', 'kind')[ClaimCheck::TRADESMAN_WORDS];

        expect([$words['said'], $words['message']])->toBe([$said, $whole])
            ->and(replyRecipients($model))->toHaveCount(1)
            ->and(replyRecipients($model)[0])->toMatchArray([ClaimCheck::ROLE => ClaimCheck::ROLE_CUSTOMER, 'name' => $name])
            ->and(replyRecipients($model)[0]['identifiers'])->toHaveCount(1)
            ->and(ReplyTurns::checkInstructions(ReplyTurns::checkCalls($model)[0]))->toContain('Slova řemeslníka o jiném jmenovaném zákazníkovi, než je recipient nebo někdo z writes_for, nic nedokládají.');
    }
});

it('správce dvou zákazníků: kontrola odpovědi ve vlastní místnosti dostane jeho i jména obou, za které píše', function () {
    $second = $this->scene->otherCustomer();
    $manager = People::create($this->scene->company, 'Eva Malá', '+420777555222', roles: []);
    foreach ([$this->scene->jobId, $second->jobId] as $jobId) {
        expect(Jobs::run($this->scene->company, new AddJobContact($jobId, $manager))->ok())->toBeTrue();
    }
    $room = (string) Rooms::sms($this->scene->company, '+420777555222', FollowUpTurns::ASKED)->roomId;
    expect(CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::of($room)))->toBe($manager);
    $customers = CompanyContext::run($this->scene->company->id, fn () => Person::query()->with('identifiers')->findMany([$this->scene->customerId, $second->customerId])->map(fn (Person $person) => $person->shownName())->all());
    sort($customers);
    $handoff = FollowUpTurns::handoff($this->scene->company, $room);
    $this->travel(1)->seconds();
    FollowUpTurns::close($this->scene, $handoff, 'Novákovi dej 5 %.');

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Pan Hájek mi odpověděl.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);

    expect(replyRecipients($model))->toHaveCount(1)
        ->and(replyRecipients($model)[0])->toMatchArray(['name' => 'Eva Malá', MessageRecipient::WRITES_FOR => $customers])
        ->and($customers)->toHaveCount(2);
});

it('odpověď bez slov řemeslníka z karet příjemce v podkladech nemá', function () {
    $room = WriteCustomerScene::introduced($this->scene, 'Jan Novák', '+420777555444')['room'];
    $model = FakeModel::swap([ReplyTurns::call('Kde se bude pracovat?'), ReplyTurns::checkPasses()]);

    Turns::run($this->scene->company, $room);

    expect(replyRecipients($model))->toBe([]);
});
