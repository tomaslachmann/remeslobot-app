<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\MembershipState;
use App\Domain\Contacts\Actions\ErasePersonContacts;
use App\Domain\Contacts\Actions\ForgetHeldMessages;
use App\Domain\Contacts\Actions\HoldContactMessage;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\HeldMessages\DeliverHeldMessages;
use App\Domain\Rooms\HeldMessages\HeldMessageFailed;
use App\Domain\Rooms\InboundQuarantine\ScreenInboundMessage;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\ReceivedMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Dossiers;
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
 * | výmaz člověka | smaže zadržené z jeho čísel i kartu, jiné nechá |
 * | další SMS mezi odpovědí a jejím provedením | druhá karta nevznikne, odpověď vyřídí i ji |
 * | řemeslník si člověka při čekající kartě zapíše | karta se stáhne, zprávy se doručí do jeho rozhovoru |
 * | adresát karty z firmy odešel | zeptá se kolegy; jeho odpověď stáhne i starou kartu |
 * | zpráva se do rozhovoru nedostane | zůstane zadržená a po vyčerpaných pokusech se zkusí znovu |
 * | chyba databáze při zadržení | hlášení nenese text ani číslo |
 * | porada nad firmou | karta je v podkladech mezi čekajícími |
 * | porada a karty z rozhovorů | běžná karta vlastníka i karta kolegy tam jsou; nad 20 karet řekne, kolik se jich nevešlo |
 *
 * Oznámení na telefon: `PushTriggerTest`.
 */

uses(CleanDatabase::class);

const HELD_NUMBER = '+420602111222';

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
    // Doručení je v provozu ve frontě databáze a běží po commitu konzumenta; tady ho pouští `drainHeld()`.
    Queue::fake([RunAssistantTurn::class, ScreenInboundMessage::class, DeliverHeldMessages::class]);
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
    $this->delivered = 0;
    // Kurzory konzumentů začínají „teď“.
    drainHeld();
});

function drainHeld(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
        $jobs = Queue::pushed(DeliverHeldMessages::class, fn (DeliverHeldMessages $job) => $job->delay === null)->all();
        foreach (array_slice($jobs, test()->delivered) as $job) {
            app()->call([$job, 'handle']);
            test()->delivered++;
        }
    } while ($processed > 0);
}

/** Čekající karty o čísle z kontaktů. */
function waitingCards(object $test): int
{
    return count(array_filter(($test->rows)('proposals'), fn (object $card) => $card->status === 'pending'));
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
    app(Actions::class)->run(Actor::system($this->company->id), new HoldContactMessage($held['phone'], $held['channel'], $held['provider'], $held['provider_message_id'], $held['body'], null));

    app()->call([new DeliverHeldMessages($this->company->id, ($this->rows)('contact_held_messages')[0]->id), 'handle']);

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
    expect(($this->rows)('contact_held_messages'))->toHaveCount(1)->and(waitingCards($this))->toBe(1);

    $person = People::create($this->company, 'Petra Malá', HELD_NUMBER, [PersonRole::Customer]);
    app(Actions::class)->run(Actor::system($this->company->id), new ErasePersonContacts($person));

    expect(($this->rows)('contact_held_messages'))->toBe([])->and(waitingCards($this))->toBe(0);
});

it('zadržené zprávy jiné firma nevidí', function () {
    ($this->sms)('Teče mi bojler.');
    $other = Companies::create('Dvořák podlahy');

    expect(CompanyContext::run($other->id, fn () => DB::table('contact_held_messages')->count()))->toBe(0);
});

it('SMS mezi odpovědí a jejím provedením druhou kartu nezaloží a odpověď vyřídí obě zprávy', function (string $option, array $delivered) {
    ($this->sms)('Teče mi bojler.', 'sms-1');
    Proposals::answer($this->company, $this->owner, ($this->rows)('proposals')[0]->id, ['option' => $option]);
    ($this->sms)('Spěchá to.', 'sms-2');
    expect(($this->rows)('contact_held_messages'))->toHaveCount(2);

    drainHeld();

    expect(($this->rows)('proposals'))->toHaveCount(1)
        ->and(($this->rows)('contact_held_messages'))->toBe([])
        ->and(array_column(($this->rows)('room_messages'), 'body'))->toBe($delivered);
})->with(['zákazník' => ['customer', ['Teče mi bojler.', 'Spěchá to.']], 'soukromé' => ['private', []]]);

it('zapsání člověka při čekající kartě ji stáhne a zprávu doručí do jeho rozhovoru', function () {
    ($this->sms)('Teče mi bojler.');
    $person = People::create($this->company, 'Petra Malá', HELD_NUMBER, [PersonRole::Customer]);

    drainHeld();

    expect(waitingCards($this))->toBe(0)
        ->and(($this->rows)('contact_held_messages'))->toBe([])
        ->and(array_column(($this->rows)('persons'), 'id'))->toBe([$person])
        ->and(array_column(($this->rows)('room_messages'), 'author_person_id'))->toBe([$person]);
});

it('když adresát karty z firmy odešel, zeptá se kolegy a jeho odpověď stáhne i starou kartu', function () {
    $colleague = Proposals::tradesman($this->company);
    ManualPrivateMarks::inContacts($this->company->id, $colleague, HELD_NUMBER);
    ($this->sms)('Ahoj, přijedeš v neděli?');
    DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->owner)->update(['state' => MembershipState::Pending->value]);

    ($this->sms)('Tak co ta neděle?');

    [$old, $new] = ($this->rows)('proposals');
    expect([$old->subject_id, $new->subject_id])->toBe([$this->owner, $colleague]);
    Proposals::answer($this->company, $colleague, $new->id, ['option' => 'private']);
    drainHeld();
    expect(($this->rows)('proposals')[0]->status)->toBe('withdrawn')
        ->and(($this->rows)('contact_held_messages'))->toBe([]);
});

it('zprávu, kterou filtr při doručení vyřadí, job nesmaže', function () {
    ($this->sms)('Teče mi bojler.');
    $job = new DeliverHeldMessages($this->company->id, ($this->rows)('contact_held_messages')[0]->id);

    // Nikdo zatím neřekl, čí číslo je: příjem zprávu znovu vyřadí.
    expect(fn () => app()->call([$job, 'handle']))->toThrow(RuntimeException::class, 'Zadrženou zprávu nejde doručit: private_contact.')
        ->and(($this->rows)('contact_held_messages'))->toHaveCount(1)
        ->and(($this->rows)('proposals'))->toHaveCount(1);
});

it('po vyčerpaných pokusech se doručení zkusí znovu později a zpráva nakonec dojde', function () {
    ($this->sms)('Teče mi bojler.');
    $job = new DeliverHeldMessages($this->company->id, ($this->rows)('contact_held_messages')[0]->id);
    People::create($this->company, 'Petra Malá', HELD_NUMBER, [PersonRole::Customer]);

    $job->failed(new RuntimeException('výpadek'));

    $later = Queue::pushed(DeliverHeldMessages::class, fn (DeliverHeldMessages $pushed) => $pushed->delay === 3600)->all();
    expect($later)->toHaveCount(1)->and(($this->rows)('contact_held_messages'))->toHaveCount(1);
    app()->call([$later[0], 'handle']);
    expect(array_column(($this->rows)('room_messages'), 'body'))->toBe(['Teče mi bojler.'])
        ->and(($this->rows)('contact_held_messages'))->toBe([]);
});

it('chyba databáze při zadržení zprávy neprozradí její text ani číslo', function () {
    $schema = DB::connection(Connections::OWNER);
    $schema->statement("ALTER TABLE contact_held_messages ADD CONSTRAINT held_test_failure CHECK (body <> 'Teče mi bojler.') NOT VALID");

    try {
        $failure = rescue(fn () => ($this->sms)('Teče mi bojler.'), fn (Throwable $e) => $e, report: false);
    } finally {
        $schema->statement('ALTER TABLE contact_held_messages DROP CONSTRAINT held_test_failure');
    }

    expect($failure)->toBeInstanceOf(HeldMessageFailed::class)
        ->and($failure->getMessage())->toContain('23514')
        ->and($failure->getPrevious())->toBeNull()
        ->and((string) $failure)->not->toContain('bojler')->not->toContain('602111222')
        ->and(($this->rows)('proposals'))->toBe([]);
});

it('porada nad firmou má kartu mezi věcmi, které čekají na řemeslníka, bez textu zprávy', function () {
    ($this->sms)('Teče mi bojler.');
    $dossier = Dossiers::of($this->company, CueSubject::COMPANY, $this->company->id);

    expect(json_encode($dossier['open_items']['waiting_for_tradesman'], JSON_UNESCAPED_UNICODE))->toContain('Z čísla +420 602 111 222 mi přišla zpráva.')
        ->and(json_encode($dossier, JSON_UNESCAPED_UNICODE))->not->toContain('bojler');
});

it('porada má čekající karty z rozhovoru kteréhokoli člena, i běžné', function () {
    $colleague = Proposals::tradesman($this->company);
    $mine = Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Mám objednat materiál?', 'options' => ['Jo', 'Ne']], $this->owner, subjectType: 'conversation'));
    $theirs = Proposals::id(Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Mám přesunout zítřek?', 'options' => ['Jo', 'Ne']], $colleague, subjectType: 'conversation'));

    $waiting = Dossiers::of($this->company, CueSubject::COMPANY, $this->company->id)['open_items']['waiting_for_tradesman'];

    expect(array_column($waiting, 'id'))->toBe([$mine, $theirs])
        ->and(array_column($waiting, 'more_cards_not_shown'))->toBe([]);
});

it('porada řekne, kolik čekajících karet se jí nevešlo', function () {
    $colleague = Proposals::tradesman($this->company);
    foreach (range(1, Dossier::PER_PART + 2) as $i) {
        Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => "Otázka {$i}?", 'options' => ['Jo', 'Ne']], $i % 2 === 0 ? $colleague : $this->owner, subjectType: 'conversation');
    }

    $waiting = Dossiers::of($this->company, CueSubject::COMPANY, $this->company->id)['open_items']['waiting_for_tradesman'];

    expect($waiting)->toHaveCount(Dossier::PER_PART)
        ->and($waiting[Dossier::PER_PART - 1]['more_cards_not_shown'])->toBe(2);
});
