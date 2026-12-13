<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Users\NamedMembers;

/*
 * Podpis první zprávy řemeslníka na kartě (#1591). Zakladatel 25. 11. 2026: „jen na pokyn nebo po souhlasu řemeslníka
 * na kartě, se jménem řemeslníka a firmy ve zprávě“; 13. 12. 2026: „Podpis viditelný na kartě (Doporučeno)“. Přes šev
 * tahu s falešným modelem (`draft_customer_message`), schválení karty a skutečného dispečera.
 *
 * | situace | chování |
 * |---|---|
 * | karta s návrhem Báry / diktát z místnosti člověku, kterému nikdo nepsal a který nenapsal | text karty končí „\n\nJan Hájek, Hájek podlahy“ a odejde přesně text karty |
 * | firma se jmenuje jako účet (OSVČ) / účet bez jména | „Jan Hájek“ / „Hájek podlahy“ |
 * | člověk už psal | bez podpisu |
 * | druhá zpráva (první mu odešla) | bez podpisu |
 * | nový návrh, který podpisem už končí | podpis se nezdvojí |
 * | zákazník napsal mezi kartou a schválením | odejde text karty i s podpisem, jak ho řemeslník viděl |
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-09 10:00');
    Queue::fake();
    $company = Companies::create('Hájek podlahy');
    $this->scene = Appointments::scene($company, workerId: NamedMembers::add($company, 'Jan Hájek', 'male', null)->id);
    $this->novakova = People::create($company, 'Jana Nováková', '+420777555444');
    signOffDrain();
});

const SIGN_OFF_DRAFT = 'Dnes přijdu asi o hodinu později.';

const SIGN_OFF_SIGNED = SIGN_OFF_DRAFT."\n\nJan Hájek, Hájek podlahy";

function signOffDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Řemeslník požádá o zprávu Novákové a Bára připraví kartu se vstupem `$input`.
 *
 * @param  array<string, mixed>  $input
 */
function signOffCard(mixed $test, array $input = ['name' => 'Jana Nováková', 'text' => SIGN_OFF_DRAFT]): void
{
    $call = fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['claims' => TradesmanTurns::saidClaims($test->scene), ...$input], id: 'call_draft');
    TradesmanTurns::ask($test->scene, 'Napiš Novákové, že přijdu později.', [$call, ReplyTurns::checkPasses(), Reply::withText('Máš to na kartě.')]);
    signOffDrain();
}

/** Text zprávy na poslední kartě, jak ho řemeslník vidí a schvaluje. */
function signOffShown(mixed $test): string
{
    $card = CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());

    return (string) ($card->payload['command']['input']['reply']['text'] ?? null);
}

/** Řemeslník schválí poslední kartu a dispečer zprávu odešle; vrátí odeslanou zprávu. */
function signOffApprove(mixed $test, string $at): RoomMessage
{
    $card = CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail());
    Proposals::answer($test->scene->company, $test->scene->workerId, $card->id, ['decision' => 'approve']);
    signOffDrain();
    Outbound::dispatch($at);

    return CompanyContext::run($test->scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->where('proposal_id', $card->id)->sole());
}

it('karta s návrhem Báry člověku, který nikdy nepsal: podpis je na kartě a odejde přesně text karty', function () {
    signOffCard($this);
    $shown = signOffShown($this);
    $sent = signOffApprove($this, '2026-11-09 10:02');

    expect($shown)->toBe(SIGN_OFF_SIGNED)
        ->and($sent)->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeFalse()->body->toBe($shown)
        ->and(array_column(Outbound::sms(), 'text', 'phone')['+420777555444'] ?? null)->toBe($shown);
});

it('diktát z místnosti člověka, který nikdy nepsal: podpis je na kartě', function () {
    $room = (string) CompanyActions::run($this->scene->company, new OpenPersonRoom($this->novakova))->data['room_id'];
    // Aplikace pošle místnost, ze které řemeslník diktuje, u jeho zprávy (`RoomDictationTest`); tady ji fake zná rovnou.
    BlindFake::knows($room, 'místnost, ze které řemeslník diktuje');
    signOffCard($this, ['room_id' => $room, 'text' => SIGN_OFF_DRAFT]);

    expect(signOffShown($this))->toBe(SIGN_OFF_SIGNED)
        ->and(signOffApprove($this, '2026-11-09 10:02')->body)->toBe(SIGN_OFF_SIGNED);
});

it('firma pojmenovaná jako účet (OSVČ) se vynechá, účet bez jména podepíše firma', function (string $company, ?string $name, string $signOff) {
    DB::connection(Connections::OWNER)->table('companies')->where('id', $this->scene->company->id)->update(['name' => $company]);
    DB::connection(Connections::OWNER)->table('users')->where('id', $this->scene->workerId)->update(['name' => $name]);
    signOffCard($this);

    expect(signOffShown($this))->toBe(SIGN_OFF_DRAFT."\n\n".$signOff);
})->with([
    'OSVČ' => ['Jan Hájek', 'Jan Hájek', 'Jan Hájek'],
    'účet bez jména' => ['Hájek podlahy', null, 'Hájek podlahy'],
    'firma podobná, ne stejná' => ['Jan Hájek s.r.o.', 'Jan Hájek', 'Jan Hájek, Jan Hájek s.r.o.'],
]);

it('člověk, který už psal, dostane kartu bez podpisu', function () {
    Rooms::sms($this->scene->company, '+420777555444', 'Kdy dorazíte?');
    signOffDrain();
    signOffCard($this);

    expect(signOffShown($this))->toBe(SIGN_OFF_DRAFT);
});

it('druhá zpráva už podpis nenese', function () {
    signOffCard($this);
    signOffApprove($this, '2026-11-09 10:02');
    signOffCard($this, ['name' => 'Jana Nováková', 'text' => 'A ještě vezmu lištu.']);

    expect(signOffShown($this))->toBe('A ještě vezmu lištu.')
        ->and(signOffApprove($this, '2026-11-09 10:04')->body)->toBe('A ještě vezmu lištu.');
});

it('nový návrh, který podpisem už končí, ho nezdvojí', function () {
    signOffCard($this, ['name' => 'Jana Nováková', 'text' => SIGN_OFF_SIGNED]);

    expect(signOffShown($this))->toBe(SIGN_OFF_SIGNED);
});

it('zákazník napsal mezi kartou a schválením: odejde text karty i s podpisem', function () {
    signOffCard($this);
    $room = CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::roomIdOfPerson($this->novakova));
    $wrote = Rooms::sms($this->scene->company, '+420777555444', 'Dobrý den, kdo jste?');
    signOffDrain();

    expect($wrote->roomId)->toBe($room)
        ->and(signOffApprove($this, '2026-11-09 10:02')->body)->toBe(SIGN_OFF_SIGNED);
});
