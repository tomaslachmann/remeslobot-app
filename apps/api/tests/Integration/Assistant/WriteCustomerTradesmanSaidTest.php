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
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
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
 * Slova řemeslníka jako opora zprávy zákazníkovi z rozhovoru s ním: kontrola zahajované zprávy dostane od serveru jeho
 * zprávy z okna rozhovoru, které dostal tah (vstupy tahu i dřívější zprávy), jako podklad `tradesman_said` ({@see TradesmanSaid}, #2064 D2).
 * Model žádná id neposílá a kód text nečte (ADR 0041); co z jeho slov zprávu dokládá, posoudí kontrola.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „napiš jí, že přijdu zítra v osm“ | kontrola dostane jeho slova, čas i příjemce, kdo je řemeslník a kdo zákazník (`role`), zpráva odejde |
 * | „Přijdu k ní zítra v osm.“ a v dalším tahu „Jo, napiš jí to.“ | kontrola dostane obě od nejstarší, dřívější s `current` false, zpráva odejde |
 * | dlouhý rozhovor | kontrola dostane jeho slova z téhož okna, které má Bára v historii tahu (žádný vlastní strop počtu) |
 * | cenu řekl dřív v místnosti Dvořáka, zpráva jde Novákové (review #2254 S1) | u jeho dřívějších slov je, čí místnost to byla a že to příjemce není (`customer`); u pokynu tohoto tahu fakt není, i když ho píše z místnosti Dvořáka |
 * | odpověděl na kartu z místnosti bez člověka (skryté číslo; kolo 2 L1) | u jeho slov je zákazník bez jména, který příjemce není |
 * | odpověděl ťuknutím na kartu z místnosti a pak „Napiš jí to.“ (S2) | odpověď je v opoře, i když tah nespustila, s otázkou karty a zákazníkem místnosti |
 * | Bára řekla částku, on „Díky.“ (S4) | text Báry je jen otázka u jeho „Díky.“, mezi jeho slovy není |
 * | odpověď na kartu, která se neprovedla (L1) | jeho slova to nejsou v tom tahu ani později |
 * | zpráva, která přišla za běhu tahu a tah ji ještě nevzal | v opoře není |
 * | v rozhovoru jiné firmy, kolegy nebo od Báry | mezi jeho slovy to není |
 * | kontrola najde údaj, který v jeho slovech není | nic neodejde, výsledek vede na otázku řemeslníkovi |
 * | termín řekl o jiném zákazníkovi, než kterého Bára vybrala | kontrola příjemce ověřuje, její nález zprávu zastaví |
 * | ťukl „Ano“ na otázku Báry | kontrola dostane jeho odpověď i otázku |
 * | píše Hlídač | kontrola podklad `tradesman_said` nedostane, zpráva odejde |
 * | táž věta přes `write_customer`, zrušení a nabídku termínu (#2064) | jedna kontrola, jeden pokyn, stejná jeho slova s časem a kalendářem, příjemce u všech |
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

/** Volání `write_customer` Novákové; jeho slova dodá kontrole server. */
function wcsWrite(string $text = WCS_TEXT, string $id = 'call_write'): Reply
{
    return Reply::withToolCall(WriteCustomerTool::NAME, ['name' => 'Jana Nováková', 'text' => $text, 'topic' => 'appointments'], id: $id);
}

/** Co z jeho slov první kontrola dostala: znění a jestli je z tohoto tahu. @return list<array{string, bool}> */
function wcsWords(FakeModel $model): array
{
    return array_map(fn (array $fact): array => [$fact['content']['said'], $fact['content'][TradesmanSaid::CURRENT]], wcsSaid(wcsFacts($model)[0]));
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

/** Doběhnou následky událostí (výsledek karty v rozhovoru). */
function wcsDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/** Zprávy Báry Novákové na pokyn řemeslníka. @return list<RoomMessage> */
function wcsSent(Appointments $scene, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, $room), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Tradesman));
}

it('„napiš jí, že přijdu zítra v osm“: kontrola dostane jeho slova, čas i příjemce a zpráva odejde', function () {
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite(), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí, že přijdeš zítra v osm.'),
    ]);
    $said = wcsSaid(wcsFacts($model)[0]);
    $recipient = array_values(array_filter(wcsFacts($model)[0], fn (array $fact) => $fact['kind'] === ClaimCheck::RECIPIENT));

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and($said)->toHaveCount(1)
        ->and($said[0]['content']['said'])->toBe(WCS_SAID)
        ->and($said[0]['content'][TradesmanSaid::CURRENT])->toBeTrue()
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
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite('Pan Hájek přijde {time:1}.'), wcsWrite(id: 'call_words'), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.'),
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
        wcsWrite('Dobrý den, pan Hájek přijde zítra, v úterý 10. 11. v 8:00, práce bude stát 5 000 Kč.'),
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
        wcsWrite(), ReplyTurns::checkFinds('pan Hájek k vám přijde zítra'), Reply::withText('Spletla jsem si zákazníka.'),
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

it('termín řekl v dřívějším tahu: kontrola dostane obě jeho zprávy od nejstarší, pozná tu dřívější a zpráva odejde', function () {
    TradesmanTurns::ask($this->scene, 'K Novákové přijdu zítra v osm.', [Reply::withText('Dobře.')]);

    $model = TradesmanTurns::ask($this->scene, 'Jo, napiš jí to.', [wcsWrite(), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and(wcsWords($model))->toBe([['K Novákové přijdu zítra v osm.', false], ['Jo, napiš jí to.', true]])
        ->and(array_column(wcsSaid(wcsFacts($model)[0]), 'content')[0]['at'])->toHaveKey('calendar')
        ->and(app(InitiatedMessageCheck::class)->instructions())->toContain('content.current true má zpráva, na kterou parťák teď reaguje')
        ->and(wcsSent($this->scene, $this->room))->toHaveCount(1);
});

it('kontrola dostane jeho slova z téhož okna rozhovoru, které má Bára v historii tahu: žádný vlastní strop počtu', function () {
    foreach (range(1, 35) as $n) {
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => "Zpráva {$n}."]);
    }
    // Tah vezme nejvýš 20 vstupů, proto dva.
    foreach ([1, 2] as $turn) {
        FakeModel::swap([Reply::withText('Dobře.')]);
        TradesmanTurns::run($this->scene);
    }

    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [wcsWrite(), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);
    $history = TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['history'];
    $seen = array_column(array_filter($history, fn (array $said) => $said['author'] === EntryAuthor::Tradesman->value), 'text');

    expect(wcsWords($model))->toBe([...array_map(fn (string $text): array => [$text, false], $seen), [WCS_SAID, true]])
        ->and(count($seen))->toBeGreaterThan(10)
        ->and($seen)->toContain('Zpráva 35.')->not->toContain('Zpráva 1.');
});

it('slova z místnosti zákazníka nesou, koho se týkala a jestli je to příjemce: cena pro Dvořáka zprávu Novákové nepodepře (review #2254 S1)', function () {
    People::create($this->scene->company, 'Karel Dvořák', '+420777555111');
    $dvorak = (string) Rooms::sms($this->scene->company, '+420777555111', 'Dobrý den, kolik by stála podlaha?')->roomId;
    TradesmanTurns::ask($this->scene, 'Řekni mu, že to bude 5 000.', [Reply::withText('Dobře.')], $dvorak);
    TradesmanTurns::ask($this->scene, 'A sem přijdu zítra v osm.', [Reply::withText('Dobře.')], $this->room);

    // Pokyn tohoto tahu píše z místnosti Dvořáka: fakt o místnosti u něj není, komu psát, z něj vybrala Bára (kolo 2 S1).
    $model = TradesmanTurns::ask($this->scene, 'Napiš Novákové, kolik to bude.', [
        wcsWrite('Dobrý den, paní Nováková, bude to 5 000 Kč.'), ReplyTurns::checkFinds('5 000 Kč'), Reply::withText('Cenu pro paní Novákovou jsi neřekl.'),
    ], $dvorak);
    $customers = array_map(fn (array $fact): array => [$fact['content']['said'], $fact['content'][TradesmanSaid::CUSTOMER] ?? null], wcsSaid(wcsFacts($model)[0]));

    expect($customers)->toBe([
        ['Řekni mu, že to bude 5 000.', ['name' => 'Karel Dvořák', 'is_recipient' => false]],
        ['A sem přijdu zítra v osm.', ['name' => 'Jana Nováková', 'is_recipient' => true]],
        ['Napiš Novákové, kolik to bude.', null],
    ])
        ->and(app(InitiatedMessageCheck::class)->instructions())->toContain('Taková slova s is_recipient false příjemci nic nedokládají.')->toContain('nikoho nejmenoval ani jinak neoznačil a content.customer má is_recipient false')->toContain('U zprávy s current true content.customer není')
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('odpověď ťuknutím na kartu z místnosti, která tah nespustila, je v opoře i s otázkou a zákazníkem místnosti (review #2254 S2)', function (bool $sameTurn) {
    // Dřívější tah skončil, nebo jeho zprávu tah ještě nevzal: odpověď na kartu leží před prvním vstupem tahu, nebo mezi jeho vstupy.
    $sameTurn
        ? Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Mrkni na Novákovou.'])
        : TradesmanTurns::ask($this->scene, 'Mrkni na Novákovou.', [Reply::withText('Mrknu.')]);
    $question = 'Kolik bude oprava u paní Novákové?';
    $card = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => $question, 'options' => ['9 500 Kč', '12 000 Kč']], $this->room));
    // Karta z místnosti bez tahu v rozhovoru (založil ji kód): výsledek dostane ten, kdo ji vyřídil, a tah nespustí (#802).
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['turn_id' => null]);
    wcsDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => '9 500 Kč']);
    wcsDrain();
    $outcomes = array_filter(TradesmanTurns::entries($this->scene), fn (array $entry): bool => $entry[0] === 'proposal_outcome');

    $model = TradesmanTurns::ask($this->scene, 'Napiš jí to.', [
        wcsWrite('Dobrý den, paní Nováková, oprava bude stát 9 500 Kč.'), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí cenu.'),
    ]);
    $said = array_column(wcsSaid(wcsFacts($model)[0]), 'content');

    // Výsledek karty z místnosti tah nespouští (`starts_turn` nemá): vstupem tahu není, a proto má `current` false.
    expect($outcomes)->toHaveCount(1)
        ->and(array_map(fn (array $content): array => array_diff_key($content, ['at' => true, 'question' => true]), $said))->toBe([
            ['said' => 'Mrkni na Novákovou.', TradesmanSaid::CURRENT => $sameTurn],
            ['said' => '9 500 Kč', TradesmanSaid::CUSTOMER => ['name' => 'Jana Nováková', 'is_recipient' => true], TradesmanSaid::CURRENT => false],
            ['said' => 'Napiš jí to.', TradesmanSaid::CURRENT => true],
        ])
        ->and($said[1]['question'])->toBe($question)
        ->and(wcsSent($this->scene, $this->room))->toHaveCount(1);
})->with(['po dřívějším tahu' => [false], 'mezi vstupy téhož tahu' => [true]]);

it('odpověď na kartu z místnosti bez člověka (skryté číslo): zákazník bez jména, který příjemce není (review #2254 kolo 2 L1)', function () {
    $hidden = (string) Rooms::hiddenCall($this->scene->company, 'call-hidden-1')->roomId;
    $card = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => 'Kolik mu mám říct?', 'options' => ['5 000 Kč', '7 000 Kč']], $hidden));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['turn_id' => null]);
    wcsDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => '5 000 Kč']);
    wcsDrain();

    $model = TradesmanTurns::ask($this->scene, 'Napiš Novákové, kolik to bude.', [
        wcsWrite('Dobrý den, paní Nováková, bude to 5 000 Kč.'), ReplyTurns::checkFinds('5 000 Kč'), Reply::withText('Cenu pro paní Novákovou jsi neřekl.'),
    ]);
    $customers = array_map(fn (array $fact): array => [$fact['content']['said'], $fact['content'][TradesmanSaid::CUSTOMER] ?? null], wcsSaid(wcsFacts($model)[0]));

    expect($customers)->toBe([['5 000 Kč', ['is_recipient' => false]], ['Napiš Novákové, kolik to bude.', null]])
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('částka od Báry a jeho „Díky.“: text Báry je u jeho slov jen jako otázka, jeho tvrzení to není (review #2254 S4)', function () {
    TradesmanTurns::ask($this->scene, 'Kolik vychází Nováková?', [Reply::withText('U Novákové to vychází na 12 000 Kč.')]);
    TradesmanTurns::ask($this->scene, 'Díky.', [Reply::withText('Není zač.')]);

    $model = TradesmanTurns::ask($this->scene, 'Napiš jí cenu.', [
        wcsWrite('Dobrý den, paní Nováková, bude to 12 000 Kč.'), ReplyTurns::checkFinds('12 000 Kč'), Reply::withText('Mám jí napsat 12 000 Kč?'),
    ]);
    $said = array_map(fn (array $fact): array => array_diff_key($fact['content'], ['at' => true, TradesmanSaid::CURRENT => true]), wcsSaid(wcsFacts($model)[0]));

    expect($said)->toBe([
        ['said' => 'Kolik vychází Nováková?'],
        ['said' => 'Díky.', 'question' => 'U Novákové to vychází na 12 000 Kč.'],
        ['said' => 'Napiš jí cenu.', 'question' => 'Není zač.'],
    ])
        ->and(app(InitiatedMessageCheck::class)->instructions())->toContain('Text v content.question napsal parťák, ne řemeslník, a sám nic nedokládá.')
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('odpověď na kartu, která se neprovedla, jeho slova nejsou ani o tah později (review #2254 L1)', function (bool $failed) {
    $card = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => 'Mám Novákové nabídnout úterý v osm?', 'options' => ['Ano', 'Ne']], $this->scene->workerId, subjectType: 'conversation'));
    wcsDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'Ano']);
    wcsDrain();
    FakeModel::swap([Reply::withText('Dobře.')]);
    TradesmanTurns::run($this->scene);
    // Neprovedení složíme stavem: otázka sama příkaz nemá, neprovedená bývá karta s krokem (obsazený čas).
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['outcome' => $failed ? 'failed' : 'answered']);

    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [wcsWrite(), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);

    expect(array_column(wcsWords($model), 0))->toBe($failed ? [WCS_SAID] : ['Ano', WCS_SAID]);
})->with(['neprovedená' => [true], 'provedená' => [false]]);

it('zpráva, která přišla za běhu tahu a tah ji ještě nevzal, v opoře není', function () {
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        function (): Reply {
            Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Vlastně až v devět.']);

            return wcsWrite();
        },
        ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.'), Reply::withText('Opravím to.'),
    ]);

    expect(wcsWords($model))->toBe([[WCS_SAID, true]]);
});

it('zprávy z rozhovoru jiné firmy, kolegy ani odpovědi Báry mezi jeho slovy nejsou', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    Conversations::append($other->tradesman(), $other->workerId, 'text_user', ['text' => 'Slova jiné firmy.']);
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague);
    Conversations::append(Actor::tradesman($this->scene->company->id, $colleague->id), $colleague->id, 'text_user', ['text' => 'Slova kolegy.']);
    TradesmanTurns::ask($this->scene, 'Novákové přijdu zítra v osm.', [Reply::withText('Slova Báry.')]);

    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [wcsWrite(), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);

    expect(array_column(wcsWords($model), 0))->toBe(['Novákové přijdu zítra v osm.', WCS_SAID]);
});

it('ťukl „Ano“ na otázku Báry: kontrola dostane jeho odpověď i otázku, takže „Ano“ něco znamená', function () {
    $question = 'Mám Novákové napsat, že přijdeš zítra v osm?';
    $proposal = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => $question, 'options' => ['Ano', 'Ne']], $this->scene->workerId, subjectType: 'conversation'));
    wcsDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Ano']);
    wcsDrain();

    $model = FakeModel::swap([wcsWrite(), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);
    TradesmanTurns::run($this->scene);
    $said = wcsSaid(wcsFacts($model)[0]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false]])
        ->and($said)->toHaveCount(1)
        ->and($said[0]['content'])->toMatchArray(['said' => 'Ano', 'question' => $question]);
});

it('Hlídač jeho slova z rozhovoru nedostane: kontrola podklad tradesman_said nedostane a zpráva odejde', function () {
    TradesmanTurns::ask($this->scene, WCS_SAID, [Reply::withText('Dobře.')]);
    $company = $this->scene->company;
    CompanyActions::run($company, new RecordCue('room', $this->room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, pošlete nám prosím fotky koupelny.', 'topic' => 'messages'], id: 'call_write'),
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
        WriteCustomerTool::NAME => wcsWrite(),
        CancelAppointmentTool::NAME => fn () => Reply::withToolCall(CancelAppointmentTool::NAME, [
            'said' => 'přijdu zítra v osm', 'appointment_id' => $agreed, 'text' => 'Pan Hájek {time:1} bohužel nestihne, termín ruší.',
        ], id: 'call_cancel'),
        OfferAppointmentTool::NAME => fn () => Reply::withToolCall(OfferAppointmentTool::NAME, [
            'said' => 'přijdu zítra v osm', 'job_id' => $this->scene->jobId, 'kind' => 'survey',
            'parts' => [['date' => '2026-11-10', 'from_time' => '08:00', 'to_time' => null]],
            'text' => 'Dobrý den, pan Hájek by k vám přišel {time:1}.',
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
    // Jeho poslední zpráva, ta s pokynem: dřívější z předchozích kol smyčky se u nástrojů liší.
    $words = fn (Prompt $check): array => array_column(array_slice(wcsSaid(ReplyTurns::checkInput($check)['facts']), -1), 'content');
    $kinds = fn (Prompt $check): array => collect(ReplyTurns::checkInput($check)['facts'])->pluck('kind')->unique()->sort()->values()->all();

    expect(array_map(fn (array $prompts) => count($prompts), $checks))->toBe(array_fill_keys(array_keys($calls), 1))
        ->and(array_unique(array_map(fn (array $prompts) => $prompts[0]->stablePrefix[0]->text, $checks)))->toBe([WriteCustomerTool::NAME => (new InitiatedMessageCheck)->instructions()])
        ->and($words($checks[CancelAppointmentTool::NAME][0]))->toBe($words($checks[WriteCustomerTool::NAME][0]))
        ->and($words($checks[OfferAppointmentTool::NAME][0]))->toBe($words($checks[WriteCustomerTool::NAME][0]))
        ->and($kinds($checks[WriteCustomerTool::NAME][0]))->toContain(ClaimCheck::SPEAKS_FOR, ClaimCheck::RECIPIENT)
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
