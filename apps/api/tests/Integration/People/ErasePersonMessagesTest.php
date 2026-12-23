<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Company\Company;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\PersonErasure\RoomsErasureStep;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Rooms;

/*
 * Výmaz zpráv a místností člověka (#1569) přes `ErasePerson` (šev 1).
 *
 * | Data nebo zápis | Po výmazu |
 * |---|---|
 * | zprávy obou směrů v místnosti člověka, i ty od kontaktní osoby | smazané |
 * | zprávy z místnosti sloučeného a z přiřazené místnosti bez člověka | smazané |
 * | zařazená zpráva jemu | smazaná, neodejde |
 * | jeho zpráva v místnosti jiného zákazníka a odpověď na ni | řádek zůstane, text je nahrazený |
 * | zařazená odpověď jemu v místnosti jiného zákazníka | stažená `person_erased` |
 * | ostatní zprávy jiného zákazníka, jiná firma | beze změny |
 * | tah nad jeho místností | nemá vstupy ani historii |
 * | tah jiného zákazníka, jehož kurzor ukazuje na smazaný text | další zprávu dostane |
 * | nová zpráva Báry jemu, odpověď na jeho zprávu | `person_erased` |
 * | „Píšu sám“ v místnosti jiného zákazníka, kde vymazaný psal naposledy | jde tomu zákazníkovi, i když sám ještě nenapsal |
 * | „Poslat znovu“ u odpovědi jemu, o které se neví, jestli došla | nejde |
 * | nová zpráva z jeho čísla nebo z přiřazeného hovoru | nová místnost |
 * | zpráva od relace, která vede na něj | `person_erased` |
 */

uses(CleanDatabase::class);

const ERASED_PHONE = '+420777000111';

beforeEach(function () {
    Outbound::registerTestModules();
    [$this->company, $this->other] = Companies::two();
    Outbound::at('2026-11-03 10:00');
    $this->erased = People::create($this->company, 'Jana Horáková', ERASED_PHONE);
    $this->neighbour = People::create($this->company, 'Petr Soused', '+420777000222');
    $this->erase = function (): void {
        $result = CompanyActions::run($this->company, new ErasePerson($this->erased));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    };
});

afterEach(fn () => Outbound::resetClock());

/** @return array<string, string> text podle ID zprávy */
function erasureBodies(Company $company, ?string $roomId = null): array
{
    return CompanyContext::run($company->id, fn () => RoomMessage::query()->when($roomId !== null, fn ($all) => $all->where('room_id', $roomId))->pluck('body', 'id')->all());
}

it('z místnosti vymazaného zmizí všechny zprávy, zařazená neodejde a místnost zůstane prázdná', function () {
    $input = Rooms::sms($this->company, ERASED_PHONE, 'Tady Horáková, Lipová 12.');
    $room = (string) $input->roomId;
    Outbound::queued($this->company, Outbound::send($this->company, $room, new HandoffTemplate, InitiatedBy::Reply, $input->messageId));
    Outbound::dispatch('2026-11-03 10:05');
    Rooms::sms($this->company, '+420777000333', 'Píšu za Horákovou.', roomPersonId: $this->erased);
    Outbound::queued($this->company, Outbound::send($this->company, $room, new ReminderTemplate, InitiatedBy::Assistant));
    $kept = Rooms::sms($this->company, '+420777000222', 'Chci plot.');
    $foreign = Rooms::sms($this->other, ERASED_PHONE, 'Tady Horáková.');
    $sent = count(Outbound::sms());
    expect(erasureBodies($this->company, $room))->toHaveCount(4)->and($sent)->toBe(1);

    ($this->erase)();
    Outbound::dispatch('2026-11-03 12:00');

    expect(erasureBodies($this->company))->toBe([$kept->messageId => 'Chci plot.'])
        ->and(erasureBodies($this->other))->toBe([$foreign->messageId => 'Tady Horáková.'])
        ->and(Outbound::sms())->toHaveCount($sent)
        ->and(Rooms::room($this->company, $room)->person_id)->toBe($this->erased)
        ->and(CompanyContext::run($this->company->id, fn () => app(RoomTurnSubject::class)->inputs($room, ['sms'], null)->isEmpty()))->toBeTrue()
        ->and(CompanyContext::run($this->company->id, fn () => app(RoomTimeline::class)->before($room, null, 20)))->toBe([])
        ->and(CompanyContext::run($this->company->id, fn () => app(RoomTurnSubject::class)->closedWithoutOpenDocuments($room)))->toBeTrue();
});

it('zmizí i zprávy sloučeného a přiřazeného hovoru, další vzkaz z téhož hovoru má novou místnost', function () {
    $merged = People::create($this->company, 'J. Horáková', '+420777000444');
    Rooms::sms($this->company, '+420777000444', 'Píšu z druhého čísla.');
    $toMerged = Rooms::hiddenCall($this->company, 'call-1', 'Vzkaz pro sloučenou.');
    $toErased = Rooms::hiddenCall($this->company, 'call-2', 'Tady Horáková.');
    $stranger = Rooms::hiddenCall($this->company, 'call-3', 'Někdo jiný.');
    expect(CompanyActions::run($this->company, new AssignRoom((string) $toMerged->roomId, $merged), actor: Outbound::tradesman($this->company))->ok())->toBeTrue()
        ->and(CompanyActions::run($this->company, new AssignRoom((string) $toErased->roomId, $this->erased), actor: Outbound::tradesman($this->company))->ok())->toBeTrue();
    People::merge($this->company, $merged, $this->erased);

    ($this->erase)();
    $again = Rooms::hiddenCall($this->company, 'call-2', 'Volám znovu.');

    expect(erasureBodies($this->company))->toEqualCanonicalizing([$stranger->messageId => 'Někdo jiný.', $again->messageId => 'Volám znovu.'])
        ->and($again->roomId)->not->toBe($toErased->roomId)
        ->and(Rooms::room($this->company, (string) $again->roomId)->person_id)->toBeNull()
        ->and(CompanyContext::run($this->company->id, fn () => Room::query()->whereNotNull('conversation_key')->pluck('id')->all()))
        ->toEqualCanonicalizing([$stranger->roomId, $again->roomId])
        ->and(CompanyActions::run($this->company, new UnassignRoom((string) $toErased->roomId), actor: Outbound::tradesman($this->company))->ok())->toBeTrue();
});

it('v místnosti jiného zákazníka zmizí text kontaktní osoby i odpovědí na něj, zbytek a další tah zůstanou', function () {
    $own = Rooms::sms($this->company, '+420777000222', 'Chci plot.');
    $room = (string) $own->roomId;
    Outbound::at('2026-11-03 10:01');
    $contact = Rooms::sms($this->company, ERASED_PHONE, 'Tady Horáková, klíče mám já.', roomPersonId: $this->neighbour);
    $sent = Outbound::queued($this->company, Outbound::send($this->company, $room, new HandoffTemplate, InitiatedBy::Reply, $contact->messageId));
    Outbound::dispatch('2026-11-03 10:05');
    $waiting = Outbound::queued($this->company, Outbound::send($this->company, $room, new HandoffTemplate, InitiatedBy::Reply, $contact->messageId));
    $toNeighbour = Outbound::queued($this->company, Outbound::send($this->company, $room, new HandoffTemplate, InitiatedBy::Reply, $own->messageId));

    ($this->erase)();
    Outbound::at('2026-11-03 10:10');
    $next = Rooms::sms($this->company, '+420777000222', 'A co ta branka?');

    $blank = Rooms::message($this->company, (string) $contact->messageId);
    expect(erasureBodies($this->company, $room))->toEqualCanonicalizing([
        $own->messageId => 'Chci plot.', $contact->messageId => RoomsErasureStep::ERASED_BODY, $sent->id => RoomsErasureStep::ERASED_BODY,
        $waiting->id => RoomsErasureStep::ERASED_BODY, $toNeighbour->id => $toNeighbour->body, $next->messageId => 'A co ta branka?',
    ])
        ->and($blank->quarantine)->toBeNull()
        ->and(Outbound::message($this->company, $sent->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($this->company, $waiting->id)->only(['status', 'status_reason']))->toBe(['status' => OutboundStatus::Withdrawn, 'status_reason' => UnmergedPerson::ERASED])
        ->and(Outbound::message($this->company, $toNeighbour->id)->status)->toBe(OutboundStatus::Queued);

    // Text vymazaného už není vstup tahu, ale kurzor, který na něj ukazuje, další zprávu zákazníka najde.
    $inputs = fn (?string $after) => CompanyContext::run($this->company->id, fn () => array_column(app(RoomTimeline::class)->turnInbound($room, ['sms'], $after), 'id'));
    expect($inputs(null))->toBe([$own->messageId, $next->messageId])
        ->and($inputs($contact->messageId))->toBe([$next->messageId]);
});

it('vymazanému Bára nic nezařadí, ani odpověď na jeho zprávu u jiného zákazníka', function () {
    $room = (string) Rooms::sms($this->company, ERASED_PHONE)->roomId;
    $contact = Rooms::sms($this->company, ERASED_PHONE, 'Klíče mám já.', roomPersonId: $this->neighbour);
    ($this->erase)();
    $count = CompanyActions::count($this->company, 'room_messages');

    $own = Outbound::send($this->company, $room, new ReminderTemplate, InitiatedBy::Assistant);
    $reply = Outbound::send($this->company, (string) $contact->roomId, new HandoffTemplate, InitiatedBy::Reply, $contact->messageId);

    expect($own->ok())->toBeFalse()
        ->and($reply->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(CompanyActions::count($this->company, 'room_messages'))->toBe($count);
});

it('řemeslník napíše zákazníkovi, i když v jeho místnosti naposledy psal vymazaný', function (bool $wrote) {
    if ($wrote) {
        Rooms::sms($this->company, '+420777000222', 'Chci plot.');
        Outbound::at('2026-11-03 10:01');
    }
    $room = (string) Rooms::sms($this->company, ERASED_PHONE, 'Klíče mám já.', roomPersonId: $this->neighbour)->roomId;
    ($this->erase)();

    $offer = CompanyContext::run($this->company->id, fn () => app(PersonContact::class)->ofLastWriter($room));
    $written = CompanyContext::run($this->company->id, fn () => app(TradesmanMessages::class)->write(Outbound::tradesman($this->company), $room, 'Přijedu v osm.', null, 'erased-last-writer'));
    Outbound::dispatch('2026-11-03 10:10');

    expect($offer->replyChannel)->toBe('sms')
        ->and($written->ok())->toBeTrue($written->reason ?? '')
        ->and(array_column(Outbound::sms(), 'phone'))->toBe(['+420777000222']);
})->with(['zákazník psal dřív' => true, 'zákazník ještě nepsal' => false]);

it('odpověď vymazanému, o které se neví, jestli došla, znovu poslat nejde', function () {
    $contact = Rooms::sms($this->company, ERASED_PHONE, 'Klíče mám já.', roomPersonId: $this->neighbour);
    $room = (string) $contact->roomId;
    $reply = Outbound::queued($this->company, Outbound::send($this->company, $room, new HandoffTemplate, InitiatedBy::Reply, $contact->messageId));
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $reply->id)->update(['status' => 'unknown']);
    $resendable = fn (): bool => CompanyContext::run($this->company->id, fn () => app(CustomerOutbox::class)->resendable($room, $reply->id, null));
    expect($resendable())->toBeTrue();

    ($this->erase)();

    expect($resendable())->toBeFalse();
});

it('zpráva z jeho čísla založí nového člověka, zprávu relace, která vede na něj, příjem odmítne', function () {
    $before = Rooms::sms($this->company, ERASED_PHONE, 'Tady Horáková.');
    ($this->erase)();

    $new = Rooms::sms($this->company, ERASED_PHONE, 'Píšu znovu.');
    $session = Rooms::receive($this->company, new IncomingMessage('storefront', 'storefront', (string) Str::uuid7(), 'Píšu z výlohy.', senderPersonId: $this->erased));
    $forErased = Rooms::sms($this->company, '+420777000222', 'Píšu za ni.', roomPersonId: $this->erased);

    expect($new->senderPersonId)->not->toBe($this->erased)
        ->and($new->roomId)->not->toBe($before->roomId)
        ->and([$session->rejected, $forErased->rejected])->toBe([UnmergedPerson::ERASED, UnmergedPerson::ERASED])
        ->and(erasureBodies($this->company))->toBe([$new->messageId => 'Píšu znovu.']);
});

it('výmaz neodhalí text zprávy v žádném sloupci zpráv ani v logu událostí', function () {
    Rooms::sms($this->company, ERASED_PHONE, 'Tajný vzkaz Horákové.');
    Rooms::sms($this->company, ERASED_PHONE, 'Tajný vzkaz Horákové.', roomPersonId: $this->neighbour);
    ($this->erase)();

    $rows = CompanyContext::run($this->company->id, fn () => json_encode([DB::table('room_messages')->get(), DB::table('domain_events')->get()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    expect($rows)->not->toContain('Tajný vzkaz');
});
