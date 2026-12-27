<?php

namespace Tests\Support\Documents;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredPaymentQuestions\AnsweredPaymentQuestions;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\Handoff\HandoffContent;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Proposals\Types\Question\DecisionTopic;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/**
 * Připomínka platby faktury z myšlení (#53, #1522): vystavená faktura, tah Hlídače nad zakázkou, který ji připomene,
 * karta a její schválení. Model je fake.
 */
final class InvoiceReminders
{
    /** Kolik je k úhradě z vystavené faktury. */
    public const int PAYABLE = 1240000;

    /** Vystavená faktura na 12 400 Kč u zakázky `$job` placená `$method` (výchozí na účet firmy); vrátí její ID. */
    public static function issued(Company $company, string $job, PaymentMethod $method = PaymentMethod::Cashless): string
    {
        $id = DocumentDrafts::create($company, job: $job);
        $draft = DocumentDrafts::content(lumpSum: self::PAYABLE);
        $totals = DocumentTotals::compute([new LineItem('1.000', self::PAYABLE, 'non_payer')], 'net', $draft->taxableDate, $method, new VatRateSchedule([]));
        $content = new DocumentContent($draft->lines, $totals, 'net', $draft->taxableDate, Issuing::terms($company, $method));
        expect(CompanyActions::run($company, new IssueDocumentContent($id, content: $content))->ok())->toBeTrue();

        return $id;
    }

    /** Zpráva zákazníka, na kterou otázka na platbu vznikla. */
    public const string QUESTION_INPUT = '0190a0a0-0000-7000-8000-000000000001';

    /**
     * Čekající otázka na platbu v místnosti `$room` (#1522), s fakturou `$invoice` na kartě (zbývá `$outstanding`);
     * vrátí ID otázky. Zakládá ji tah se zákazníkem jako ve skutečnosti: výsledek karty bez tahu by šel jen do rozhovoru
     * řemeslníka.
     */
    public static function question(Company $company, string $room, ?string $invoice = null, int $outstanding = self::PAYABLE): string
    {
        return Proposals::id(Proposals::send($company, Proposals::make('question', [
            'kind' => HandoffContent::NAME, 'reason' => 'no_customer_reply', 'after_input_id' => null, 'last_input_id' => self::QUESTION_INPUT,
            'pending_tools' => [], 'customer_notified' => true, 'topic_kind' => DecisionTopic::PAYMENT, 'requested_discount_bp' => null, 'quote_id' => null,
            PaymentChoices::FIELD => ['invoice' => $invoice === null ? null : ['document_id' => $invoice, 'number' => '2026000001', 'outstanding' => $outstanding, 'currency' => 'CZK']],
        ], $room, turnId: Turns::finished($company, AssistantMode::Customer, $room))));
    }

    /** Kolik na faktuře `$invoice` zbývá zaplatit. */
    public static function outstanding(Company $company, string $invoice): int
    {
        return CompanyContext::run($company->id, fn () => DocumentBilling::outstanding(Document::query()->findOrFail($invoice)));
    }

    /** @return list<array<string, mixed>> odpovědi na otázky na platbu ve složce subjektu, bez času */
    public static function answers(Company $company, string $type, string $id): array
    {
        return array_map(fn (array $row) => array_diff_key($row, ['at' => true]), Dossiers::of($company, $type, $id, now()->toImmutable())['observations'][AnsweredPaymentQuestions::NAME] ?? []);
    }

    /** Připomínka faktury `$invoice` zařazená večer 23. 11., která čeká na ráno; vrátí ID zprávy. */
    public static function queued(Company $company, string $job, string $invoice, string $room): string
    {
        GrantedAreas::install(granted: true);
        Outbound::at('2026-11-23 21:30');
        self::thought($company, $job, $invoice);
        $queued = self::messages($company, $room);
        expect($queued)->toHaveCount(1)->and($queued[0]->status)->toBe(OutboundStatus::Queued);

        return $queued[0]->id;
    }

    /** Myslící tah nad zakázkou, který pošle připomínku k dokladu `$document` šablonou `$template`; vrátí model. */
    public static function thought(Company $company, string $job, string $document, string $template = InvoiceReminderTemplate::NAME, CueKind $kind = CueKind::Event): FakeModel
    {
        return self::thinks($company, $job, [
            Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => [['kind' => 'invoice', 'id' => $document]]], id: 'call_reminder'),
            ReplyTurns::silent(),
        ], $kind);
    }

    /**
     * Myslící tah nad zakázkou s odpověďmi modelu `$replies`; vrátí model.
     *
     * @param  list<Reply>  $replies
     */
    public static function thinks(Company $company, string $job, array $replies, CueKind $kind = CueKind::Event): FakeModel
    {
        CompanyActions::run($company, new RecordCue('job', $job, $kind, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
        $model = FakeModel::swap($replies);
        app(AssistantTurns::class)->run($company->id, 'job', $job, AssistantMode::Watcher);

        return $model;
    }

    /** @return list<Proposal> karty z myšlení */
    public static function cards(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => array_values(Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all()));
    }

    /**
     * Zprávy šablon připomínky (první i další) v místnosti zákazníka, v jakémkoli stavu.
     *
     * @return list<RoomMessage>
     */
    public static function messages(Company $company, string $room): array
    {
        return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => in_array($message->template, [InvoiceReminderTemplate::NAME, InvoiceNextReminderTemplate::NAME], true)));
    }

    /** Řemeslník schválí první kartu z myšlení a exekutor ji vyřídí. */
    public static function approve(Company $company, string $tradesman): void
    {
        $card = self::cards($company)[0];
        Proposals::answer($company, $tradesman, $card->id, ['decision' => 'approve']);
        self::consume();
    }

    /** Konzumenti logu doběhnou: stažení karty vyřídí exekutor a teprve vyřízení zapíše výsledek do rozhovoru. */
    public static function consume(): void
    {
        do {
            $processed = app(EventConsumers::class)->run();
        } while ($processed > 0);
    }
}
