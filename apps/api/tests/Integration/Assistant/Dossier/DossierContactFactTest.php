<?php

use App\Domain\Events\CueSubject;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Co Hlídač ve složce místnosti ví o člověku (#1995): fakt `contact` (kudy mu jde psát, druhy zapsaných a neověřených
 * kontaktů, příznaky fakturačních údajů, bez hodnot) místo `has_contact`, a u čekající poznámky od zákazníka její
 * slova pod vlastním klíčem `customer_words`, ne jako znění karty (#1158).
 *
 * | stav | `who.person.contact` / `waiting_for_tradesman` |
 * |---|---|
 * | zákazník z SMS, jen telefon | `reachable_channels` sms, `recorded` phone, `unverified` prázdné |
 * | sám uvedl e-mail | `unverified` email, hodnota ve složce není |
 * | čeká poznámka od zákazníka | položka má `customer_words`, ne `text` |
 * | poznámka vymazaná stopou paměti | bez `customer_words` |
 * | jiná karta | bez `customer_words` |
 */

uses(CleanDatabase::class);

it('složka místnosti nese fakt contact: kudy mu jde psát a jaké kontakty má, bez hodnot', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $person = fn (): array => Dossiers::of($a->company, CueSubject::ROOM, $room)['who']['person'];

    $before = $person();
    People::run($a->company, new RecordUnverifiedContact($a->customerId, null, ['email' => 'jana@example.cz']));
    $after = $person();

    expect($before)->not->toHaveKey('has_contact')
        ->and($before['contact'])->toBe(['reachable_channels' => ['sms'], 'recorded' => ['phone'], 'unverified' => [], 'billing' => ['name' => false, 'address' => false, 'ico' => false, 'dic' => false]])
        ->and($after['contact']['unverified'])->toBe(['email'])
        ->and(json_encode($after))->not->toContain('jana@example.cz');
});

it('čekající poznámka od zákazníka nese jeho slova jako customer_words; vymazaná ani jiná karta je nemá', function () {
    $a = Appointments::scene();
    $room = Dossiers::room($a->company, $a->customerId);
    $note = Proposals::id(Proposals::raise($a->company, 'question', ['kind' => 'customer_note', 'text' => 'Příště mi doklady posílejte raději e-mailem.', 'about_money' => false], $room));
    $erased = Proposals::id(Proposals::raise($a->company, 'question', ['kind' => 'customer_note', 'text' => 'Zvoňte dvakrát.', 'about_money' => false], $room));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $erased)->update(['payload' => json_encode(['kind' => 'customer_note', 'text' => '', 'about_money' => false])]);
    $notice = Proposals::id(Proposals::raise($a->company, 'notice', ['text' => 'Ptá se na cenu.'], $room));

    $waiting = array_column(Dossiers::of($a->company, CueSubject::ROOM, $room)['open_items']['waiting_for_tradesman'], null, 'id');

    expect($waiting[$note])->toMatchArray(['customer_words' => 'Příště mi doklady posílejte raději e-mailem.'])->not->toHaveKey('text')
        ->and($waiting[$erased])->not->toHaveKey('customer_words')
        ->and($waiting[$notice])->toMatchArray(['text' => 'Ptá se na cenu.'])->not->toHaveKey('customer_words');
});
