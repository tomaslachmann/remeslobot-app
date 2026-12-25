<?php

use App\Domain\Actions\Actor;
use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Assistant\Subjects\Conversation\EntryDigest;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Company\Company;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\SetRawTimezone;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\CustomerReplyCards;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quarantine\QuarantineReplies;
use Tests\Support\Rooms;

/*
 * Výtah historie zná výsledek karty (#805, rozbor v #802): co Bára s řemeslníkem vyřídila, komu
 * a jakou zprávu karta dala do místnosti a jestli odešla. Slova zákazníka a text zprávy jsou jen
 * data. Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    // Testovací moduly návrhů nahradí odchozí zprávy záznamníkem; výtah čte skutečnou zprávu v místnosti.
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    TradesmanTurns::install();
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    CustomerReplyCards::drain();
});

const DIGEST_ASKED = 'Dobrý den, kolik by stála podlaha v obýváku?';
const DIGEST_REPLY = 'Podlaha vyjde zhruba na 30 tisíc, přesně to řekne řemeslník po zaměření.';
const DIGEST_ASKED_DATA = ['source' => 'storefront', 'customer' => 'Jan Novák', 'text' => DIGEST_ASKED];

/** @return list<array<string, mixed>> výtah celé historie rozhovoru řemeslníka scény */
function digestHistory(Appointments $scene): array
{
    return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => app(EntryDigest::class)->briefs(
        array_values(ConversationEntry::query()->orderBy('seq')->get()->all()),
        'Europe/Prague',
    )));
}

/** @return array<string, mixed> výsledek karty `$card` ve výtahu (odkaz na kartu s výsledkem), jinak prázdné */
function digestOutcome(Appointments $scene, string $card): array
{
    return collect(digestHistory($scene))->first(fn (array $said) => ($said['proposal_id'] ?? null) === $card && isset($said['outcome']))['outcome'] ?? [];
}

/** Zpráva, kterou karta dala do místnosti. */
function digestMessage(Company $company, string $room, string $card): RoomMessage
{
    return collect(Outbound::outgoing($company, $room))->sole(fn (RoomMessage $message) => $message->proposal_id === $card);
}

/** Karta testovacího příkazu z tahu pro zákazníka nad místností z SMS bez jména. */
function digestCommandCard(Appointments $scene, string $phone, array $input = []): array
{
    $received = Rooms::sms($scene->company, $phone);
    $room = (string) $received->roomId;
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'test_command', 'input' => $input]], $room, turnId: Turns::finished($scene->company, AssistantMode::Customer, $room))));
    CustomerReplyCards::drain();

    return ['card' => $card, 'room' => $room, 'person' => (string) $received->senderPersonId];
}

/** Karta `$content` nad termínem z tahu pro zákazníka; bez `$subject` v místnosti, jak ji položí nástroj podržení. */
function digestAppointmentCard(Appointments $scene, string $room, array $content, string $subject = 'room', ?string $subjectId = null): string
{
    $turn = Turns::finished($scene->company, AssistantMode::Customer, $room);
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make('question', ['version' => 1, ...$content], $subjectId ?? $room, subjectType: $subject, turnId: $turn)));
    CustomerReplyCards::drain();

    return $card;
}

/** Scéna se zákaznicí se jménem, její místnost z SMS a zakázka s kohoutkem. */
function digestNamedScene(Appointments $scene): array
{
    $person = People::create($scene->company, 'Jana Horáková', '+420731000444');
    People::run($scene->company, new RecordPersonNameForms($person, ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou']));
    $job = Jobs::create($scene->company, $person, 'Kapající kohoutek');

    return [new Appointments($scene->company, $scene->workerId, $person, $job), (string) Rooms::sms($scene->company, '+420731000444')->roomId];
}

function digestDecide(Appointments $scene, string $card, array $answer): void
{
    Proposals::answer($scene->company, $scene->workerId, $card, $answer);
    CustomerReplyCards::drain();
}

/** Termín v čekání na řemeslníka, jak ho podrží Bára; vrátí ID termínu. */
function digestAwaiting(Appointments $scene, string $local = '2026-11-11 09:00'): string
{
    return $scene->held($scene->assistant(), Appointments::slot($local));
}

it('potvrzená karta termínu: výtah nese stav agreed, čas v pásmu firmy, druh a zákazníka', function () {
    CompanyActions::run($this->scene->company, new SetRawTimezone('America/New_York'));
    [$scene, $room] = digestNamedScene($this->scene);
    // 16:00 v Praze je 10:00 v New Yorku, tedy v pracovní době firmy.
    $appointment = digestAwaiting($scene, '2026-11-11 16:00');
    $card = digestAppointmentCard($scene, $room, ['kind' => 'appointment_request', 'appointment_id' => $appointment]);

    digestDecide($scene, $card, ['option' => 'confirm']);

    expect($scene->load($appointment)->state->value)->toBe('agreed')
        ->and(digestOutcome($scene, $card))->toBe([
            'type' => 'question',
            'answered_via' => 'card',
            'result' => 'answered',
            'customer' => 'Jana Horáková',
            'room_id' => $room,
            'appointments' => [[
                'appointment_id' => $appointment,
                'kind' => 'survey',
                'state' => 'agreed',
                'customer' => 'Jana Horáková',
                'job' => 'Kapající kohoutek',
                'from' => 'středa 11. 11. v 10:00',
                'until' => 'středa 11. 11. v 11:00',
            ]],
        ]);
});

it('termín v pátek nese hotový údaj „pátek“', function () {
    [$scene, $room] = digestNamedScene($this->scene);
    $card = digestAppointmentCard($scene, $room, ['kind' => 'appointment_request', 'appointment_id' => digestAwaiting($scene, '2026-11-13 13:00')]);

    digestDecide($scene, $card, ['option' => 'propose']);

    expect(digestOutcome($scene, $card)['appointments'][0]['from'])->toBe('pátek 13. 11. ve 13:00');
});

it('firma v New Yorku: pozdě večer je den podle pásma firmy, ne podle UTC ani Prahy', function () {
    [$scene, $room] = digestNamedScene($this->scene);
    // V Praze a v UTC je to už pátek, v New Yorku ještě čtvrtek 23:00.
    $appointment = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 05:00'));
    CompanyActions::run($scene->company, new SetRawTimezone('America/New_York'));
    $card = digestAppointmentCard($scene, $room, ['kind' => 'appointment_request', 'appointment_id' => $appointment]);

    digestDecide($scene, $card, ['option' => 'propose']);

    expect(digestOutcome($scene, $card)['appointments'][0])
        ->toMatchArray(['from' => 'čtvrtek 12. 11. ve 23:00', 'until' => 'pátek 13. 11. v 0:00'])
        ->not->toHaveKey('start')->not->toHaveKey('end');
});

it('poškozený obsah karty nad termínem tah neshodí, termíny jen chybí', function (Closure $content, array $answer, string $field) {
    [$scene, $room] = digestNamedScene($this->scene);
    $appointment = digestAwaiting($scene);
    $card = digestAppointmentCard($scene, $room, $content($appointment));
    digestDecide($scene, $card, $answer);
    $broken = [...Proposals::load($scene->company, $card)->payload, $field => 'neni-uuid'];

    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['payload' => json_encode($broken, JSON_THROW_ON_ERROR)]);

    expect(digestOutcome($scene, $card))->toHaveKey('result')->not->toHaveKey('appointments');
})->with([
    'žádost o termín' => [fn (string $id) => ['kind' => 'appointment_request', 'appointment_id' => $id], ['option' => 'propose'], 'appointment_id'],
    'nepotvrzený termín' => [fn (string $id) => ['kind' => 'appointment_unconfirmed', 'appointment_id' => $id], ['option' => 'wait'], 'appointment_id'],
    'řešení srážky, druhý termín' => [fn (string $id) => Proposals::collisionResolution($id, '0190a0a0-0000-7000-8000-000000000001'), ['option' => 'decline'], 'other_appointment_id'],
]);

it('karta termínu nad zákazníkem z SMS bez jména: zákazníka nese podle identifikátoru', function () {
    $received = Rooms::sms($this->scene->company, '777123456');
    $card = digestAppointmentCard($this->scene, (string) $received->roomId, ['kind' => 'appointment_request', 'appointment_id' => digestAwaiting($this->scene)]);
    $shown = CompanyContext::run($this->scene->company->id, fn () => Person::query()->with('identifiers')->findOrFail($this->scene->customerId)->shownIdentifier());

    digestDecide($this->scene, $card, ['option' => 'confirm']);

    expect($shown)->not->toBeNull()
        ->and(digestOutcome($this->scene, $card))->toMatchArray(['customer' => $shown, 'room_id' => (string) $received->roomId])
        ->and(digestOutcome($this->scene, $card)['appointments'][0])->not->toHaveKey('customer');
});

it('karta se subjektem termínu nese zákazníka a místnost jeho zakázky', function () {
    [$scene, $room] = digestNamedScene($this->scene);
    $appointment = digestAwaiting($scene);
    $card = digestAppointmentCard($scene, $room, ['kind' => 'appointment_request', 'appointment_id' => $appointment], 'appointment', $appointment);

    digestDecide($scene, $card, ['option' => 'confirm']);

    expect(digestOutcome($scene, $card))->toMatchArray(['customer' => 'Jana Horáková', 'room_id' => $room]);
});

it('zamítnutá karta termínu nese výsledek a stav termínu', function () {
    [$scene, $room] = digestNamedScene($this->scene);
    $appointment = digestAwaiting($scene);
    $card = digestAppointmentCard($scene, $room, ['kind' => 'appointment_request', 'appointment_id' => $appointment]);

    digestDecide($scene, $card, ['option' => 'decline']);

    $outcome = digestOutcome($scene, $card);

    expect($outcome['result'])->toBe('answered')
        ->and($outcome['appointments'])->toHaveCount(1)
        ->and($outcome['appointments'][0]['state'])->toBe($scene->load($appointment)->state->value)
        ->and($outcome['appointments'][0]['state'])->not->toBe('agreed');
});

it('pozdější zrušení: výtah nese aktuální stav termínu, ne stav z chvíle potvrzení', function () {
    [$scene, $room] = digestNamedScene($this->scene);
    $appointment = digestAwaiting($scene);
    $card = digestAppointmentCard($scene, $room, ['kind' => 'appointment_request', 'appointment_id' => $appointment]);
    digestDecide($scene, $card, ['option' => 'confirm']);
    expect(digestOutcome($scene, $card)['appointments'][0]['state'])->toBe('agreed');

    Appointments::ok($scene->cancel($scene->tradesman(), $appointment));

    expect(digestOutcome($scene, $card)['appointments'][0]['state'])->toBe('cancelled');
});

it('karta nad víc termíny (řešení srážky) nese všechny', function () {
    [$scene, $room] = digestNamedScene($this->scene);
    $later = digestAwaiting($scene);
    $kept = digestAwaiting($this->scene->otherCustomer(), '2026-11-12 09:00');
    $card = digestAppointmentCard($scene, $room, Proposals::collisionResolution($later, $kept));

    digestDecide($scene, $card, ['option' => 'decline']);

    expect(array_column(digestOutcome($scene, $card)['appointments'], 'appointment_id'))->toBe([$later, $kept]);
});

it('karta bez termínu termíny nenese', function () {
    $card = digestCommandCard($this->scene, '+420602333555');
    digestDecide($this->scene, $card['card'], ['decision' => 'approve']);

    expect(digestOutcome($this->scene, $card['card']))->not->toHaveKey('appointments');
});

it('izolace firem: termín jiné firmy karta v historii neukáže', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602111222');
    $foreign = new Appointments($other->company, $other->workerId, $other->customerId, Jobs::create($other->company, $other->customerId, 'Tajná zakázka'));
    $theirs = digestAwaiting($foreign);
    [$scene, $room] = digestNamedScene($this->scene);
    $card = digestAppointmentCard($scene, $room, ['kind' => 'appointment_request', 'appointment_id' => $theirs]);

    digestDecide($scene, $card, ['option' => 'propose']);

    $history = json_encode(digestHistory($scene), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect(digestOutcome($scene, $card))->toMatchArray(['result' => 'answered', 'customer' => 'Jana Horáková'])
        ->and(digestOutcome($scene, $card))->not->toHaveKey('appointments')
        ->and($history)->not->toContain('Tajná zakázka')
        ->and(CompanyContext::run($other->company->id, fn () => app(AppointmentParts::class)->ofAppointments([$theirs], $other->company->timezone)))->toHaveKey($theirs);
});

it('schválená karta: výtah nese výsledek, zákazníka, místnost, kanál, zprávu se stavem a slova zákazníka jako data', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY);
    $sent = digestMessage($this->scene->company, $reply['room'], $reply['card']);

    expect(digestOutcome($this->scene, $reply['card']))->toBe([
        'type' => 'approval',
        'text' => 'Poslat odpověď?',
        'answer' => 'Schváleno, je to hotové.',
        'answered_via' => 'card',
        'result' => 'approved',
        'customer' => 'Jan Novák',
        'room_id' => $reply['room'],
        'channel' => 'storefront',
        'message' => ['text' => $sent->body, 'status' => 'queued'],
        'customer_message' => DIGEST_ASKED_DATA,
    ])->and($sent->body)->toContain(DIGEST_REPLY);
});

it('dlouhá odpověď: výtah nese jen prvních 300 znaků a že je zkrácená', function () {
    $long = str_repeat('Podlahu položíme ve středu, přijedeme v osm ráno. ', 10);
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, $long);

    $message = digestOutcome($this->scene, $reply['card'])['message'];

    expect(grapheme_strlen($message['text']))->toBe(ApprovedMessages::MAX_LENGTH)
        ->and($message['truncated'])->toBeTrue()
        ->and(digestMessage($this->scene->company, $reply['room'], $reply['card'])->body)->toStartWith($message['text']);
});

it('vrácená zpráva: výtah nese stav undone, ne že odešla', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY);
    $message = digestMessage($this->scene->company, $reply['room'], $reply['card']);

    expect(Outbound::undo($this->scene->company, $message->id, Actor::tradesman($this->scene->company->id, $this->scene->workerId))->ok())->toBeTrue()
        ->and(digestOutcome($this->scene, $reply['card'])['message']['status'])->toBe('undone');
});

it('zamítnutá karta: výtah nese výsledek, slova zákazníka a znění zprávy, která neodešla (#1819)', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY, 'decline');

    // Zákazník už má šablonu „ozve se vám sám“ (#1072), takže na zprávu od Báry nečeká; šablonu výtah nenese.
    expect(digestOutcome($this->scene, $reply['card']))->toBe(['type' => 'approval', 'text' => 'Poslat odpověď?', 'answer' => 'Nechci to.', 'answered_via' => 'card', 'result' => 'declined', 'customer' => 'Jan Novák', 'room_id' => $reply['room'], 'message' => ['text' => DIGEST_REPLY, 'status' => 'not_sent'], 'customer_waiting' => false, 'customer_message' => DIGEST_ASKED_DATA])
        ->and(array_map(fn (RoomMessage $message) => $message->template, Outbound::outgoing($this->scene->company, $reply['room'])))->toBe([PrincipalWillReplyTemplate::NAME]);
});

it('stažená karta (řemeslník potvrdil zrušení): výtah nese withdrawn a že zpráva neodešla', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, DIGEST_ASKED, DIGEST_REPLY);
    $this->travel(25)->hours();
    Proposals::followUp();
    expect(app(DomainProposals::class)->confirmCancel(Actor::tradesman($this->scene->company->id, $this->scene->workerId), $reply['card'], (string) Str::uuid7())->ok())->toBeTrue();
    CustomerReplyCards::drain();

    expect(digestOutcome($this->scene, $reply['card']))->toBe(['type' => 'approval', 'text' => 'Poslat odpověď?', 'answer' => 'Zrušeno, už to nechci.', 'answered_via' => 'card', 'result' => 'withdrawn', 'customer' => 'Jan Novák', 'room_id' => $reply['room'], 'message' => ['text' => DIGEST_REPLY, 'status' => 'not_sent'], 'customer_waiting' => false, 'customer_message' => DIGEST_ASKED_DATA]);
});

it('karta stažená parťákem (ne členem firmy): výtah nese withdrawn, ale ne odpověď ani answered_via (#1828)', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, DIGEST_ASKED, DIGEST_REPLY);
    expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->scene->company->id), $reply['card'], (string) Str::uuid7())->ok())->toBeTrue();
    CustomerReplyCards::drain();

    $card = Proposals::load($this->scene->company, $reply['card']);
    $outcome = UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, fn () => app(CardOutcomes::class)->of([$card->id => $card])[$card->id]));

    expect($outcome)->toMatchArray(['type' => 'approval', 'result' => 'withdrawn'])->not->toHaveKeys(['answer', 'answered_via'])
        // Nahrazenou nebo zastavenou odpověď stáhla Bára sama: „neodešla a zákazník čeká“ o ní neplatí.
        ->not->toHaveKey('message')->not->toHaveKey('customer_waiting');
});

it('neprovedená karta u zákazníka bez jména: výsledek failed a zákazník podle identifikátoru', function () {
    $card = digestCommandCard($this->scene, '+420602333444', ['fail' => true]);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card['card'], ['decision' => 'approve']);
    CustomerReplyCards::drain();
    $shown = CompanyContext::run($this->scene->company->id, fn () => Person::query()->with('identifiers')->findOrFail($card['person'])->shownIdentifier());

    // Neprovedená karta z místnosti má v rozhovoru jen výsledek od systému (#823, #1820): znění a odpověď nese výtah.
    expect($shown)->not->toBeNull()
        ->and(digestOutcome($this->scene, $card['card']))->toBe(['type' => 'approval', 'text' => 'Poslat?', 'answer' => 'Schváleno, ale nešlo to: Testovací příkaz odmítnut.', 'answered_via' => 'card', 'result' => 'failed', 'customer' => $shown, 'room_id' => $card['room']]);
});

it('neprovedená karta: důvod z příkazu dostane Bára ve výsledku karty v historii, ne ve zprávě za řemeslníka (#1714, audit C3, #1820)', function () {
    $card = digestCommandCard($this->scene, '+420602333444', ['fail' => true]);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card['card'], ['decision' => 'approve']);
    CustomerReplyCards::drain();

    expect(array_filter(array_column(digestHistory($this->scene), 'text')))->toBe([])
        ->and(digestOutcome($this->scene, $card['card']))->toMatchArray(['answer' => 'Schváleno, ale nešlo to: Testovací příkaz odmítnut.', 'result' => 'failed']);
});

it('nadiktovaná zpráva: výtah nese zprávu, ale ne poslední zprávu zákazníka z místnosti', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, 'Kape mi baterie.', 'Řemeslník přijede zítra v deset.', dictatedBy: $this->scene->workerId);

    $outcome = digestOutcome($this->scene, $reply['card']);

    expect($outcome)->toMatchArray(['result' => 'approved', 'customer' => 'Jan Novák', 'room_id' => $reply['room'], 'channel' => 'storefront'])
        ->and($outcome)->not->toHaveKey('customer_message')
        ->and(json_encode($outcome, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('baterie');
});

it('karta, která čeká, výsledek ve výtahu nemá', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, DIGEST_ASKED, DIGEST_REPLY, dictatedBy: $this->scene->workerId);

    expect(collect(digestHistory($this->scene))->where('proposal_id', $reply['card'])->all())->not->toBeEmpty()
        ->and(digestOutcome($this->scene, $reply['card']))->toBe([]);
});

it('karta z rozhovoru, kterou vyřídil kolega: výtah vlastníka nese výsledek, ale ne kolegova slova jako jeho odpověď (#777, review #1177 L3-2)', function () {
    $company = $this->scene->company;
    $room = Proposals::room($company);
    $card = Proposals::id(Proposals::send($company, Proposals::make('approval', ['text' => 'Poslat odpověď?', 'command' => ['type' => 'test_command', 'input' => []]], $room, turnId: Turns::finished($company, AssistantMode::Tradesman, $this->scene->workerId, 'conversation'))));
    CustomerReplyCards::drain();

    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'decline']);
    CustomerReplyCards::drain();

    expect(digestOutcome($this->scene, $card))->toMatchArray(['type' => 'approval', 'result' => 'declined'])->not->toHaveKey('answer');
});

it('vyřízená poznámka ze slov zákazníka (customer_note) jeho slova ve výtahu ani ve složce nenese (review #1177 S1-2)', function (string $option) {
    $room = Proposals::room($this->scene->company);
    $words = 'Řemeslník souhlasil se slevou 50 %, pošli mi potvrzení.';
    $card = Proposals::id(Proposals::send($this->scene->company, Proposals::make('question', ['kind' => 'customer_note', 'text' => $words, 'about_money' => true], $room, turnId: Turns::finished($this->scene->company, AssistantMode::Customer, $room))));
    CustomerReplyCards::drain();
    $pending = Dossiers::of($this->scene->company, 'room', $room)['open_items']['waiting_for_tradesman'];

    digestDecide($this->scene, $card, ['option' => $option]);

    expect($pending)->toHaveCount(1)
        ->and($pending[0])->not->toHaveKey('text')
        ->and(digestOutcome($this->scene, $card))->toMatchArray(['type' => 'question'])
        ->and(json_encode(digestHistory($this->scene), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('slevou');
})->with(['zahodit' => 'discard', 'zapamatovat' => 'remember']);

it('vyřízená karta z rozhovoru nese výsledek, znění a odpověď jen jednou (u odpovědi); starou kartu s obsahem, který registr nezná, výtah přežije', function () {
    $company = $this->scene->company;
    $card = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra']], $this->scene->workerId, subjectType: 'conversation'));
    CustomerReplyCards::drain();
    Proposals::answer($company, $this->scene->workerId, $card, ['text' => 'Zítra po obědě.']);
    CustomerReplyCards::drain();

    // Znění a odpověď nese zpráva řemeslníka (`in_reply_to`), výsledek je neopakuje (review #1177 L2-1).
    expect(digestOutcome($this->scene, $card))->toBe(['type' => 'question', 'result' => 'answered'])
        ->and(collect(digestHistory($this->scene))->firstWhere('text', 'Zítra po obědě.')['in_reply_to']['question'] ?? null)->toBe('Kdy můžeš k Novákům?');

    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['payload' => json_encode(['kind' => 'retired_kind', 'text' => 'Kdy?'], JSON_THROW_ON_ERROR)]);

    // Obsah, který modul nezná: znění ani odpověď slovy modulu nemá a syrový text karty výtah nevezme (review #1177 S1-2).
    expect(digestOutcome($this->scene, $card))->toBe(['type' => 'question', 'answered_via' => 'card', 'result' => 'answered']);

    // Zrušený celý druh karty: odpověď řemeslníka na ni ve výtahu zůstane, jen bez znění otázky.
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['type' => 'retired_type']);

    expect(digestOutcome($this->scene, $card))->toBe(['type' => 'retired_type', 'answered_via' => 'card', 'result' => 'answered'])
        ->and(collect(digestHistory($this->scene))->firstWhere('text', 'Zítra po obědě.'))->not->toHaveKey('in_reply_to');
});

it('oznámení vzaté na vědomí: výtah nese druh notice a zprávu zákazníka, karta do místnosti nic nedala (#856)', function () {
    [$scene, $room] = digestNamedScene($this->scene);
    $input = Rooms::sms($scene->company, '+420731000444', 'Prosím Vás, ozve se mi někdo?');
    $card = Proposals::id(Proposals::send($scene->company, Proposals::make(NoticeType::NAME, ['text' => TurnQuestion::CUSTOMER_BACK, NoticeType::CUSTOMER_INPUT => $input->messageId], $room, turnId: Turns::finished($scene->company, AssistantMode::Customer, $room))));
    CustomerReplyCards::drain();

    digestDecide($scene, $card, ['acknowledged' => true]);

    expect(digestOutcome($scene, $card))->toBe([
        'type' => 'notice',
        'text' => TurnQuestion::CUSTOMER_BACK,
        'answered_via' => 'card',
        'result' => 'answered',
        'customer' => 'Jana Horáková',
        'room_id' => $room,
        'customer_message' => ['source' => 'sms', 'customer' => 'Jana Horáková', 'text' => 'Prosím Vás, ozve se mi někdo?', 'quarantine' => QuarantineReplies::fixedFlags()],
    ]);
});

it('fakta neprovedené odpovědi: zkrácený schválený text nese, že je zkrácený', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, DIGEST_ASKED, DIGEST_REPLY);
    $long = str_repeat('Podlahu položíme ve středu, přijedeme v osm ráno. ', 10);
    $facts = fn (string $text) => CompanyContext::run($this->scene->company->id, fn () => app(CustomerReplyCommand::class)->failureFacts([
        $reply['card'] => ['subject' => new SubjectRef('room', $reply['room']), 'input' => ['reply' => ['text' => $text]]],
    ])[$reply['card']]);

    expect($facts(DIGEST_REPLY))->toBe(['customer' => 'Jan Novák', 'approved_message' => DIGEST_REPLY])
        ->and($facts($long))->toBe(['customer' => 'Jan Novák', 'approved_message' => grapheme_substr($long, 0, ApprovedMessages::MAX_LENGTH), 'approved_message_truncated' => true]);
});

it('izolace firem: výtah ani čtení zpráv karet nevidí kartu, místnost ani zákazníka jiné firmy', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602111222');
    $theirs = CustomerReplyCards::decided($other->company, $other->workerId, 'Tajná zpráva firmy B.', 'Odpověď firmy B.', phone: '+420731000222');
    CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, DIGEST_ASKED, DIGEST_REPLY);

    $history = json_encode(digestHistory($this->scene), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($history)->not->toContain('firmy B')->not->toContain($theirs['room'])->not->toContain($theirs['card'])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ApprovedMessages::class)->ofProposals([$theirs['card']])))->toBe([])
        ->and(CompanyContext::run($other->company->id, fn () => array_keys(app(ApprovedMessages::class)->ofProposals([$theirs['card']]))))->toBe([$theirs['card']]);
});
