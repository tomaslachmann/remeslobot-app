<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\RefuseContact\RefuseContactTool;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Kontaktní osoba v místnosti zákazníka (#137) přes šev tahu s fake modelem a výchozími dohodami firmy, se kterými
 * by odpověď s fakturou zákazníkovi odešla rovnou. Pojistku rozhodl vedoucí kanálů 22. 12. 2026, zakladatel může změnit.
 *
 * | Kdo píše | Výsledek |
 * |---|---|
 * | zákazník sám | tah s modelem, částka jeho faktury odejde rovnou |
 * | kontaktní osoba | model se nezavolá; ona šablonu předání na své číslo, řemeslník předání s její zprávou |
 * | kontaktní osoba „nepište mi“ | zákaz se nezapíše zákazníkovi ani jí |
 * | zákazník i ona v jedné dávce, v obou pořadích | model se nezavolá, řemeslník předání |
 * | zákazník po její vyřízené zprávě | tah s modelem jako dřív |
 * | navazující tah na její zprávu | model se nezavolá, nic neodejde, řemeslník předání |
 * | naposledy psala ona, řemeslník pošle fakturu | faktura jde zákazníkovi, i když on sám ještě nenapsal |
 * | totéž, řemeslník potvrdí termín | potvrzení jde zákazníkovi na zapsaný kontakt |
 */

uses(CleanDatabase::class);

const CONTACT_TURN_CUSTOMER = '777123456';

const CONTACT_TURN_PHONE = '+420602111222';

const CONTACT_TURN_AMOUNT = '15 130';

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Rules::id(CompanyActions::run($this->scene->company, $agreement, actor: $this->scene->tradesman()));
    }
    // Faktura zákazníka je u jiné zakázky, než ke které patří kontaktní osoba.
    $this->invoice = DocumentDrafts::create($this->scene->company, job: Jobs::create($this->scene->company, $this->scene->customerId));
    GoldenDocuments::billedBuyer($this->scene->company, $this->invoice);
    GoldenDocuments::issue($this->scene->company, $this->invoice, CreditNotes::INVOICE);
    BlindFake::knows($this->invoice, 'doklad z přípravy testu; v rozhovoru je z get_job_details nebo list_documents_without_job');
    $this->contact = People::create($this->scene->company, 'Jana Nováková', CONTACT_TURN_PHONE, roles: []);
    expect(Jobs::run($this->scene->company, new AddJobContact($this->scene->jobId, $this->contact))->ok())->toBeTrue();
    app(EventConsumers::class)->run();

    // Odpověď modelu, která by zákazníkovi řekla částku jeho faktury.
    $this->amount = fn (): array => [ReplyTurns::call('Dobrý den. {claim:1}', [['kind' => 'invoice', 'invoice_id' => $this->invoice]]), ReplyTurns::checkPasses()];
    // `$phone` napíše a proběhne tah; vrátí [model, místnost, ID zprávy].
    $this->ask = function (string $phone, string $body, array $replies): array {
        $received = Rooms::sms($this->scene->company, $phone, $body);
        $model = FakeModel::swap($replies);
        Turns::run($this->scene->company, (string) $received->roomId);

        return [$model, (string) $received->roomId, (string) $received->messageId];
    };
    $this->bodies = fn (string $room): array => array_column(Turns::outbound($this->scene->company, $room), 'body');
    $this->lastTurn = fn (): object => array_last(Turns::all($this->scene->company));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('zákazníkovi se nic nemění: na svou fakturu dostane částku rovnou, i po vyřízené zprávě kontaktní osoby', function (bool $contactBefore) {
    if ($contactBefore) {
        ($this->ask)(CONTACT_TURN_PHONE, 'Klíče jsou u sousedky.', []);
    }

    [$model, $room] = ($this->ask)(CONTACT_TURN_CUSTOMER, 'Kolik mám zaplatit za tu fakturu?', ($this->amount)());

    // S kontaktní osobou vyřídil první zprávu zákazníka ze scény už její tah.
    expect($model->prompts())->not->toBe([])
        ->and(($this->lastTurn)()->fallback_reason)->toBeNull()
        ->and(array_last(($this->bodies)($room)))->toContain(CONTACT_TURN_AMOUNT);
})->with(['jen zákazník' => false, 'před ním psala kontaktní osoba' => true]);

it('kontaktní osobě nejde částka zákazníkovy faktury: model se nezavolá, ona dostane šablonu na své číslo a řemeslník předání', function () {
    [, $room] = ($this->ask)(CONTACT_TURN_CUSTOMER, 'Kolik mám zaplatit za tu fakturu?', ($this->amount)());
    $before = count(($this->bodies)($room));

    [$model, $contactRoom, $message] = ($this->ask)(CONTACT_TURN_PHONE, 'A kolik máme zaplatit?', ($this->amount)());
    $turn = ($this->lastTurn)();
    $sent = array_slice(Outbound::outgoing($this->scene->company, $room), $before);

    expect($contactRoom)->toBe($room)
        ->and($model->prompts())->toBe([])
        ->and($turn->state)->toBe('done')
        ->and($turn->last_input_id)->toBe($message)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0]->body)->toEndWith(ReplyTurns::HANDOFF_TEXT)->not->toContain(CONTACT_TURN_AMOUNT)
        ->and($sent[0]->reply_to_id)->toBe($message)
        ->and(Turns::handoffs($this->scene->company))->toEqual([Turns::handoff($turn, 'contact_person', customerNotified: true)]);
    Outbound::dispatch('2026-11-09 10:05');
    expect(array_last(Outbound::sms())['phone'])->toBe(CONTACT_TURN_PHONE);
});

it('„nepište mi“ od kontaktní osoby se nezapíše zákazníkovi ani jí', function () {
    ($this->ask)(CONTACT_TURN_CUSTOMER, 'Kolik mám zaplatit za tu fakturu?', ($this->amount)());

    [$model] = ($this->ask)(CONTACT_TURN_PHONE, 'Už mi prosím nepište.', [Reply::withToolCall(RefuseContactTool::NAME, ['refused' => true], id: 'call_refuse'), Reply::withText('Rozumím.'), ReplyTurns::forcedFails()]);
    $refused = CompanyContext::run($this->scene->company->id, fn () => Person::query()->whereKey([$this->scene->customerId, $this->contact])->where('contact_refused', true)->count());

    expect($model->prompts())->toBe([])
        ->and($refused)->toBe(0)
        ->and(array_column(array_column(Turns::handoffs($this->scene->company), 'payload'), 'reason'))->toBe(['contact_person']);
});

it('zprávy zákazníka i kontaktní osoby v jedné dávce model nedostane', function (array $phones) {
    foreach ($phones as $phone) {
        $received = Rooms::sms($this->scene->company, $phone, 'Kolik máme zaplatit?');
    }
    $model = FakeModel::swap(($this->amount)());

    Turns::run($this->scene->company, (string) $received->roomId);

    expect($model->prompts())->toBe([])
        ->and(implode(' ', ($this->bodies)((string) $received->roomId)))->not->toContain(CONTACT_TURN_AMOUNT)
        ->and(Turns::handoffs($this->scene->company))->toEqual([Turns::handoff(($this->lastTurn)(), 'contact_person', customerNotified: true)]);
})->with(['poslední ona' => [[CONTACT_TURN_CUSTOMER, CONTACT_TURN_PHONE]], 'poslední zákazník' => [[CONTACT_TURN_PHONE, CONTACT_TURN_CUSTOMER]]]);

it('navazující tah na zprávu kontaktní osoby model nezavolá: nic jí neodejde a řemeslník to ví z předání', function () {
    [, $room] = ($this->ask)(CONTACT_TURN_PHONE, 'Kolik máme zaplatit?', []);
    $handoff = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('subject_id', $room)->where('type', 'question')->value('id'));
    $before = ($this->bodies)($room);
    FollowUpTurns::close($this->scene, $handoff, said: 'Řekni jí částku z faktury.');

    $model = FollowUpTurns::run(FollowUpTurns::job(), ($this->amount)());
    [$turn] = FollowUpTurns::turns($this->scene->company);

    expect($model->prompts())->toBe([])
        ->and(($this->bodies)($room))->toBe($before)
        ->and(Turns::handoffs($this->scene->company))->toHaveCount(2)
        ->and(array_last(Turns::handoffs($this->scene->company)))->toEqual(Turns::handoff($turn, 'contact_person', customerNotified: false));
});

it('faktura poslaná po SMS kontaktní osoby jde zákazníkovi, ne jí', function (bool $customerWrote) {
    $company = $this->scene->company;
    if (! $customerWrote) {
        // Zákazníka zapsal řemeslník, do jeho místnosti píše jen kontaktní osoba.
        DB::connection(Connections::OWNER)->table('room_messages')->delete();
    }
    ($this->ask)(CONTACT_TURN_PHONE, 'Klíče jsou u sousedky.', []);
    $document = DocumentDrafts::load($company, $this->invoice);

    $sent = app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($company), $document, 'sms', IssuedMessageKey::of($document), false);
    Outbound::dispatch('2026-11-09 10:05');

    expect($sent->channel)->toBe('sms')
        ->and(array_column(Outbound::sms(), 'phone'))->toBe([CONTACT_TURN_PHONE, '+420'.CONTACT_TURN_CUSTOMER])
        ->and(Outbound::sms()[1]['text'])->toContain('faktur');
})->with(['zákazník už psal' => true, 'zákazník ještě nenapsal' => false]);

it('potvrzení termínu po SMS kontaktní osoby jde zákazníkovi, který sám nenapsal, na zapsaný kontakt', function () {
    DB::connection(Connections::OWNER)->table('room_messages')->delete();
    ($this->ask)(CONTACT_TURN_PHONE, 'Klíče jsou u sousedky.', []);
    $id = $this->scene->held($this->scene->assistant(), Appointments::slot('2026-11-12 11:00'));
    Appointments::ok($this->scene->confirm($this->scene->tradesman(), $id));
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-09 10:05');

    expect(array_column(Outbound::sms(), 'phone'))->toBe([CONTACT_TURN_PHONE, '+420'.CONTACT_TURN_CUSTOMER]);
});
