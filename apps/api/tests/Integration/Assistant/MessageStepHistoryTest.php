<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ComposeConversationSummary;
use App\Domain\Assistant\Modes\Tradesman\Summaries\ConversationSummaryComposer;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedMessages;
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

/** Část o rozhovoru z prvního promptu tahu nad rozhovorem. */
function stepConversation(FakeModel $model): array
{
    $system = $model->prompts()[0]->system;

    return TradesmanTurns::subject($system)['conversation'];
}

/** Historie z prvního promptu tahu nad rozhovorem. */
function stepHistory(FakeModel $model): array
{
    return stepConversation($model)['history'];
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

it('dlouhou zprávu dostane model zkrácenou jako schválenou odpověď, s příznakem zkrácení', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $text = str_repeat('Kde se oprava bude dělat a o jakou baterii jde? ', 10);
    FakeModel::swap([ReplyTurns::call($text), ReplyTurns::checkPasses()]);
    Turns::run($scene->company, $customer['room']);
    app(EventConsumers::class)->run();

    $history = stepHistory(TradesmanTurns::ask($scene, 'Co jsi psala Novákovi?', [Reply::withText('Ptala jsem se.')]));

    expect(mb_strlen($text))->toBeGreaterThan(ApprovedMessages::MAX_LENGTH)
        ->and($history[0]['step']['message'])->toEqual([
            'to' => 'Jan Novák', 'channel' => 'sms', 'text' => CustomerMessages::shortened($text, ApprovedMessages::MAX_LENGTH), 'truncated' => true,
        ]);
});

it('dávka připomínek řeč řemeslníka z okna historie nevytlačí: okno má dál celé okno vět a kroky mezi nimi', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    Conversations::assistantTexts($scene->company, $scene->workerId, $window + 5);
    sendReminders($scene, $customer['room'], 3);

    $conversation = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));
    $history = $conversation['history'];
    $said = array_values(array_filter(array_column($history, 'text')));

    // Všechny kroky se vešly: počet vynechaných model nedostane.
    expect($conversation)->not->toHaveKey('omitted_steps')
        ->and($said)->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(6, $window + 5)))
        ->and(array_column(array_column(array_slice($history, -3), 'step'), 'status'))->toBe(['queued', 'queued', 'queued'])
        ->and($history)->toHaveCount($window + 3);
});

it('samé kroky bez řeči: model vidí nejvýš tolik kroků, kolik je okno vět, a ví, kolik starších nevidí', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    sendReminders($scene, $customer['room'], $window + 2);

    $conversation = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));
    $history = $conversation['history'];

    expect($conversation['omitted_steps'] ?? null)->toBe(2)
        ->and($history)->toHaveCount($window)
        ->and(array_filter(array_column($history, 'text')))->toBe([])
        ->and(array_column($history, 'step'))->toHaveCount($window);
});

it('shrnutí uprostřed: kroky pod shrnutím model znovu nedostane, řeč a kroky po něm ano', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    // Záznamy 1–2 kroky, pak víc řeči, než je okno, a krok; shrnutí pokrývá 1–4.
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    sendReminders($scene, $customer['room'], 2);
    Conversations::assistantTexts($scene->company, $scene->workerId, $window + 5);
    sendReminders($scene, $customer['room'], 1);
    ConversationSummaries::keep($scene->company->id, $scene->workerId, 1, 4);

    $history = stepHistory(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    expect(array_values(array_filter(array_column($history, 'text'))))->toBe(array_map(fn (int $i) => "Hotovo {$i}.", range(3, $window + 5)))
        ->and($history)->toHaveCount($window + 4)
        ->and($history[$window + 3])->toHaveKey('step');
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

it('dávka kroků mezi dvěma shrnutími: shrnutí dostane všechnu novou řeč, nejnovější kroky do stropu a počet vynechaných, další tah zbytek řeči; řeč se neztratí', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $say = fn (int $from, int $to) => array_map(fn (int $i) => Conversations::assistantText($scene->company, $scene->workerId, "Řeč {$i}."), range($from, $to));
    $said = fn (array $entries) => array_values(array_filter(array_column($entries, 'text')));
    // Řeč 1–10 (záznamy 1–10) pod prvním shrnutím, řeč 11–25, 40 kroků (26–65), řeč 26–40 (66–80).
    $say(1, 10);
    ConversationSummaries::keep($scene->company->id, $scene->workerId, 1, 10);
    $say(11, 25);
    sendReminders($scene, $customer['room'], 40);
    $say(26, 40);
    $model = FakeModel::swap([ConversationSummaries::reply('Řešili jste dlažbu.')]);

    ConversationSummaries::compose($scene->company->id, $scene->workerId);
    $data = ConversationSummaries::data(ConversationSummaries::prompts($model)[0]);
    $entries = $data['entries'];
    $kept = ConversationSummaries::kept($scene->company->id, $scene->workerId);
    $history = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    // Shrnutí: řeč 11–30 (doslova zůstává posledních deset), z kroků jen nejnovější do stropu, konec na poslední řeči.
    expect($said($entries))->toBe(array_map(fn (int $i) => "Řeč {$i}.", range(11, 30)))
        ->and(array_column(array_filter($entries, fn (array $entry) => isset($entry['step'])), 'seq'))
        ->toBe(range(66 - ConversationSummaryComposer::MAX_STEPS, 65))
        ->and($data['omitted_steps'] ?? null)->toBe(40 - ConversationSummaryComposer::MAX_STEPS)
        ->and([$kept?->from_seq, $kept?->to_seq])->toBe([1, 70])
        // Tah: shrnutí a po něm aspoň celé okno řeči doslova, takže řeč 1–40 je celá ve shrnutích nebo v okně.
        ->and($history['history_summary']['to_seq'])->toBe(70)
        ->and($history)->not->toHaveKey('omitted_steps')
        ->and($said($history['history']))->toBe(array_map(fn (int $i) => "Řeč {$i}.", range(41 - ConversationTurnSubject::HISTORY_LIMIT, 40)));
});

it('první shrnutí po dávce kroků: vezme řeč od začátku, ne kroky místo ní (sonda recenze #982)', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    // Řeč 1–25, 90 kroků, řeč 26–30.
    foreach (range(1, 25) as $i) {
        Conversations::assistantText($scene->company, $scene->workerId, "Řeč {$i}.");
    }
    sendReminders($scene, $customer['room'], 90);
    foreach (range(26, 30) as $i) {
        Conversations::assistantText($scene->company, $scene->workerId, "Řeč {$i}.");
    }
    $model = FakeModel::swap([ConversationSummaries::reply('Řešili jste dlažbu.')]);

    ConversationSummaries::compose($scene->company->id, $scene->workerId);
    $data = ConversationSummaries::data(ConversationSummaries::prompts($model)[0]);
    $entries = $data['entries'];

    // Kroky jsou až za vybranou řečí: nevynechaly se, zůstanou doslova pro tah.
    expect($data)->not->toHaveKey('omitted_steps')
        ->and(array_values(array_filter(array_column($entries, 'text'))))->toBe(array_map(fn (int $i) => "Řeč {$i}.", range(1, 20)))
        ->and(array_column($entries, 'step'))->toBe([])
        ->and(ConversationSummaries::kept($scene->company->id, $scene->workerId)?->to_seq)->toBe(20);
});

/** Řemeslník a Bára spolu mluví: odpovědi „Řeč {$from}.“ až „Řeč {$to}.“ v rozhovoru řemeslníka scény. */
function stepSay(Appointments $scene, int $from, int $to): void
{
    foreach (range($from, $to) as $i) {
        Conversations::assistantText($scene->company, $scene->workerId, "Řeč {$i}.");
    }
}

it('kroky mezi poslední shrnutou řečí a doslovným oknem do shrnutí nepatří, zůstanou v historii tahu', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    // Řeč 1–20 (záznamy 1–20), 3 kroky (21–23), řeč 21–30 (24–33); doslova zůstává řeč 21–30.
    stepSay($scene, 1, 20);
    sendReminders($scene, $customer['room'], 3);
    stepSay($scene, 21, 30);
    $model = FakeModel::swap([ConversationSummaries::reply('Řešili jste dlažbu.')]);

    ConversationSummaries::compose($scene->company->id, $scene->workerId);
    $data = ConversationSummaries::data(ConversationSummaries::prompts($model)[0]);
    $conversation = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    expect(array_values(array_filter(array_column($data['entries'], 'text'))))->toBe(array_map(fn (int $i) => "Řeč {$i}.", range(1, 20)))
        ->and(array_column($data['entries'], 'step'))->toBe([])
        ->and($data)->not->toHaveKey('omitted_steps')
        ->and(ConversationSummaries::kept($scene->company->id, $scene->workerId)?->to_seq)->toBe(20)
        ->and($conversation['history_summary']['to_seq'])->toBe(20)
        ->and(array_column($conversation['history'], 'step'))->toHaveCount(3);
});

it('přesně tolik řeči, kolik se vejde do okna: model dostane všechnu i s kroky před ní', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    sendReminders($scene, $customer['room'], 2);
    stepSay($scene, 1, $window);

    $conversation = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    expect(array_values(array_filter(array_column($conversation['history'], 'text'))))->toBe(array_map(fn (int $i) => "Řeč {$i}.", range(1, $window)))
        ->and(array_column($conversation['history'], 'step'))->toHaveCount(2)
        ->and($conversation)->not->toHaveKey('omitted_steps');
});

it('víc řeči, než se vejde do okna: kroky pod nejstarší řečí v okně model nedostane', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    sendReminders($scene, $customer['room'], 2);
    stepSay($scene, 1, $window + 1);

    $conversation = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    expect(array_values(array_filter(array_column($conversation['history'], 'text'))))->toBe(array_map(fn (int $i) => "Řeč {$i}.", range(2, $window + 1)))
        ->and(array_column($conversation['history'], 'step'))->toBe([])
        ->and($conversation)->not->toHaveKey('omitted_steps');
});

it('krok stranou při dosaženém prahu shrnutí job nezařadí: shrnutí spouští jen řeč', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $company = Companies::create('Hájek podlahy');
    $owner = Proposals::tradesman($company);
    $customer = Outbound::customer($company, 'sms');
    app(EventConsumers::class)->run();
    Conversations::assistantTexts($company, $owner, ConversationSummaryComposer::THRESHOLD);
    app(EventConsumers::class)->run();
    Queue::assertPushed(ComposeConversationSummary::class, 1);

    // Práh platí dál (shrnutí ještě nevzniklo); krok, který pak přibude, o nové nežádá.
    Queue::fake();
    Outbound::queued($company, Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    Queue::assertNotPushed(ComposeConversationSummary::class);
});

/**
 * Řeč „Řeč {$from}.“ až „Řeč {$to}.“ a za každou druhou kartou s výsledkem (odkaz a výsledek od systému, který tah
 * nespouští): jako při zkoušce 13. 12. 2026, kdy karty a jejich výsledky vytlačily větu řemeslníka z okna (#1991).
 */
function stepSayWithCards(Appointments $scene, string $room, int $from, int $to): void
{
    $assistant = Actor::assistantFor($scene->company->id, $scene->workerId);
    foreach (range($from, $to) as $i) {
        Conversations::assistantText($scene->company, $scene->workerId, "Řeč {$i}.");
        if ($i % 2 === 0) {
            $card = Proposals::question($scene->company, $room);
            Conversations::append($assistant, $scene->workerId, 'proposal_ref', [], proposalId: $card);
            Conversations::append($assistant, $scene->workerId, 'proposal_outcome', [], proposalId: $card);
        }
    }
}

it('karty a jejich výsledky řeč z okna nevytlačí: okno se počítá ve větách a karty model vidí mezi nimi (#1991)', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    stepSayWithCards($scene, $customer['room'], 1, $window);

    $conversation = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));
    $history = $conversation['history'];

    // Polovina vět má za sebou odkaz na kartu a výsledek: záznamů stranou je tolik, kolik je okno, vejdou se všechny.
    expect(array_values(array_filter(array_column($history, 'text'))))->toBe(array_map(fn (int $i) => "Řeč {$i}.", range(1, $window)))
        ->and($history)->toHaveCount(2 * $window)
        ->and($conversation)->not->toHaveKey('omitted_steps');
});

it('víc vět, než se vejde do okna: karty pod nejstarší větou v okně model nedostane', function () {
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    stepSayWithCards($scene, $customer['room'], 1, 2);
    stepSay($scene, 3, $window + 2);

    $history = stepHistory(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    expect(array_values(array_filter(array_column($history, 'text'))))->toBe(array_map(fn (int $i) => "Řeč {$i}.", range(3, $window + 2)))
        ->and($history)->toHaveCount($window);
});

it('karty a jejich výsledky se do prahu shrnutí nepočítají: shrnutí spustí až věta', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $scene = Appointments::scene();
    $customer = Outbound::customer($scene->company, 'sms');
    app(EventConsumers::class)->run();
    stepSayWithCards($scene, $customer['room'], 1, ConversationSummaryComposer::THRESHOLD - 1);
    app(EventConsumers::class)->run();
    Queue::assertNotPushed(ComposeConversationSummary::class);

    Conversations::assistantText($scene->company, $scene->workerId);
    app(EventConsumers::class)->run();

    Queue::assertPushed(ComposeConversationSummary::class, 1);
});

/** Pět karet s výsledky, které jsou starší než dávka čtyřiceti kroků, a za ní `$tail` vět (#1991, review: dávka kroků karty nevytlačí). */
function stepCardsThenBatch(Appointments $scene, string $room, int $tail = 1): void
{
    $assistant = Actor::assistantFor($scene->company->id, $scene->workerId);
    Conversations::assistantText($scene->company, $scene->workerId, 'Řeč 1.');
    foreach (range(1, 5) as $ignored) {
        $card = Proposals::question($scene->company, $room);
        Conversations::append($assistant, $scene->workerId, 'proposal_ref', [], proposalId: $card);
        Conversations::append($assistant, $scene->workerId, 'proposal_outcome', [], proposalId: $card);
    }
    sendReminders($scene, $room, 40);
    Conversations::assistantTexts($scene->company, $scene->workerId, $tail);
}

it('dávka čtyřiceti kroků karty z okna nevytlačí: kroky a karty mají každé vlastní strop (#1991)', function () {
    $scene = Appointments::scene();
    stepCardsThenBatch($scene, Outbound::customer($scene->company, 'sms')['room']);

    $conversation = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));
    $history = $conversation['history'];
    $cards = array_filter($history, fn (array $entry) => ! isset($entry['step']) && ! isset($entry['text']));

    // Všech pět karet s výsledky (deset záznamů) zůstalo, ze čtyřiceti kroků nejnovějších třicet, deset se jen spočítalo.
    expect($cards)->toHaveCount(10)
        ->and(array_filter($history, fn (array $entry) => isset($entry['step'])))->toHaveCount(ConversationTurnSubject::HISTORY_LIMIT)
        ->and($conversation['omitted_steps'] ?? null)->toBe(40 - ConversationTurnSubject::HISTORY_LIMIT);
});

it('karty nad strop skupiny se mezi vynechané počítají stejně jako kroky (#2196)', function () {
    $scene = Appointments::scene();
    $window = ConversationTurnSubject::HISTORY_LIMIT;
    $room = Outbound::customer($scene->company, 'sms')['room'];
    stepSayWithCards($scene, $room, 1, 2);
    $assistant = Actor::assistantFor($scene->company->id, $scene->workerId);
    foreach (range(1, $window) as $ignored) {
        Conversations::append($assistant, $scene->workerId, 'proposal_ref', [], proposalId: Proposals::question($scene->company, $room));
    }

    $conversation = stepConversation(TradesmanTurns::ask($scene, 'Co je nového?', [Reply::withText('Nic.')]));

    // Odkaz a výsledek první karty se do stropu nevešly.
    expect($conversation['omitted_steps'] ?? null)->toBe(2);
});

it('dávka čtyřiceti kroků karty ze shrnutí nevytlačí: strop kroků shrnutí neplatí pro karty (#1991)', function () {
    config(['ai.conversation_summary.enabled' => true]);
    $scene = Appointments::scene();
    stepCardsThenBatch($scene, Outbound::customer($scene->company, 'sms')['room'], ConversationSummaryComposer::THRESHOLD);
    $model = FakeModel::swap([ConversationSummaries::reply('Řešili jste karty.')]);

    ConversationSummaries::compose($scene->company->id, $scene->workerId);
    $entries = ConversationSummaries::data(ConversationSummaries::prompts($model)[0])['entries'];

    expect(array_filter($entries, fn (array $entry) => ! isset($entry['step']) && ! isset($entry['text'])))->toHaveCount(10)
        ->and(array_filter($entries, fn (array $entry) => isset($entry['step'])))->toHaveCount(ConversationSummaryComposer::MAX_STEPS);
});

it('okno historie tahu je aspoň práh shrnutí: co shrnutí ještě nepokrylo, má Bára doslova (#1991)', function () {
    expect(ConversationTurnSubject::HISTORY_LIMIT)->toBeGreaterThanOrEqual(ConversationSummaryComposer::THRESHOLD);
});
