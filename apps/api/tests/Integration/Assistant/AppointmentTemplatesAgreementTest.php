<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Confirmations\AppointmentConfirmedTemplate;
use App\Domain\Appointments\DayBefore\TomorrowConfirmTemplate;
use App\Domain\Appointments\Releases\ApologyNoSlotsTemplate;
use App\Domain\Appointments\Releases\ApologyTwoSlotsTemplate;
use App\Domain\Appointments\Releases\UnconfirmedTwoSlotsTemplate;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Waiting\StillConfirmingTemplate;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\SendAt;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Rules;

/*
 * Každou šablonu o termínu, kterou Bára pošle z myšlení, řídí dohoda o termínech (#56, zakladatel 25. 12. 2026: „i neutralni
 * sablony ma ridit dohoda - pouze ma zapnute defaultne, ze uze bara sama“, „vsechny akce jsou rizene dohodou“). Skutečné
 * dohody (žádné `GrantedAreas`): firma má výchozí dohody jako po registraci. Šev tahu Hlídače s fake modelem, skutečná
 * fronta odchozích zpráv s hodinami databáze. „Teď“ je pondělí 9. 11. 2026 10:00.
 *
 * | Dohoda | Každá ze sedmi šablon |
 * |---|---|
 * | výchozí „o termínech jednej sama“ | odejde a řemeslník dostane jedno oznámení s textem zprávy |
 * | k tomu „o zprávách o termínech, které píšeš sama, mi nedávej vědět“ | odejde, oznámení ne |
 * | „u termínů se zeptej“ | jen karta s textem; po schválení odejde |
 * | „nezahajuj zprávy o termínech“ | nic: ani zpráva, ani karta |
 *
 * | Připomenutí zítřka | Výsledek |
 * |---|---|
 * | „ve všem se zeptej“, „zeptej se“ jen u tohohle zákazníka | karta |
 * | „zeptej se“ jen u jiného zákazníka | odejde samo |
 * | schválené v noci na ráno, řemeslník mezitím zprávy o termínech zakáže | ráno neodejde |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    // Výchozí dohody dřív než změny: verze, která v tutéž chvíli vznikla i skončila, neprojde.
    Outbound::at('2026-11-09 09:55');
    $this->scene = Appointments::scene();
    $this->agreed = QuoteFollowUps::defaults($this->scene->company);
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Podržení po uplynutí lhůty (úterý 12:00) na potvrzení: časovače a konzument, který termín podle dohody uvolní. */
function agreementDeadlinePassed(): void
{
    Outbound::at('2026-11-10 12:01');
    Appointments::timers();
    Appointments::timers();
    app(EventConsumers::class)->run();
}

/**
 * Šablony o termínech z myšlení a termín, ke kterému každá sedí.
 *
 * @return array<string, array{string, Closure(Appointments): string}>
 */
function appointmentTemplates(): array
{
    $expired = function (Appointments $scene): string {
        $id = $scene->held($scene->customer(), Appointments::slot('2026-11-12 08:00'));
        agreementDeadlinePassed();

        return $id;
    };

    return [
        'připomenutí zítřka' => [TomorrowConfirmTemplate::NAME, fn (Appointments $scene) => $scene->agreed(Appointments::slot('2026-11-10 09:00'))],
        'potvrzený termín' => [AppointmentConfirmedTemplate::NAME, fn (Appointments $scene) => $scene->agreed(Appointments::slot('2026-11-11 09:00'))],
        '„ozvu se do …“' => [StillConfirmingTemplate::NAME, fn (Appointments $scene) => $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'))],
        'připomínka nepotvrzeného termínu' => [ReminderTemplate::NAME, function (Appointments $scene): string {
            $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
            Outbound::at('2026-11-10 09:00');

            return $id;
        }],
        'omluva se dvěma časy' => [ApologyTwoSlotsTemplate::NAME, $expired],
        'omluva bez časů' => [ApologyNoSlotsTemplate::NAME, function (Appointments $scene) use ($expired): string {
            $id = $expired($scene);
            // Slib „ozve se vám“ smí odejít, jen když u řemeslníka čeká otázka.
            Proposals::question($scene->company, WatcherThoughts::room($scene));

            return $id;
        }],
        'nepotvrzený termín a dva časy' => [UnconfirmedTwoSlotsTemplate::NAME, function (Appointments $scene): string {
            $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-13 08:00'));
            agreementDeadlinePassed();

            return $id;
        }],
    ];
}

/**
 * O minutu později řemeslník změní dohody (`$change`) a po další minutě myslící tah pošle šablonu `$template` k termínu
 * `$appointment`; vrátí model a karty a oznámení, které tah založil.
 *
 * @param  (Closure(): mixed)|null  $change
 * @return array{FakeModel, list<Proposal>}
 */
function agreementThought(Appointments $scene, string $template, string $appointment, ?Closure $change = null): array
{
    if ($change !== null) {
        agreementMinuteLater();
        $change();
        agreementMinuteLater();
    }
    $before = array_map(fn (Proposal $proposal) => $proposal->id, Outbound::proposals($scene->company));
    WatcherThoughts::cue($scene);
    $model = WatcherThoughts::think($scene, Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => $template, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_template'));

    return [$model, array_values(array_filter(Outbound::proposals($scene->company), fn (Proposal $proposal) => ! in_array($proposal->id, $before, true)))];
}

function agreementMinuteLater(): void
{
    Outbound::at(now('Europe/Prague')->addMinute()->format('Y-m-d H:i'));
}

/** @return list<RoomMessage> zprávy ze šablony `$template` v místnosti zákazníka */
function agreementSent(Appointments $scene, string $template): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, WatcherThoughts::room($scene)), fn (RoomMessage $message) => $message->template === $template));
}

/** Frontu odchozích zpráv zpracuje plánovač o minutu později; stav jediné zprávy ze šablony `$template`. */
function agreementDelivered(Appointments $scene, string $template): OutboundStatus
{
    $messages = agreementSent($scene, $template);
    expect($messages)->toHaveCount(1);
    agreementMinuteLater();
    Outbound::dispatch();

    return Outbound::message($scene->company, $messages[0]->id)->status;
}

/** Řemeslník scény kartu se zprávou schválí, s `$morning` volbou „Ráno v …“. */
function agreementApproved(Appointments $scene, bool $morning = false): void
{
    $card = QuoteFollowUps::card($scene->company);
    Proposals::answer($scene->company, $scene->workerId, $card->id, SendAt::chosen($scene->company, $card->id, $morning));
    Turns::drainEvents();
}

it('výchozí dohoda: šablona o termínu odejde bez ptaní a řemeslník dostane jedno oznámení s jejím textem', function (string $template, Closure $prepare) {
    [, $cards] = agreementThought($this->scene, $template, $prepare($this->scene));
    [$message] = agreementSent($this->scene, $template);

    expect(array_map(fn (Proposal $card) => $card->type, $cards))->toBe(['notice'])
        ->and($cards[0]->payload['text'])->toContain($message->body)
        ->and(agreementDelivered($this->scene, $template))->toBe(OutboundStatus::Sent);
})->with(appointmentTemplates());

it('„o zprávách o termínech, které píšeš sama, mi nedávej vědět“: šablona odejde a oznámení řemeslník nedostane', function (string $template, Closure $prepare) {
    $appointment = $prepare($this->scene);

    [, $cards] = agreementThought($this->scene, $template, $appointment, fn () => Rules::agreeInitiatedNotify($this->scene->company, 'log', 'appointments'));

    expect($cards)->toBe([])
        ->and(agreementDelivered($this->scene, $template))->toBe(OutboundStatus::Sent);
})->with(appointmentTemplates());

it('„u termínů se zeptej“: šablona čeká na kartě, zákazník nic nedostane a po schválení odejde', function (string $template, Closure $prepare) {
    $appointment = $prepare($this->scene);

    [, $cards] = agreementThought($this->scene, $template, $appointment, fn () => QuoteFollowUps::agree($this->scene->company, $this->agreed, ['appointments' => 'ask']));
    $before = agreementSent($this->scene, $template);
    agreementApproved($this->scene);

    expect(array_map(fn (Proposal $card) => [$card->type, $card->payload['command']['input']['reply']['template'] ?? null], $cards))->toBe([['approval', $template]])
        ->and($before)->toBe([])
        ->and(agreementDelivered($this->scene, $template))->toBe(OutboundStatus::Sent);
})->with(appointmentTemplates());

it('zákaz zahajovat zprávy o termínech: šablona neodejde a karta nevznikne', function (string $template, Closure $prepare) {
    $appointment = $prepare($this->scene);

    [$model, $cards] = agreementThought($this->scene, $template, $appointment, fn () => Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'appointments'])));

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TemplateGuards::AGREEMENT, 'Sama nezahajuj zprávy o termínech.'), true])
        ->and($cards)->toBe([])
        ->and(agreementSent($this->scene, $template))->toBe([]);
})->with(appointmentTemplates());

it('připomenutí zítřka: rozhoduje dohoda, která platí pro tohohle zákazníka', function (Closure $agree, string $card) {
    $appointment = $this->scene->agreed(Appointments::slot('2026-11-10 09:00'));

    [, $cards] = agreementThought($this->scene, TomorrowConfirmTemplate::NAME, $appointment, fn () => Rules::id($agree($this->scene)));

    expect(array_map(fn (Proposal $proposal) => $proposal->type, $cards))->toBe([$card])
        ->and(agreementSent($this->scene, TomorrowConfirmTemplate::NAME))->toHaveCount($card === 'notice' ? 1 : 0);
})->with([
    '„ve všem se zeptej“' => [fn (Appointments $scene) => Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask']), 'approval'],
    '„zeptej se“ u tohohle zákazníka' => [fn (Appointments $scene) => Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']), 'approval'],
    '„zeptej se“ u jiného zákazníka' => [fn (Appointments $scene) => Rules::agree($scene->company, 'autonomy', 'person', $scene->otherCustomer()->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']), 'notice'],
]);

// Zakladatel 17. 12. 2026: zákaz dohody zastaví i schválenou zprávu čekající ve frontě.
it('připomenutí termínu schválené v noci na ráno: když řemeslník mezitím zprávy o termínech zakáže, neodejde', function () {
    $scene = $this->scene;
    $appointment = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    agreementThought($scene, TomorrowConfirmTemplate::NAME, $appointment, fn () => QuoteFollowUps::agree($scene->company, $this->agreed, ['appointments' => 'ask']));
    Outbound::at('2026-11-09 23:00');
    agreementApproved($scene, morning: true);
    [$queued] = agreementSent($scene, TomorrowConfirmTemplate::NAME);
    Outbound::at('2026-11-09 23:10');
    Rules::id(Rules::agree($scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'appointments']));
    Outbound::dispatch('2026-11-10 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($scene->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe(ClaimMessage::AGREEMENT_FORBIDS);
});
