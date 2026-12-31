<?php

use App\Domain\Actions\Actions;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\QuoteFollowUp\QuoteFollowUpOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\TemplateDraft;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Quotes\Actions\DiscardQuoteEdit;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Proposals\SendAt;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Dokud čeká otázka po vrácené změně nabídky („Původní nabídku na 8 750 Kč … zákazník nedostal. Mám mu ji poslat?“, ADR 0050),
 * Bára tutéž nabídku sama nepřipomene (#2522; zakladatel 27. 12. 2026: „Ano, samostatný tiket (Recommended)“). Totéž pravidlo
 * jako u faktury drží `ReturnedReminderQuestionTest`. Zákazník dostal 1. verzi (7 000 Kč); zprávu s 2. verzí (8 750 Kč)
 * zastavila další úprava a tu řemeslník zahodil. Výchozí dohoda připomenutí nabídky pouští bez karty.
 *
 * | Otázka čeká a mezitím | Výsledek |
 * |---|---|
 * | Bára chce nabídku připomenout z myšlení (událost, časovač; dohoda „sama“ i „zeptej se“) | nic nevznikne; dozví se, na co se řemeslníka ptá |
 * | zákazník ještě nedostal žádnou verzi | totéž; ne rada napsat mu vlastními slovy |
 * | otázka je na odpověď s cenou, ne na „Posílám nabídku“ | totéž |
 * | Bára po dni nabídne otázku zrušit | drží dál |
 * | řemeslník řekne „ne“ | původní neodejde, Bára smí nabídku zase připomenout |
 * | řemeslník nabídku znovu upraví, takže „ano“ nic nepošle | otázka nedrží, platí dosavadní „řemeslník ji upravuje“ |
 * | otázka je na odpověď se starou cenou a odejde dražší verze, takže „ano“ nic nepošle | otázka nedrží, připomene se nová cena |
 * | jiná nabídka téhož zákazníka | připomene se |
 * | nabídku připomíná tah nad jiným zákazníkem | cizí nabídka, o otázce se nic nedozví |
 * | řemeslník řekne „připomeň mu to“, i po „ne“ na otázku | jeho pokyn platí, zpráva odejde |
 * | karta s připomenutím vznikla těsně před otázkou, napřed „ano“ na otázku | odejde jen původní nabídka; karta nic nepošle a řekne proč, a když ji neotevře, po odeslání se stáhne |
 * | totéž, ale původní nabídku ještě před odesláním vrátí | karta zase platí |
 * | karta vznikla těsně před otázkou, napřed schválí kartu | odejde obojí, obojí si řekl |
 * | karta s připomenutím vznikla až po „ano“ na otázku | platí a po schválení odejde |
 * | po vzniku karty odejde nová verze | karta řekne dosavadní „Údaj ve schválené zprávě už neplatí.“ |
 * | karta vznikla těsně před otázkou na odpověď s cenou | odpověď připomenutí nenahrazuje, karta platí dál |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    Outbound::at('2026-11-20 09:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->agreed = QuoteFollowUps::defaults($this->company);
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    Outbound::at('2026-11-20 10:00');
    ['person' => $this->novak, 'room' => $this->room] = WriteCustomerScene::introduced($this->scene, 'Jan Novák', '+420777555444');
    $this->job = Jobs::create($this->company, $this->novak, 'Podlaha v obýváku');
    // Konzumenti logu začínají od teď, ať události nabídky zpracují.
    Turns::drainEvents();

    $this->answer = function (string $card, string $decision, bool $later = false): void {
        expect(Proposals::answer($this->company, $this->scene->workerId, $card, $decision === 'approve' ? SendAt::chosen($this->company, $card, $later) : ['decision' => $decision])->ok())->toBeTrue();
        Turns::drainEvents();
    };
    $this->waiting = fn (): array => array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $card): bool => $card->type === ApprovalType::NAME && $card->status === ProposalStatus::Pending));
    // Zprávy o nabídce od první, ať odešly, nebo ne: šablona (odpověď a vlastní slova ji nemají) a stav.
    $this->messages = fn (): array => array_map(fn (RoomMessage $message): array => [$message->template, $message->status], array_slice(Outbound::outgoing($this->company, $this->room), 1));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

const RETURNED_FIRST_SENT = [QuoteSentTemplate::NAME, OutboundStatus::Sent];

/** Zákazník má 1. verzi nabídky; vrátí její ID, je 20. 11. 11:05. */
function returnedQuoteReceived(object $test): string
{
    Outbound::at('2026-11-20 11:00');
    $quote = QuoteFollowUps::quote($test->company, $test->job, $test->novak);
    Outbound::dispatch('2026-11-20 11:05');
    Turns::drainEvents();

    return $quote;
}

function returnedQuoteChange(object $test, string $quote): void
{
    expect(Quotes::run($test->company, new EditQuote($quote, Quotes::load($test->company, $quote)->version, Quotes::content('Pokládka dlažby')))->ok())->toBeTrue();
}

/** Řemeslník úpravu zahodí, ale log to ještě nezpracoval: otázka teprve vznikne. */
function returnedQuoteDiscard(object $test, string $quote): void
{
    expect(Quotes::run($test->company, new DiscardQuoteEdit($quote, Quotes::load($test->company, $quote)->version))->ok())->toBeTrue();
}

/** Zpráva s poslední verzí nabídky se před odesláním zastaví, protože ji řemeslník zase upravuje; je 23. 11. 10:10. */
function returnedQuoteHalted(object $test, bool $received = true): string
{
    $quote = $received ? returnedQuoteReceived($test) : null;
    Outbound::at('2026-11-23 10:00');
    if ($quote === null) {
        $quote = QuoteFollowUps::quote($test->company, $test->job, $test->novak);
    } else {
        QuoteFollowUps::secondRevision($test->company, $test->job, $test->novak, $quote);
    }
    returnedQuoteChange($test, $quote);
    Outbound::dispatch('2026-11-23 10:05');
    Turns::drainEvents();
    Outbound::at('2026-11-23 10:10');
    expect(($test->messages)())->toBe([...($received ? [RETURNED_FIRST_SENT] : []), [QuoteSentTemplate::NAME, OutboundStatus::Withdrawn]]);

    return $quote;
}

/** Schválená odpověď s cenou 1. verze se do rána 24. 11. zastaví ze stejného důvodu; je 9:00. */
function returnedQuoteHaltedReply(object $test): string
{
    $quote = returnedQuoteReceived($test);
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    Outbound::at('2026-11-23 22:30');
    $asked = (string) Rooms::sms($test->company, '+420777555444', 'Dobrý den, na kolik ta nabídka vychází?')->messageId;
    $card = Proposals::approval($test->company, $test->room, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply_to_input_id' => $asked, 'reply' => [
        'text' => 'Nabídka vychází na 7 000 Kč s platností do 5. prosince.', 'draft' => 'Nabídka vychází na {claim:1}.',
        'claims' => [['kind' => 'quote', 'quote_id' => $quote, 'stated' => ['total' => '7 000 Kč', 'valid_until' => '2026-12-05']]],
    ]]]);
    ($test->answer)($card, 'approve', true);
    returnedQuoteChange($test, $quote);
    Outbound::dispatch('2026-11-24 08:00');
    Turns::drainEvents();
    Outbound::at('2026-11-24 09:00');

    return $quote;
}

/** Jediná karta, která na řemeslníka čeká, je otázka, jestli zastavenou zprávu poslat. */
function returnedQuoteQuestion(object $test, string $quote): Proposal
{
    returnedQuoteDiscard($test, $quote);
    Turns::drainEvents();
    $waiting = ($test->waiting)();
    expect($waiting)->toHaveCount(1)->and($waiting[0]->payload['command']['type'])->toBe(ResendMessageCommand::NAME);

    return $waiting[0];
}

/** Dohoda „zeptej se“ o připomínání nabídek: připomenutí jde na kartu. */
function returnedQuoteAsk(object $test): void
{
    QuoteFollowUps::agree($test->company, $test->agreed, ['quote_follow_ups' => 'ask']);
}

/** Karta s připomenutím vznikne po zahození úpravy a těsně před otázkou. @return array{Proposal, Proposal} karta, otázka */
function returnedQuoteRace(object $test, string $quote): array
{
    returnedQuoteAsk($test);
    returnedQuoteDiscard($test, $quote);
    QuoteFollowUps::thought($test->company, $test->job, $quote);
    Turns::drainEvents();
    $waiting = ($test->waiting)();
    expect(array_map(fn (Proposal $card): string => $card->payload['command']['type'], $waiting))->toBe(['customer_reply', ResendMessageCommand::NAME]);

    return $waiting;
}

/** Bára chce z myšlení nabídku připomenout; vrátí, co se dozví. @return list<array{string, bool}> */
function returnedQuoteThought(object $test, string $quote, CueKind $kind = CueKind::Event, ?string $job = null): array
{
    return ReplyTurns::results(QuoteFollowUps::thought($test->company, $job ?? $test->job, $quote, kind: $kind));
}

/** Co se Bára dozví o čekající otázce. @return list<array{string, bool}> */
function returnedQuoteAsks(Proposal $question): array
{
    return [[ProposeDecision::PENDING.' '.sprintf(CardInResult::ON_CARD, $question->payload['text']), true]];
}

/** Co karta říká po schválení. */
function returnedQuoteSpokenCard(object $test, Proposal $card): ?string
{
    return CompanyContext::run($test->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($card->id)));
}

it('myšlení nabídku nepřipomene a dozví se, na co se řemeslníka ptá', function (CueKind $kind, bool $received, bool $asks) {
    $quote = returnedQuoteHalted($this, $received);
    if ($asks) {
        returnedQuoteAsk($this);
    }
    $question = returnedQuoteQuestion($this, $quote);
    $before = ($this->messages)();

    $result = returnedQuoteThought($this, $quote, $kind);

    expect($result)->toBe(returnedQuoteAsks($question))
        ->and($question->payload['text'])->toContain($received ? '8 750 Kč' : '7 000 Kč')
        ->and(array_column(($this->waiting)(), 'id'))->toBe([$question->id])
        ->and(($this->messages)())->toBe($before);
})->with([
    'událost' => [CueKind::Event, true, false],
    'časovač' => [CueKind::Timer, true, false],
    'dohoda „zeptej se“' => [CueKind::Event, true, true],
    'zákazník ještě nedostal žádnou verzi' => [CueKind::Event, false, false],
]);

it('otázka na odpověď s cenou drží taky; po „ano“ odejde ona', function () {
    $question = returnedQuoteQuestion($this, $quote = returnedQuoteHaltedReply($this));

    $result = returnedQuoteThought($this, $quote);
    ($this->answer)($question->id, 'approve');
    Outbound::dispatch('2026-11-24 09:10');

    expect($result)->toBe(returnedQuoteAsks($question))
        ->and(($this->messages)())->toBe([RETURNED_FIRST_SENT, [null, OutboundStatus::Sent]]);
});

it('Bára po dni nabídne otázku zrušit: pořád drží', function () {
    $question = returnedQuoteQuestion($this, $quote = returnedQuoteHalted($this));
    Outbound::at('2026-11-24 11:00');
    Proposals::followUp();
    Turns::drainEvents();

    expect(Proposals::load($this->company, $question->id)->status)->toBe(ProposalStatus::CancelOffered)
        ->and(returnedQuoteThought($this, $quote))->toBe(returnedQuoteAsks($question));
});

it('po „ne“ původní nabídka neodejde a Bára ji smí připomenout', function () {
    $question = returnedQuoteQuestion($this, $quote = returnedQuoteHalted($this));
    ($this->answer)($question->id, 'decline');

    returnedQuoteThought($this, $quote);
    Outbound::dispatch('2026-11-23 10:20');

    expect(($this->messages)())->toBe([RETURNED_FIRST_SENT, [QuoteSentTemplate::NAME, OutboundStatus::Withdrawn], [QuoteFollowUpTemplate::NAME, OutboundStatus::Sent]]);
});

it('řemeslník nabídku znovu upravuje: otázka už nic nepošle, a tak platí dosavadní důvod', function () {
    returnedQuoteQuestion($this, $quote = returnedQuoteHalted($this));
    returnedQuoteChange($this, $quote);

    expect(returnedQuoteThought($this, $quote))->toBe([[sprintf(QuoteFollowUpOffer::UPDATING, $quote), true]]);
});

it('odpověď se starou cenou po odeslání dražší verze už nic nepošle: otázka nedrží a připomene se nová cena', function () {
    $question = returnedQuoteQuestion($this, $quote = returnedQuoteHaltedReply($this));
    $content = new QuoteContent([new QuoteLine('Pokládka vinylu', '25.000', Unit::SquareMetre, 35000, 'non_payer', null, 'said')], 'net', '2026-11-05', '2026-12-05');
    expect(Quotes::run($this->company, new EditQuote($quote, Quotes::load($this->company, $quote)->version, $content))->ok())->toBeTrue()
        ->and(Quotes::run($this->company, SendQuote::direct($quote, Quotes::load($this->company, $quote)->version))->ok())->toBeTrue();
    QuoteFollowUps::portalMessage($this->company, $this->job, $this->novak, $quote);
    Outbound::dispatch('2026-11-24 09:10');
    Turns::drainEvents();
    $waiting = array_column(($this->waiting)(), 'id');
    Outbound::at('2026-11-27 10:00');

    returnedQuoteThought($this, $quote);

    $sent = QuoteFollowUps::sent($this->company, $this->room);
    expect($waiting)->toBe([$question->id])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->body)->toContain('8 750 Kč');
});

it('jiná nabídka téhož zákazníka se připomene', function () {
    $question = returnedQuoteQuestion($this, returnedQuoteHalted($this));
    $job = Jobs::create($this->company, $this->novak, 'Dlažba');
    $other = QuoteFollowUps::quote($this->company, $job, $this->novak);

    returnedQuoteThought($this, $other, job: $job);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(1)
        ->and(array_column(($this->waiting)(), 'id'))->toBe([$question->id]);
});

it('myšlení nad jiným zákazníkem se o otázce k cizí nabídce nic nedozví', function () {
    returnedQuoteQuestion($this, $quote = returnedQuoteHalted($this));
    BlindFake::knows($quote, 'cizí nabídka z přípravy testu; model ji v téhle složce vidět nemá, zkouší se odmítnutí');

    expect(returnedQuoteThought($this, $quote, job: $this->scene->jobId))->toBe([[sprintf(QuoteFollowUpOffer::NOT_AWAITING, $quote), true]]);
});

// Zásada zakladatele 27. 12. 2026: výslovný pokyn je autorizace.
it('řemeslník řekne „připomeň mu to“: zpráva odejde, ať otázka čeká, nebo na ni předtím řekl „ne“', function (bool $declined) {
    $question = returnedQuoteQuestion($this, returnedQuoteHalted($this));
    if ($declined) {
        ($this->answer)($question->id, 'decline');
    }

    TradesmanTurns::ask($this->scene, 'Připomeň Novákovi tu nabídku.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jan Novák', 'text' => 'Dobrý den, pane Nováku, podíval jste se prosím na naši nabídku?']),
        Reply::withText('Napsala jsem mu.'),
    ]);
    WriteCustomerScene::drain();
    Outbound::dispatch('2026-11-23 10:20');

    expect(($this->messages)())->toBe([RETURNED_FIRST_SENT, [QuoteSentTemplate::NAME, OutboundStatus::Withdrawn], [null, OutboundStatus::Sent]])
        ->and(array_column(($this->waiting)(), 'id'))->toBe($declined ? [] : [$question->id]);
})->with(['otázka čeká' => [false], 'předtím řekl „ne“' => [true]]);

// Zakladatel 27. 12. 2026: „Ano, nové znění (Recommended)“.
it('karta vznikla těsně před otázkou, napřed „ano“ na otázku: odejde jen původní nabídka a schválená karta řekne proč', function (bool $sent) {
    [$card, $question] = returnedQuoteRace($this, returnedQuoteHalted($this));
    Outbound::at('2026-11-23 10:15');
    ($this->answer)($question->id, 'approve');
    if ($sent) {
        Outbound::dispatch('2026-11-23 10:20');
    }

    ($this->answer)($card->id, 'approve');
    Outbound::dispatch('2026-11-23 10:30');

    expect(returnedQuoteSpokenCard($this, $card))->toBe('Schváleno, ale nešlo to: Neodešla, protože tahle nabídka zákazníkovi mezitím odešla nebo čeká na odeslání.')
        ->and(($this->messages)())->toBe([RETURNED_FIRST_SENT, [QuoteSentTemplate::NAME, OutboundStatus::Sent]]);
})->with(['nabídka čeká na odeslání' => [false], 'nabídka odešla' => [true]]);

it('totéž, ale kartu neotevře: stáhne se, až nabídka odejde; dokud ji jde vrátit, karta čeká', function () {
    [$card, $question] = returnedQuoteRace($this, returnedQuoteHalted($this));
    Outbound::at('2026-11-23 10:15');
    ($this->answer)($question->id, 'approve');
    $queued = Proposals::load($this->company, $card->id)->status;

    Outbound::dispatch('2026-11-23 10:20');
    Turns::drainEvents();

    expect($queued)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(($this->messages)())->toBe([RETURNED_FIRST_SENT, [QuoteSentTemplate::NAME, OutboundStatus::Sent]]);
});

it('totéž, ale původní nabídku řemeslník před odesláním vrátí: karta zase platí a po schválení odejde', function () {
    [$card, $question] = returnedQuoteRace($this, returnedQuoteHalted($this));
    Outbound::at('2026-11-23 10:15');
    ($this->answer)($question->id, 'approve');
    $queued = array_values(array_filter(Outbound::outgoing($this->company, $this->room), fn (RoomMessage $message): bool => $message->status === OutboundStatus::Queued))[0];
    expect(app(Actions::class)->run(Outbound::tradesman($this->company), new UndoMessage($queued->id))->ok())->toBeTrue();

    ($this->answer)($card->id, 'approve');
    Outbound::dispatch('2026-11-23 10:30');

    expect(($this->messages)())->toBe([RETURNED_FIRST_SENT, [QuoteSentTemplate::NAME, OutboundStatus::Undone], [QuoteFollowUpTemplate::NAME, OutboundStatus::Sent]]);
});

it('karta vznikla až po „ano“ na otázku: původní nabídka ji nepředběhla, platí a po schválení odejde', function () {
    $question = returnedQuoteQuestion($this, $quote = returnedQuoteHalted($this));
    ($this->answer)($question->id, 'approve');
    Outbound::dispatch('2026-11-23 10:20');
    Turns::drainEvents();
    returnedQuoteAsk($this);
    Outbound::at('2026-11-27 10:00');
    returnedQuoteThought($this, $quote);
    [$card] = ($this->waiting)();

    ($this->answer)($card->id, 'approve');
    Outbound::dispatch('2026-11-27 10:10');

    expect(($this->messages)())->toBe([RETURNED_FIRST_SENT, [QuoteSentTemplate::NAME, OutboundStatus::Sent], [QuoteFollowUpTemplate::NAME, OutboundStatus::Sent]]);
});

it('po vzniku karty odejde nová verze: tutéž nabídku zákazník nedostal, karta řekne dosavadní důvod', function () {
    $quote = returnedQuoteReceived($this);
    returnedQuoteAsk($this);
    returnedQuoteThought($this, $quote);
    [$card] = ($this->waiting)();
    Outbound::at('2026-11-20 11:10');
    QuoteFollowUps::secondRevision($this->company, $this->job, $this->novak, $quote);

    ($this->answer)($card->id, 'approve');

    expect(returnedQuoteSpokenCard($this, $card))->toBe('Schváleno, ale nešlo to: '.TemplateDraft::CHANGED);
});

it('totéž, napřed schválí kartu: odejde připomenutí a po „ano“ i původní nabídka, obojí si řekl', function () {
    [$card, $question] = returnedQuoteRace($this, returnedQuoteHalted($this));
    Outbound::at('2026-11-23 10:15');

    ($this->answer)($card->id, 'approve');
    ($this->answer)($question->id, 'approve');
    Outbound::dispatch('2026-11-23 10:20');

    expect(($this->messages)())->toBe([RETURNED_FIRST_SENT, [QuoteSentTemplate::NAME, OutboundStatus::Sent], [QuoteFollowUpTemplate::NAME, OutboundStatus::Sent]]);
});

it('odpověď s cenou připomenutí nenahrazuje: karta po ní čeká dál a po schválení odejde', function () {
    [$card, $question] = returnedQuoteRace($this, returnedQuoteHaltedReply($this));
    Outbound::at('2026-11-24 09:05');
    ($this->answer)($question->id, 'approve');
    Outbound::dispatch('2026-11-24 09:10');
    Turns::drainEvents();
    $waiting = array_column(($this->waiting)(), 'id');

    ($this->answer)($card->id, 'approve');
    Outbound::dispatch('2026-11-24 09:20');

    expect($waiting)->toBe([$card->id])
        ->and(($this->messages)())->toBe([RETURNED_FIRST_SENT, [null, OutboundStatus::Sent], [QuoteFollowUpTemplate::NAME, OutboundStatus::Sent]]);
});

it('zpráva o jiné nabídce kartu s připomenutím nestáhne', function () {
    $quote = returnedQuoteReceived($this);
    returnedQuoteAsk($this);
    returnedQuoteThought($this, $quote);
    [$card] = ($this->waiting)();
    QuoteFollowUps::quote($this->company, Jobs::create($this->company, $this->novak, 'Dlažba'), $this->novak);
    Outbound::dispatch('2026-11-20 11:20');
    Turns::drainEvents();

    expect(array_column(($this->waiting)(), 'id'))->toBe([$card->id]);
});
