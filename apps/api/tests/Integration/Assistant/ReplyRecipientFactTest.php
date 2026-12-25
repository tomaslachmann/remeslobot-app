<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Facts\MessageRecipient;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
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
 * Podklad je týž jako u `write_customer` ({@see MessageRecipient}). Co z něj kontrola posoudí, je tu fake (TODO(#746)).
 *
 * | Situace | Podklad `recipient` |
 * |---|---|
 * | jedna věta řemeslníka rozhodla o dvou zákaznících, každému jde jeho zpráva | v kontrole každé zprávy její zákazník |
 * | odpověď kontaktní osobě v místnosti zákazníka | ona, se jménem zákazníka, za kterého píše |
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
            ->and(ReplyTurns::checkInstructions(ReplyTurns::checkCalls($model)[0]))->toContain('odpověď dokládá jen to, co řekl k recipient');
    }
});

it('odpověď kontaktní osobě v místnosti zákazníka: příjemce je ona a nese jméno zákazníka, za kterého píše', function () {
    $company = $this->scene->company;
    $customer = WriteCustomerScene::introduced($this->scene, 'Jan Novák', '+420777555444');
    $contact = People::create($company, 'Eva Nováková', '+420777333222', roles: []);
    expect(Jobs::run($company, new AddJobContact(Jobs::create($company, $customer['person']), $contact))->ok())->toBeTrue();
    $card = Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => 'Odvezeš suť?'], $customer['room'], turnId: Turns::finished($company, AssistantMode::Watcher, $customer['room']))));
    Turns::drainEvents();
    expect(Proposals::answer($company, $this->scene->workerId, $card, ['text' => 'Ano, odvezu ji.'])->ok())->toBeTrue();
    Turns::drainEvents();
    // Začátek tahu dávají hodiny databáze: tah začne až po odpovědi.
    Turns::startAt(Outbound::at('2026-11-09 11:00'));
    expect(Rooms::sms($company, '+420777333222', 'Odvezete suť?')->roomId)->toBe($customer['room']);

    $model = FakeModel::swap([ReplyTurns::call('Ano, suť odvezeme.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);
    Turns::run($company, $customer['room']);

    expect(replyRecipients($model))->toHaveCount(1)
        ->and(replyRecipients($model)[0])->toMatchArray(['name' => 'Eva Nováková', MessageRecipient::WRITES_FOR => ['Jan Novák']]);
});

it('odpověď bez slov řemeslníka z karet příjemce v podkladech nemá', function () {
    $room = WriteCustomerScene::introduced($this->scene, 'Jan Novák', '+420777555444')['room'];
    $model = FakeModel::swap([ReplyTurns::call('Kde se bude pracovat?'), ReplyTurns::checkPasses()]);

    Turns::run($this->scene->company, $room);

    expect(replyRecipients($model))->toBe([]);
});
