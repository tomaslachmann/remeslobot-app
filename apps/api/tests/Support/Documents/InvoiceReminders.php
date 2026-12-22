<?php

namespace Tests\Support\Documents;

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Totals\DocumentTotals;
use App\Domain\Documents\Totals\LineItem;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Documents\VatRates\VatRateSchedule;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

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

    /** Myslící tah nad zakázkou, který pošle připomínku k dokladu `$document`; vrátí model. */
    public static function thought(Company $company, string $job, string $document): FakeModel
    {
        CompanyActions::run($company, new RecordCue('job', $job, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
        $model = FakeModel::swap([
            Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => InvoiceReminderTemplate::NAME, 'claims' => [['kind' => 'invoice', 'id' => $document]]], id: 'call_reminder'),
            ReplyTurns::silent(),
        ]);
        app(AssistantTurns::class)->run($company->id, 'job', $job, AssistantMode::Watcher);

        return $model;
    }

    /** @return list<Proposal> karty z myšlení */
    public static function cards(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => array_values(Proposal::query()->whereNotNull('turn_id')->where('type', 'approval')->get()->all()));
    }

    /**
     * Zprávy šablony připomínky v místnosti zákazníka, v jakémkoli stavu.
     *
     * @return list<RoomMessage>
     */
    public static function messages(Company $company, string $room): array
    {
        return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->template === InvoiceReminderTemplate::NAME));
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
