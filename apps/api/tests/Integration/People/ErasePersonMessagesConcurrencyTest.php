<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Email\Inbound\Attachments\InboundAttachmentRetention;
use App\Domain\Files\Files;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Souběh výmazu člověka se zprávami (#1569), skutečné transakce.
 *
 * | Souběh | Výsledek |
 * |---|---|
 * | příchozí SMS, zatímco výmaz drží odesílatele | počká a skončí u nového člověka, do místnosti vymazaného nic nepřibude |
 * | zařazení zprávy vymazanému během výmazu | počká a skončí `person_erased` |
 * | příloha ke zprávě vymazaného během výmazu | počká a skončí `person_erased`, výmaz na ní nespadne |
 * | převzetí zprávy drží místnost (jeho, i jiného zákazníka, kam psal) | výmaz na ni počká dřív, než zamkne cokoli dalšího |
 * | převzetí nebo vrácení přiřazení drží místnost sloučeného nebo přiřazený hovor | výmaz na ni počká dřív, než zamkne místnost, do které vede |
 * | „Poslat znovu“ odpovědi vymazanému během výmazu | výmaz počká a nový pokus stáhne |
 */

uses(CleanDatabase::class);

/** Akce `$argv[2]` nad člověkem `$argv[3]` a jeho místností `$argv[4]`; u `attach` je to zpráva a `$argv[5]` soubor. */
const MESSAGE_ERASURE_SCRIPT = <<<'PHP'
    Illuminate\Support\Facades\DB::statement("set application_name = 'message_erasure_test'");
    $actor = App\Domain\Actions\Actor::system($argv[1]);
    if ($argv[2] === 'receive') {
        $received = app(App\Domain\Rooms\Inbox::class)->receive($argv[1], new App\Domain\Rooms\IncomingMessage('sms', 'telnyx', 'race-1', 'Ještě jedna věc.', senderAddress: '+420777000111'));
        echo json_encode(['code' => $received->rejected, 'person' => $received->senderPersonId, 'room' => $received->roomId]);
        return;
    }
    if ($argv[2] === 'attach') {
        $attached = app(App\Domain\Actions\Actions::class)->run($actor, new App\Domain\Files\Internal\Actions\AttachFile($argv[4], $argv[5]));
        echo json_encode(['code' => $attached->data['code'] ?? null]);
        return;
    }
    $result = app(App\Domain\Actions\Actions::class)->run($actor, match ($argv[2]) {
        'erase' => new App\Domain\People\Actions\ErasePerson($argv[3]),
        'queue' => new App\Domain\Rooms\Outbound\Actions\QueueMessage($argv[4], 'sms', null, 'Ozveme se.', App\Domain\Rooms\InitiatedBy::Assistant, false, 'race-queue', App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow::NAME),
    });
    echo json_encode(['code' => $result->data['code'] ?? null, 'erased' => $result->data['erased'] ?? null]);
    PHP;

/**
 * Spustí akci, dokud `$hold` drží zámky z jiné transakce, ověří, že na ně čeká, udělá `$whileWaiting` a po commitu vrátí její výsledek.
 *
 * @return array<string, mixed>
 */
function messageErasureRace(Company $company, string $action, string $personId, string $roomId, Closure $hold, ?Closure $whileWaiting = null, string $fileId = ''): array
{
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        $hold($owner);
        $process = AppProcess::start(MESSAGE_ERASURE_SCRIPT, [$company->id, $action, $personId, $roomId, $fileId]);
        AppProcess::waitUntilBlocked('message_erasure_test', 1, [$process], seconds: 30);
        if ($whileWaiting !== null) {
            $whileWaiting($owner);
        }
        $owner->commit();
    } finally {
        if ($owner->transactionLevel() > 0) {
            $owner->rollBack();
        }
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
}

/** Rozběhnutý výmaz: drží zámek jako `ErasePerson` a jeho zápis ještě nikdo nevidí. */
function runningErasure(string $personId): Closure
{
    return function (Connection $owner) use ($personId): void {
        $owner->select('select id from persons where id = ? for update', [$personId]);
        $owner->table('room_messages')->where('author_person_id', $personId)->delete();
        $owner->table('person_identifiers')->where('person_id', $personId)->delete();
        $owner->table('persons')->where('id', $personId)->update(['display_name' => null, 'erased_at' => now()]);
    };
}

beforeEach(function () {
    [$this->company] = Companies::two();
    $this->person = People::create($this->company, 'Jana Horáková', '+420777000111');
    $this->room = (string) Rooms::sms($this->company, '+420777000111')->roomId;
});

it('SMS, která čekala na výmaz odesílatele, se neztratí a skončí u nového člověka', function () {
    $result = messageErasureRace($this->company, 'receive', $this->person, $this->room, runningErasure($this->person));

    $messages = DB::connection(Connections::OWNER)->table('room_messages')->get(['room_id', 'author_person_id']);
    expect($result['code'])->toBeNull()
        ->and($result['person'])->not->toBeNull()->not->toBe($this->person)
        ->and($result['room'])->not->toBe($this->room)
        ->and($messages->map(fn (object $row) => (array) $row)->all())->toBe([['room_id' => $result['room'], 'author_person_id' => $result['person']]]);
});

it('zpráva Báry, která čekala na výmaz zákazníka, se nezařadí', function () {
    $result = messageErasureRace($this->company, 'queue', $this->person, $this->room, runningErasure($this->person));

    expect($result['code'])->toBe('person_erased')
        ->and(DB::connection(Connections::OWNER)->table('room_messages')->count())->toBe(0);
});

it('příloha ke zprávě, která čekala na výmaz jejího autora, se nepřiloží', function () {
    $message = (string) Rooms::sms($this->company, '+420777000111', 'Posílám fotku.')->messageId;
    $file = app(Files::class)->storeIncoming(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('souběh')), 'message', $message, InboundAttachmentRetention::NAME);

    $result = messageErasureRace($this->company, 'attach', $this->person, $message, runningErasure($this->person), fileId: $file);

    expect($result['code'])->toBe(UnmergedPerson::ERASED)
        ->and(DB::connection(Connections::OWNER)->table('attachments')->count())->toBe(0);
});

it('výmaz čeká na místnost dřív, než zamkne zakázku nebo zprávu, takže se s převzetím zprávy nezamkne navzájem', function (bool $asContact) {
    $job = Jobs::create($this->company, $this->person);
    $holder = $asContact ? People::create($this->company, 'Petr Soused', '+420777000222') : $this->person;
    $message = Rooms::sms($this->company, '+420777000111', 'Klíče mám já.', roomPersonId: $holder)->messageId;

    // Převzetí zprávy (`ClaimMessage`) drží místnost a teprve pak sahá na řádek zprávy.
    $holdRoom = fn (Connection $owner) => $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('room', "{$this->company->id}:person:{$holder}")]);
    $result = messageErasureRace($this->company, 'erase', $this->person, $this->room, $holdRoom, function (Connection $owner) use ($job, $message): void {
        $owner->select('select id from jobs where id = ? for update nowait', [$job]);
        $owner->select('select id from room_messages where id = ? for update nowait', [$message]);
    });

    expect($result)->toBe(['code' => null, 'erased' => true]);
})->with(['jeho místnost' => false, 'místnost jiného zákazníka, kam psal' => true]);

it('výmaz zamyká přesměrovanou místnost před tou, do které vede, jako převzetí a vrácení přiřazení', function (bool $merged) {
    if ($merged) {
        // Sloučený je novější, takže podle abecedy klíčů by jeho místnost přišla na řadu až po výsledné.
        $source = People::create($this->company, 'J. Horáková', '+420777000333');
        Rooms::sms($this->company, '+420777000333');
        People::merge($this->company, $source, $this->person);
        $key = "person:{$source}";
    } else {
        $call = (string) Rooms::hiddenCall($this->company, null)->roomId;
        expect(CompanyActions::run($this->company, new AssignRoom($call, $this->person))->ok())->toBeTrue();
        $key = "room:{$call}";
    }
    $lock = fn (Connection $owner, string $function, string $key) => $owner->scalar("select {$function}(hashtextextended(?, 0))", [TransactionLock::key('room', "{$this->company->id}:{$key}")]);
    $free = null;

    $result = messageErasureRace($this->company, 'erase', $this->person, $this->room, fn (Connection $owner) => $lock($owner, 'pg_advisory_xact_lock', $key), function (Connection $owner) use ($lock, &$free): void {
        $free = $lock($owner, 'pg_try_advisory_xact_lock', "person:{$this->person}");
    });

    expect($free)->toBeTrue()->and($result)->toBe(['code' => null, 'erased' => true]);
})->with(['sloučený' => true, 'přiřazený hovor bez klíče' => false]);

it('nový pokus „Poslat znovu“, na který výmaz čekal, stáhne', function () {
    $neighbour = People::create($this->company, 'Petr Soused', '+420777000222');
    $contact = Rooms::sms($this->company, '+420777000111', 'Klíče mám já.', roomPersonId: $neighbour);
    $reply = Outbound::queued($this->company, Outbound::send($this->company, (string) $contact->roomId, new HandoffTemplate, InitiatedBy::Reply, $contact->messageId))->id;
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $reply)->update(['status' => 'unknown']);

    // `RequeueMessage` drží jen řádek zprávy a jeho zápis ještě nikdo nevidí.
    $result = messageErasureRace($this->company, 'erase', $this->person, $this->room, fn (Connection $owner) => $owner->table('room_messages')->where('id', $reply)->update(['status' => 'queued']));

    expect($result['erased'])->toBeTrue()
        ->and(Outbound::message($this->company, $reply)->only(['status', 'status_reason']))->toBe(['status' => OutboundStatus::Withdrawn, 'status_reason' => UnmergedPerson::ERASED]);
});
