<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\WaitingProposals;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quarantine\QuarantineReplies;
use Tests\Support\Rooms;

/*
 * Parťák v rozhovoru s řemeslníkem ví, co na něj čeká (#644): otevřené návrhy firmy napříč subjekty
 * s druhem a s tím, kdo a co chtěl. Z testu zakladatele: na kartu předání „Tady si nevím rady
 * a potřebuju tebe.“ se zeptal „S čím si nevíš rady?“ a Bára nevěděla. Model je fake; jestli Bára
 * odpoví dobře, měří eval (#636). Tah zapisuje vlastním spojením, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    Turns::registerTestModules();
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
});

afterEach(fn () => Outbound::resetClock());

/**
 * Řemeslník scény se zeptá a vrátí část kontextu o jeho rozhovoru, jak ji dostal model.
 *
 * @return array<string, mixed>
 */
function openProposalsAsk(Appointments $scene, string $text = 'Co na mě čeká?'): array
{
    $model = TradesmanTurns::ask($scene, $text, [Reply::withText('Jedna věc od Horákové.')]);
    // Vrstva 5 je proměnná část systému: úvodní řádek a JSON.
    $data = TradesmanTurns::subject($model->prompts()[0]->system);

    return $data['conversation'];
}

/** Otázka parťáka k místnosti `$roomId` v tahu firmy; vrátí ID návrhu. */
function openProposalsQuestion(Appointments $scene, string $roomId, string $text, string $subjectType = 'room'): string
{
    return Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'text', 'text' => $text, 'options' => ['ano', 'ne']], $roomId, subjectType: $subjectType));
}

it('na kartu předání se řemeslník zeptá „S čím si nevíš rady?“ a tah zná předání i zprávu zákazníka, kvůli které vzniklo', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Horáková', '+420602111222');
    $room = (string) Rooms::sms($scene->company, '+420602111222', 'Kape mi baterie, můžete přijít ještě tento týden?')->roomId;
    FakeModel::swap([fn () => throw ModelFailed::because('Anthropic nedostupný.')]);
    expect(fn () => dispatch(new RunAssistantTurn($scene->company->id, 'room', $room, AssistantMode::Customer)))->toThrow(TurnFailed::class);
    /** @var list<OpenProposal> $open */
    $open = CompanyContext::run($scene->company->id, fn () => app(DomainProposals::class)->waiting());

    $conversation = openProposalsAsk($scene, 'S čím si nevíš rady?');

    expect($conversation['open_proposals'])->toHaveCount(1)
        ->and($conversation['open_proposals'][0])->toMatchArray([
            'id' => $open[0]->proposal->id,
            'type' => 'question',
            'status' => 'pending',
            // Čas v pásmu firmy, jako výsledky nástrojů (#621).
            'at' => '2026-11-09T10:00:00+01:00',
        ])
        // Text zákazníka jde do modelu jen jako data se zdrojem: kanál, kterým zpráva přišla.
        ->and($conversation['open_proposals'][0]['customer_message'])
        ->toBe(['source' => 'sms', 'customer' => 'Jana Horáková', 'text' => 'Kape mi baterie, můžete přijít ještě tento týden?', 'quarantine' => QuarantineReplies::fixedFlags()])
        ->and($conversation['open_proposals'][0]['payload']['kind'])->toBe('handoff')
        // Předání větou přes `answer_card` nejde (zavírá ho `close_handoff`, #616): odpovědi k větě karta nenese (#1809).
        ->and($conversation['open_proposals'][0])->not->toHaveKeys(['answer_question', 'answer_choices', 'answer_own_words', 'requires_signature'])
        ->and($conversation)->not->toHaveKey('open_proposals_not_listed');
});

it('otevřený návrh k termínu nese u částí termínu i den v týdnu (#1185)', function () {
    $scene = Appointments::scene();
    // Pátek 13. 11. 2026 v 8:00 firemního času.
    $appointment = $scene->held($scene->customer(), Appointments::slot('2026-11-13 08:00'));
    Proposals::raise($scene->company, 'question', ['kind' => 'appointment_request', 'appointment_id' => $appointment, 'version' => 1], $appointment, subjectType: 'appointment');

    $appointments = openProposalsAsk($scene)['open_proposals'][0]['appointments'];

    expect($appointments)->toHaveCount(1)
        ->and($appointments[0])->toMatchArray(['start' => '2026-11-13T08:00:00+01:00', 'weekday' => 'pátek']);
});

it('čekající odpověď zákazníkovi nese v kontextu zprávu, na kterou odpovídá (#801)', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Horáková', '+420602111222');
    $input = Rooms::sms($scene->company, '+420602111222', 'Stihli byste to ještě tenhle týden?');
    Proposals::approval($scene->company, (string) $input->roomId, ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'V pátek v osm to stihnu.'], 'reply_to_input_id' => $input->messageId,
    ]]);

    expect(openProposalsAsk($scene)['open_proposals'][0]['customer_message'])
        ->toBe(['source' => 'sms', 'customer' => 'Jana Horáková', 'text' => 'Stihli byste to ještě tenhle týden?', 'quarantine' => QuarantineReplies::fixedFlags()]);
});

it('v noci zná Bára odpovědi v pořadí tlačítek a kdy odložená zpráva odejde; v době zpráv odklad není (#2550)', function (string $at, array $times, ?string $later) {
    $scene = Appointments::scene();
    $input = Rooms::sms($scene->company, '+420602111222', 'Stihli byste to ještě tenhle týden?');
    Outbound::at($at);
    Proposals::approval($scene->company, (string) $input->roomId, ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'V pátek v osm to stihnu.'], 'reply_to_input_id' => $input->messageId,
    ]]);
    $card = openProposalsAsk($scene)['open_proposals'][0];

    expect(array_column($card['answer_choices'], 'send_at'))->toBe($times)
        ->and($card['send_later'] ?? null)->toBe($later);
})->with([
    'pátek 23:00' => ['2026-11-13 23:00', ['2026-11-16T07:00:00Z', 'now'], 'v pondělí v 8:00'],
    'úterý 10:00' => ['2026-11-10 10:00', ['now'], null],
]);

it('oznámení o návratu zákazníka nečeká (#1822), ale Bára o něm ví z `recent_notices` i se zprávou, kterou se zákazník ozval (#856)', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Horáková', '+420602111222');
    $input = Rooms::sms($scene->company, '+420602111222', 'Prosím Vás, ozve se mi někdo?');
    Proposals::id(Proposals::raise($scene->company, NoticeType::NAME, ['text' => TurnQuestion::CUSTOMER_BACK, NoticeType::CUSTOMER_INPUT => $input->messageId], (string) $input->roomId));
    Proposals::id(Proposals::raise($scene->company, NoticeType::NAME, ['text' => 'Provedeno bez ptaní.'], (string) $input->roomId));

    $question = openProposalsQuestion($scene, (string) $input->roomId, 'Kdy můžeš k Horákovým?');

    // Aplikace oznámení ukázala (starý klient poslal „Dobře.“): Bára o něm ví dál.
    foreach (CompanyContext::run($scene->company->id, fn () => Proposal::query()->where('type', NoticeType::NAME)->pluck('id')) as $noticeId) {
        Proposals::answer($scene->company, $scene->workerId, $noticeId, ['acknowledged' => true]);
    }
    $context = openProposalsAsk($scene);
    $notices = collect($context['recent_notices']);

    expect(array_column($context['open_proposals'], 'id'))->toBe([$question])
        ->and($notices->firstWhere('payload.text', TurnQuestion::CUSTOMER_BACK))->toMatchArray([
            'type' => 'notice',
            'customer_message' => ['source' => 'sms', 'customer' => 'Jana Horáková', 'text' => 'Prosím Vás, ozve se mi někdo?', 'quarantine' => QuarantineReplies::fixedFlags()],
        ])
        ->and($notices->firstWhere('payload.text', 'Provedeno bez ptaní.'))->not->toHaveKey('customer_message');
});

it('izolace firem: návrh cizí firmy v kontextu není, vlastní ano', function () {
    $scene = Appointments::scene();
    $own = openProposalsQuestion($scene, Proposals::room($scene->company, '+420602111222'), 'Kdy můžeš k Novákům?');
    $other = Companies::create('Cizí instalatér');
    Proposals::question($other, Proposals::room($other, '+420602111222'));

    expect(array_column(openProposalsAsk($scene)['open_proposals'], 'id'))->toBe([$own]);
});

it('když nic nečeká, v kontextu nic o návrzích není', function () {
    $other = Companies::create('Cizí instalatér');
    Proposals::question($other, Proposals::room($other, '+420602111222'));

    expect(openProposalsAsk(Appointments::scene()))->not->toHaveKey('open_proposals')->not->toHaveKey('open_proposals_not_listed');
});

it('když je otevřených návrhů hodně, kontext nese jen nejnovější od nejstaršího a kolik se nevešlo', function () {
    $scene = Appointments::scene();
    $room = Proposals::room($scene->company, '+420602111222');
    $count = WaitingProposals::LIMIT + 2;
    for ($i = 1; $i <= $count; $i++) {
        openProposalsQuestion($scene, $room, "Otázka {$i}");
        $this->travel(1)->minutes();
    }

    $conversation = openProposalsAsk($scene);

    expect(array_map(fn (array $proposal) => $proposal['payload']['text'], $conversation['open_proposals']))
        ->toBe(array_map(fn (int $i) => "Otázka {$i}", range(3, $count)))
        ->and($conversation['open_proposals_not_listed'])->toBe(2);
});

it('soukromý rozhovor: otázka z vlastního rozhovoru v kontextu je, z rozhovoru kolegy ne', function () {
    $scene = Appointments::scene();
    $colleague = Proposals::tradesman($scene->company);
    $own = openProposalsQuestion($scene, $scene->workerId, 'Mám ti připomenout nákup?', 'conversation');
    openProposalsQuestion($scene, $colleague, 'Mám ti připomenout servis auta?', 'conversation');

    expect(array_column(openProposalsAsk($scene)['open_proposals'], 'id'))->toBe([$own]);
});
