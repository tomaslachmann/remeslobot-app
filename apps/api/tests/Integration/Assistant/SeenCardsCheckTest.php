<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\SendQuote\SendQuoteTool;
use App\Domain\Proposals\CardLines\CardLineEditors;
use App\Domain\Proposals\CardPreview\SpokenCardPreview;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Kontrola odpovědi má o kartách totéž, co tah z historie, kterou dostal (#1717; živé ověření 18. 12. 2026, nález B1;
 * zakladatel: „chce to vyresit duvod a ne lepit hot fix“). V průchodu dostala znění nahrazené karty jen v tahu, který
 * nesl výsledek nové karty; v dalších tazích na zprávu řemeslníka („kolik to bylo předtím?“, „co je teď s tou
 * nabídkou?“) neměla oporu pro starou ani novou částku, vracela pravdivé odpovědi a tah končil zálohou. Nabídka
 * z `Quotes::content()`: 20 m² vinylu po 350 Kč (7 000 Kč); úpravy na kartě 380 Kč (7 600 Kč) a 400 Kč (8 000 Kč).
 *
 * | Situace, pak tah na jeho zprávu | `cards` v podkladech kontroly |
 * |---|---|
 * | úprava na kartě a schválení nové karty | stará karta `withdrawn` s `replaced_by` nové, nová `approved` |
 * | úprava na kartě a odmítnutí nové karty větou | stará `withdrawn` s `replaced_by`, nová `declined` |
 * | dvě úpravy po sobě, nic nevyřízeno | A s `replaced_by` B, B s `replaced_by` C, C `pending` |
 * | čekající otázka větou s částkou, kterou Bára napsala sama | otázka chybí (znění není z dat, review #2125 S1), karta nabídky je |
 * | karta z cizího rozhovoru; karta jen z čekajících (zakázka, bez odkazu v jeho rozhovoru) | cizí chybí, čekající je |
 * | vyřízená karta vytlačená z okna historie | žádná karta, klíč chybí (bez karet klíč chybí hlídá i `TradesmanAnswerAmountsTest`) |
 * | úprava na kartě a schválení, pak „proč se to změnilo?“ (B1') | stará i nová karta s `facts`: položky, cena za jednotku a součty k vyslovení; model má fakta staré karty v historii, `tradesman_said` je nenese |
 * | čekající karta příkazu, který text skládá, ale fakta nemá (oslovení) | karta bez `facts`, v `open_proposals` také |
 * | nabídka s 12 položkami | `facts.lines` jen prvních 10 a `lines_not_listed: 2` |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    app()->forgetInstance(DeferredCommands::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    InvoiceMessages::realOutbound();
    $this->scene = Appointments::scene();
    $this->company = $company = $this->scene->company;
    $this->quote = (string) CompanyActions::run($company, new CreateQuote(DocumentDrafts::job($company, '777555111'), Quotes::content()))->data['quote_id'];
    CompanyActions::run($company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $company->today()->plusDays(30), $this->quote]));
    BlindFake::knows($this->quote, 'quote_id z výsledku draft_quote v dřívějším tahu');
    Turns::drainEvents();

    // Karta odeslání nabídky z tahu; výsledek nástroje je pak v paměti nástrojů dalších tahů, takže kontrola v nich běží.
    TradesmanTurns::ask($this->scene, 'Pošli to Novákovi.', [Reply::withToolCall(SendQuoteTool::NAME, ['quote_id' => $this->quote], id: 'call_send'), Reply::withText('Máš to ke schválení.')]);
    Turns::drainEvents();
});

function seenCardsPending(mixed $test): Proposal
{
    return CompanyContext::run($test->company->id, fn () => Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->where('status', ProposalStatus::Pending)->firstOrFail());
}

/** Řemeslník na čekající kartě přepíše cenu vinylu na `$price` haléřů; vrátí [starou kartu, novou kartu]. */
function seenCardsEdit(mixed $test, int $price): array
{
    $old = seenCardsPending($test);
    $test->travel(2)->minutes();
    CompanyContext::run($test->company->id, fn () => app(CardLineEditors::class)->of($old)->revise(
        Actor::tradesman($test->company->id, $test->scene->workerId),
        $old,
        Quotes::load($test->company, $test->quote)->version,
        [['name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => $price, 'vat_code' => null]],
        (string) Str::uuid7(),
    ));
    Turns::drainEvents();

    return [$old, seenCardsPending($test)];
}

/**
 * Řemeslník napíše `$text`, Bára odpoví `$answer` a kontrola projde; vrátí `cards` z podkladů jediné kontroly tahu.
 *
 * @return list<array<string, mixed>>|null
 */
function seenCardsChecked(mixed $test, string $text, string $answer): ?array
{
    $test->travel(2)->minutes();
    $model = $test->model = TradesmanTurns::ask($test->scene, $text, [Reply::withText($answer), ReplyTurns::checkPasses()]);
    $checks = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));
    expect($model->remaining())->toBe(0)->and($checks)->toHaveCount(1);
    $message = ReplyTurns::firstMessage($checks[0]);
    $subject = json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 32, JSON_THROW_ON_ERROR);
    expect($subject['text'])->toBe($answer);

    return $subject['cards'] ?? null;
}

/**
 * Karty podkladu bez znění, podle ID, a znění zvlášť.
 *
 * @param  list<array<string, mixed>>|null  $cards
 * @return array{0: array<string, array<string, mixed>>, 1: array<string, string>}
 */
function seenCardsSplit(?array $cards): array
{
    $facts = [];
    $texts = [];
    foreach ($cards ?? [] as $card) {
        $facts[$card['card_id']] = array_diff_key($card, ['text' => true, 'facts' => true]);
        $texts[$card['card_id']] = $card['text'];
    }

    return [$facts, $texts];
}

it('po schválení upravené karty: v tahu na jeho další zprávu má kontrola platné znění nové karty i nahrazené znění staré', function () {
    [$old, $new] = seenCardsEdit($this, 38000);
    Proposals::answer($this->company, $this->scene->workerId, $new->id, ['decision' => 'approve'], new DeviceSignature($new->payload_hash, Quotes::SIGNED));
    Turns::drainEvents();
    FakeModel::swap([Reply::withText('Nabídka na 7 600 Kč odešla.'), ReplyTurns::checkPasses()]);
    TradesmanTurns::run($this->scene);

    [$facts, $texts] = seenCardsSplit(seenCardsChecked($this, 'A kolik to bylo předtím?', 'Předtím to bylo 7 000 Kč, teď je to 7 600 Kč.'));

    expect($facts)->toBe([
        $old->id => ['card_id' => $old->id, 'state' => 'withdrawn', 'replaced_by' => $new->id],
        $new->id => ['card_id' => $new->id, 'state' => 'approved'],
    ])
        ->and($texts[$old->id])->toContain('7 000 Kč')
        ->and($texts[$new->id])->toContain('7 600 Kč');
});

it('po odmítnutí upravené karty větou: v tahu na jeho další zprávu má kontrola obě znění a nová karta je odmítnutá', function () {
    [$old, $new] = seenCardsEdit($this, 38000);
    $this->travel(2)->minutes();
    TradesmanTurns::ask($this->scene, 'Tu nabídku zatím neposílej.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $new->id, 'said' => 'zatím neposílej', 'answer' => ['decision' => 'decline']], id: 'call_decline'),
        Reply::withText('Dobře, nabídka neodešla.'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::drainEvents();
    expect(Proposals::load($this->company, $new->id)->outcome?->value)->toBe('declined');

    [$facts, $texts] = seenCardsSplit(seenCardsChecked($this, 'Co je teď s tou nabídkou?', 'Neodešla. Na kartě, kterou jsi odmítl, stálo 7 600 Kč, předtím 7 000 Kč.'));

    expect($facts)->toBe([
        $old->id => ['card_id' => $old->id, 'state' => 'withdrawn', 'replaced_by' => $new->id],
        $new->id => ['card_id' => $new->id, 'state' => 'declined'],
    ])
        ->and($texts[$old->id])->toContain('7 000 Kč')
        ->and($texts[$new->id])->toContain('7 600 Kč');
});

it('dvě úpravy po sobě: kontrola má oporu pro A i B jako dřívější znění a C jako čekající kartu', function () {
    [$first, $second] = seenCardsEdit($this, 38000);
    [, $third] = seenCardsEdit($this, 40000);

    [$facts, $texts] = seenCardsSplit(seenCardsChecked($this, 'Kolik to bylo předtím?', 'Nejdřív 7 000 Kč, pak 7 600 Kč, teď na kartě čeká 8 000 Kč.'));

    $turn = array_values(array_filter($this->model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== ConversationAnswerCheck::NAME))[0];
    $open = TradesmanTurns::subject($turn->system)['conversation']['open_proposals'] ?? [];

    expect($facts)->toBe([
        $first->id => ['card_id' => $first->id, 'state' => 'withdrawn', 'replaced_by' => $second->id],
        $second->id => ['card_id' => $second->id, 'state' => 'withdrawn', 'replaced_by' => $third->id],
        $third->id => ['card_id' => $third->id, 'state' => 'pending'],
    ])
        ->and($texts[$first->id])->toContain('7 000 Kč')
        ->and($texts[$second->id])->toContain('7 600 Kč')
        ->and($texts[$third->id])->toContain('8 000 Kč')
        // Čekající nástupce nese `replaces` i ve vstupu tahu (review #2125 L3): model má znění předchůdce u karty, kterou vidí.
        ->and(array_column(array_column($open, 'replaces'), 'card_id'))->toBe([$second->id]);
});

it('čekající otázka větou s částkou, kterou Bára napsala sama: kontrola ji mezi kartami nemá, kartu nabídky z dat ano', function () {
    $card = seenCardsPending($this);
    Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Mám zákazníkovi potvrdit montáž za 9 000 Kč?'], $this->scene->workerId, subjectType: 'conversation');

    $cards = seenCardsChecked($this, 'Kolik stojí montáž?', 'Montáž stojí 9 000 Kč.');

    expect(array_column($cards ?? [], 'card_id'))->toBe([$card->id])
        ->and(json_encode($cards, JSON_UNESCAPED_UNICODE))->not->toContain('9 000');
});

it('rozsah: karta z cizího rozhovoru chybí, karta jen z čekajících bez odkazu v jeho rozhovoru je', function () {
    $card = seenCardsPending($this);
    $foreign = Proposals::id(Proposals::raise($this->company, 'approval', $card->payload, Proposals::tradesman($this->company), subjectType: 'conversation'));
    $waiting = Proposals::id(Proposals::raise($this->company, 'approval', $card->payload, Quotes::load($this->company, $this->quote)->job_id, subjectType: 'job'));

    $ids = array_column(seenCardsChecked($this, 'Co čeká?', 'Nabídka za 7 000 Kč čeká na podpis.') ?? [], 'card_id');

    expect($ids)->toBe([$card->id, $waiting])->and($ids)->not->toContain($foreign);
});

it('rozsah: vyřízená karta vytlačená z okna historie mezi kartami není a klíč chybí', function () {
    $card = seenCardsPending($this);
    Proposals::answer($this->company, $this->scene->workerId, $card->id, ['decision' => 'decline']);
    Turns::drainEvents();
    FakeModel::swap([Reply::withText('Dobře, neodešla.'), ReplyTurns::checkPasses()]);
    TradesmanTurns::run($this->scene);
    Conversations::assistantTexts($this->company, $this->scene->workerId, ConversationTurnSubject::HISTORY_LIMIT);

    expect(seenCardsChecked($this, 'A co ta nabídka?', 'Nabídka za 7 000 Kč neodešla.'))->toBeNull();
});

it('karta v místnosti zákazníka nese jeho jméno, karta bez místnosti ne', function () {
    $card = seenCardsPending($this);
    $inRoom = Proposals::id(Proposals::raise($this->company, 'approval', $card->payload, Proposals::room($this->company, '+420777555111')));

    [$facts] = seenCardsSplit(seenCardsChecked($this, 'Co čeká?', 'Nabídka za 7 000 Kč čeká na podpis.'));

    expect($facts[$inRoom]['customer'] ?? null)->toBe('Jan Novák')
        ->and($facts[$card->id])->not->toHaveKey('customer');
});

it('karta schválení, jejíž znění nesložil příkaz z dat (píše ho Bára), mezi kartami není ani s částkou', function () {
    $card = seenCardsPending($this);
    Proposals::registerTestModules();
    $own = Proposals::id(Proposals::raise($this->company, 'approval', ['text' => 'Poslat Novákovi odpověď za 9 000 Kč?', 'command' => ['type' => 'test_command', 'input' => []]], Quotes::load($this->company, $this->quote)->job_id, subjectType: 'job'));

    $cards = seenCardsChecked($this, 'Co čeká?', 'Čeká nabídka za 7 000 Kč.');

    expect(array_column($cards ?? [], 'card_id'))->toBe([$card->id])
        ->and(json_encode($cards, JSON_UNESCAPED_UNICODE))->not->toContain('9 000');
});

/**
 * Fakta karty `$id` z `cards` podkladu kontroly.
 *
 * @param  list<array<string, mixed>>|null  $cards
 * @return array<string, mixed>|null
 */
function seenCardsFacts(?array $cards, string $id): ?array
{
    $card = array_values(array_filter($cards ?? [], fn (array $card) => $card['card_id'] === $id))[0] ?? null;

    return $card === null ? null : $card['facts'] ?? [];
}

it('po schválení upravené karty: kontrola i model mají položky staré i nové karty s cenou za jednotku k vyslovení (B1\')', function () {
    [$old, $new] = seenCardsEdit($this, 38000);
    Proposals::answer($this->company, $this->scene->workerId, $new->id, ['decision' => 'approve'], new DeviceSignature($new->payload_hash, Quotes::SIGNED));
    Turns::drainEvents();
    $approval = FakeModel::swap([Reply::withText('Nabídka na 7 600 Kč odešla.'), ReplyTurns::checkPasses()]);
    TradesmanTurns::run($this->scene);
    $approvalCheck = array_values(array_filter($approval->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME))[0];
    $approvalSubject = json_decode(substr($message = ReplyTurns::firstMessage($approvalCheck), (int) strpos($message, "\n") + 1), true, 32, JSON_THROW_ON_ERROR);

    $cards = seenCardsChecked($this, 'Proč se to změnilo?', 'Předtím bylo 20 m² po 350 Kč, celkem 7 000 Kč. Teď je to po 380 Kč, celkem 7 600 Kč.');
    $turn = array_values(array_filter($this->model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== ConversationAnswerCheck::NAME))[0];
    $history = TradesmanTurns::subject($turn->system)['conversation']['history'];
    $oldInHistory = array_values(array_filter($history, fn (array $entry) => ($entry['proposal_id'] ?? null) === $old->id && isset($entry['outcome'])))[0]['outcome'];
    $line = ['name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre'];

    expect(seenCardsFacts($cards, $old->id))->toMatchArray(['lines' => [[...$line, 'unit_price' => '350 Kč', 'total' => '7 000 Kč']], 'total' => '7 000 Kč', 'payable' => '7 000 Kč'])
        ->and(seenCardsFacts($cards, $new->id))->toMatchArray(['lines' => [[...$line, 'unit_price' => '380 Kč', 'total' => '7 600 Kč']], 'total' => '7 600 Kč'])
        // Model tahu má fakta staré karty u jejího výsledku v historii, ve stejném tvaru jako kontrola.
        ->and($oldInHistory['facts'])->toBe(seenCardsFacts($cards, $old->id))
        // Kontrola v tahu se schválením: fakta v `cards`, ne podruhé ve slovech řemeslníka.
        ->and(seenCardsFacts($approvalSubject['cards'], $new->id))->toBe(seenCardsFacts($cards, $new->id))
        ->and($approvalSubject['tradesman_said'][0]['outcome'])->not->toHaveKey('facts')->not->toHaveKey('replaces')
        ->and(json_encode($cards, JSON_UNESCAPED_UNICODE))->not->toContain('35000');
});

it('karta příkazu, který text skládá, ale fakta nemá: v podkladech kontroly i v čekajících kartách je bez facts', function () {
    $quoteCard = seenCardsPending($this);
    $salutation = Proposals::id(Proposals::raise($this->company, 'approval', ['command' => ['type' => 'set_tradesman_salutation', 'input' => ['salutation' => 'Pepa']]], $this->scene->workerId, subjectType: 'conversation'));

    $cards = seenCardsChecked($this, 'Co čeká?', 'Nabídka za 7 000 Kč a oslovení.');
    $turn = array_values(array_filter($this->model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== ConversationAnswerCheck::NAME))[0];
    $open = array_column(TradesmanTurns::subject($turn->system)['conversation']['open_proposals'], null, 'id');

    expect(array_column($cards ?? [], 'card_id'))->toContain($salutation)
        ->and(seenCardsFacts($cards, $salutation))->toBe([])
        ->and($open[$salutation])->not->toHaveKey('facts')
        ->and($open[$quoteCard->id]['facts']['lines'][0]['unit_price'] ?? null)->toBe('350 Kč');
});

it('strop: karta nabídky s víc položkami nese jen prvních MAX_LINES a počet zbytku', function () {
    $count = SpokenCardPreview::MAX_LINES + 2;
    $lines = array_map(fn (int $index) => new QuoteLine("Položka {$index}", '1.000', Unit::Piece, 10000, 'non_payer', null, 'said'), range(1, $count));
    $quote = (string) CompanyActions::run($this->company, new CreateQuote(DocumentDrafts::job($this->company, '777555222'), new QuoteContent($lines, 'net', '2026-11-05', '2026-12-05')))->data['quote_id'];
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->company->today()->plusDays(30), $quote]));
    BlindFake::knows($quote, 'quote_id druhé nabídky');
    Turns::drainEvents();
    TradesmanTurns::ask($this->scene, 'Pošli i tu druhou.', [Reply::withToolCall(SendQuoteTool::NAME, ['quote_id' => $quote], id: 'call_send_long'), Reply::withText('Máš to ke schválení.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    $long = CompanyContext::run($this->company->id, fn () => Proposal::query()->where('payload->command->input->quote_id', $quote)->firstOrFail());

    $facts = seenCardsFacts(seenCardsChecked($this, 'Co čeká?', 'Dvě nabídky.'), $long->id);

    expect($facts['lines'] ?? [])->toHaveCount(SpokenCardPreview::MAX_LINES)
        ->and($facts['lines'][0] ?? null)->toBe(['name' => 'Položka 1', 'quantity' => '1.000', 'unit' => 'piece', 'unit_price' => '100 Kč', 'total' => '100 Kč'])
        ->and($facts['lines_not_listed'] ?? null)->toBe(2)
        ->and($facts['total'] ?? null)->toBe('1 200 Kč');
});
