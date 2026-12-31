<?php

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Documents\Rendering\RenderedPdfFile;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Messages\Sent\QuoteSentAttachment;
use App\Domain\Quotes\Messages\Sent\QuoteSentKey;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Domain\Rooms\Channels\Email\EmailAttachments;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachment;
use App\Domain\Rooms\Outbound\TemplateAttachments\TemplateAttachments;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Quotes;

/*
 * PDF nabídky v příloze e-mailu (#2036; zakladatel 13. 12. 2026: „až půjde e-mail, PDF i tam“): zpráva „Posílám
 * nabídku“ odchází e-mailem s uloženým PDF té verze, o které je (tentýž soubor jako v portálu, #2009), modulem
 * registru `TemplateAttachments`. Celá cesta `QuoteSentMessage::send` → fronta → falešný ovladač, který přílohu
 * zaznamená. Render je fake (phpunit.xml) a běží jobem jako v `PortalQuotePdfTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | odeslaná verze s hotovým PDF, schválený název | příloha „Nabídka – Koupelna Nováková.pdf“, `application/pdf`, bajty uloženého renderu; odkaz v textu zůstává |
 * | karta bez názvu | příloha „Nabídka.pdf“ |
 * | schválený název s lomítkem a uvozovkami | znaky v názvu souboru jako mezera |
 * | PDF není (render čeká nebo selhal) | e-mail odejde bez přílohy, jen s odkazem |
 * | „Poslat znovu?“ téže zprávy (další pokus) | táž příloha |
 * | verze jiné firmy, klíč jiné zprávy, klíč s ID, které není UUID | modul přílohu nedá |
 * | čtení přílohy vyhodí výjimku | e-mail odejde bez přílohy, výjimka je nahlášená |
 * | PDF nad strop `EmailAttachments::MAX_BYTES` / prázdné | bez přílohy |
 * | jméno s lomítkem, uvozovkami, zalomením / jen ze zakázaných znaků nebo teček | znaky jako mezera, bez mezery před příponou / „Příloha.pdf“ |
 * | název zakázky o 255 znacích / základ delší než strop předmětu | zkrácený jako předmět (`EmailSubject::line`), přípona `.pdf` vždy, nejvýš 255 znaků |
 * | zpráva bez šablony s přílohou | bez přílohy |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class, RenderQuotePdf::class]);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Outbound::at('2026-11-23 10:00');
    $this->company = Companies::create('Hájek podlahy');
});

afterEach(fn () => Outbound::resetClock());

/** Odeslaná první verze nabídky firmy `$company`; s `$render` i s hotovým PDF. Vrací ID verze. */
function quotePdfRevision(Company $company, bool $render = true): string
{
    $quote = Quotes::create($company);
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $revision = Quotes::revision($company, $quote)->id;
    if ($render) {
        app()->call([new RenderQuotePdf($company->id, $revision), 'handle']);
    }

    return $revision;
}

/** Souhlas s kartou „Poslat nabídku?“ verze `$revision` e-mailem s náhledem `$preview`: zpráva zákazníkovi se zařadí. */
function quotePdfSend(Company $company, string $revision, array $preview = ['job_title' => 'Koupelna Nováková']): void
{
    $quote = CompanyContext::run($company->id, fn () => DB::table('quote_revisions')->where('id', $revision)->value('quote_id'));
    $customer = CompanyContext::run($company->id, fn () => JobCustomer::of(Quotes::load($company, $quote)->job_id));
    People::run($company, new AddPersonIdentifier($customer, 'email', 'jan.novak@example.cz'));
    $command = new ApprovedCommand($company->id, 'clen', (string) Str::uuid7(), 'otisk', new SubjectRef('job', 'zakazka'), ['quote_id' => $quote, 'channel' => 'email', 'preview' => $preview], ['decision' => 'approve'], 'klic');

    app(QuoteSentMessage::class)->send(new Result(Outcome::Ok, null, ['revision_id' => $revision]), Outbound::tradesman($company), $command);
}

/** Odeslané e-maily (falešný ovladač) po rozeslání fronty. */
function quotePdfEmails(): array
{
    Outbound::dispatch('2026-11-23 10:05');

    return app(FakeEmailSender::class)->sent();
}

/** Přílohy e-mailu jako [jméno, typ, sha256 obsahu]. */
function quotePdfAttached(EmailMessage $email): array
{
    return array_map(fn ($attachment) => [$attachment->fileName, $attachment->contentType, hash('sha256', $attachment->content)], $email->attachments);
}

function quotePdfStoredHash(Company $company, string $revision): string
{
    return CompanyContext::run($company->id, fn () => DB::table('quote_renders')->where('revision_id', $revision)->value('sha256'));
}

/** Registr příloh jen s modulem šablony `quote_sent`, který vrátí `$file` (nebo vyhodí, co vyhodí). */
function quotePdfModule(Closure $file): void
{
    app()->bind(TemplateAttachments::class, fn () => new TemplateAttachments([new readonly class($file) implements TemplateAttachment
    {
        public function __construct(private Closure $file) {}

        public function name(): string
        {
            return QuoteSentTemplate::NAME;
        }

        public function of(RoomMessage $message): ?RenderedPdfFile
        {
            return ($this->file)();
        }
    }]));
}

function quotePdfStream(string $content): mixed
{
    $stream = fopen('php://temp', 'r+b');
    fwrite($stream, $content);
    rewind($stream);

    return $stream;
}

/** Zpráva o odeslané nabídce firmy `$company` s klíčem `$key`, jak ji vidí modul přílohy. */
function quotePdfMessage(Company $company, ?string $key): RoomMessage
{
    return (new RoomMessage)->forceFill(['company_id' => $company->id, 'template' => QuoteSentTemplate::NAME, 'idempotency_key' => $key]);
}

it('odeslaná verze s hotovým PDF: příloha s věcným jménem a bajty uloženého renderu, odkaz v textu zůstává', function (array $preview, string $name) {
    $revision = quotePdfRevision($this->company);
    quotePdfSend($this->company, $revision, $preview);

    $emails = quotePdfEmails();

    expect($emails)->toHaveCount(1)
        ->and(quotePdfAttached($emails[0]))->toBe([[$name, 'application/pdf', quotePdfStoredHash($this->company, $revision)]])
        ->and($emails[0]->text)->toContain('/p/');
})->with([
    'schválený název' => [['job_title' => 'Koupelna Nováková'], 'Nabídka – Koupelna Nováková.pdf'],
    'karta bez názvu' => [[], 'Nabídka.pdf'],
    'název s lomítkem a uvozovkami' => [['job_title' => 'Byt 2/3 "A"'], 'Nabídka – Byt 2 3 A.pdf'],
    'název o 255 znacích' => [['job_title' => str_repeat('a', 255)], 'Nabídka – '.str_repeat('a', 39).'….pdf'],
]);

it('PDF ještě není: e-mail odejde bez přílohy, jen s odkazem', function () {
    quotePdfSend($this->company, quotePdfRevision($this->company, render: false));

    $emails = quotePdfEmails();

    expect($emails)->toHaveCount(1)
        ->and($emails[0]->attachments)->toBe([])
        ->and($emails[0]->text)->toContain('/p/');
});

it('„Poslat znovu?“ téže zprávy: další pokus přiloží totéž PDF', function () {
    $revision = quotePdfRevision($this->company);
    quotePdfSend($this->company, $revision);
    $first = quotePdfEmails()[0];
    $message = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('idempotency_key', QuoteSentKey::of($revision))->sole());
    $personId = Outbound::roomPerson($this->company, $message->room_id);

    app(EmailTransport::class)->send(new OutgoingMessage($this->company->id, $message->id, $message->room_id, $personId, $message->body, "{$message->id}:2"));

    $again = app(FakeEmailSender::class)->sent()[1];
    expect(quotePdfAttached($again))->toBe(quotePdfAttached($first))
        ->and(quotePdfAttached($again))->toHaveCount(1)
        ->and($again->reference)->toBe("{$message->id}:2");
});

it('verze jiné firmy ani klíč jiné zprávy přílohu nedají; vlastní verze ano', function () {
    $other = Companies::create('Cizí firma');
    $foreign = quotePdfRevision($other);
    $own = quotePdfRevision($this->company);
    $of = fn (Company $company, ?string $key) => CompanyContext::run($company->id, fn () => app(QuoteSentAttachment::class)->of(quotePdfMessage($company, $key)));

    $file = $of($this->company, QuoteSentKey::of($own));
    expect($file)->toBeInstanceOf(RenderedPdfFile::class)->name->toBe('Nabídka');
    fclose($file->stream);

    expect($of($this->company, QuoteSentKey::of($foreign)))->toBeNull()
        ->and($of($this->company, "invoice:{$own}:issued_message"))->toBeNull()
        ->and($of($this->company, QuoteSentKey::of($own).':resend'))->toBeNull()
        ->and($of($this->company, 'quote:abc:sent_message'))->toBeNull()
        ->and($of($this->company, null))->toBeNull();
});

it('čtení přílohy vyhodí výjimku: e-mail odejde bez přílohy a výjimka je nahlášená', function () {
    Exceptions::fake();
    quotePdfModule(fn () => throw new RuntimeException('Úložiště neodpovídá.'));
    quotePdfSend($this->company, quotePdfRevision($this->company, render: false));

    $emails = quotePdfEmails();

    expect($emails)->toHaveCount(1)->and($emails[0]->attachments)->toBe([]);
    Exceptions::assertReported(RuntimeException::class);
});

it('PDF nad strop velikosti nebo prázdné: bez přílohy; na stropu ještě s přílohou', function (int $bytes, int $attached) {
    quotePdfModule(fn () => new RenderedPdfFile(quotePdfStream(str_repeat('x', $bytes)), 'Nabídka'));
    quotePdfSend($this->company, quotePdfRevision($this->company, render: false));

    expect(quotePdfEmails()[0]->attachments)->toHaveCount($attached);
})->with([
    'o bajt nad strop' => [EmailAttachments::MAX_BYTES + 1, 0],
    'přesně strop' => [EmailAttachments::MAX_BYTES, 1],
    'prázdné' => [0, 0],
]);

it('jméno souboru: zakázané a řídicí znaky jako mezera, strop délky, přípona vždy; bez znaků „Příloha.pdf“', function (string $name, string $expected) {
    expect($fileName = EmailAttachments::fileName($name))->toBe($expected)
        ->and(mb_strlen($fileName))->toBeLessThanOrEqual(255);
})->with([
    'věcné' => ['Nabídka – Koupelna Nováková', 'Nabídka – Koupelna Nováková.pdf'],
    'lomítko a uvozovky, bez mezery před příponou' => ['Nabídka – Byt 2/3 „A“ "B"', 'Nabídka – Byt 2 3 „A“ B.pdf'],
    'zalomení a obrácení směru' => ["Nabídka\r\n\u{202E}fdp.exe", 'Nabídka fdp.exe.pdf'],
    'jen zakázané znaky' => ['/\\:*?"<>|', 'Příloha.pdf'],
    'jen tečky' => ['...', 'Příloha.pdf'],
    'tečka na začátku (skrytý soubor)' => ['.bashrc', 'bashrc.pdf'],
    'delší než strop předmětu' => [str_repeat('a', 300), str_repeat('a', 119).'….pdf'],
]);

it('zpráva šablony bez modulu přílohy: bez přílohy', function () {
    app()->bind(TemplateAttachments::class, fn () => new TemplateAttachments([]));
    quotePdfSend($this->company, quotePdfRevision($this->company));

    expect(quotePdfEmails()[0]->attachments)->toBe([]);
});
