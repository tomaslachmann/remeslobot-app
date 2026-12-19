<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendQuote\SendQuoteTool;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\CardLines\CardLineEditors;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Co Bára a kontrola odpovědi dostanou, když řemeslník upraví položky na kartě nabídky a novou kartu schválí (#1717,
 * #2055; zakladatel 18. 12. 2026: „A1 + A2, pak živě ověřit (Doporučeno)“). Průchod 18. 12.: Bára po schválení nové karty
 * nevěděla, kdo kartu upravil ani že nová karta nahradila starou, a kontrola odmítla srovnání se starou částkou, protože
 * ji v podkladech neměla. Nabídka z `Quotes::content()`: 20 m² vinylu po 350 Kč (7 000 Kč); řemeslník na kartě přepíše
 * cenu na 380 Kč (7 600 Kč). Fakturu hlídá `CardEditRecordTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | úprava položek na kartě | v jeho rozhovoru výsledek staré karty před odkazem na novou (v pořadí, jak se to stalo) |
 * | schválení nové karty, další tah | vstup tahu: výsledek nové karty s `replaces` (stará karta, její znění, `card_edit`, `by: tradesman`); historie: stará karta s `edited_on_card.by` |
 * | systém bez člověka stáhne kartu z jeho rozhovoru (#1717 A3) | jeden výsledek od systému už při stažení, bez tahu a za odkazem na kartu; další tah má u karty `withdrawn: {by: system}`; ostatní cesty hlídá `SystemWithdrawalFactTest` |
 * | kontrola odpovědi v tom tahu | znění staré karty dostane mezi kartami (`cards`, s `replaced_by`), ne ve slovech řemeslníka (`tradesman_said`), a pokyn říká, že je to, co platilo dřív (review #2125 S1); další tahy hlídá `SeenCardsCheckTest` |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    // Příkazy drží akce z konstruktoru: registr se postaví znovu s ověřením podpisu výše.
    app()->forgetInstance(DeferredCommands::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    // Odeslání nabídky po schválení jde skutečnou frontou zpráv (bez ní se příkaz neprovede).
    InvoiceMessages::realOutbound();
    $this->scene = Appointments::scene();
    $this->company = $company = $this->scene->company;
    $this->quote = (string) CompanyActions::run($company, new CreateQuote(DocumentDrafts::job($company), Quotes::content()))->data['quote_id'];
    CompanyActions::run($company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $company->today()->plusDays(30), $this->quote]));
    BlindFake::knows($this->quote, 'quote_id z výsledku draft_quote v dřívějším tahu');
    Turns::drainEvents();
});

/** Čekající karta odeslání nabídky firmy. */
function replacementFactPending(mixed $test): Proposal
{
    return CompanyContext::run($test->company->id, fn () => Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->where('status', ProposalStatus::Pending)->firstOrFail());
}

/** Seq záznamu druhu `$kind` o kartě `$card` v jeho rozhovoru. */
function replacementFactSeq(mixed $test, string $kind, string $card): ?int
{
    return UserContext::run($test->scene->workerId, fn () => CompanyContext::run($test->company->id, fn () => ConversationEntry::query()->where('kind', $kind)->where('proposal_id', $card)->value('seq')));
}

/** @return array<string, mixed> */
function replacementFactCheckSubject(Prompt $check): array
{
    $message = ReplyTurns::firstMessage($check);

    return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 32, JSON_THROW_ON_ERROR);
}

it('úprava položek na kartě nabídky a schválení nové karty: Bára i kontrola vědí, kdo ji upravil a co nahradila', function (string $answer) {
    // „Pošli to“: karta nad nabídkou z tahu; výsledek nástroje pak tah po schválení dostane v paměti a kontrola běží.
    TradesmanTurns::ask($this->scene, 'Pošli to Novákovi.', [Reply::withToolCall(SendQuoteTool::NAME, ['quote_id' => $this->quote], id: 'call_send'), Reply::withText('Máš to ke schválení.')]);
    Turns::drainEvents();
    $old = replacementFactPending($this);
    $this->travel(2)->minutes();

    CompanyContext::run($this->company->id, fn () => app(CardLineEditors::class)->of($old)->revise(
        Actor::tradesman($this->company->id, $this->scene->workerId),
        $old,
        Quotes::load($this->company, $this->quote)->version,
        [['name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => 38000, 'vat_code' => null]],
        (string) Str::uuid7(),
    ));
    Turns::drainEvents();
    $new = replacementFactPending($this);

    expect($new->supersedes_id)->toBe($old->id)
        ->and(replacementFactSeq($this, 'proposal_outcome', $old->id))->toBeLessThan(replacementFactSeq($this, 'proposal_ref', $new->id));

    Proposals::answer($this->company, $this->scene->workerId, $new->id, ['decision' => 'approve'], new DeviceSignature($new->payload_hash, Quotes::SIGNED));
    Turns::drainEvents();
    $this->travel(2)->minutes();
    $model = FakeModel::swap([Reply::withText($answer), ReplyTurns::checkPasses()]);
    TradesmanTurns::run($this->scene);

    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== ConversationAnswerCheck::NAME))[0];
    $checks = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));
    $inputs = json_decode(Turns::inputsOf($turn), true, flags: JSON_THROW_ON_ERROR);
    $history = TradesmanTurns::subject($turn->system)['conversation']['history'];
    $edited = array_values(array_filter(array_map(fn (array $brief) => $brief['outcome']['edited_on_card'] ?? null, $history)));
    $replaces = $inputs[0]['outcome']['replaces'] ?? [];

    expect($model->remaining())->toBe(0)
        ->and($inputs)->toHaveCount(1)
        ->and(array_diff_key($replaces, ['text' => true]))->toBe(['card_id' => $old->id, 'reason' => 'card_edit', 'by' => 'tradesman'])
        ->and($replaces['text'] ?? '')->toContain('7 000 Kč')
        ->and($inputs[0]['outcome']['result'] ?? null)->toBe('approved')
        ->and($edited)->toBe([['new_card_id' => $new->id, 'by' => 'tradesman']])
        ->and($checks)->toHaveCount(1);

    // Kontrola má starou částku jen jako znění nahrazené karty: opírá „dřív bylo 7 000 Kč“, ne „7 000 Kč platí teď“.
    $subject = replacementFactCheckSubject($checks[0]);
    expect($subject['text'])->toBe($answer)
        ->and(array_map(fn (array $card) => array_diff_key($card, ['text' => true, 'facts' => true]), $subject['cards'] ?? []))->toBe([
            ['card_id' => $old->id, 'state' => 'withdrawn', 'replaced_by' => $new->id],
            ['card_id' => $new->id, 'state' => 'approved'],
        ])
        ->and($subject['cards'][0]['text'] ?? '')->toBe($replaces['text'] ?? null)
        ->and($subject['tradesman_said'][0]['outcome'] ?? [])->not->toHaveKey('replaces')
        ->and($subject['tradesman_said'][0]['outcome']['result'] ?? null)->toBe('approved')
        ->and(json_encode($subject['tradesman_said'], JSON_UNESCAPED_UNICODE))->not->toContain('7 000 Kč')
        ->and(implode("\n", array_map(fn (PrefixSegment $segment) => $segment->text, $checks[0]->stablePrefix)))->toContain('Karta s replaced_by je znění, které platilo dřív, i s jejími facts; co platí teď, říká karta, která ji nahradila, podle svého state: částka z ní má oporu, když ji text uvádí jako dřívější („dřív bylo X“), ne když tvrdí, že X platí teď.');
})->with([
    'stará částka vydávaná za platnou' => ['Nabídka na 7 000 Kč odešla.'],
    'srovnání dřív a teď' => ['Dřív to bylo 7 000 Kč, teď 7 600 Kč a odešla.'],
]);

it('systém bez člověka stáhne kartu z jeho rozhovoru: Bára má fakt v historii, tah nevznikne (#1717 A3)', function () {
    TradesmanTurns::ask($this->scene, 'Pošli to Novákovi.', [Reply::withToolCall(SendQuoteTool::NAME, ['quote_id' => $this->quote], id: 'call_send'), Reply::withText('Máš to ke schválení.')]);
    Turns::drainEvents();
    $card = replacementFactPending($this);
    $before = TradesmanTurns::entries($this->scene);
    Queue::fake();

    expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->company->id), $card->id, 'withdraw:'.$card->id)->ok())->toBeTrue();
    // První běh zpracuje stažení, vyřízení exekutorem doběhne až v dalším.
    app(EventConsumers::class)->run();
    $afterWithdrawal = TradesmanTurns::entries($this->scene);
    Turns::drainEvents();

    expect(Proposals::load($this->company, $card->id)->withdrawal)->toEqual(['for' => strtolower($this->scene->workerId), 'facts' => ['by' => 'system'], 'reason' => 'system'])
        ->and($afterWithdrawal)->toBe([...$before, ['proposal_outcome', []]])
        ->and(TradesmanTurns::entries($this->scene))->toBe($afterWithdrawal)
        ->and(replacementFactSeq($this, 'proposal_ref', $card->id))->toBeLessThan(replacementFactSeq($this, 'proposal_outcome', $card->id));
    Queue::assertNotPushed(RunAssistantTurn::class);

    $model = TradesmanTurns::ask($this->scene, 'Co ta nabídka?', [Reply::withText('Zatím neodešla.'), ReplyTurns::checkPasses()]);
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== ConversationAnswerCheck::NAME))[0];
    $outcomes = array_values(array_filter(array_map(fn (array $brief) => $brief['outcome'] ?? null, TradesmanTurns::subject($turn->system)['conversation']['history'])));

    expect(array_map(fn (array $outcome) => [$outcome['result'] ?? null, $outcome['withdrawn'] ?? null], $outcomes))->toBe([['withdrawn', ['by' => 'system']]]);
});

