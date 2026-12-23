<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\Parts\Messages\MessagesPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\LinkMessages;
use Tests\Support\Outbound\PortalLinkTemplate;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rules;

uses(CleanDatabase::class);

/*
 * Místnosti a zprávy v exportu „Odnes si všechno“ (#1622, díl 2): tvar podle `docs/architektura/export-dat.md`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | SMS zákazníka s přílohou a odpověď, kterou napsal řemeslník | obě zprávy, příloha jako ID souboru, odpověď se jménem člena |
 * | skryté číslo | místnost i zpráva bez člověka |
 * | sloučený člověk | jedna místnost se zprávami obou |
 * | nedoručená zpráva | v exportu se stavem |
 * | zpráva, kterou řemeslník vrátil | v exportu není |
 * | zpráva s odkazem do portálu | zástupné místo, ne adresa |
 * | vymazaný člověk | jeho místnost, jeho zprávy jinde, zprávy k jeho zakázce ani odpovědi na ně v exportu nejsou |
 * | člověk sloučený do vymazaného | jeho zprávy taky ne |
 * | vymazaný ve víc dávkách | chybí v každé, i odpověď v jiné dávce než zpráva; dotazů je na dávku pořád stejně |
 * | cizí firma | nic |
 * | víc zpráv, než se vejde do dávky | všechny jednou; první dávka je na disku dřív, než se čte druhá |
 */

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/messages-export-'.Str::uuid7()]);
    FileFixtures::bindRetention();
    Queue::fake([ScanFileObject::class]);
    Outbound::at('2026-11-03 10:00');
    $this->company = Companies::create('Hájek podlahy');
});

afterEach(function () {
    Outbound::resetClock();
    File::deleteDirectory(config('files.root'));
});

/** @return array{rooms: list<array<string, mixed>>, messages: list<array<string, mixed>>} oba soubory, jak je zapíše část */
function exportedMessages(Company $company): array
{
    $export = (string) Str::uuid7();
    $store = app(ArchiveStore::class);
    $archive = $store->begin($company->id, $export);
    app(MessagesPart::class)->write(Actor::system($company->id), $archive);
    expect($archive->missingCount())->toBe(0);
    $store->publish($company->id, $export, $archive, now()->addDay());
    $zip = new ZipArchive;
    expect($zip->open((string) $store->find($company->id, $export), ZipArchive::CHECKCONS))->toBeTrue()->and($zip->numFiles)->toBe(2);

    return array_map(fn (string $file) => json_decode((string) $zip->getFromName($file), true, flags: JSON_THROW_ON_ERROR), ['rooms' => 'rooms.json', 'messages' => 'messages.json']);
}

/** Řemeslník napíše sám do místnosti; vrátí ID zprávy. */
function tradesmanWrites(Company $company, string $room, string $text): string
{
    return Outbound::queued($company, app(TradesmanMessages::class)->write(Outbound::tradesman($company), $room, $text, null, 'test:'.Str::uuid7()))->id;
}

/** @param  array<string, mixed>  $values  sloupce zprávy, které v testu nezapisuje žádná akce */
function rewriteMessage(string $id, array $values): void
{
    expect(DB::connection(Connections::OWNER)->table('room_messages')->where('id', $id)->update($values))->toBe(1);
}

/**
 * `$count` kopií příchozí zprávy `$id` s texty „`$text` 1“, „`$text` 2“…, v pořadí vzniku.
 *
 * @param  array<string, mixed>  $values  sloupce, kterými se kopie liší
 */
function copyMessage(Company $company, string $id, int $count, string $text, array $values = []): void
{
    $row = CompanyContext::run($company->id, fn () => RoomMessage::query()->findOrFail($id))->getRawOriginal();
    $rows = [];
    foreach (range(1, $count) as $number) {
        $copy = (string) Str::uuid7();
        $rows[] = [...$row, ...$values, 'id' => $copy, 'provider_message_id' => $copy, 'body' => "{$text} {$number}"];
    }
    DB::connection(Connections::OWNER)->transaction(function ($owner) use ($rows): void {
        $owner->statement('set local session_replication_role = replica');
        $owner->table('room_messages')->insert($rows);
    });
}

it('SMS zákazníka s přílohou a odpověď řemeslníka: celý tvar místnosti i obou zpráv', function () {
    $person = People::create($this->company, 'Jana Horáková', '777000111');
    $job = Jobs::create($this->company, $person);
    $received = Rooms::sms($this->company, '+420777000111', 'Dobrý den, posílám fotku.');
    [$room, $input] = [(string) $received->roomId, (string) $received->messageId];
    rewriteMessage($input, ['job_id' => $job]);
    $system = Actor::system($this->company->id);
    $file = app(Files::class)->storeIncoming($system, FileFixtures::stream(FileFixtures::png()), 'message', $input, 'communication');
    app(Files::class)->attach($system, $input, $file);
    $reply = tradesmanWrites($this->company, $room, 'Děkuji, ozvu se.');
    $author = Outbound::message($this->company, $reply)->author_user_id;
    DB::connection(Connections::OWNER)->table('users')->where('id', $author)->update(['name' => 'Karel Hájek']);

    $export = exportedMessages($this->company);

    expect($export['rooms'])->toHaveCount(1)
        ->and(array_keys($export['rooms'][0]))->toBe(['address', 'person', 'created_at'])
        ->and($export['rooms'][0])->toMatchArray(['address' => "rooms/{$room}", 'person' => "people/{$person}"])
        ->and($export['rooms'][0]['created_at'])->toMatch('/^2026-11-03T10:00:\d{2}\+01:00$/')
        ->and($export['messages'])->toBe([[
            'address' => "inbound_messages/{$input}",
            'room' => "rooms/{$room}",
            'job' => "jobs/{$job}",
            'direction' => 'inbound',
            'channel' => 'sms',
            'written_by' => 'customer',
            'person' => "people/{$person}",
            'member' => null,
            'subject' => null,
            'body' => 'Dobrý den, posílám fotku.',
            'file_ids' => [$file],
            'reply_to' => null,
            'status' => null,
            'delivered_at' => null,
            'read_at' => null,
            'created_at' => '2026-11-03T10:00:00+01:00',
        ], [
            'address' => "outbound_messages/{$reply}",
            'room' => "rooms/{$room}",
            'job' => $export['messages'][1]['job'],
            'direction' => 'outbound',
            'channel' => 'sms',
            'written_by' => 'tradesman',
            'person' => null,
            'member' => 'Karel Hájek',
            'subject' => null,
            'body' => 'Děkuji, ozvu se.',
            'file_ids' => [],
            'reply_to' => "inbound_messages/{$input}",
            'status' => 'queued',
            'delivered_at' => null,
            'read_at' => null,
            'created_at' => '2026-11-03T10:00:00+01:00',
        ]]);
    expect(['people', 'jobs', 'outbound_messages'])->each->toBeIn(app(RecordKinds::class)->names());
});

it('skryté číslo: místnost i zpráva jsou bez člověka', function () {
    $received = Rooms::hiddenCall($this->company, 'hovor-1', 'Vzkaz: ozvěte se.');

    $export = exportedMessages($this->company);

    expect(array_map(fn (array $room) => [$room['address'], $room['person']], $export['rooms']))->toBe([["rooms/{$received->roomId}", null]])
        ->and($export['messages'][0])->toMatchArray(['room' => "rooms/{$received->roomId}", 'channel' => 'phone', 'person' => null, 'body' => 'Vzkaz: ozvěte se.']);
});

it('sloučený člověk: zbude jedna místnost se zprávami obou', function () {
    $into = People::create($this->company, 'Petr Malý', '777000222');
    $from = People::create($this->company, 'Petr M.', '777000444');
    $room = Rooms::sms($this->company, '+420777000222', 'První.')->roomId;
    Rooms::sms($this->company, '+420777000444', 'Druhá.');
    People::merge($this->company, $from, $into);

    $export = exportedMessages($this->company);

    expect(array_column($export['rooms'], 'address'))->toBe(["rooms/{$room}"])
        ->and(array_map(fn (array $message) => [$message['room'], $message['person'], $message['body']], $export['messages']))
        ->toBe([["rooms/{$room}", "people/{$into}", 'První.'], ["rooms/{$room}", "people/{$into}", 'Druhá.']]);
});

it('nedoručená a stažená zpráva v exportu je se stavem, zpráva vrácená řemeslníkem ne', function () {
    $room = Outbound::customer($this->company, 'sms')['room'];
    $failed = tradesmanWrites($this->company, $room, 'Nedošla.');
    $withdrawn = tradesmanWrites($this->company, $room, 'Stažená.');
    $undone = tradesmanWrites($this->company, $room, 'Tohle neposílej.');
    rewriteMessage($failed, ['status' => 'failed']);
    rewriteMessage($withdrawn, ['status' => 'withdrawn']);
    expect(Outbound::undo($this->company, $undone)->ok())->toBeTrue();

    $messages = exportedMessages($this->company)['messages'];

    expect(array_map(fn (array $message) => [$message['body'], $message['status']], $messages))
        ->toBe([['Kolik stojí podlaha?', null], ['Nedošla.', 'failed'], ['Stažená.', 'withdrawn']]);
});

it('zpráva s odkazem do portálu nese zástupné místo, ne adresu s tokenem', function () {
    app()->tag([PortalLinkTemplate::class], RoomsServiceProvider::TEMPLATES);
    $customer = Outbound::customer($this->company, 'sms');
    LinkMessages::send($this->company, $customer['room'], $customer['person'], 'sms');

    $body = exportedMessages($this->company)['messages'][1]['body'];

    expect($body)->toBe('Fakturu najdete tady: '.PortalMessageLink::PLACEHOLDER)->and(LinkMessages::token($body))->toBe('');
});

it('vymazaný člověk: jeho místnost, zprávy jinde, zprávy k jeho zakázce ani odpovědi na ně v exportu nejsou', function () {
    $erased = People::create($this->company, 'Jana Horáková', '777000111');
    $kept = People::create($this->company, 'Petr Malý', '777000222');
    $job = Jobs::create($this->company, $erased);
    // Místnost vymazané i se zprávou, kterou řemeslník poslal sám od sebe, ne jako odpověď.
    $own = (string) Rooms::sms($this->company, '+420777000111', 'Horáková: kape mi baterie.')->roomId;
    rewriteMessage(tradesmanWrites($this->company, $own, 'Paní Horáková, přijedu.'), ['reply_to_id' => null, 'job_id' => null]);
    // Člověk, který se do ní sloučil, s vlastní dřívější místností.
    $duplicate = People::create($this->company, 'J. Horáková', '777000999');
    Rooms::sms($this->company, '+420777000999', 'Horáková z druhého čísla.');
    People::merge($this->company, $duplicate, $erased);
    // Místnost druhého zákazníka: jeho zpráva, zpráva vymazané jako kontaktní osoby s odpovědí a zpráva k její zakázce s odpovědí.
    $room = (string) Rooms::sms($this->company, '+420777000222', 'Malý: kolik stojí podlaha?')->roomId;
    $contact = Rooms::sms($this->company, '+420777000111', 'Tady Horáková za Malého.', roomPersonId: $kept);
    expect($contact->roomId)->toBe($room);
    $toContact = tradesmanWrites($this->company, $room, 'Horákové odpovídám.');
    rewriteMessage($toContact, ['reply_to_id' => $contact->messageId]);
    $aboutJob = (string) Rooms::sms($this->company, '+420777000222', 'Klíče má Horáková.')->messageId;
    rewriteMessage($aboutJob, ['job_id' => $job]);
    $toJob = tradesmanWrites($this->company, $room, 'Zavolám Horákové.');
    rewriteMessage($toJob, ['reply_to_id' => $aboutJob, 'job_id' => null]);
    $before = exportedMessages($this->company);
    expect($before['rooms'])->toHaveCount(2)->and($before['messages'])->toHaveCount(8);

    expect(CompanyActions::run($this->company, new ErasePerson($erased), actor: Rules::tradesman($this->company))->ok())->toBeTrue();

    $export = exportedMessages($this->company);
    expect(array_column($export['rooms'], 'address'))->toBe(["rooms/{$room}"])
        ->and(array_column($export['messages'], 'body'))->toBe(['Malý: kolik stojí podlaha?']);
});

it('cizí firma: její místnosti ani zprávy v exportu nejsou', function () {
    $foreign = Companies::create('Novák instalace');
    Rooms::sms($foreign, '+420777000333', 'Cizí zpráva.');

    expect(exportedMessages($foreign)['messages'])->toHaveCount(1)
        ->and(exportedMessages($this->company))->toBe(['rooms' => [], 'messages' => []]);
});

it('víc zpráv, než je dávka: všechny jednou v pořadí, přílohy dotazem na dávku a první dávka leží na disku dřív, než se čte druhá', function () {
    $received = Rooms::sms($this->company, '+420777000111', 'Zpráva 0');
    copyMessage($this->company, (string) $received->messageId, RecordsFile::CHUNK, 'Zpráva');
    $written = [];
    DB::listen(function (QueryExecuted $query) use (&$written): void {
        if (str_contains($query->sql, 'from "attachments"')) {
            clearstatcache();
            $written[] = filesize(File::glob(config('files.root').'/exports/*/*.build/2.part')[0]);
        }
    });

    $messages = exportedMessages($this->company)['messages'];

    expect(array_column($messages, 'body'))->toBe(array_map(fn (int $number) => "Zpráva {$number}", range(0, RecordsFile::CHUNK)))
        ->and($written)->toHaveCount(2)->and($written[0])->toBe(0)->and($written[1])->toBeGreaterThan(RecordsFile::CHUNK * 100);
});

it('vymazaný ve víc dávkách: jeho zprávy chybí v každé, i odpověď v jiné dávce, a dotazů je na dávku stejně', function () {
    $erased = People::create($this->company, 'Jana Horáková', '777000111');
    $kept = People::create($this->company, 'Petr Malý', '777000222');
    $room = (string) Rooms::sms($this->company, '+420777000222', 'První.')->roomId;
    // Zpráva vymazané jako kontaktní osoby v první dávce, její kopie vyplní zbytek první, celou druhou a začátek třetí.
    $contact = (string) Rooms::sms($this->company, '+420777000111', 'Horáková 0', roomPersonId: $kept)->messageId;
    copyMessage($this->company, $contact, RecordsFile::CHUNK * 2, 'Horáková');
    rewriteMessage(tradesmanWrites($this->company, $room, 'Horákové odpovídám.'), ['reply_to_id' => $contact]);
    rewriteMessage(tradesmanWrites($this->company, $room, 'Poslední.'), ['reply_to_id' => null]);
    expect(CompanyActions::run($this->company, new ErasePerson($erased), actor: Rules::tradesman($this->company))->ok())->toBeTrue();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $messages = exportedMessages($this->company)['messages'];

    // Tři dávky: stránka a zprávy, na které se odpovídá; žádný dotaz přes všechny zprávy firmy.
    $reads = array_filter($queries, fn (string $sql) => str_contains($sql, 'from "room_messages"'));
    expect(array_column($messages, 'body'))->toBe(['První.', 'Poslední.'])
        ->and(count($reads))->toBeLessThanOrEqual(6)
        ->and(array_filter($reads, fn (string $sql) => substr_count($sql, '"room_messages"') > 0 && ! str_contains($sql, 'limit') && ! str_contains($sql, '"id" in (')))->toBe([]);
});
