<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ComposeConversationSummary;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryComposer;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversation\ConversationSummaries;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;

/*
 * Co Bára sama poslala zákazníkovi, ví i v rozhovoru s řemeslníkem (#291, manažer v 1. kole recenze
 * #982): krok zprávy má v rozhovoru vlastníka záznam `step_ref` a model z něj dostane komu, čím, co
 * a s jakým stavem. Záznam je stranou řeči: dávka kroků řeč řemeslníka z okna historie nevytlačí
 * ani nespustí shrnutí. Kroky zapisuje konzument logu, tah vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Outbound::registerTestModules();
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Historie z prvního promptu tahu nad rozhovorem. */
function stepHistory(FakeModel $model): array
{
    $system = $model->prompts()[0]->system;

    return json_decode(substr($system, (int) strpos($system, '{')), true, flags: JSON_THROW_ON_ERROR)['conversation']['history'];
}

/** Bára sama zařadí `$count` připomínek do místnosti `$room`; konzument logu zapíše jejich kroky. */
function sendReminders(Appointments $scene, string $room, int $count): void
{
    foreach (range(1, $count) as $ignored) {
        Outbound::queued($scene->company, Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Assistant));
    }
    app(EventConsumers::class)->run();
}

it('odpověď zákazníkovi z reply_customer zná Bára v tahu s vlastníkem: komu, čím, co a s jakým stavem', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $text = 'Dobrý den, kde se oprava bude dělat?';
    FakeModel::swap([ReplyTurns::call($text), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $customer['room']);
    app(EventConsumers::class)->run();

    $history = stepHistory(TradesmanTurns::ask($scene, 'Co jsi psala Novákovi?', [Reply::withText('Ptala jsem se, kde se to bude dělat.')]));

    expect($history)->toHaveCount(1)
        ->and($history[0])->toHaveKey('author', 'assistant')->not->toHaveKey('text')
        // Výsledek kroku je jsonb: pořadí klíčů nehraje roli.
        ->and($history[0]['step'])->toEqual([
            'kind' => 'did',
            'initiated_by' => 'reply',
            'status' => 'queued',
            'message' => ['to' => 'Jan Novák', 'channel' => 'sms', 'text' => $text],
        ]);
});

it('dávka připomínek řeč řemeslníka z okna historie nevytlačí: okno má dál dvacet záznamů řeči a kroky mezi nimi', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    Conversations::assistantTexts($scene->company, $scene->workerId, 25);
    sendReminders($scene, $customer['room'], 3);

    $history = stepHistory(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));
    $said = array_values(array_filter(array_column($history, 'text')));

    expect($said)->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(6, 25)))
        ->and(array_column(array_column(array_slice($history, -3), 'step'), 'status'))->toBe(['queued', 'queued', 'queued'])
        ->and($history)->toHaveCount(23);
});

it('samé kroky bez řeči: model vidí nejvýš dvacet kroků', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    sendReminders($scene, $customer['room'], 22);

    $history = stepHistory(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    expect($history)->toHaveCount(20)
        ->and(array_filter(array_column($history, 'text')))->toBe([])
        ->and(array_column($history, 'step'))->toHaveCount(20);
});

it('shrnutí uprostřed: kroky pod shrnutím model znovu nedostane, řeč a kroky po něm ano', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    // Záznamy 1–2 kroky, 3–27 řeč, 28 krok; shrnutí pokrývá 1–4.
    sendReminders($scene, $customer['room'], 2);
    Conversations::assistantTexts($scene->company, $scene->workerId, 25);
    sendReminders($scene, $customer['room'], 1);
    ConversationSummaries::keep($scene->company->id, $scene->workerId, 1, 4);

    $history = stepHistory(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    expect(array_values(array_filter(array_column($history, 'text'))))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(3, 25)))
        ->and($history)->toHaveCount(24)
        ->and($history[23])->toHaveKey('step');
});

it('kroky stranou se do prahu shrnutí nepočítají: připomínky shrnutí nespustí, třicátý záznam řeči ano', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $customer = Outbound::customer($company, 'sms');
    app(EventConsumers::class)->run();

    Conversations::assistantTexts($company, $owner, ConversationSummaryComposer::THRESHOLD - 1);
    foreach (range(1, 3) as $ignored) {
        Outbound::queued($company, Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    }
    // Druhý průchod zpracuje i záznamy kroků, které zapsal první.
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    Queue::assertNotPushed(ComposeConversationSummary::class);

    Conversations::assistantText($company, $owner);
    app(EventConsumers::class)->run();

    Queue::assertPushed(ComposeConversationSummary::class, 1);
});
