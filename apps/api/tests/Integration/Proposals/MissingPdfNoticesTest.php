<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Events\EventConsumers;
use App\Domain\Files\Files;
use App\Domain\HandoverProtocols\Pdf\RenderHandoverPdf;
use App\Domain\Papers\Actions\CreatePaper;
use App\Domain\Papers\Papers;
use App\Domain\Papers\Pdf\RenderPaperPdf;
use App\Domain\Papers\Sending\AttachedPaper;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Messages\Sent\QuoteSentKey;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Nevzniklé PDF po vyčerpání pokusů při „o ničem mi nedávej vědět“ (#2539; zakladatel 31. 12. 2026: „O výjimce z tichého
 * režimu rozhoduje skutečný dopad události a odpovědnost, kterou Bára převzala. Samotný typ dokumentu nebo technická chyba
 * k tomu nestačí.“).
 *
 * | Dokument | Co na PDF čeká | Řemeslník |
 * |---|---|---|
 * | faktura, nabídka, dokument | nic | jen deník (řídí se dohodou) |
 * | faktura, nabídka | zpráva zákazníkovi, která odešla nebo čeká | uslyší to |
 * | faktura | opětovně poslaná faktura | uslyší to |
 * | faktura, nabídka | zpráva, která neodešla (stažená, vrácená) | jen deník |
 * | dokument | karta, která ho posílá a čeká na řemeslníka | uslyší to |
 * | dokument | karta, kterou řemeslník stáhl | jen deník |
 * | faktura, nabídka | PDF selhalo potichu, zpráva odešla, další pokus selhal | uslyší to (podruhé už ne) |
 * | dokument | PDF selhalo potichu, pak ho posílá karta, další pokus selhal | uslyší to |
 * | faktura | PDF selhalo potichu a řemeslník ji nechá poslat zákazníkovi | uslyší to hned při odeslání |
 * | faktura | totéž, ale o chybějícím PDF už nahlas slyšel, nebo PDF mezitím vzniklo | nic navíc |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->company = Companies::create('Hájek podlahy');
    Rules::written($this->company, 'notify', 'company', $this->company->id, ['mode' => 'log']);
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna');
    /** Zpráva zákazníkovi s klíčem nebo tvrzeními dokumentu, ve stavu `$status`. */
    $this->message = function (array $carries, OutboundStatus $status): void {
        $message = Outbound::initiated($this->company);
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update([...$carries, 'status' => $status->value]);
    };
    $this->informs = fn (): array => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', 'notice')->where('payload->text', 'like', '%PDF%')->pluck('inform')->all());
    /** Založí dokument druhu `$kind` a vrátí [úloha renderu, co nese zpráva, která ho posílá]. */
    $this->document = fn (string $kind): array => match ($kind) {
        'faktura' => (function (): array {
            $id = DocumentDrafts::issuedWithLine($this->company);

            return [new RenderDocumentPdf($this->company->id, $id), ['idempotency_key' => IssuedMessageKey::of(DocumentDrafts::load($this->company, $id))]];
        })(),
        'faktura znovu' => (function (): array {
            $id = DocumentDrafts::issuedWithLine($this->company);

            return [new RenderDocumentPdf($this->company->id, $id), ['idempotency_key' => IssuedMessageKey::resend(DocumentDrafts::load($this->company, $id), (string) Str::uuid7())]];
        })(),
        'nabídka' => (function (): array {
            $quote = Quotes::create($this->company);
            expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
            $revision = Quotes::revision($this->company, $quote)->id;

            return [new RenderQuotePdf($this->company->id, $revision), ['idempotency_key' => QuoteSentKey::of($revision)]];
        })(),
    };
});

/** @return array{string, AttachedPaper} */
function missingPdfPaper(Company $company, string $job): array
{
    $result = CompanyActions::run($company, new CreatePaper($job, null, 'Záruční list', [['type' => 'paragraph', 'slots' => ['text' => 'Záruka 24 měsíců.']]]), actor: Rules::tradesman($company));
    $paper = CompanyActions::string($result->data['paper_id'] ?? null, 'Dokument nevznikl.');

    return [$paper, CompanyContext::run($company->id, fn () => new AttachedPaper($paper, Papers::find($paper)->latestVersion()->id))];
}

/** Karta, která čeká na řemeslníka a pošle zákazníkovi dokument `$attached`; vrátí její ID. */
function missingPdfCard(Company $company, AttachedPaper $attached): string
{
    Proposals::registerTestModules();
    $card = Proposals::approval($company, Proposals::room($company));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['payload' => json_encode(['command' => ['type' => 'reply_customer', 'input' => ['reply' => ['kind' => 'own_text', 'text' => 'Posílám záruční list.', ...$attached->reply()]]]])]);

    return $card;
}

it('na PDF nic nečeká: rozhoduje dohoda; má ho dostat zákazník: řemeslník to uslyší i přes ticho', function (string $kind, ?OutboundStatus $status, string $expected) {
    [$job, $carries] = ($this->document)($kind);
    $status === null || ($this->message)($carries, $status);

    $job->failed(null);
    $job->failed(null);

    expect(($this->informs)())->toBe([$expected]);
})->with(['faktura', 'faktura znovu', 'nabídka'])->with([
    'žádná zpráva' => [null, 'log'],
    'zpráva čeká' => [OutboundStatus::Queued, 'alert'],
    'zpráva odešla' => [OutboundStatus::Sent, 'alert'],
    'zpráva neodešla' => [OutboundStatus::Withdrawn, 'log'],
]);

it('dokument posílá karta: dokud čeká na řemeslníka, uslyší to; stažená karta na PDF nečeká', function (bool $withdrawn, string $expected) {
    [$paper, $attached] = missingPdfPaper($this->company, $this->job);
    $card = missingPdfCard($this->company, $attached);
    if ($withdrawn) {
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['status' => 'withdrawn', 'settled_at' => now(), 'outcome' => 'withdrawn']);
    }

    (new RenderPaperPdf($this->company->id, $paper, 1))->failed(null);

    expect(($this->informs)())->toBe([$expected]);
})->with(['čeká' => [false, 'alert'], 'stažená' => [true, 'log']]);

it('podepsaný protokol jde zákazníkovi až s hotovým PDF: jeho selhání řemeslník uslyší vždy', function () {
    $notice = CompanyContext::run($this->company->id, fn () => new RenderHandoverPdf($this->company->id, (string) Str::uuid7())->failureNotice(['job_id' => $this->job], awaited: true));

    expect($notice)->not->toBeNull();
    Proposals::send($this->company, $notice);
    expect(($this->informs)())->toBe(['alert']);
});

it('PDF selže potichu, zákazník ho pak má dostat a další pokus selže: řemeslník to uslyší, jednou', function (string $kind) {
    [$job, $carries] = ($this->document)($kind);
    $job->failed(null);
    ($this->message)($carries, OutboundStatus::Sent);

    $job->failed(null);
    $job->failed(null);

    expect(($this->informs)())->toEqualCanonicalizing(['log', 'alert']);
})->with(['faktura', 'faktura znovu', 'nabídka']);

it('PDF dokumentu selže potichu, pak ho posílá karta a další pokus selže: řemeslník to uslyší', function () {
    [$paper, $attached] = missingPdfPaper($this->company, $this->job);
    $job = new RenderPaperPdf($this->company->id, $paper, 1);
    $job->failed(null);
    missingPdfCard($this->company, $attached);

    $job->failed(null);

    expect(($this->informs)())->toEqualCanonicalizing(['log', 'alert']);
});

describe('faktura se zákazníkovi posílá až po selhání PDF', function () {
    beforeEach(function () {
        $this->invoice = DocumentDrafts::issuedWithLine($this->company);
        $this->render = new RenderDocumentPdf($this->company->id, $this->invoice);
        $this->event = function (): void {
            $document = DocumentDrafts::load($this->company, $this->invoice);
            $message = Outbound::initiated($this->company);
            DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['idempotency_key' => IssuedMessageKey::resend($document, (string) Str::uuid7())]);
            app(EventConsumers::class)->run();
        };
    });

    it('selhalo potichu: řemeslník to uslyší hned při odeslání a další selhání už nic nepřidá', function () {
        $this->render->failed(null);
        expect(($this->informs)())->toBe(['log']);

        ($this->event)();
        $this->render->failed(null);

        expect(($this->informs)())->toEqualCanonicalizing(['log', 'alert']);
    });

    it('o chybějícím PDF už nahlas slyšel: podruhé mu to Bára neříká', function () {
        $customer = CompanyContext::run($this->company->id, fn () => DB::table('jobs')->where('id', DocumentDrafts::load($this->company, $this->invoice)->job_id)->value('customer_person_id'));
        Rules::written($this->company, 'notify', 'person', $customer, ['mode' => 'alert']);
        $this->render->failed(null);

        ($this->event)();

        expect(($this->informs)())->toBe(['alert']);
    });

    it('další pokus mezitím PDF vytvořil: při odeslání není co říct', function () {
        $this->render->failed(null);
        $file = app(Files::class)->storeIncoming(Actor::system($this->company->id), FileFixtures::stream("%PDF-1.7\nfaktura"), 'document', $this->invoice, 'document');
        DB::connection(Connections::OWNER)->table('document_renders')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'document_id' => $this->invoice, 'file_id' => $file,
            'sha256' => hash('sha256', 'x'), 'template_version' => str_repeat('a', 64), 'renderer_version' => 'fake', 'rendered_at' => now(),
        ]);

        ($this->event)();

        expect(($this->informs)())->toBe(['log']);
    });

    it('pokusy o PDF ještě běží: při odeslání není co říct', function () {
        ($this->event)();

        expect(($this->informs)())->toBe([]);
    });
});
