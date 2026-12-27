<?php

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Rooms;

/*
 * Rozhovor se zákazníkem ve složce zakázky (#137; zakladatel 27. 12. 2026: „Ano, obě strany (Recommended)“). Odpověď
 * zákazníka zakázku nenese, proto složka ukáže celý rozhovor místnosti od první zprávy, která ji nese, a u každé zprávy
 * `about_job`.
 *
 * | Zprávy místnosti | Složka zakázky |
 * |---|---|
 * | žádná zakázku nenese | prázdná |
 * | zpráva zakázky a odpověď zákazníka | obě: `this`, `not_determined` |
 * | zpráva před první zprávou zakázky | není |
 * | zpráva jiné zakázky téhož zákazníka po ní | je, `other` |
 * | víc než strop | posledních `PER_PART` |
 * | zpráva zakázky starší než okno, odpověď v okně | jen odpověď |
 * | jiný zákazník téže firmy | jeho zprávy nejsou |
 * | zakázka přešla od jiného zákazníka, který ji ve zprávě měl | rozhovor nového zákazníka ta zpráva neotevře |
 * | cizí firma | 404 |
 * | vymazaný zákazník | prázdná |
 * | složka místnosti | beze změny, bez `about_job` |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
    /** Zpráva Báry zákazníkovi, která nese zakázku `$job`; vrátí její ID. */
    $this->about = function (string $job): string {
        $id = Outbound::queued($this->scene->company, Outbound::send($this->scene->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant))->id;
        Dossiers::patchMessage($id, ['job_id' => $job, 'status' => 'sent', 'held_as_assistant' => true]);

        return $id;
    };
    $this->wrote = fn (string $body): string => (string) Rooms::sms($this->scene->company, '777123456', $body)->messageId;
    /** Zprávy složky zakázky scény jako dvojice autor (u zákazníka text) a `about_job`. */
    $this->seen = fn (): array => array_map(
        fn (array $message) => [$message['author'] === 'customer' ? $message['body'] : $message['author'], $message['about_job']],
        Dossiers::of($this->scene->company, CueSubject::JOB, $this->scene->jobId)['recent_messages'],
    );
});

it('bez zprávy, která zakázku nese, je rozhovor ve složce zakázky prázdný', function () {
    ($this->wrote)('Dobrý den, kdy přijedete?');
    ($this->about)(Jobs::create($this->scene->company, $this->scene->customerId));

    expect(($this->seen)())->toBe([]);
});

it('rozhovor od první zprávy zakázky má obě strany a u každé zprávy, jestli zakázku nese', function () {
    $other = Jobs::create($this->scene->company, $this->scene->customerId);
    ($this->wrote)('Dobrý den, píšu poprvé.');
    ($this->about)($this->scene->jobId);
    ($this->wrote)('Ano, platí.');
    ($this->about)($other);
    ($this->wrote)('To taky.');
    ($this->about)($this->scene->jobId);

    $room = Dossiers::of($this->scene->company, CueSubject::ROOM, $this->room)['recent_messages'];

    expect(($this->seen)())->toBe([['assistant', 'this'], ['Ano, platí.', 'not_determined'], ['assistant', 'other'], ['To taky.', 'not_determined'], ['assistant', 'this']])
        ->and(array_column($room, 'body'))->toContain('Dobrý den, píšu poprvé.')
        ->and(array_column($room, 'about_job'))->toBe([]);
});

it('drží strop počtu zpráv: nejnovější zůstanou', function () {
    ($this->about)($this->scene->jobId);
    foreach (range(1, Dossier::PER_PART + 1) as $number) {
        ($this->wrote)("Zpráva {$number}");
    }

    $seen = array_column(($this->seen)(), 0);

    expect($seen)->toHaveCount(Dossier::PER_PART)
        ->and($seen[0])->toBe('Zpráva 2')
        ->and(end($seen))->toBe('Zpráva '.(Dossier::PER_PART + 1));
});

it('zpráva zakázky starší než okno v něm není, odpověď po ní ano', function () {
    $old = ($this->about)($this->scene->jobId);
    Dossiers::patchMessage($old, ['created_at' => now()->subDays(Dossier::DAYS + 1)->format('Y-m-d H:i:s.uP')]);
    ($this->wrote)('Omlouvám se, odpovídám až teď.');

    expect(($this->seen)())->toContain(['Omlouvám se, odpovídám až teď.', 'not_determined'])
        ->not->toContain(['assistant', 'this']);
});

it('zprávy jiného zákazníka ve složce nejsou a zakázku cizí firma nenajde', function () {
    ($this->about)($this->scene->jobId);
    Rooms::sms($this->scene->company, '+420602999888', 'Píše někdo jiný.');

    expect(($this->seen)())->toBe([['assistant', 'this']])
        ->and(fn () => Dossiers::of(Companies::create('Cizí firma'), CueSubject::JOB, $this->scene->jobId))->toThrow(ModelNotFoundException::class);
});

it('zakázka přešla na jiného zákazníka: zpráva z místnosti původního jeho rozhovor neotevře', function () {
    ($this->about)($this->scene->jobId);
    $other = $this->scene->otherCustomer()->customerId;
    ($this->wrote)('Ano, platí.');
    Rooms::sms($this->scene->company, '602111222', 'Dobrý den, mám dotaz k jiné věci.');
    $change = Jobs::run($this->scene->company, new ChangeJobCustomer($this->scene->jobId, $other, Jobs::load($this->scene->company, $this->scene->jobId)->version));

    expect($change->ok())->toBeTrue()
        ->and(array_column(Dossiers::of($this->scene->company, CueSubject::ROOM, Dossiers::room($this->scene->company, $other))['recent_messages'], 'body'))->toContain('Dobrý den, mám dotaz k jiné věci.')
        ->and(($this->seen)())->toBe([]);
});

it('po výmazu zákazníka ve složce zakázky nezůstane nic z rozhovoru', function () {
    ($this->about)($this->scene->jobId);
    ($this->wrote)('Ano, platí.');

    expect(CompanyActions::run($this->scene->company, new ErasePerson($this->scene->customerId))->ok())->toBeTrue()
        ->and(($this->seen)())->toBe([]);
});
