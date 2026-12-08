<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;

/*
 * Druh záznamu `outbound_messages`: co zákazníkovi odešlo, co čeká a co k němu nedošlo. Čtou ho tentýž, kdo čte rozhovor
 * se zákazníkem (člen firmy i Hlídač), ne jen vlastník. Příchozí zprávy zákazníka a vrácená zpráva v něm nejsou.
 */

uses(CleanDatabase::class);

/** Zpráva parťáka zákazníkovi `$customer` s textem `$body` a stavem `$status`; vrátí její ID. */
function outboundMessageIn($test, array $customer, string $body, string $status): string
{
    $message = Outbound::queued($test->company, Outbound::send($test->company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant, $customer['input']));
    $set = $status === 'queued' ? '' : ", status = '{$status}'";
    CompanyActions::run($test->company, new RunStatement("update room_messages set body = ?{$set} where id = ?", [$body, $message->id]));

    return $message->id;
}

/*
 * Firma s vlastníkem, členem a dvěma zákazníky v SMS místnostech. Novákovi odešla zpráva (sent), druhá čeká (queued)
 * a třetí neodešla (failed); Dvořákovi byla jedna stažena (withdrawn) a jednu vrátil řemeslník (undone).
 */
beforeEach(function () {
    Outbound::registerTestModules();
    Outbound::at('2026-11-20 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->novak = Outbound::customer($this->company, 'sms', '+420731000111');
    $this->dvorak = Outbound::customer($this->company, 'sms', '+420731000222');
    CompanyActions::run($this->company, new RunStatement("update persons set display_name = 'Petr Dvořák' where id = ?", [$this->dvorak['person']]));
    $this->job = Jobs::create($this->company, $this->novak['person'], 'Koupelna Nováková');

    $this->sent = outboundMessageIn($this, $this->novak, 'Dobrý den, v pondělí přijedu v osm.', 'sent');
    CompanyActions::run($this->company, new RunStatement('update room_messages set job_id = ? where id = ?', [$this->job, $this->sent]));
    Outbound::at('2026-11-20 10:05');
    $this->queued = outboundMessageIn($this, $this->novak, 'Posílám nabídku na koupelnu.', 'queued');
    Outbound::at('2026-11-20 10:10');
    $this->failed = outboundMessageIn($this, $this->novak, 'Potvrďte prosím termín.', 'failed');
    CompanyActions::run($this->company, new RunStatement("update room_messages set status_reason = 'rejected' where id = ?", [$this->failed]));
    Outbound::at('2026-11-20 10:15');
    $this->withdrawn = outboundMessageIn($this, $this->dvorak, 'Ozvu se k nabídce.', 'withdrawn');
    Outbound::at('2026-11-20 10:20');
    $this->undone = outboundMessageIn($this, $this->dvorak, 'Zrušit, napsal jsem to špatně.', 'undone');

    $this->asOwner = Actor::assistantFor($this->company->id, $this->owner->id);
    $this->in = fn (Closure $read) => CompanyContext::run($this->company->id, fn () => $read(app(RecordKinds::class)));
    $this->list = fn (array $filters = [], ?Actor $as = null, int $limit = 20, ?string $cursor = null): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->list($kinds->query('outbound_messages', $filters, null, $limit, $cursor), $as ?? $this->asOwner));
    $this->search = fn (string $text, array $filters = []): RecordPage => ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery($text), $kinds->query('outbound_messages', $filters), $this->asOwner));
    $this->read = fn (string $id, ?Actor $as = null): ?array => ($this->in)(fn (RecordKinds $kinds) => $kinds->read("outbound_messages/{$id}", $as ?? $this->asOwner));
    $this->ids = fn (RecordPage $page): array => array_map(fn (RecordRow $row) => $row->address->id, $page->items);
});
afterEach(fn () => Outbound::resetClock());

it('výpis ukazuje odchozí zprávy od nejnovější s příjemcem, kanálem, stavem a časem zařazení; příchozí a vrácená v něm nejsou', function () {
    $listed = ($this->list)();

    expect(($this->ids)($listed))->toBe([$this->withdrawn, $this->failed, $this->queued, $this->sent])
        ->and($listed->count)->toBe(4)
        ->and(array_map(fn (RecordRow $row) => [$row->title, $row->status], $listed->items))->toBe([
            ['Zpráva: Petr Dvořák', 'withdrawn'],
            ['Zpráva: Jan Novák', 'failed'],
            ['Zpráva: Jan Novák', 'queued'],
            ['Zpráva: Jan Novák', 'sent'],
        ])
        ->and($listed->items[3]->subtitle)->toBe('sms: Dobrý den, v pondělí přijedu v osm.')
        ->and($listed->items[3]->date?->format('Y-m-d H:i'))->toBe('2026-11-20 10:00');
});

it('detail nese text, kanál, stav, důvod selhání, časy a zakázku', function () {
    $read = ($this->read)($this->sent);

    expect($read)->toMatchArray([
        'address' => "outbound_messages/{$this->sent}",
        'state' => 'sent',
        'status_reason' => null,
        'channel' => 'sms',
        'body' => 'Dobrý den, v pondělí přijedu v osm.',
        'written_by' => 'assistant',
        'initiated_by' => 'assistant',
        'customer' => "people/{$this->novak['person']}",
        'customer_name' => 'Jan Novák',
        'job' => "jobs/{$this->job}",
        'job_title' => 'Koupelna Nováková',
        'queued_at' => '2026-11-20T10:00:00+01:00',
        'delivered_at' => null,
    ])
        ->and($read)->not->toHaveKey('status_changed_at')
        ->and(($this->read)($this->failed))->toMatchArray(['state' => 'failed', 'status_reason' => 'rejected', 'job' => null, 'job_title' => null]);
});

it('filtruje zákazníka, zakázku a stav a hledá v textu zprávy', function () {
    expect(($this->ids)(($this->list)(['person_id' => $this->dvorak['person']])))->toBe([$this->withdrawn])
        ->and(($this->ids)(($this->list)(['job_id' => $this->job])))->toBe([$this->sent])
        ->and(($this->ids)(($this->list)(['state' => 'queued'])))->toBe([$this->queued])
        ->and(($this->ids)(($this->list)(['state' => 'failed', 'person_id' => $this->novak['person']])))->toBe([$this->failed])
        ->and(($this->list)(['state' => 'delivered'])->count)->toBe(0)
        ->and(($this->ids)(($this->search)('koupelnu')))->toBe([$this->queued])
        ->and(($this->ids)(($this->search)('termín', ['person_id' => $this->novak['person']])))->toBe([$this->failed])
        ->and(($this->search)('Kolik stojí podlaha')->count)->toBe(0);
});

it('vrácenou zprávu druh nezná ani podle adresy ani podle stavu', function () {
    expect(($this->read)($this->undone))->toBeNull()
        ->and(fn () => ($this->list)(['state' => 'undone']))->toThrow(Rejection::class);
});

it('příjemce je autor vstupu, na který zpráva odpovídá, stejně jako při odeslání; filtr zákazníka s ním souhlasí', function () {
    // Kontaktní osoba napsala do Novákovy místnosti: odpověď patří jí, ne Novákovi.
    $contact = People::create($this->company, 'Eva Nováková', '+420731000333');
    CompanyActions::run($this->company, new RunStatement('update room_messages set author_person_id = ? where id = ?', [$contact, $this->novak['input']]));

    $recipient = Addressee::recipient($this->company->id, $this->novak['room'], $this->novak['input']);

    expect($recipient->personId)->toBe($contact)
        ->and(($this->read)($this->sent))->toMatchArray(['customer' => "people/{$contact}", 'customer_name' => 'Eva Nováková'])
        ->and(($this->ids)(($this->list)(['person_id' => $contact])))->toBe([$this->failed, $this->queued, $this->sent])
        ->and(($this->ids)(($this->list)(['person_id' => $this->novak['person']])))->toBe([]);
});

it('filtr zákazníka dává u každého tvaru zprávy totéž co pravidlo příjemce při odeslání', function (string $sql) {
    $contact = People::create($this->company, 'Eva Nováková', '+420731000333');
    foreach (explode(';', $sql) as $statement) {
        CompanyActions::run($this->company, new RunStatement(str_replace(['{contact}', '{input}', '{room}', '{message}'], [$contact, $this->novak['input'], $this->novak['room'], $this->sent], $statement)));
    }
    $message = Outbound::message($this->company, $this->sent);
    $recipient = Addressee::recipient($this->company->id, $message->room_id, $message->reply_to_id)->personId;

    foreach ([$this->novak['person'], $this->dvorak['person'], $contact] as $person) {
        expect(in_array($this->sent, ($this->ids)(($this->list)(['person_id' => $person])), true))->toBe($recipient === $person);
    }
})->with([
    'odpověď na vstup zákazníka' => ['select 1'],
    'odpověď na vstup kontaktní osoby' => ["update room_messages set author_person_id = '{contact}' where id = '{input}'"],
    'zpráva bez vstupu (zahájená Bárou nebo řemeslníkem)' => ["update room_messages set reply_to_id = null where id = '{message}'"],
    'odpověď na vstup bez autora' => ["update room_messages set author_person_id = null where id = '{input}'"],
    'místnost bez člověka' => ["update rooms set person_id = null where id = '{room}'; update room_messages set reply_to_id = null where id = '{message}'"],
]);

it('hledání má při stejné shodě pevné pořadí od nejnovější i po oříznutí na limit', function () {
    CompanyActions::run($this->company, new RunStatement("update room_messages set body = 'Posílám nabídku na koupelnu.' where direction = 'outbound'"));

    $all = ($this->ids)(($this->search)('koupelnu'));
    $top = ($this->in)(fn (RecordKinds $kinds) => $kinds->search(new TextQuery('koupelnu'), $kinds->query('outbound_messages', [], null, 2), $this->asOwner));

    expect($all)->toBe([$this->withdrawn, $this->failed, $this->queued, $this->sent])
        ->and(($this->ids)($top))->toBe([$this->withdrawn, $this->failed])
        ->and($top->count)->toBe(4);
});

it('stránkuje kurzorem bez duplicit a mezer a počet je za celý výpis', function () {
    $first = ($this->list)([], null, 3);
    $second = ($this->list)([], null, 3, $first->nextCursor);

    expect(($this->ids)($first))->toBe([$this->withdrawn, $this->failed, $this->queued])
        ->and($first->count)->toBe(4)
        ->and(($this->ids)($second))->toBe([$this->sent])
        ->and($second->nextCursor)->toBeNull();
});

it('počet dotazů nezávisí na počtu zpráv na stránce', function () {
    ($this->list)(); // první čtení si načte, co se pak drží (nastavení, schémata)
    $queries = function (array $filters): int {
        $count = 0;
        DB::listen(function () use (&$count) {
            $count++;
        });
        ($this->list)($filters);

        return $count;
    };

    expect($queries(['state' => 'sent']))->toBe($queries([]));
});

it('čtou ho člen i Hlídač, ne jen vlastník; zpráva jiné firmy mezi zprávami není', function () {
    $member = Companies::user();
    Companies::addMember($this->company, $member, 'member');
    $other = Companies::create('Novák instalace');
    Companies::addMember($other, $this->owner);
    $foreign = Outbound::initiated($other)->id;

    foreach ([Actor::assistantFor($this->company->id, $member->id), Actor::assistant($this->company->id)] as $as) {
        expect(($this->ids)(($this->list)([], $as)))->toBe([$this->withdrawn, $this->failed, $this->queued, $this->sent])
            ->and(($this->read)($this->sent, $as)['body'])->toBe('Dobrý den, v pondělí přijedu v osm.');
    }
    expect(($this->read)($foreign))->toBeNull()
        ->and(($this->ids)(($this->list)()))->not->toContain($foreign);
});
