<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Contacts\Actions\ErasePersonContacts;
use App\Domain\Contacts\Actions\ForgetHeldMessages;
use App\Domain\Contacts\Actions\HoldContactMessage;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\InboundQuarantine\ScreenInboundMessage;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\ReceivedMessage;
use App\Domain\Rooms\HeldMessages\DeliverHeldMessages;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Contacts\ManualPrivateMarks;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Zpráva z čísla, které má řemeslník jen v kontaktech telefonu a Bára ho nezná (#238, zakladatel 23. 12. 2026: „Oznámení
 * bez obsahu, rozhodnete Vy (Doporučeno)“). Odpověď vyřizuje exekutor a doručuje job, proto bez obalující transakce.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | přijde SMS | zadržená mimo místnosti, karta s číslem a bez obsahu; obsah není v kartě, událostech ani vstupech příkazů |
 * | další SMS z téhož čísla, opakované doručení | jedna karta; stejná zpráva jen jednou |
 * | „Je to zákazník“ | zákazník a rozhovor se všemi zprávami v pořadí, zadržené zmizí, další SMS je běžná |
 * | „Je to soukromé“ | zprávy smazané, číslo označené, další SMS zmizí beze stopy a bez karty |
 * | vlastní slova | neplatná odpověď, karta i zpráva čekají |
 * | kartu vidí | jen člen, který má číslo v kontaktech |
 */

uses(CleanDatabase::class);

const HELD_NUMBER = '+420602111222';

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    Queue::fake([RunAssistantTurn::class, ScreenInboundMessage::class]);
    $this->company = Companies::create('Hájek instalatérství');
    $this->owner = Proposals::tradesman($this->company);
    $this->sms = fn (string $body, ?string $id = null): ReceivedMessage => app(Inbox::class)->receive($this->company->id, new IncomingMessage('sms', 'vonage', $id ?? (string) Str::uuid7(), $body, senderAddress: '602 111 222'));
    $this->rows = fn (string $table) => CompanyContext::run($this->company->id, fn () => DB::table($table)->orderBy('id')->get()->all());
    $this->answer = function (array $answer): Outcome {
        $result = Proposals::answer($this->company, $this->owner, ($this->rows)('proposals')[0]->id, $answer);
        drainHeld();

        return $result->outcome;
    };
    ManualPrivateMarks::inContacts($this->company->id, $this->owner, HELD_NUMBER);
});

function drainHeld(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

it('zprávu zadrží a na kartě se zeptá bez obsahu; obsah není v kartě, událostech ani ve vstupech příkazů', function () {
    $received = ($this->sms)('Dobrý den, teče mi bojler.');
    drainHeld();

    [$card] = ($this->rows)('proposals');
    $open = CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get('question')->answerOptions(Proposals::load($this->company, $card->id)));
    expect($received->excludedBy)->toBe('private_contact')
        ->and($received->messageId)->toBeNull()
        ->and(($this->rows)('persons'))->toBe([])
        ->and(($this->rows)('rooms'))->toBe([])
        ->and(array_column(($this->rows)('contact_held_messages'), 'body'))->toBe(['Dobrý den, teče mi bojler.'])
        ->and([$card->subject_type, $card->subject_id])->toBe(['conversation', $this->owner])
        ->and(json_decode($card->payload, true))->toEqual(['kind' => 'phone_contact', 'phone' => HELD_NUMBER])
        ->and($open->choices)->toBe([['option' => 'customer'], ['option' => 'private']])
        ->and($open->freeTextField)->toBeNull();
    foreach (['action_invocations', 'domain_events', 'proposals'] as $table) {
        expect(json_encode(($this->rows)($table), JSON_UNESCAPED_UNICODE))->not->toContain('bojler');
    }
    $held = array_filter(($this->rows)('action_invocations'), fn (object $row) => $row->command_type === HoldContactMessage::class);
    expect(array_column($held, 'input'))->toBe(['{}']);
});

it('znění otázky říká číslo a nic ze zprávy', function () {
    ($this->sms)('Dobrý den, teče mi bojler.');
    $card = Proposals::load($this->company, ($this->rows)('proposals')[0]->id);

    expect(app(ProposalTypes::class)->get('question')->spokenQuestion($card))
        ->toBe('Z čísla +420 602 111 222 mi přišla zpráva. Máš ho v kontaktech, ale mezi zákazníky ho neznám. Je to zákazník?');
});

it('víc zpráv z jednoho čísla je jedna karta a opakované doručení nic nepřidá', function () {
    ($this->sms)('První.', 'sms-1');
    ($this->sms)('Druhá.', 'sms-2');
    ($this->sms)('Druhá.', 'sms-2');

    expect(($this->rows)('proposals'))->toHaveCount(1)
        ->and(array_column(($this->rows)('contact_held_messages'), 'body'))->toBe(['První.', 'Druhá.']);
});

it('„Je to zákazník“ založí zákazníka a rozhovor se zprávami v pořadí; další zpráva jde rovnou do něj', function () {
    ($this->sms)('Teče mi bojler.', 'sms-1');
    ($this->sms)('Spěchá to.', 'sms-2');

    $outcome = ($this->answer)(['option' => 'customer']);
    $later = ($this->sms)('Ještě adresa: Dlouhá 12.');
    drainHeld();

    [$person] = ($this->rows)('persons');
    $messages = CompanyContext::run($this->company->id, fn () => DB::table('room_messages')->orderBy('id')->get(['room_id', 'body', 'author_person_id', 'author_kind']));
    expect($outcome)->toBe(Outcome::Ok)
        ->and(($this->rows)('proposals')[0]->outcome)->toBe(SettlementOutcome::Answered->value)
        ->and(People::load($this->company, $person->id)['roles'])->toBe([PersonRole::Customer->value])
        ->and($messages->pluck('body')->all())->toBe(['Teče mi bojler.', 'Spěchá to.', 'Ještě adresa: Dlouhá 12.'])
        ->and($messages->pluck('author_person_id')->unique()->all())->toBe([$person->id])
        ->and($messages->pluck('room_id')->unique()->all())->toBe([$later->roomId])
        ->and($later->excludedBy)->toBeNull()
        ->and(($this->rows)('contact_held_messages'))->toBe([])
        ->and(($this->rows)('proposals'))->toHaveCount(1);
    Queue::assertPushed(ScreenInboundMessage::class, 3);
});

it('opakované doručení po pádu jobu zprávu nezdvojí', function () {
    ($this->sms)('Teče mi bojler.', 'sms-1');
    $held = (array) ($this->rows)('contact_held_messages')[0];
    ($this->answer)(['option' => 'customer']);
    $person = ($this->rows)('persons')[0]->id;
    app(Actions::class)->run(Actor::system($this->company->id), new HoldContactMessage($held['phone'], $held['channel'], $held['provider'], $held['provider_message_id'], $held['body'], null));

    dispatch_sync(new DeliverHeldMessages($this->company->id, $person));

    expect(($this->rows)('room_messages'))->toHaveCount(1)
        ->and(($this->rows)('contact_held_messages'))->toBe([]);
});

it('„Je to soukromé“ zprávu smaže a číslo zůstane soukromé: další zpráva zmizí beze stopy a bez karty', function () {
    ($this->sms)('Ahoj, přijedeš v neděli?');
    $outcome = ($this->answer)(['option' => 'private']);
    $before = array_map(fn (string $table) => count(($this->rows)($table)), ['proposals', 'action_invocations', 'domain_events']);

    $later = ($this->sms)('Tak co ta neděle?');

    expect($outcome)->toBe(Outcome::Ok)
        ->and(($this->rows)('proposals')[0]->outcome)->toBe(SettlementOutcome::Answered->value)
        ->and(($this->rows)('contact_held_messages'))->toBe([])
        ->and(($this->rows)('persons'))->toBe([])
        ->and(($this->rows)('rooms'))->toBe([])
        ->and(ManualPrivateMarks::left($this->company->id, $this->owner)['marks'])->toBe(1)
        ->and($later->excludedBy)->toBe('private_contact')
        ->and(array_map(fn (string $table) => count(($this->rows)($table)), ['proposals', 'action_invocations', 'domain_events']))->toBe($before);
    $forgotten = array_filter(($this->rows)('action_invocations'), fn (object $row) => $row->command_type === ForgetHeldMessages::class);
    expect(array_column($forgotten, 'input'))->toBe(['{}']);
});

it('odpověď vlastními slovy karta nebere: karta i zpráva čekají dál', function () {
    ($this->sms)('Teče mi bojler.');

    $outcome = ($this->answer)(['text' => 'zavolám mu sám']);

    expect($outcome)->toBe(Outcome::Rejected)
        ->and(($this->rows)('proposals')[0]->status)->toBe('pending')
        ->and(($this->rows)('contact_held_messages'))->toHaveCount(1);
});

it('kartu vidí jen člen, který má číslo v kontaktech', function () {
    $colleague = Proposals::tradesman($this->company);
    ($this->sms)('Teče mi bojler.');
    $cards = fn (string $user) => CompanyContext::run($this->company->id, fn () => UserContext::run($user, fn () => app(DomainProposals::class)->open()->pluck('id')->all()));

    expect($cards($this->owner))->toBe([($this->rows)('proposals')[0]->id])->and($cards($colleague))->toBe([]);
});

it('výmaz člověka smaže i zprávy zadržené z jeho čísla, jiné nechá', function () {
    ($this->sms)('Teče mi bojler.');
    $other = People::create($this->company, 'Jan Novák', '+420777123456', [PersonRole::Customer]);
    app(Actions::class)->run(Actor::system($this->company->id), new ErasePersonContacts($other));
    expect(($this->rows)('contact_held_messages'))->toHaveCount(1);

    $person = People::create($this->company, 'Petra Malá', HELD_NUMBER, [PersonRole::Customer]);
    app(Actions::class)->run(Actor::system($this->company->id), new ErasePersonContacts($person));

    expect(($this->rows)('contact_held_messages'))->toBe([]);
});

it('zadržené zprávy jiné firma nevidí', function () {
    ($this->sms)('Teče mi bojler.');
    $other = Companies::create('Dvořák podlahy');

    expect(CompanyContext::run($other->id, fn () => DB::table('contact_held_messages')->count()))->toBe(0);
});
