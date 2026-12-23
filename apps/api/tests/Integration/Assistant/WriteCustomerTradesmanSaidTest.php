<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\Guides\CheckFactsGuide;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;
use Tests\Support\Users\NamedMembers;

/*
 * Slova řemeslníka jako opora zprávy zákazníkovi z rozhovoru s ním (#1997 díl 2c): `write_customer` odkáže polem
 * `tradesman_said` na jeho zprávy z tohoto tahu a kontrola zahajované zprávy je dostane jako podklad `tradesman_said`
 * ({@see TradesmanSaid}). Kód text nečte (ADR 0041), ověří jen, že ID je jeho zpráva z tohoto tahu. Slepý falešný model:
 * ID smí poslat jen to, které viděl v promptu, jinak to test říká výslovně.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „napiš jí, že přijdu zítra v osm“, zpráva odkáže na jeho zprávu tohoto tahu | kontrola dostane jeho slova, čas i příjemce, kdo je řemeslník a kdo zákazník (`role`), zpráva odejde |
 * | ID velkými písmeny a totéž ID dvakrát | jeden podklad, zpráva odejde |
 * | chybné ID za opakovaným | číslo odkazu je jeho pořadí ve volání |
 * | kontrola najde údaj, který v jeho slovech není | nic neodejde, výsledek vede na otázku řemeslníkovi |
 * | termín řekl o jiném zákazníkovi, než kterého Bára vybrala | kontrola příjemce ověřuje, její nález zprávu zastaví |
 * | odkaz na jeho zprávu z dřívějšího tahu | nic neodejde, kontrola neběží, výsledek nevede na druhý nástroj (#2064) |
 * | odkaz na zprávu cizího rozhovoru, kolegy, Báry nebo podvržené ID | dopadne stejně jako starý vstup |
 * | ťukl „Ano“ na otázku Báry, zpráva odkáže na výsledek karty | kontrola dostane jeho odpověď i otázku |
 * | doptání bez odkazu | kontrola podklad `tradesman_said` nedostane, zpráva odejde s původem `assistant` |
 * | Hlídač pošle pole s ID jeho zprávy | pole nečte, kontrola podklad `tradesman_said` nedostane, zpráva odejde |
 * | táž věta přes `write_customer`, kartu se zněním a nabídku termínu (#2064) | jedna kontrola, jeden pokyn, stejná jeho slova s časem a kalendářem |
 * | zpráva s místem `{time:1}`, které `write_customer` nevyplňuje (živá zkouška #2168) | kontrola neběží, nic neodejde, výsledek říká, které místo v textu zůstalo; druhé volání bez místa odejde |
 * | jeden pokyn kontroly (#2064) | odstavec o jeho slovech, o dni a o čase od kódu je v něm jednou, pravidlo „nic nezpřesňuje“ zmizelo |
 */

uses(CleanDatabase::class);

const WCS_SAID = 'Napiš Novákové, že přijdu zítra v osm.';

const WCS_TEXT = 'Dobrý den, paní Nováková, pan Hájek k vám přijde zítra, v úterý 10. 11. v 8:00.';

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    // Řemeslník s tvary jména: kontrola pak dostane i podklad `speaks_for`, za koho Bára mluví.
    $company = Companies::create('Hájek podlahy');
    $this->scene = Appointments::scene($company, workerId: NamedMembers::add($company, 'Jan Hájek', 'male', NamedMembers::HAJEK)->id);
    Rules::messagesDefault($this->scene->company);
    // Nováková napsala SMS a jednu zahájenou zprávu už dostala: představení má za sebou.
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    $this->room = (string) Rooms::sms($this->scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    Outbound::send($this->scene->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-09 10:05');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Volání `write_customer` Novákové na pokyn řemeslníka; `$said` dává ID až v čase volání, kdy jeho zpráva je.
 *
 * @param  Closure(): list<string>|null  $said
 * @return Closure(Prompt): Reply
 */
function wcsWrite(?Closure $said, string $text = WCS_TEXT, string $id = 'call_write'): Closure
{
    return fn (Prompt $prompt): Reply => Reply::withToolCall(WriteCustomerTool::NAME, [
        'name' => 'Jana Nováková', 'text' => $text, 'topic' => 'appointments',
        ...($said === null ? [] : [TradesmanWriting::MESSAGE_IDS => $said()]),
    ], id: $id);
}

/** Podklady kontrolních volání zahajované zprávy, každé volání zvlášť. @return list<list<array<string, mixed>>> */
function wcsFacts(FakeModel $model): array
{
    $checks = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));

    return array_map(fn (Prompt $check): array => ReplyTurns::checkInput($check)['facts'], $checks);
}

/** Podklady `tradesman_said` jednoho kontrolního volání. @param list<array<string, mixed>> $facts @return list<array<string, mixed>> */
function wcsSaid(array $facts): array
{
    return array_values(array_filter($facts, fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_SAID));
}

/** Zprávy Báry Novákové na pokyn řemeslníka. @return list<RoomMessage> */
function wcsSent(Appointments $scene, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, $room), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Tradesman));
}

it('„napiš jí, že přijdu zítra v osm“: kontrola dostane jeho slova, čas i příjemce a zpráva odejde', function () {
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene)]), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí, že přijdeš zítra v osm.'),
    ]);
    $said = wcsSaid(wcsFacts($model)[0]);
    $recipient = array_values(array_filter(wcsFacts($model)[0], fn (array $fact) => $fact['kind'] === ClaimCheck::RECIPIENT));

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and($said)->toHaveCount(1)
        ->and($said[0]['content']['said'])->toBe(WCS_SAID)
        ->and($said[0]['content']['at'])->toMatchArray(['date' => '2026-11-09', 'time' => '10:05'])->toHaveKey('weekday')
        // Příjemce, ať kontrola pozná slova o jiném zákazníkovi (review #2061 S1); porozumění je na evalu (TODO(#746)).
        // Vlastní podklad, ne pole u jeho slov: jinak ho kontrola nepoznala a hlásila „jiného zákazníka“ (live37).
        ->and($said[0]['content'])->not->toHaveKey('to')
        ->and($recipient)->toHaveCount(1)
        ->and($recipient[0]['content']['name'])->toBe('Jana Nováková')
        // Kdo je kdo, jako fakt (živá zkouška #2168: kontrola pletla pana Hájka ze `speaks_for` se zákazníkem).
        ->and($recipient[0]['content']['role'])->toBe('zákazník')
        ->and(array_column(wcsFacts($model)[0], 'content', 'kind')[ClaimCheck::SPEAKS_FOR])->toMatchArray(['role' => 'řemeslník', 'name' => 'pan Hájek'])
        ->and($recipient[0]['content']['identifiers'])->toHaveCount(1)
        ->and(wcsSent($this->scene, $this->room))->toHaveCount(1)
        ->and(wcsSent($this->scene, $this->room)[0]->body)->toBe(WCS_TEXT);
});

it('místo {time:1}, které write_customer nevyplňuje: kontrola neběží, nic neodejde a Bára dostane fakt, které místo v textu zůstalo', function () {
    $said = fn () => [TradesmanTurns::lastSaid($this->scene)];
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite($said, 'Pan Hájek přijde {time:1}.'), wcsWrite($said, id: 'call_words'), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.'),
    ]);
    [[$result, $error]] = ReplyTurns::results($model);

    expect($error)->toBeTrue()
        ->and($result)->toBe(sprintf(OutgoingText::UNFILLED, WriteCustomerTool::UNSENT, '{time:1}'))
        // Kontrola běžela jen nad druhým voláním: text s místem k ní nedošel a zákazník dostal jen zprávu beze závorek.
        ->and(wcsFacts($model))->toHaveCount(1)
        ->and(array_map(fn (RoomMessage $message) => $message->body, wcsSent($this->scene, $this->room)))->toBe([WCS_TEXT]);
});

it('údaj, který v jeho slovech není: kontrola ho najde, nic neodejde a výsledek vede na otázku řemeslníkovi', function () {
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene)], 'Dobrý den, pan Hájek přijde zítra, v úterý 10. 11. v 8:00, práce bude stát 5 000 Kč.'),
        ReplyTurns::checkFinds('5 000 Kč'), Reply::withText('Cenu jsi neřekl, kolik to bude?'),
    ]);
    [[$result, $error]] = ReplyTurns::results($model);

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(WriteCustomerTool::UNSENT)->toContain(InstructedMessageChannel::INSTEAD)->not->toContain('draft_customer_message')
        ->and(wcsSaid(wcsFacts($model)[0]))->toHaveCount(1)
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('termín řekl o Dvořákovi, ale Bára vybrala Novákovou: kontrola dostane obě jména s pokynem příjemce ověřit a její nález zprávu zastaví', function () {
    $model = TradesmanTurns::ask($this->scene, 'Napiš Dvořákovi, že přijdu zítra v osm.', [
        wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene)]), ReplyTurns::checkFinds('pan Hájek k vám přijde zítra'), Reply::withText('Spletla jsem si zákazníka.'),
    ]);
    [[$result, $error]] = ReplyTurns::results($model);
    $facts = array_column(wcsFacts($model)[0], 'content', 'kind');

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(WriteCustomerTool::UNSENT)
        ->and($facts[ClaimCheck::RECIPIENT]['name'])->toBe('Jana Nováková')
        ->and($facts[ClaimCheck::TRADESMAN_SAID]['said'])->toContain('Dvořákovi')
        // Zákazníka vybírá model: kontrola to musí vědět, jinak by záměnu brala za ověřenou (review #2164 S2).
        ->and(app(InitiatedMessageCheck::class)->instructions())->toContain('Vybral ho parťák z údajů firmy, které nevidíš, a mohl se splést.')->not->toContain('určil ho kód')
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('jeho zpráva z dřívějšího tahu oporou není: nic neodejde, kontrola neběží a výsledek nevede na druhý nástroj', function () {
    TradesmanTurns::ask($this->scene, 'Novákové přijdu zítra v osm.', [Reply::withText('Dobře.')]);
    $older = TradesmanTurns::lastSaid($this->scene);
    BlindFake::knows($older, 'jeho zpráva z dřívějšího tahu: test hlídá, že oporou zprávy zákazníkovi není');

    $model = TradesmanTurns::ask($this->scene, 'Napiš jí to.', [wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene), $older]), Reply::withText('Zopakuj mi prosím, kdy přijdeš.')]);

    expect(ReplyTurns::results($model))->toBe([[sprintf(TradesmanSaid::NOT_IN_TURN, 2), true]])
        ->and(TradesmanSaid::NOT_IN_TURN)->not->toContain('draft_customer_message')
        ->and(wcsFacts($model))->toBe([])
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('zpráva cizího rozhovoru, kolegy, Báry ani podvržené ID oporou nejsou a dopadnou stejně', function (Closure $entryOf) {
    $id = $entryOf($this->scene);
    BlindFake::knows($id, 'schválně cizí nebo podvržené ID zprávy: test hlídá, že opora neprojde');

    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [wcsWrite(fn () => [$id]), Reply::withText('Dám ti to na kartu.')]);

    expect(ReplyTurns::results($model))->toBe([[sprintf(TradesmanSaid::NOT_IN_TURN, 1), true]])
        ->and(wcsFacts($model))->toBe([])
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
})->with([
    'zpráva řemeslníka jiné firmy' => [function (): string {
        $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
        $id = (string) Str::uuid7();
        Conversations::append($other->tradesman(), $other->workerId, 'text_user', ['text' => WCS_SAID], entryId: $id);

        return $id;
    }],
    'zpráva kolegy z téže firmy' => [function (Appointments $scene): string {
        $colleague = Companies::user();
        Companies::addMember($scene->company, $colleague);
        $id = (string) Str::uuid7();
        Conversations::append(Actor::tradesman($scene->company->id, $colleague->id), $colleague->id, 'text_user', ['text' => WCS_SAID], entryId: $id);

        return $id;
    }],
    'odpověď Báry v jeho rozhovoru' => [function (Appointments $scene): string {
        $id = (string) Str::uuid7();
        Conversations::append(Actor::system($scene->company->id), $scene->workerId, 'text_assistant', ['text' => 'Přijdeš zítra v osm.'], entryId: $id);

        return $id;
    }],
    'ID, které neexistuje' => [fn (): string => (string) Str::uuid7()],
]);

it('doptání bez odkazu: kontrola podklad tradesman_said nedostane a zpráva odejde z vlastní iniciativy', function () {
    $ask = 'Dobrý den, paní Nováková, pošlete nám prosím fotky koupelny.';
    $model = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [
        wcsWrite(null, $ask), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí, ať pošle fotky.'),
    ]);
    $own = array_values(array_filter(Outbound::outgoing($this->scene->company, $this->room), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Assistant && $message->template === null));

    // Bez odkazu není pokyn (návrh #2064 díl 2): původ `assistant`, v okně zpráv pod stropem odejde.
    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and(wcsSaid(wcsFacts($model)[0]))->toBe([])
        ->and(wcsSent($this->scene, $this->room))->toBe([])
        ->and($own)->toHaveCount(1);
});

it('ťukl „Ano“ na otázku Báry: kontrola dostane jeho odpověď i otázku, takže „Ano“ něco znamená', function () {
    $question = 'Mám Novákové napsat, že přijdeš zítra v osm?';
    $drain = function (): void {
        do {
            $processed = app(EventConsumers::class)->run();
        } while ($processed > 0);
    };
    $proposal = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => $question, 'options' => ['Ano', 'Ne']], $this->scene->workerId, subjectType: 'conversation'));
    $drain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Ano']);
    $drain();

    $model = FakeModel::swap([wcsWrite(fn () => [TradesmanTurns::lastOutcome($this->scene)]), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);
    TradesmanTurns::run($this->scene);
    $said = wcsSaid(wcsFacts($model)[0]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and($said)->toHaveCount(1)
        ->and($said[0]['content'])->toMatchArray(['said' => 'Ano', 'question' => $question]);
});

it('ID velkými písmeny a totéž ID dvakrát: jeden podklad a zpráva odejde', function () {
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite(fn () => [strtoupper(TradesmanTurns::lastSaid($this->scene)), TradesmanTurns::lastSaid($this->scene)]), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.'),
    ]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and(wcsSaid(wcsFacts($model)[0]))->toHaveCount(1)
        ->and(wcsSent($this->scene, $this->room))->toHaveCount(1);
});

it('chybné ID za opakovaným: číslo odkazu v chybě je jeho pořadí ve volání', function () {
    $bogus = (string) Str::uuid7();
    BlindFake::knows($bogus, 'podvržené ID: test hlídá číslo odkazu v chybě');

    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene), TradesmanTurns::lastSaid($this->scene), $bogus]), Reply::withText('Dám ti to na kartu.'),
    ]);

    expect(ReplyTurns::results($model))->toBe([[sprintf(TradesmanSaid::NOT_IN_TURN, 3), true]])
        ->and(wcsFacts($model))->toBe([]);
});

it('Hlídač pole s ID jeho zprávy nečte: kontrola podklad tradesman_said nedostane a zpráva odejde', function () {
    TradesmanTurns::ask($this->scene, WCS_SAID, [Reply::withText('Dobře.')]);
    $id = TradesmanTurns::lastSaid($this->scene);
    BlindFake::knows($id, 'zpráva řemeslníka z jeho rozhovoru: test hlídá, že Hlídač ji oporou nedostane');
    $company = $this->scene->company;
    CompanyActions::run($company, new RecordCue('room', $this->room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, pošlete nám prosím fotky koupelny.', 'topic' => 'messages', TradesmanWriting::MESSAGE_IDS => [$id]], id: 'call_write'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::run($company, $this->room, AssistantMode::Watcher);

    $own = array_filter(Outbound::outgoing($company, $this->room), fn (RoomMessage $message) => $message->template === null && $message->initiated_by === InitiatedBy::Assistant);

    expect(wcsFacts($model))->toHaveCount(1)
        ->and(wcsSaid(wcsFacts($model)[0]))->toBe([])
        ->and($own)->toHaveCount(1);
});

it('táž věta řemeslníka přes write_customer, zrušení i nabídku termínu: jedna kontrola, jeden pokyn a stejná jeho slova i ostatní podklady', function () {
    $agreed = $this->scene->agreed(Appointments::slot('2026-11-12 09:00'));
    Turns::drainEvents();
    BlindFake::knows($agreed, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
    BlindFake::knows($this->scene->jobId, 'zakázka z přípravy testu; vyhledání, ze kterého by ji Bára měla, test vynechává');
    $calls = [
        WriteCustomerTool::NAME => wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene)]),
        CancelAppointmentTool::NAME => fn () => Reply::withToolCall(CancelAppointmentTool::NAME, [
            'said' => 'přijdu zítra v osm', 'appointment_id' => $agreed, 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.', 'claims' => TradesmanTurns::saidClaims($this->scene),
        ], id: 'call_cancel'),
        OfferAppointmentTool::NAME => fn () => Reply::withToolCall(OfferAppointmentTool::NAME, [
            'said' => 'přijdu zítra v osm', 'job_id' => $this->scene->jobId, 'kind' => 'survey',
            'parts' => [['date' => '2026-11-10', 'from_time' => '08:00', 'to_time' => null]],
            'text' => 'Dobrý den, pan Hájek by k vám přišel {time:1}.', 'claims' => TradesmanTurns::saidClaims($this->scene),
        ], id: 'call_offer'),
    ];
    $checks = [];
    foreach ($calls as $tool => $call) {
        $model = TradesmanTurns::ask($this->scene, WCS_SAID, [$call, ReplyTurns::checkFinds('zítra'), Reply::withText('Nepovedlo se.')]);
        Turns::drainEvents();
        // Jeho další zpráva: poslední odpověď Báry pak není otázka, na kterou by odpovídal další tah (`AnsweredQuestion`).
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Zkusíme to jinak.']);
        $checks[$tool] = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
    }
    $words = fn (Prompt $check): array => array_column(wcsSaid(ReplyTurns::checkInput($check)['facts']), 'content');
    // Druhy podkladů bez příjemce: ten zatím nese jen write_customer (TODO(#2064) D2).
    $kinds = fn (Prompt $check): array => collect(ReplyTurns::checkInput($check)['facts'])->pluck('kind')->diff([ClaimCheck::RECIPIENT])->sort()->values()->all();

    expect(array_map(fn (array $prompts) => count($prompts), $checks))->toBe(array_fill_keys(array_keys($calls), 1))
        ->and(array_unique(array_map(fn (array $prompts) => $prompts[0]->stablePrefix[0]->text, $checks)))->toBe([WriteCustomerTool::NAME => (new InitiatedMessageCheck)->instructions()])
        ->and($words($checks[CancelAppointmentTool::NAME][0]))->toBe($words($checks[WriteCustomerTool::NAME][0]))
        ->and($words($checks[OfferAppointmentTool::NAME][0]))->toBe($words($checks[WriteCustomerTool::NAME][0]))
        ->and($kinds($checks[WriteCustomerTool::NAME][0]))->toContain(ClaimCheck::SPEAKS_FOR)
        ->and($kinds($checks[CancelAppointmentTool::NAME][0]))->toBe($kinds($checks[WriteCustomerTool::NAME][0]))
        ->and($kinds($checks[OfferAppointmentTool::NAME][0]))->toBe($kinds($checks[WriteCustomerTool::NAME][0]))
        ->and($words($checks[WriteCustomerTool::NAME][0])[0]['said'])->toBe(WCS_SAID)
        // Čas jeho slov s kalendářem dnů, ve kterém kontrola „zítra“ najde a nepočítá ho.
        ->and($words($checks[WriteCustomerTool::NAME][0])[0]['at']['calendar'][1])->toBe(['date' => '2026-11-10', 'weekday' => 'úterý', 'week' => 'tento týden'])
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('jeden pokyn kontroly: jeho slova, den a čas od kódu v něm jsou jednou a pravidlo „nic nezpřesňuje“ zmizelo', function () {
    $instructions = (new InitiatedMessageCheck)->instructions();

    expect(substr_count($instructions, CheckFactsGuide::TRADESMAN_SAID))->toBe(1)
        ->and(substr_count($instructions, CheckFactsGuide::SPOKEN_DAY))->toBe(1)
        ->and(substr_count($instructions, CheckFactsGuide::TIMES))->toBe(1)
        ->and($instructions)->toContain('Takový převod nebo doplnění dne je věrné předání, ne přidání ani zpřesnění')
        ->and($instructions)->toContain('Den nebo datum, které z jeho slov a té chvíle neplyne, je nález.')
        ->and($instructions)->not->toContain('nic nepřidává, nezpřesňuje ani nemění');
});
