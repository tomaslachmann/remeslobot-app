<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Email\Inbound\Attachments\InboundAttachmentRetention;
use App\Domain\Email\Inbound\EmailInbox;
use App\Domain\Email\Inbound\InboundEmail;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\EmailThreads\RecordInboundEmail;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\PersonErasure\RoomsErasureStep;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\HookedObjectStore;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Výmaz člověka, který psal e-mailem (#242, #1569, #1570), přes `ErasePerson` (šev 1). Skutečný commit: soubor vzniká
 * mimo transakci.
 *
 * | Data | Po výmazu |
 * |---|---|
 * | e-mail s fotkou v jeho místnosti | zpráva, příloha i fotka v úložišti smazané, výmaz projde |
 * | předmět a vlákno ve vstupu příkazu, který je zapsal | pole `null`, ID zprávy a počet příloh zůstanou |
 * | jeho e-mail v místnosti jiného zákazníka | řádek bez textu, předmětu, vlákna a přílohy; fotka smazaná i z úložiště |
 * | pozdní zápis vlákna, výsledku příloh, souboru i přílohy, v jeho místnosti i u jiného zákazníka | odmítne se `person_erased`, předmět nezůstane ani ve vstupu |
 * | výmaz uprostřed ukládání příloh | příjem skončí bez chyby, žádná příloha, fotka ani předmět nezůstanou |
 * | zpráva, která ve firmě nikdy nebyla, i vymazaná zpráva jiné firmy | 404 jako dosud |
 * | e-mail jiného zákazníka s přílohou | beze změny |
 */

uses(CleanDatabase::class);

const ERASED_EMAIL = 'jana.horakova@example.cz';

beforeEach(function () {
    Outbound::at('2026-11-03 10:00');
    config(['email.inbound.domain' => 'bara.example']);
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    [$this->company, $this->other] = Companies::two();
    $this->erase = function (string $personId): void {
        $result = CompanyActions::run($this->company, new ErasePerson($personId));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
});

afterEach(fn () => Outbound::resetClock());

/** Příchozí e-mail s předmětem, vláknem a jednou fotkou; vrátí jeho zprávu. */
function erasureEmail(Company $company, string $from, string $id): RoomMessage
{
    app(EmailInbox::class)->receive(new InboundEmail(
        'fake', $id, $from, [$company->slug.'@bara.example'], 'Horáková, Lipová 12', 'Posílám fotku.',
        senderAuthenticated: true, automatic: false, internetMessageId: "<{$id}@posta.example>", references: '<r1@posta.example>', attachments: [FileFixtures::png($id)],
    ));

    return CompanyContext::run($company->id, fn () => RoomMessage::query()->where('provider_message_id', $id)->firstOrFail());
}

/** @return list<string> zprávy, které mají přílohu */
function erasureAttached(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('attachments')->orderBy('id')->pluck('message_id')->all());
}

/** @return list<string> klíče obsahů firmy v úložišti */
function erasureContents(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('file_objects')->orderBy('id')->pluck('storage_key')->all());
}

/** @return list<array<string, mixed>> vstupy zápisů předmětu a vlákna ke zprávě */
function erasureEmailInputs(Company $company, string $messageId): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', RecordInboundEmail::class)
        ->where('input->messageId', $messageId)->orderBy('id')->pluck('input')->map(fn (string $input) => json_decode($input, true))->all());
}

/** Kód, se kterým úložiště zápis odmítlo; `null`, když prošel. */
function erasureRejection(Closure $write): ?string
{
    try {
        $write();
    } catch (FileRejected $rejection) {
        return $rejection->reasonCode;
    }

    return null;
}

it('e-mail s fotkou: výmaz projde, zmizí zpráva, příloha, fotka v úložišti i předmět ve vstupu příkazu; cizí e-mail zůstane', function () {
    $message = erasureEmail($this->company, ERASED_EMAIL, 'm-1');
    $photo = erasureContents($this->company);
    $kept = erasureEmail($this->company, 'petr.soused@example.cz', 'm-2');
    $keptPhoto = array_values(array_diff(erasureContents($this->company), $photo));
    expect(erasureAttached($this->company))->toBe([$message->id, $kept->id])
        ->and(array_map(FileFixtures::stored(...), [...$photo, ...$keptPhoto]))->toBe([true, true])
        ->and(erasureEmailInputs($this->company, $message->id)[0]['subject'])->toBe('Horáková, Lipová 12');

    ($this->erase)((string) $message->author_person_id);

    expect(CompanyContext::run($this->company->id, fn () => RoomMessage::query()->pluck('id')->all()))->toBe([$kept->id])
        ->and(erasureAttached($this->company))->toBe([$kept->id])
        ->and(array_map(FileFixtures::stored(...), [...$photo, ...$keptPhoto]))->toBe([false, true])
        ->and(erasureContents($this->company))->toBe($keptPhoto)
        ->and(CompanyActions::events($this->company, 'attachment.removed'))->toHaveCount(1)
        ->and(erasureEmailInputs($this->company, $message->id))->toHaveCount(2)
        ->each->toMatchArray(['messageId' => $message->id, 'attachments' => 1, 'subject' => null, 'references' => null, 'internetMessageId' => null])
        ->and(erasureEmailInputs($this->company, $kept->id)[0])->toMatchArray(['subject' => 'Horáková, Lipová 12', 'internetMessageId' => '<m-2@posta.example>']);
});

it('výsledek uložení příloh předmět ani vlákno do vstupu příkazu podruhé nezapíše', function () {
    $message = erasureEmail($this->company, ERASED_EMAIL, 'm-1');

    [$thread, $outcome] = erasureEmailInputs($this->company, $message->id);

    expect($thread)->toMatchArray(['subject' => 'Horáková, Lipová 12', 'references' => '<r1@posta.example>', 'internetMessageId' => '<m-1@posta.example>', 'outcome' => null])
        ->and($outcome)->toMatchArray(['subject' => '', 'references' => '', 'internetMessageId' => null, 'outcome' => ['same_content' => 0, 'rejected' => []]])
        ->and($message)->subject->toBe('Horáková, Lipová 12')->email_message_id->toBe('<m-1@posta.example>');
});

it('pozdní zápis ke zprávě vymazaného se odmítne: vlákno, výsledek příloh, soubor i příloha', function (bool $ownRoom) {
    $neighbour = $ownRoom ? null : People::create($this->company, 'Petr Soused', '+420777000222');
    $id = (string) Rooms::receive($this->company, new IncomingMessage('email', 'fake', 'm-1', 'Klíče mám já.', senderAddress: ERASED_EMAIL, roomPersonId: $neighbour))->messageId;
    $system = Actor::system($this->company->id);
    $store = fn (string $photo): string => app(Files::class)->storeIncoming($system, FileFixtures::stream(FileFixtures::png($photo)), 'message', $id, InboundAttachmentRetention::NAME);
    $file = $store('uložená před výmazem');
    ($this->erase)((string) Rooms::message($this->company, $id)->author_person_id);
    $files = CompanyActions::count($this->company, 'files');

    $thread = CompanyActions::run($this->company, new RecordInboundEmail($id, '<m-1@posta.example>', '<r1@posta.example>', 'Horáková, Lipová 12', 1));
    $outcome = CompanyActions::run($this->company, new RecordInboundEmail($id, null, '', '', 1, ['same_content' => 0, 'rejected' => []]));

    expect([$thread->rejectionCode(''), $outcome->rejectionCode('')])->toBe([UnmergedPerson::ERASED, UnmergedPerson::ERASED])
        ->and(erasureEmailInputs($this->company, $id))->toHaveCount(2)
        ->each->toMatchArray(['messageId' => $id, 'subject' => null, 'references' => null, 'internetMessageId' => null])
        ->and(erasureRejection(fn () => $store('po výmazu')))->toBe(UnmergedPerson::ERASED)
        ->and(erasureRejection(fn () => app(Files::class)->attach($system, $id, $file)))->toBe(UnmergedPerson::ERASED)
        ->and(CompanyActions::count($this->company, 'files'))->toBe($files)
        ->and(erasureAttached($this->company))->toBe([]);
})->with(['jeho místnost' => true, 'místnost jiného zákazníka' => false]);

it('výmaz uprostřed ukládání příloh: příjem skončí bez chyby a nic z e-mailu nezůstane', function () {
    // Výmaz proběhne, když se ukládá obsah první fotky: zpráva i její vlákno už zapsané jsou, příloha ještě ne.
    app()->instance(ObjectStore::class, new HookedObjectStore(fn () => ($this->erase)(CompanyContext::run($this->company->id, fn () => RoomMessage::query()->sole()->author_person_id))));

    $accepted = app(EmailInbox::class)->receive(new InboundEmail(
        'fake', 'm-1', ERASED_EMAIL, [$this->company->slug.'@bara.example'], 'Horáková, Lipová 12', 'Posílám fotky.',
        senderAuthenticated: true, automatic: false, internetMessageId: '<m-1@posta.example>', attachments: [FileFixtures::png('první'), FileFixtures::png('druhá')],
    ));

    $inputs = CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', RecordInboundEmail::class)->pluck('input')->all());
    expect($accepted)->toBeTrue()
        ->and(CompanyActions::count($this->company, 'room_messages'))->toBe(0)
        ->and(erasureAttached($this->company))->toBe([])
        ->and(CompanyActions::count($this->company, 'files'))->toBe(0)
        ->and(erasureContents($this->company))->toBe([])
        ->and($inputs)->toHaveCount(2)
        ->and(implode($inputs))->not->toContain('Lipová')->not->toContain('posta.example');
});

it('zpráva, která ve firmě nikdy nebyla, je dál 404, i když ji jiná firma vymazala', function () {
    $message = erasureEmail($this->company, ERASED_EMAIL, 'm-1');
    ($this->erase)((string) $message->author_person_id);

    foreach ([[$this->other, $message->id], [$this->company, (string) Str::uuid7()]] as [$company, $id]) {
        expect(fn () => CompanyActions::run($company, new RecordInboundEmail($id, null, '', '', 1)))->toThrow(ModelNotFoundException::class);
    }
});

it('jeho e-mail v místnosti jiného zákazníka zůstane bez předmětu, vlákna, přílohy a fotky v úložišti', function () {
    $neighbour = People::create($this->company, 'Petr Soused', '+420777000222');
    $id = (string) Rooms::receive($this->company, new IncomingMessage('email', 'fake', 'm-1', 'Klíče mám já.', senderAddress: ERASED_EMAIL, roomPersonId: $neighbour))->messageId;
    $record = new RecordInboundEmail($id, '<m-1@posta.example>', '<r1@posta.example>', 'Horáková, Lipová 12', 1);
    expect(CompanyActions::run($this->company, $record)->ok())->toBeTrue();
    $system = Actor::system($this->company->id);
    $file = app(Files::class)->storeIncoming($system, FileFixtures::stream(FileFixtures::png('klíče')), 'message', $id, InboundAttachmentRetention::NAME);
    app(Files::class)->attach($system, $id, $file);
    [$photo] = erasureContents($this->company);
    expect(FileFixtures::stored($photo))->toBeTrue();

    ($this->erase)((string) Rooms::message($this->company, $id)->author_person_id);

    expect(Rooms::message($this->company, $id))->body->toBe(RoomsErasureStep::ERASED_BODY)
        ->subject->toBeNull()->email_message_id->toBeNull()->email_references->toBeNull()
        ->and(erasureAttached($this->company))->toBe([])
        ->and(CompanyActions::count($this->company, 'files'))->toBe(0)
        ->and(erasureContents($this->company))->toBe([])
        ->and(FileFixtures::stored($photo))->toBeFalse()
        ->and(array_column(erasureEmailInputs($this->company, $id), 'subject'))->toBe([null]);
});
