<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\SendQuote\SendQuoteTool;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversations;
use Tests\Support\CustomerPortal\PortalForms;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Nabídka celou cestou (#1540, story #47): jedna zakázka, fake model a veřejná rozhraní, žádné volání vnitřností. Adresu portálu čteme z textu odeslané SMS. Řemeslník
 * větou zadá položky (`draft_quote`), větou „pošli to“ vznikne karta `send_quote` s podpisem, souhlas s podpisem verzi
 * odešle a zákazníkovi SMS s odkazem do portálu; zákazník v portálu (HTTP, osobní odkaz bez SMS kódu) nabídku přijme
 * nebo se zeptá a z toho vznikne podnět, ze kterého Bára řekne řemeslníkovi, co se stalo. Jednotlivé kroky mají vlastní
 * testy (`DraftQuoteToolTest`, `SendQuoteToolTest`, `SendQuoteCardTest`, `QuoteMessageTest`, `PortalQuoteTest`,
 * `QuoteCuesTest`); tenhle hlídá, že na sebe v provozu navazují. „Dnes“ je pondělí 23. 11. 2026 10:00; firma je neplátce,
 * věta „dlažba 12 m² po 1 400, práce 18 000“ je 34 800 Kč, po úpravě „dlažba je za 1 300“ 33 600 Kč.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | věta → koncept → „pošli to“ → souhlas s podpisem → portál „Přijímám“ → podnět | koncept bez odeslání; karta čeká a nic neodejde; po souhlasu verze odeslaná a SMS s odkazem do portálu; stránka ukáže položky a částku; přijetí jedním krokem; Bára řekne řemeslníkovi částku z přijaté verze |
 * | zákazník v portálu napíše dotaz | dotaz je zpráva v jeho místnosti a tah zákazníka z něj udělá otázku řemeslníkovi; nabídka čeká dál |
 * | „dlažba je za 1 300“ po odeslání, pak „pošli to“ | nová verze konceptu; zákazník dál vidí odeslanou verzi; nová karta, po souhlasu nová zpráva s novým odkazem |
 * | zákazník přijímá starou verzi (formulář otevřený před odesláním nové) | 422, nabídka zůstane odeslaná a stránka ukáže novou verzi |
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    TradesmanTurns::install();
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    Outbound::at('2026-11-23 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->job = $this->scene->jobId;
    $this->room = ReplyTurns::room($this->company);
    BlindFake::knows($this->job, 'zakázka ze scény testu; Bára ji má z hledání, test ten krok vynechává');
    $this->lines = [
        ['name' => 'Dlažba', 'quantity' => '12', 'unit' => 'square_metre', 'unit_price' => 1400, 'price_list_item_id' => null, 'vat_code' => null],
        ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 18000, 'price_list_item_id' => null, 'vat_code' => null],
    ];
    // Řemeslník napíše větu `$said`, Bára zavolá nástroj `$tool` se vstupem `$input`; vrátí text výsledku nástroje.
    $this->say = function (string $said, string $tool, array $input): string {
        $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_whole_path'), Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return explode("\n\nV tomto tahu", ReplyTurns::results($model)[0][0])[0];
    };
    // Koncept z věty s položkami `$lines`; bez `$quote` nová nabídka zakázky, s ním úprava. Vrátí ID nabídky z výsledku.
    $this->draft = function (string $said, array $lines, ?string $quote = null): string {
        $text = ($this->say)($said, DraftQuoteTool::NAME, ['quote_id' => $quote, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'lines' => $lines, 'valid_days' => 30]);
        $id = json_decode(explode("\n\n", $text)[0], true)['body']['quote_id'];
        BlindFake::knows($id, 'quote_id z výsledku draft_quote v dřívějším tahu');

        return $id;
    };
    // „Pošli to“: karta `send_quote` nad poslední verzí nabídky; vrátí její ID.
    $this->sendSentence = function (string $quote): string {
        ($this->say)('Pošli to.', SendQuoteTool::NAME, ['quote_id' => $quote]);

        return CompanyContext::run($this->company->id, fn () => (string) Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->where('status', ProposalStatus::Pending)->orderByDesc('created_at')->value('id'));
    };
    $this->approve = function (string $card): void {
        $hash = Proposals::load($this->company, $card)->payload_hash;
        Proposals::answer($this->company, $this->scene->workerId, $card, ['decision' => 'approve'], new DeviceSignature($hash, Quotes::SIGNED));
        Turns::drainEvents();
    };
    $this->quote = fn (string $id): Quote => Quotes::load($this->company, $id);
    $this->messages = fn (): array => array_values(array_filter(InvoiceMessages::sent($this->company), fn ($message) => $message->template === QuoteSentTemplate::NAME));
    // Osobní odkaz do portálu ze zprávy, kterou zákazník dostal.
    // Osobní odkaz z textu SMS, kterou zákazník dostal: odeslání kanálem složí adresu na místo zástupného textu.
    $this->token = function (int $index = 0): string {
        Outbound::dispatch('2026-11-23 10:'.str_pad((string) (5 + $index), 2, '0', STR_PAD_LEFT));
        $links = array_values(array_filter(array_column(Outbound::sms(), 'text'), fn (string $text) => str_contains($text, '/p/')));

        return preg_match('~/p/([^\s/?#]+)~', $links[$index] ?? '', $found) === 1 ? $found[1] : throw new LogicException('SMS s odkazem do portálu nedošla.');
    };
    Turns::drainEvents();
});

it('věta, karta, souhlas s podpisem, zpráva s odkazem, přijetí v portálu a podnět, ze kterého Bára řekne řemeslníkovi, co se stalo', function () {
    $quote = ($this->draft)('Novákovi nabídka: dlažba 12 m² po 1 400, práce 18 000.', $this->lines);

    expect(($this->quote)($quote)->state)->toBe(Quote::DRAFT)
        ->and(Quotes::revision($this->company, $quote)->totals['payable'])->toBe(3480000)
        ->and(($this->messages)())->toBe([]);

    $card = ($this->sendSentence)($quote);

    expect(Proposals::load($this->company, $card)->requires_signature)->toBeTrue()
        ->and(Proposals::load($this->company, $card)->payload['text'])->toContain('Poslat nabídku na 34 800 Kč')
        ->and(Quotes::revision($this->company, $quote)->sent_at)->toBeNull()
        ->and(($this->messages)())->toBe([]);

    ($this->approve)($card);
    [$message] = ($this->messages)();

    expect(($this->quote)($quote)->state)->toBe(Quote::SENT)
        ->and($message->body)->toContain('34 800 Kč')->toContain('[odkaz do portálu]')
        ->and($message->room_id)->toBe($this->room);

    $token = ($this->token)();
    $this->get("/p/{$token}")->assertOk()->assertSeeInOrder(['Nabídka', 'Dlažba', 'Práce', 'Celkem k úhradě 34 800 Kč']);
    $this->post("/p/{$token}", PortalForms::find($this, $token, 'accept') ?? throw new LogicException('Přijetí stránka nenabízí.'))->assertRedirect("/p/{$token}")->assertStatus(303);
    $this->get("/p/{$token}")->assertSee('Nabídku jste přijali.');
    Turns::drainEvents();

    expect(($this->quote)($quote)->state)->toBe(Quote::ACCEPTED);

    // Přijetí je podnět nad zakázkou; Bára v tahu Hlídače z částky přijaté verze řekne řemeslníkovi, co se stalo.
    $model = FakeModel::swap([Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Zákazník přijal nabídku na 34 800 Kč. Domluvíme termín?'], id: 'call_notice'), ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($this->company->id, 'job', $this->job, AssistantMode::Watcher);

    expect($model->prompts()[0]->system)->toContain('"event":"quote.accepted","by":"customer_link","revision_no":1,"payable":"34 800 Kč"')
        // Zákazníkovi po přijetí nic dalšího neodešlo: jen zpráva s odkazem.
        ->and(($this->messages)())->toHaveCount(1);
});

it('zákazník se v portálu zeptá: dotaz je zpráva v jeho místnosti, tah z něj udělá otázku řemeslníkovi a nabídka čeká dál', function () {
    $quote = ($this->draft)('Novákovi nabídka: dlažba 12 m² po 1 400, práce 18 000.', $this->lines);
    ($this->approve)(($this->sendSentence)($quote));
    $token = ($this->token)();
    $form = PortalForms::find($this, $token, 'ask') ?? throw new LogicException('Dotaz stránka nenabízí.');

    $this->post("/p/{$token}", [...$form, 'text' => 'Platí ještě ta nabídka?'])->assertRedirect("/p/{$token}")->assertStatus(303);
    $asked = ['topic_kind' => 'other', 'question' => 'Zákazník se ptá, jestli nabídka ještě platí. Co mu odpovím?', 'options' => []];
    $received = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('channel', 'portal')->get());
    $inbound = $received->map(fn (RoomMessage $message) => [$message->room_id, $message->body])->all();
    // Karanténu zprávy v aplikaci přečte až job (#1758); test ji pustí rovnou jako `Rooms::receive`.
    $received->each(fn (RoomMessage $message) => app(Inbox::class)->screen($this->company->id, $message->id));
    $model = FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, $asked, id: 'call_ask'), Reply::withText('Zeptám se řemeslníka a ozvu se.'), ReplyTurns::forcedFails()]);
    Turns::run($this->company, $this->room);
    $questions = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', 'question')->get()->map(fn (object $row) => json_decode($row->payload, true)['text'] ?? null)->filter()->values()->all());

    // Dotaz z portálu je zpráva v místnosti zákazníka a model ho v tahu dostal; zákazníkovi nic dalšího neodešlo.
    expect($inbound)->toBe([[$this->room, 'Platí ještě ta nabídka?']])
        ->and(Turns::inputsOf($model->prompts()[0]).json_encode(Turns::roomHistoryOf($model->prompts()[0])))->toContain('Platí ještě ta nabídka?')
        ->and($questions)->toContain($asked['question'])
        ->and(($this->messages)())->toHaveCount(1)
        ->and(($this->quote)($quote)->state)->toBe(Quote::SENT);
});

it('„dlažba je za 1 300“ po odeslání: nová verze, nová karta, nová zpráva s novým odkazem a přijetí starého formuláře neprojde', function () {
    $quote = ($this->draft)('Novákovi nabídka: dlažba 12 m² po 1 400, práce 18 000.', $this->lines);
    ($this->approve)(($this->sendSentence)($quote));
    $token = ($this->token)();
    $oldForm = PortalForms::find($this, $token, 'accept') ?? throw new LogicException('Přijetí stránka nenabízí.');

    $cheaper = [['name' => 'Dlažba', 'quantity' => '12', 'unit' => 'square_metre', 'unit_price' => 1300, 'price_list_item_id' => null, 'vat_code' => null, 'line_key' => 1], [...$this->lines[1], 'line_key' => 2]];
    ($this->draft)('Dlažba je za 1 300.', $cheaper, $quote);

    // Zákazník dál vidí odeslanou verzi; koncept druhé verze nic nezměnil.
    $this->get("/p/{$token}")->assertSee('Celkem k úhradě 34 800 Kč')->assertDontSee('33 600 Kč');

    $card = ($this->sendSentence)($quote);
    ($this->approve)($card);

    expect(($this->messages)())->toHaveCount(2)
        ->and(($this->messages)()[1]->body)->toContain('33 600 Kč')
        ->and(($this->token)(1))->not->toBe($token);
    $this->post("/p/{$token}", $oldForm)->assertStatus(422)->assertSee(__('portal.rejection.quote_changed'));

    expect(($this->quote)($quote)->state)->toBe(Quote::SENT);
    $this->get('/p/'.($this->token)(1))->assertSee('Celkem k úhradě 33 600 Kč');
});
