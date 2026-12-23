<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Company\Company;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Email\Inbound\Attachments\InboundAttachmentRetention;
use App\Domain\Email\Inbound\Attachments\InboundAttachments;
use App\Domain\Email\Inbound\InboundEmail;
use App\Domain\Email\Inbound\Providers\Fake\FakeInboundEmail;
use App\Domain\Files\Files;
use App\Domain\Files\ScanStatus;
use App\Domain\Files\StoredFiles;
use App\Domain\People\Person;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\EmailThreads\EmailThread;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Outbound;

/*
 * Vlákno a přílohy příchozího e-mailu (#242, zbytek, díl 1) přes falešného poskytovatele: webhook → `EmailInbox` →
 * místnost, přílohy přes úložiště souborů, odpověď přes hranici odchozích zpráv a falešný ovladač. Skutečný commit:
 * soubor vzniká mimo transakci. Žádná pošta ani SES se nevolá.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | e-mail jen s fotkou | zpráva „[E-mail bez textu, jen s přílohou.]“ s přílohou |
 * | příloha po příjmu | čeká na kontrolu virů, nikdo ji nepřečte; čistá jde číst, zavirovaná nikdy |
 * | příloha od neověřeného odesílatele | stejná cesta: zpráva v místnosti bez člověka, soubor čeká na kontrolu |
 * | čistá příloha ve výpisu souborů člověka (`read_file`) | u odesílatele ano, neověřeného odesílatele nemá nikdo |
 * | nepovolený typ přílohy | vynechá se, zpráva zůstane, v logu jen kód; tah dostane fakt s počty a kódem důvodu |
 * | dvě stejné přílohy | jedna příloha; fakt „stejný obsah“, ne odmítnutí |
 * | přílohy čekají na konec údržby | fakt „ještě se zpracovává“, po opakování „uloženo“ |
 * | víc než 10 příloh | prvních 10, v logu varování |
 * | opakovaný webhook | žádná druhá příloha, soubor ani záznam příkazu |
 * | opakované doručení zprávy, které část příloh chybí | chybějící se doplní, uložené se znovu neukládají |
 * | pád mezi uložením zprávy a zápisem vlákna | opakované doručení vlákno doplní |
 * | dlouhé vlákno | `References` nejvýš 900 znaků: první zpráva vlákna a poslední |
 * | noční údržba kontroly virů | zpráva se uloží, webhook 503; opakování přílohu doplní |
 * | e-mail na adresu firmy A | soubor a příloha jen ve firmě A, člen firmy B ho nepřečte |
 * | odpověď na e-mail zákazníka | `In-Reply-To`, `References`, předmět „Re: {jeho předmět}“, `Reply-To` adresa parťáka |
 * | zákazník psal „RE: …“ | druhé „Re:“ se nepřidá |
 * | e-mail bez předmětu | vlákno ano, předmět bez modelu jako dosud |
 * | `Message-ID` v jiném tvaru než `<…>` nebo s ne-ASCII znaky | vlákno se nezapíše, do hlaviček odpovědi nejde nic; předmět se uloží, odpověď „Re:“ nedostane |
 * | zpráva, která na e-mail neodpovídá | bez hlaviček vlákna, s `Reply-To` |
 * | příjem e-mailu v prostředí neběží | bez `Reply-To` |
 * | vlákno zprávy jiné firmy | nenajde se |
 */

uses(CleanDatabase::class);

const THREAD_CUSTOMER = 'jan.novak@example.cz';

beforeEach(function () {
    Outbound::at('2026-11-03 10:00');
    config(['email.inbound.domain' => 'bara.example', 'email.inbound.fake_secret' => bin2hex(random_bytes(32))]);
    [$this->company, $this->other] = Companies::two();
    $this->member = fn (Company $company): Actor => Actor::tradesman($company->id, tap(Companies::user(), fn ($user) => Companies::addMember($company, $user))->id);
    $this->logged = [];
    $test = $this;
    Log::listen(function (MessageLogged $message) use ($test) {
        $test->logged[] = $message;
    });
});

afterEach(fn () => Outbound::resetClock());

/**
 * Webhook s e-mailem na adresy parťáků firem `$to`, s platným podpisem.
 *
 * @param  list<Company>  $to
 * @param  array<string, mixed>  $overrides
 * @return TestResponse<Response>
 */
function threadEmail(mixed $test, array $to, array $overrides = []): TestResponse
{
    $body = json_encode([
        'message_id' => (string) Str::uuid(),
        'from' => THREAD_CUSTOMER,
        'to' => array_map(fn (Company $company) => $company->slug.'@bara.example', $to),
        'subject' => 'Kapající baterie',
        'text' => 'Dobrý den, kdy byste mohl přijet?',
        'sender_authenticated' => true,
        ...$overrides,
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    $header = 'HTTP_'.strtoupper(str_replace('-', '_', FakeInboundEmail::SIGNATURE_HEADER));

    return $test->call('POST', '/api/webhooks/email/inbound', [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', $header => hash_hmac('sha256', $body, config('email.inbound.fake_secret')),
    ], $body);
}

/** @return list<string> přílohy pro tělo webhooku: PNG s příponou `$suffixes`, v base64 */
function threadPhotos(string ...$suffixes): array
{
    return array_map(fn (string $suffix) => base64_encode(FileFixtures::png($suffix)), $suffixes);
}

/** @return list<object> příchozí zprávy firmy */
function threadMessages(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('direction', 'inbound')->orderBy('created_at')->orderBy('id')->get()->all());
}

/**
 * Soubory přiložené ke zprávám firmy, jak je vidí úložiště.
 *
 * @return list<array{file: string, message: string, subject: string, retention: string, origin: string, scan: string}>
 */
function threadAttachments(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('attachments')
        ->join('files', 'files.id', '=', 'attachments.file_id')->join('file_objects', 'file_objects.id', '=', 'files.object_id')
        ->orderBy('attachments.created_at')->orderBy('attachments.id')
        ->get(['files.id', 'attachments.message_id', 'files.subject_type', 'files.subject_id', 'files.retention_class', 'files.origin', 'file_objects.scan_status'])
        ->map(fn (object $row) => ['file' => $row->id, 'message' => $row->message_id, 'subject' => $row->subject_type.':'.$row->subject_id, 'retention' => $row->retention_class, 'origin' => $row->origin, 'scan' => $row->scan_status])
        ->all());
}

/** Přečte člen firmy soubor? Jinak 404. */
function threadReadable(Actor $reader, string $fileId): ?string
{
    try {
        return FileFixtures::contents(app(Files::class)->read($reader, $fileId));
    } catch (ModelNotFoundException) {
        return null;
    }
}

/** @return array<string, int> co příjem přílohy zakládá */
function threadWrites(Company $company): array
{
    return collect(['room_messages', 'files', 'file_objects', 'attachments', 'action_invocations'])
        ->mapWithKeys(fn (string $table) => [$table => CompanyActions::count($company, $table)])->all();
}

/** @return list<string> texty varování v logu */
function threadWarnings(mixed $test): array
{
    return array_values(array_map(fn (MessageLogged $m) => $m->message, array_filter($test->logged, fn (MessageLogged $m) => $m->level === 'warning')));
}

/**
 * Odpověď parťáka na příchozí zprávu `$input`, rozeslaná dispečerem.
 *
 * @return list<EmailMessage>
 */
function threadReply(Company $company, object $input): array
{
    app(Inbox::class)->screen($company->id, $input->id);
    Outbound::queued($company, Outbound::send($company, $input->room_id, new HandoffTemplate, InitiatedBy::Handoff, $input->id));
    Outbound::dispatch('2026-11-03 10:30');

    return app(FakeEmailSender::class)->sent();
}

it('e-mail jen s fotkou je zpráva s přílohou; příloha čeká na kontrolu virů a čte se až čistá', function () {
    threadEmail($this, [$this->company], ['subject' => '', 'text' => " \n", 'attachments' => threadPhotos('koupelna')])->assertNoContent();

    [$message] = threadMessages($this->company);
    $attachments = threadAttachments($this->company);
    $reader = ($this->member)($this->company);

    expect($message)->body->toBe('[E-mail bez textu, jen s přílohou.]')->channel->toBe('email')
        ->and(InboundEmail::ATTACHMENT_ONLY)->toBe('[E-mail bez textu, jen s přílohou.]')
        ->and($attachments)->toBe([[
            'file' => $attachments[0]['file'], 'message' => $message->id, 'subject' => 'message:'.$message->id,
            'retention' => InboundAttachmentRetention::NAME, 'origin' => 'incoming', 'scan' => 'pending',
        ]])
        ->and(threadReadable($reader, $attachments[0]['file']))->toBeNull();

    app(Files::class)->recordScan(Actor::system($this->company->id), $attachments[0]['file'], ScanStatus::Clean);

    expect(threadReadable($reader, $attachments[0]['file']))->toBe(FileFixtures::png('koupelna'));
});

it('zavirovanou přílohu nikdo nepřečte', function () {
    threadEmail($this, [$this->company], ['attachments' => threadPhotos('virus')])->assertNoContent();
    [$attachment] = threadAttachments($this->company);

    app(Files::class)->recordScan(Actor::system($this->company->id), $attachment['file'], ScanStatus::Infected, 'Eicar-Test-Signature');

    expect(threadReadable(($this->member)($this->company), $attachment['file']))->toBeNull();
});

it('příloha od neověřeného odesílatele jde stejnou cestou: místnost bez člověka, soubor čeká na kontrolu', function () {
    threadEmail($this, [$this->company], ['sender_authenticated' => false, 'attachments' => threadPhotos('cizí')])->assertNoContent();

    [$message] = threadMessages($this->company);
    [$attachment] = threadAttachments($this->company);

    expect($message->author_person_id)->toBeNull()
        ->and($attachment)->toMatchArray(['message' => $message->id, 'subject' => 'message:'.$message->id, 'origin' => 'incoming', 'scan' => 'pending'])
        ->and(threadReadable(($this->member)($this->company), $attachment['file']))->toBeNull();
});

it('čistou přílohu e-mailu najde Bára mezi soubory odesílatele, přílohu neověřeného odesílatele u nikoho', function () {
    threadEmail($this, [$this->company], ['attachments' => threadPhotos('koupelna')])->assertNoContent();
    threadEmail($this, [$this->company], ['sender_authenticated' => false, 'attachments' => threadPhotos('cizí')])->assertNoContent();
    $attachments = threadAttachments($this->company);
    foreach ($attachments as $attachment) {
        app(Files::class)->recordScan(Actor::system($this->company->id), $attachment['file'], ScanStatus::Clean);
    }

    // Stejný dotaz, ze kterého čte nástroj `read_file` (#2298).
    $received = CompanyContext::run($this->company->id, fn () => Person::query()->pluck('id')->mapWithKeys(fn (string $id) => [$id => array_map(fn (array $file) => [$file['file_id'], $file['state']], StoredFiles::receivedFrom($id, 10))])->all());

    expect($attachments)->toHaveCount(2)
        ->and($received)->toBe([threadMessages($this->company)[0]->author_person_id => [[$attachments[0]['file'], 'clean']]]);
});

it('nepovolený typ přílohy se vynechá, zpráva i ostatní přílohy zůstanou a v logu je jen kód', function () {
    $attachments = [base64_encode('MZ spustitelný soubor'), ...threadPhotos('první', 'druhá'), 'není base64 !!!'];

    threadEmail($this, [$this->company], ['attachments' => $attachments])->assertNoContent();

    expect(array_column(threadMessages($this->company), 'body'))->toBe(["Kapající baterie\n\nDobrý den, kdy byste mohl přijet?"])
        ->and(threadAttachments($this->company))->toHaveCount(2)
        ->and(threadWarnings($this))->toBe(['Příloha příchozího e-mailu se nepřijala.'])
        ->and(array_map(fn (MessageLogged $m) => $m->context['code'] ?? null, $this->logged))->toContain('invalid_file_content')
        ->and(array_map(fn (MessageLogged $m) => [$m->message, $m->context], $this->logged))->toContainNoPersonalData([THREAD_CUSTOMER, 'Kapající baterie', 'Dobrý den, kdy byste mohl přijet?']);
});

it('z e-mailu se přijme nejvýš deset příloh', function () {
    $photos = threadPhotos(...array_map(fn (int $i) => "fotka {$i}", range(1, InboundAttachments::MAX_PER_EMAIL + 2)));

    threadEmail($this, [$this->company], ['attachments' => $photos])->assertNoContent();

    expect(threadAttachments($this->company))->toHaveCount(10)
        ->and(threadWarnings($this))->toBe(['Příchozí e-mail má víc příloh, než se přijímá; další se vynechaly.']);
});

it('opakovaný webhook nepřidá druhou přílohu, soubor ani záznam příkazu', function () {
    $email = ['message_id' => 'm-1', 'headers' => ['Message-ID' => '<a1@posta.example>'], 'attachments' => threadPhotos('koupelna')];
    threadEmail($this, [$this->company], $email)->assertNoContent();
    $writes = threadWrites($this->company);

    threadEmail($this, [$this->company], $email)->assertNoContent();

    expect(threadWrites($this->company))->toBe($writes)
        ->and($writes)->toMatchArray(['room_messages' => 1, 'files' => 1, 'file_objects' => 1, 'attachments' => 1]);
});

it('během noční údržby kontroly virů se zpráva uloží, webhook vrátí 503 a opakování přílohu doplní', function () {
    $email = ['message_id' => 'm-1', 'attachments' => threadPhotos('koupelna')];
    config(['files.maintenance.enabled' => true, 'files.maintenance.start' => '10:00', 'files.maintenance.minutes' => 30, 'files.maintenance.timezone' => 'Europe/Prague']);

    threadEmail($this, [$this->company], $email)->assertStatus(503);

    expect(threadMessages($this->company))->toHaveCount(1)
        ->and(threadAttachments($this->company))->toBe([]);

    config(['files.maintenance.enabled' => false]);
    threadEmail($this, [$this->company], $email)->assertNoContent();

    expect(threadMessages($this->company))->toHaveCount(1)
        ->and(threadAttachments($this->company))->toHaveCount(1);
});

it('příloha e-mailu jedné firmy není v druhé firmě a její člen ji nepřečte', function () {
    $before = threadWrites($this->other);

    threadEmail($this, [$this->company], ['attachments' => threadPhotos('koupelna')])->assertNoContent();
    [$attachment] = threadAttachments($this->company);
    app(Files::class)->recordScan(Actor::system($this->company->id), $attachment['file'], ScanStatus::Clean);

    expect(threadWrites($this->other))->toBe($before)
        ->and(threadAttachments($this->other))->toBe([])
        ->and(threadReadable(($this->member)($this->other), $attachment['file']))->toBeNull()
        ->and(threadReadable(($this->member)($this->company), $attachment['file']))->not->toBeNull();
});

it('e-mail s přílohou na parťáky dvou firem: každá firma má vlastní soubor u vlastní zprávy', function () {
    threadEmail($this, [$this->company, $this->other], ['attachments' => threadPhotos('koupelna')])->assertNoContent();

    [$first] = threadAttachments($this->company);
    [$second] = threadAttachments($this->other);

    expect($first['file'])->not->toBe($second['file'])
        ->and($first['message'])->toBe(threadMessages($this->company)[0]->id)
        ->and($second['message'])->toBe(threadMessages($this->other)[0]->id)
        ->and(threadReadable(($this->member)($this->other), $first['file']))->toBeNull();
});

it('odpověď na e-mail zákazníka jde do jeho vlákna: In-Reply-To, References, Re: předmět a Reply-To parťáka', function () {
    threadEmail($this, [$this->company], ['headers' => ['Message-ID' => '<a1@posta.example>', 'References' => "<r1@posta.example>\r\n <r2@posta.example>"]])->assertNoContent();
    [$input] = threadMessages($this->company);

    $sent = threadReply($this->company, $input);

    expect($input)->email_message_id->toBe('<a1@posta.example>')->email_references->toBe('<r1@posta.example> <r2@posta.example>')->subject->toBe('Kapající baterie')
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->to->toBe(THREAD_CUSTOMER)
        ->subject->toBe('Re: Kapající baterie')
        ->replyTo->toBe($this->company->slug.'@bara.example')
        ->headers->toBe(['In-Reply-To' => '<a1@posta.example>', 'References' => '<r1@posta.example> <r2@posta.example> <a1@posta.example>']);
});

it('předmět odpovědi: druhé Re: se nepřidá; e-mail bez předmětu má vlákno a předmět bez modelu', function (string $subject, string $expected) {
    threadEmail($this, [$this->company], ['subject' => $subject, 'headers' => ['Message-ID' => '<a1@posta.example>']])->assertNoContent();

    [$email] = threadReply($this->company, threadMessages($this->company)[0]);

    expect($email)->subject->toBe($expected)
        ->headers->toBe(['In-Reply-To' => '<a1@posta.example>', 'References' => '<a1@posta.example>']);
})->with([
    'zákazník už odpovídal' => ['RE: Nabídka koupelny', 'RE: Nabídka koupelny'],
    'bez předmětu' => ['', 'Hájek podlahy'],
]);

it('Message-ID v jiném tvaru se nezapíše a do hlaviček odpovědi nejde nic', function (string $messageId) {
    threadEmail($this, [$this->company], ['headers' => ['Message-ID' => $messageId, 'References' => 'x <r1@posta.example> "y"']])->assertNoContent();
    [$input] = threadMessages($this->company);

    [$email] = threadReply($this->company, $input);

    expect($input)->email_message_id->toBeNull()->email_references->toBeNull()->subject->toBe('Kapající baterie')
        ->and($email)->headers->toBe([])->subject->toBe('Hájek podlahy');
})->with([
    'bez závorek' => ['a1@posta.example'],
    'ne-ASCII' => ['<žluťoučký@posta.example>'],
    'podstrčená hlavička' => ["<a1@posta.example>\r\nBcc: nekdo@example.cz"],
    'podstrčená hlavička uvnitř závorek' => ["<a1@posta.example\r\nBcc: nekdo@example.cz>"],
    'mezera uvnitř závorek' => ['<a1 b1@posta.example>'],
    'chybí' => [''],
]);

it('zpráva, která na e-mail neodpovídá, vlákno nemá; Reply-To nese jen tam, kde příjem běží', function () {
    threadEmail($this, [$this->company], ['headers' => ['Message-ID' => '<a1@posta.example>']])->assertNoContent();
    [$input] = threadMessages($this->company);

    // Zpráva místnosti bez `reply_to_id` přímo modulem odeslání, jak ji pošle dispečer.
    app(EmailTransport::class)->send(Addressee::of(new RoomMessage([
        'company_id' => $this->company->id, 'id' => (string) Str::uuid7(), 'room_id' => $input->room_id, 'reply_to_id' => null, 'body' => 'Dobrý den', 'attempt' => 1,
    ])));
    config(['email.inbound.fake_secret' => null]);
    [$with, $without] = threadReply($this->company, $input);

    expect($with)->headers->toBe([])->replyTo->toBe($this->company->slug.'@bara.example')
        ->and($without)->replyTo->toBeNull()->headers->toBe(['In-Reply-To' => '<a1@posta.example>', 'References' => '<a1@posta.example>']);
});

it('vlákno zprávy jiné firmy se nenajde', function () {
    threadEmail($this, [$this->company], ['headers' => ['Message-ID' => '<a1@posta.example>']])->assertNoContent();
    [$input] = threadMessages($this->company);
    $reply = Outbound::queued($this->company, Outbound::send($this->company, $input->room_id, new HandoffTemplate, InitiatedBy::Handoff, $input->id));

    expect(EmailThread::of($this->company->id, $reply->id)?->headers())->toBe(['In-Reply-To' => '<a1@posta.example>', 'References' => '<a1@posta.example>'])
        ->and(EmailThread::of($this->other->id, $reply->id))->toBeNull();
});

it('opakované doručení doplní přílohy, které zprávě chybí, a uložené znovu neukládá', function () {
    threadEmail($this, [$this->company], ['message_id' => 'm-1', 'attachments' => threadPhotos('první')])->assertNoContent();
    $first = threadAttachments($this->company);
    $writes = threadWrites($this->company);
    // Pád uprostřed ukládání: první příloha u zprávy je, výsledek uložení ještě ne.
    DB::connection('pgsql_owner')->table('room_messages')->update(['email_attachment_outcome' => null]);

    threadEmail($this, [$this->company], ['message_id' => 'm-1', 'attachments' => threadPhotos('první', 'druhá', 'třetí')])->assertNoContent();
    $after = threadAttachments($this->company);
    $complete = threadWrites($this->company);
    threadEmail($this, [$this->company], ['message_id' => 'm-1', 'attachments' => threadPhotos('první', 'druhá', 'třetí')])->assertNoContent();

    expect($after)->toHaveCount(3)
        ->and($after[0])->toBe($first[0])
        ->and($complete)->toMatchArray(['room_messages' => 1, 'files' => 3, 'file_objects' => 3, 'attachments' => 3])
        ->and($complete['action_invocations'])->toBeGreaterThan($writes['action_invocations'])
        ->and(threadWrites($this->company))->toBe($complete);
});

it('zápis vlákna ztracený pádem po uložení zprávy doplní opakované doručení', function () {
    $email = ['message_id' => 'm-1', 'headers' => ['Message-ID' => '<a1@posta.example>']];
    threadEmail($this, [$this->company], $email)->assertNoContent();
    DB::connection('pgsql_owner')->table('room_messages')->update(['email_message_id' => null, 'email_attachments' => null, 'subject' => null]);

    threadEmail($this, [$this->company], $email)->assertNoContent();

    expect(threadMessages($this->company))->toHaveCount(1)
        ->and(threadMessages($this->company)[0])->email_message_id->toBe('<a1@posta.example>')->email_attachments->toBe(0)->subject->toBe('Kapající baterie');
});

it('dlouhé vlákno: References se zkrátí na první zprávu vlákna a poslední, nejvýš 900 znaků', function () {
    $ids = array_map(fn (int $i) => '<'.str_pad((string) $i, 50, 'x', STR_PAD_LEFT).'@posta.example>', range(1, 30));
    threadEmail($this, [$this->company], ['headers' => ['Message-ID' => '<a1@posta.example>', 'References' => implode(' ', $ids)]])->assertNoContent();
    [$input] = threadMessages($this->company);

    [$email] = threadReply($this->company, $input);
    $references = explode(' ', $email->headers['References']);

    expect(explode(' ', $input->email_references))->toBe([$ids[0], ...array_slice($ids, -19)])
        ->and(strlen($email->headers['References']))->toBeLessThanOrEqual(EmailThread::MAX_REFERENCES_LENGTH)
        ->and($references[0])->toBe($ids[0])
        ->and(array_slice($references, 1))->toBe([...array_slice($ids, -(count($references) - 2)), '<a1@posta.example>'])
        ->and(count($references))->toBeGreaterThan(10)
        ->and($email->headers['In-Reply-To'])->toBe('<a1@posta.example>');
});

/** @return list<array<string, mixed>> fakta o přílohách v obalech vstupů tahu místnosti, zpráva bez příloh `[]` */
function threadFacts(Company $company): array
{
    $messages = threadMessages($company);
    array_map(fn (object $message) => app(Inbox::class)->screen($company->id, $message->id), $messages);

    return CompanyContext::run($company->id, fn () => array_map(
        fn (TurnInput $input) => $input->envelope(Timezone::fromName('Europe/Prague'))['attachments'] ?? [],
        app(RoomTurnSubject::class)->inputs($messages[0]->room_id, ['email'], null)->items,
    ));
}

it('tah dostane jako fakt, kolik příloh zákazník poslal, kolik se přijalo a proč která ne; zpráva bez příloh fakt nemá', function () {
    $attachments = [base64_encode('MZ spustitelný soubor'), ...threadPhotos(...array_map(fn (int $i) => "fotka {$i}", range(1, 11)))];
    threadEmail($this, [$this->company], ['attachments' => $attachments])->assertNoContent();
    threadEmail($this, [$this->company], ['text' => 'A ještě jedna věc.'])->assertNoContent();

    expect(threadFacts($this->company))->toBe([
        ['sent' => 12, 'status' => 'stored', 'accepted' => 9, 'same_content' => 0, 'rejected' => ['over_attachment_limit', 'over_attachment_limit', 'invalid_file_content']],
        [],
    ]);
});

it('dvě stejné fotky v jednom e-mailu jsou jedna příloha a fakt to říká, ne že jedna nedorazila', function () {
    threadEmail($this, [$this->company], ['attachments' => threadPhotos('koupelna', 'koupelna', 'kuchyň')])->assertNoContent();

    expect(threadAttachments($this->company))->toHaveCount(2)
        ->and(threadFacts($this->company))->toBe([['sent' => 3, 'status' => 'stored', 'accepted' => 2, 'same_content' => 1, 'rejected' => []]]);
});

it('během údržby fakt říká, že se přílohy ještě zpracovávají, a po opakovaném doručení, že se přijaly', function () {
    $email = ['message_id' => 'm-1', 'attachments' => threadPhotos('koupelna')];
    config(['files.maintenance.enabled' => true, 'files.maintenance.start' => '10:00', 'files.maintenance.minutes' => 30, 'files.maintenance.timezone' => 'Europe/Prague']);
    threadEmail($this, [$this->company], $email)->assertStatus(503);
    $during = threadFacts($this->company);

    config(['files.maintenance.enabled' => false]);
    threadEmail($this, [$this->company], $email)->assertNoContent();

    expect($during)->toBe([['sent' => 1, 'status' => 'processing']])
        ->and(threadFacts($this->company))->toBe([['sent' => 1, 'status' => 'stored', 'accepted' => 1, 'same_content' => 0, 'rejected' => []]]);
});
