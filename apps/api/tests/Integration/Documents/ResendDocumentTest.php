<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ResendDocument\ResendDocumentTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Document;
use App\Domain\Documents\Messages\Issued\CreditNoteIssuedTemplate;
use App\Domain\Documents\Messages\Issued\InvoiceIssuedTemplate;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Story\DocumentStory;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Proposals\Commands\ResendDocument\ResendDocumentCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\SendWhen;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DiscountedInvoices;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Proposals\SendAt;

/*
 * Doklad poslat znovu nebo jiným kanálem (#1512, UC-8 story #51). Karta „Poslat znovu?“ (`resend_document`) přes
 * exekutor návrhů se skutečným commitem a skutečnou frontou odchozích zpráv; nástroj přes šev tahu řemeslníka s fake
 * modelem (že model z věty pozná doklad a kanál, měří eval). Faktura: neplátce, 2 ks baterie po 1 400 Kč, vystavená
 * bez zprávy; zákazník Jan Novák se SMS. E-mail doručí jen testovací odeslání (`Outbound::registerTestModules()`).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | souhlas s kartou SMS | zpráva šablonou `invoice_issued` jako po vystavení, původ `tradesman`, klíč z karty; bez podpisu; „Schváleno, je to hotové.“ |
 * | ve 23:00 | nabídne i „Ráno v …“; se souhlasem na ráno zpráva čeká do okna zpráv a věta to řekne; bez volby odejde hned |
 * | exekutor odpověď zpracuje znovu | druhou zprávu nepošle |
 * | druhá karta k témuž dokladu | pošle ho znovu, nová zpráva s vlastním klíčem |
 * | karta e-mailem, e-mail zapsaný | zpráva e-mailem, text karty „… e-mailem?“ |
 * | dobropis | šablona `credit_note_issued`, text karty „Poslat zákazníkovi znovu dobropis D…“ |
 * | zákazník řekne „nepište mi“ až po kartě | nic neodejde; „Schváleno, ale nešlo to: zákazník řekl, ať mu nepíšeme, tak doklad znovu neodešel.“ |
 * | koncept / doklad jiného zákazníka než místnost karty / doklad cizí firmy | karta nevznikne (`document_draft` / `invalid_payload`, „Doklad neexistuje.“) |
 * | odeslaná zpráva | příběh dokladu má krok „odesláno“ za vystavení i za opětovné poslání, každý se svým kanálem |
 * | řemeslník: „pošli znovu“, bez kanálu | karta výchozím kanálem (SMS na zapsaný kontakt), Bára dostane text karty, nic neodejde |
 * | totéž volání znovu / jiný kanál | stejná čekající karta / nová karta nahradí čekající |
 * | „na e-mail“, e-mailem nedojde | karta nevznikne; Bára dostane, že e-mailem nedojde, a ať se zeptá na adresu |
 * | dobropis | karta „Poslat zákazníkovi znovu dobropis D…“ |
 * | koncept (i se zákazem kontaktu) | karta nevznikne; Bára dostane důvod a ať nabídne vystavení |
 * | zákazník řekl „nepište mi“ / nemá kontakt / kontakt má, ale nejde na něj psát (#2035) / doklad neznámý / doklad cizí firmy | karta nevznikne, Bára dostane důvod a co dál (u nedosažitelného kontaktu: neptat se na kontakt) |
 * | zákazník: „nepřišla mi“ | nástroj nemá, ptá se řemeslníka přes `ask_tradesman` (ToolCatalogTest) |
 */

uses(CleanDatabase::class);

const RESEND_SMS_TEXT = 'Poslat zákazníkovi znovu fakturu 2026000001 (Jan Novák) SMS?';

const RESEND_BODY = 'Posílám vám fakturu na 2 800 Kč se splatností 10. prosince. Fakturu i PDF najdete tady: [odkaz do portálu]';

afterEach(fn () => Outbound::resetClock());

/** Vystavená faktura firmy bez zprávy zákazníkovi; vrátí její ID. */
function resendInvoice(Company $company): string
{
    $draft = Issuing::draft($company, [Issuing::freeRow()]);
    expect(Issuing::run($company, Issuing::action($company, $draft))->ok())->toBeTrue();

    return $draft;
}

/** Položky a součty vystaveného dokladu, jak je nese karta (#1532). */
function resendPreview(Company $company, string $document): array
{
    return CompanyContext::run($company->id, fn (): array => app(ResendDocumentCommand::class)->previewOf(Document::query()->findOrFail($document)));
}

/** Zákazník dokladu `$document` (zákazník jeho zakázky). */
function resendCustomer(Company $company, string $document): string
{
    return (string) CompanyContext::run($company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($company, $document)->job_id)->value('customer_person_id'));
}

describe('karta Poslat znovu', function () {
    beforeEach(function () {
        Proposals::registerTestModules();
        InvoiceMessages::realOutbound();
        Outbound::registerTestModules();
        app()->bind(SignatureVerifier::class, AcceptSignatures::class);
        Outbound::at('2026-11-26 10:00');
        $this->company = Companies::create('Hájek');
        $this->invoice = resendInvoice($this->company);
        $this->room = CreditNotes::room($this->company, $this->invoice);
        $this->customer = resendCustomer($this->company, $this->invoice);
        $this->card = fn (array $input = []): string => Proposals::approval($this->company, $this->room, ['type' => ResendDocumentCommand::NAME, 'input' => ['document_id' => $this->invoice, 'channel' => 'sms', 'preview' => resendPreview($this->company, $input['document_id'] ?? $this->invoice), ...$input]], text: null);
        $this->approve = fn (string $card) => CreditNotes::approveCard($this->company, $card, null);
        $this->spoken = fn (string $card): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($card)));
        $this->messages = fn (): array => array_map(fn (RoomMessage $message) => [$message->channel, $message->template, $message->idempotency_key], InvoiceMessages::sent($this->company));
    });

    it('souhlas pošle fakturu znovu touž šablonou kanálem z karty, bez podpisu a pod klíčem karty', function () {
        $card = ($this->card)();
        $raised = Proposals::load($this->company, $card);
        $waiting = array_column(Dossiers::of($this->company, CueSubject::ROOM, $this->room)['open_items']['waiting_for_tradesman'], 'message_if_approved', 'id');

        ($this->approve)($card);
        [$message] = InvoiceMessages::sent($this->company);
        $document = DocumentDrafts::load($this->company, $this->invoice);

        expect([$raised->payload['text'] ?? null, $raised->requires_signature])->toBe([RESEND_SMS_TEXT, false])
            ->and([$message->channel, $message->template, $message->initiated_by, $message->idempotency_key])->toBe(['sms', InvoiceIssuedTemplate::NAME, InitiatedBy::Tradesman, IssuedMessageKey::resend($document, $card)])
            ->and($message->body)->toBe(RESEND_BODY)
            // Karta ukáže totéž znění, které odešlo (#2011).
            ->and($raised->payload['command']['input']['preview']['message'])->toBe($message->body)
            ->and($waiting[$card])->toBe($message->body) // znění jako data čekající karty ve složce (#1978)
            ->and(($this->spoken)($card))->toBe('Schváleno, je to hotové.');
    });

    it('Č7 ve 23:00: odložená zpráva čeká a věta to řekne, „hned“ odejde hned', function (bool $later, ?string $held, string $spoken) {
        Outbound::at('2026-11-26 23:00');
        $card = ($this->card)();
        $options = CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->answerOptions(Proposal::query()->findOrFail($card)));

        Proposals::answer($this->company, Proposals::tradesman($this->company), $card, SendAt::chosen($this->company, $card, $later));
        app(EventConsumers::class)->run();
        [$message] = InvoiceMessages::sent($this->company);

        expect([Outbound::zulu($options->sendTime?->later()), Outbound::zulu($message->held_until)])->toBe(['2026-11-27 07:00', $held])
            ->and(($this->spoken)($card))->toBe($spoken);
    })->with([
        'odklad' => [true, '2026-11-27 07:00', 'Schváleno: zpráva zákazníkovi čeká a odejde v pátek 27. listopadu v 8:00.'],
        'Poslat' => [false, null, 'Schváleno, je to hotové.'],
    ]);

    it('odklad zvolený večer před nocí (Č3) platí i u dokladu: zpráva počká na začátek doby zpráv', function (bool $later, ?string $held) {
        Outbound::at('2026-11-26 19:30');
        $card = ($this->card)();

        Proposals::answer($this->company, Proposals::tradesman($this->company), $card, SendAt::chosen($this->company, $card, $later));
        app(EventConsumers::class)->run();
        [$message] = InvoiceMessages::sent($this->company);

        expect(Outbound::zulu($message->held_until))->toBe($held);
    })->with([
        'odklad' => [true, '2026-11-27 07:00'],
        'hned' => [false, null],
    ]);

    it('exekutor odpověď zpracuje znovu: druhou zprávu nepošle', function () {
        ($this->approve)(($this->card)());

        InvoiceMessages::reexecute($this->company);

        expect(($this->messages)())->toHaveCount(1);
    });

    it('druhá karta k témuž dokladu ho pošle znovu jako novou zprávu', function () {
        $first = ($this->card)();
        ($this->approve)($first);
        $second = ($this->card)();
        ($this->approve)($second);
        $document = DocumentDrafts::load($this->company, $this->invoice);

        expect(array_column(($this->messages)(), 2))->toBe([IssuedMessageKey::resend($document, $first), IssuedMessageKey::resend($document, $second)]);
    });

    it('karta e-mailem pošle doklad na zapsaný e-mail', function () {
        People::run($this->company, new AddPersonIdentifier($this->customer, 'email', 'jan.novak@example.cz'));
        $card = ($this->card)(['channel' => 'email']);

        ($this->approve)($card);

        expect(Proposals::load($this->company, $card)->payload['text'] ?? null)->toBe('Poslat zákazníkovi znovu fakturu 2026000001 (Jan Novák) e-mailem?')
            ->and(array_column(($this->messages)(), 0))->toBe(['email']);
    });

    it('dobropis se pošle znovu šablonou dobropisu', function () {
        $credit = (string) CreditNotes::issue($this->company, $this->invoice, [['line' => 1, 'quantity' => '1', 'amount' => null]], -140000)->data['document_id'];
        $card = ($this->card)(['document_id' => $credit]);

        ($this->approve)($card);

        expect(Proposals::load($this->company, $card)->payload['text'] ?? null)->toBe('Poslat zákazníkovi znovu dobropis D'.DiscountedInvoices::number($this->company, 1).' (Jan Novák) SMS?')
            ->and(array_column(($this->messages)(), 1))->toBe([CreditNoteIssuedTemplate::NAME]);
    });

    it('zákazník řekne „nepište mi“ až po kartě: nic neodejde a souhlas řekne proč', function () {
        $card = ($this->card)();
        People::run($this->company, new SetContactRefusal($this->customer, true));

        ($this->approve)($card);

        expect(($this->messages)())->toBe([])
            ->and(($this->spoken)($card))->toBe('Schváleno, ale nešlo to: zákazník řekl, ať mu nepíšeme, tak doklad znovu neodešel.');
    });

    it('karta nese položky a součty dokladu z jeho snímku a doklad s jinými položkami nevznikne', function () {
        $totals = CompanyContext::run($this->company->id, fn () => Document::query()->findOrFail($this->invoice)->totals);
        $preview = Proposals::load($this->company, ($this->card)())->payload['command']['input']['preview'];
        $wrong = Proposals::raise($this->company, 'approval', ['command' => ['type' => ResendDocumentCommand::NAME, 'input' => ['document_id' => $this->invoice, 'channel' => 'sms', 'preview' => [...$preview, 'payable' => 1]]]], $this->room);
        $reworded = Proposals::raise($this->company, 'approval', ['command' => ['type' => ResendDocumentCommand::NAME, 'input' => ['document_id' => $this->invoice, 'channel' => 'sms', 'preview' => [...$preview, 'message' => 'Jiný text.']]]], $this->room);

        expect($preview['payable'])->toBe($totals['payable'])
            ->and($preview['lines'])->not->toBeEmpty()
            ->and([$wrong->ok(), $wrong->data['code'] ?? null])->toBe([false, 'invalid_payload'])
            ->and([$reworded->ok(), $reworded->data['code'] ?? null])->toBe([false, 'invalid_payload']);
    });

    it('koncept, doklad jiného zákazníka než místnost karty ani doklad cizí firmy karta neposílá', function (Closure $input, string $code, string $reason) {
        $raised = Proposals::raise($this->company, 'approval', ['command' => ['type' => ResendDocumentCommand::NAME, 'input' => ['document_id' => $input($this->company), 'channel' => 'sms', 'preview' => []]]], $this->room);

        expect([$raised->ok(), $raised->data['code'] ?? null, $raised->reason])->toBe([false, $code, $reason]);
    })->with([
        'koncept' => [fn ($company) => Issuing::draft($company, [Issuing::freeRow()]), 'document_draft', ResendDocumentCommand::DRAFT],
        'jiný zákazník' => [fn ($company) => resendInvoice($company), 'invalid_payload', 'Doklad nepatří zákazníkovi, u kterého karta vzniká.'],
        'doklad cizí firmy' => [fn () => resendInvoice(Companies::create('Cizí')), 'invalid_payload', 'Doklad neexistuje.'],
    ]);

    it('příběh dokladu má krok odesláno za vystavení i za opětovné poslání, každý se svým kanálem', function () {
        People::run($this->company, new AddPersonIdentifier($this->customer, 'email', 'jan.novak@example.cz'));
        // Zpráva vystavení: touž cestou pod klíčem vystavení, jako ji pošle karta „Vystavit a poslat“.
        $document = DocumentDrafts::load($this->company, $this->invoice);
        app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($this->company), $document, 'sms', IssuedMessageKey::of($document), SendWhen::ByRules);
        ($this->approve)(($this->card)(['channel' => 'email']));
        Outbound::dispatch('2026-11-26 10:05');

        $steps = CompanyContext::run($this->company->id, fn () => app(DocumentStory::class)->of(Document::query()->findOrFail($this->invoice)));

        expect(array_map(fn ($step) => [$step->kind, $step->channel], array_values(array_filter($steps, fn ($step) => $step->kind === 'sent'))))
            ->toEqualCanonicalizing([['sent', 'sms'], ['sent', 'email']]);
    });
});

describe('nástroj resend_document', function () {
    beforeEach(function () {
        TradesmanTurns::install();
        $this->scene = Appointments::scene();
        $company = $this->scene->company;
        $this->invoice = resendInvoice($company);
        $this->customer = resendCustomer($company, $this->invoice);
        BlindFake::knows($this->invoice, 'ID faktury z výsledku search_records v dřívějším tahu');
        // Řemeslník napíše větu a Bára zavolá nástroje [jméno, vstup]; vrátí výsledky nástrojů [text, chyba].
        $this->call = function (array ...$calls): array {
            $replies = array_map(fn (array $call, int $i) => Reply::withToolCall($call[0], $call[1], id: "call_resend_{$i}"), $calls, array_keys($calls));
            $model = FakeModel::swap([...$replies, Reply::withText('Hotovo.')]);
            Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Pošli Novákovi fakturu znovu.']);
            TradesmanTurns::run($this->scene);
            Turns::drainEvents();

            return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
        };
        $this->resend = fn (array $input = []): array => [ResendDocumentTool::NAME, ['document_id' => $this->invoice, ...$input]];
        $this->cards = fn (): array => CompanyContext::run($company->id, fn () => Proposal::query()->where('payload->command->type', ResendDocumentCommand::NAME)->orderBy('created_at')->get()
            ->map(fn (Proposal $card) => [$card->status, data_get($card->payload, 'command.input.channel')])->all());
        $this->sent = fn (): int => count(InvoiceMessages::sent($company));
        Turns::drainEvents();
    });

    afterEach(fn () => Turns::repairInserts());

    it('„pošli znovu“ bez kanálu založí kartu výchozím kanálem; Bára dostane text karty a nic neodejde', function (Closure $document) {
        [[$text, $error]] = ($this->call)(($this->resend)(['document_id' => $document($this->invoice)]));

        expect($error)->toBeFalse()
            ->and($text)->toContain('Řemeslníka se ptáš: „Poslat zákazníkovi znovu fakturu '.DiscountedInvoices::number($this->scene->company, 1).' (Jan Novák) SMS?“')
            ->and(($this->cards)())->toBe([[ProposalStatus::Pending, 'sms']])
            ->and(($this->sent)())->toBe(0);
    })->with([
        'ID' => [fn (string $invoice) => $invoice],
        'adresa' => [fn (string $invoice) => "invoices/{$invoice}"],
    ]);

    it('totéž volání znovu nechá čekající kartu a jiný kanál ji nahradí', function () {
        // E-mail doručí jen testovací odeslání; bez něj e-mailem nedojde nic.
        Outbound::registerTestModules();
        expect(People::run($this->scene->company, new AddPersonIdentifier($this->customer, 'email', 'faktury.novak@example.cz'))->ok())->toBeTrue();
        ($this->call)(($this->resend)());
        ($this->call)(($this->resend)());
        $again = ($this->cards)();

        [[$text, $error]] = ($this->call)(($this->resend)(['channel' => 'email']));

        expect($again)->toBe([[ProposalStatus::Pending, 'sms']])
            ->and($error)->toBeFalse()
            ->and($text)->toContain('„Poslat zákazníkovi znovu fakturu '.DiscountedInvoices::number($this->scene->company, 1).' (Jan Novák) e-mailem?“')
            ->and(array_column(($this->cards)(), 1))->toBe(['sms', 'email'])
            ->and(array_column(($this->cards)(), 0)[1])->toBe(ProposalStatus::Pending)
            ->and(array_column(($this->cards)(), 0)[0])->not->toBe(ProposalStatus::Pending);
    });

    it('„na e-mail“, kudy zpráva nedojde, kartu nezaloží a Bára se má zeptat na adresu', function () {
        [[$text]] = ($this->call)(($this->resend)(['channel' => 'email']));

        expect($text)->toStartWith('E-mailem teď zpráva nedojde')
            ->and($text)->toEndWith(ResendDocumentTool::OTHER_CHANNEL)
            ->and(($this->cards)())->toBe([]);
    });

    it('dobropis založí kartu s dobropisem', function () {
        $credit = (string) CreditNotes::issue($this->scene->company, $this->invoice, [['line' => 1, 'quantity' => '1', 'amount' => null]], -140000)->data['document_id'];
        BlindFake::knows($credit, 'ID dobropisu z výsledku dřívějšího tahu');

        [[$text, $error]] = ($this->call)(($this->resend)(['document_id' => $credit]));

        expect($error)->toBeFalse()
            ->and($text)->toContain('Řemeslníka se ptáš: „Poslat zákazníkovi znovu dobropis D'.DiscountedInvoices::number($this->scene->company, 1).' (Jan Novák) SMS?“');
    });

    it('koncept kartu nezaloží ani u zákazníka se zákazem kontaktu; Bára dostane důvod a ať nabídne vystavení', function (bool $refused) {
        $draft = Issuing::draft($this->scene->company, [Issuing::freeRow()]);
        BlindFake::knows($draft, 'ID konceptu z výsledku dřívějšího tahu');
        if ($refused) {
            People::run($this->scene->company, new SetContactRefusal(resendCustomer($this->scene->company, $draft), true));
        }

        [[$text, $error]] = ($this->call)(($this->resend)(['document_id' => $draft]));

        expect($error)->toBeTrue()
            ->and($text)->toBe(ResendDocumentTool::NOT_PROPOSED.ResendDocumentCommand::DRAFT.ResendDocumentTool::HINTS['document_draft'])
            ->and(($this->cards)())->toBe([]);
    })->with(['bez zákazu' => [false], 'nepište mi' => [true]]);

    it('zákazník se zákazem kontaktu, bez kontaktu nebo neznámý doklad: karta nevznikne a Bára ví proč', function (Closure $arrange, string $expected) {
        $arrange($this);

        [[$text]] = ($this->call)(($this->resend)());

        expect($text)->toBe($expected)
            ->and(($this->cards)())->toBe([]);
    })->with([
        'nepište mi' => [fn ($test) => People::run($test->scene->company, new SetContactRefusal($test->customer, true)), ResendDocumentTool::REFUSED],
        'bez kontaktu' => [fn ($test) => CompanyActions::run($test->scene->company, new RunStatement('delete from person_identifiers where person_id = ?', [$test->customer])), ResendDocumentTool::NO_CONTACT],
        // Kontakt, který o sobě zákazník uvedl sám: zapsaný je, ale nic na něj nechodí (#2035).
        'kontakt má, ale nejde na něj psát' => [function ($test) {
            CompanyActions::run($test->scene->company, new RunStatement('delete from person_identifiers where person_id = ?', [$test->customer]));
            CompanyActions::run($test->scene->company, new RunStatement('update persons set unverified_contacts = ? where id = ?', ['{"phone":"+420777000111"}', $test->customer]));
        }, 'Karta k opětovnému poslání dokladu nevznikla: zákazník kontakt má, ale teď na něj doklad poslat nejde. Řekni to řemeslníkovi. Na kontakt se neptej, zapsaný už má.'],
        'neznámý doklad' => [function ($test) {
            $test->invoice = (string) Str::uuid7();
            BlindFake::knows($test->invoice, 'neexistující ID');
        }, ResendDocumentTool::NOT_PROPOSED.ResendDocumentTool::NO_DOCUMENT],
        'doklad cizí firmy' => [function ($test) {
            $test->invoice = resendInvoice(Companies::create('Cizí'));
            BlindFake::knows($test->invoice, 'ID dokladu jiné firmy');
        }, ResendDocumentTool::NOT_PROPOSED.ResendDocumentTool::NO_DOCUMENT],
    ]);
});
