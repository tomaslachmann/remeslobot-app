<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\AgreementReasons\AgreementReasons;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Scénář 24 přílohy ADR 0051 (#2537, epik #2533): řemeslník Báře řekne „napiš Novákové“ proti vlastní dohodě „Novákové
 * sama nepiš“. Zakladatel 27. 12. 2026: „Ano, karta s touto větou (Recommended)“. Do etapy 2 Bára odmítla a jeho „ano“
 * nic nezměnilo; jednorázové „ano“ existovalo jen u zprávy po zrušení termínu (`AppointmentCustomerBansTest`).
 *
 * | Situace | Do etapy 2 | Od etapy 2 (#2537) |
 * |---|---|---|
 * | pokyn „napiš Novákové“ proti jeho vlastnímu zákazu | nic neodejde, karta nevznikne, Bára dostane odmítnutí | karta se zněním a větou o dohodě; nic neodešlo (HOTOVO) |
 * | řemeslník kartu schválí | (karta nebyla) | odejde právě tahle zpráva; dohoda platí dál, další pokyn dá zase kartu (HOTOVO) |
 * | řemeslník kartu odmítne | (karta nebyla) | nic neodejde |
 * | Bára chce Novákové napsat sama od sebe (kontrola řekne, že to řemeslník nechtěl) | odmítnutí se zněním dohody | stejně (DRŽÍ) |
 * | zákaz, který si vyžádala zákaznice („nepište mi“, scénář 25) | odmítnutí | stejně, pustit nejde (DRŽÍ); přijde-li až po kartě, schválení nic nepošle |
 * | „mluvím jen já“ nastavené po kartě | (karta nebyla) | schválení nic nepošle |
 */

uses(CleanDatabase::class);

const INSTRUCTED_BAN = 'Sama nezahajuj zprávy o ostatním.';

const INSTRUCTED_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky koupelny, ať to pan Hájek může nacenit.';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    // Kdyby zákaz neplatil, kontrola zprávy projde a zpráva odejde: test pak spadne na tvrzení, ne na skriptu modelu.
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, ReplyTurns::checkPasses());
    Rules::messagesDefault($this->scene->company);
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    Rules::id(Rules::agree($this->scene->company, 'never_initiate', 'person', $this->novakova['person'], Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Odmítnutí, které jmenuje dohodu Novákové; povolení pro celou firmu je přebité (přesnější vyhraje). */
function instructedRefusal(): string
{
    return TradesmanWriting::NEVER.sprintf(AgreementReasons::MET, implode(', ', [
        sprintf(AgreementReasons::ITEM, INSTRUCTED_BAN, 'Jana Nováková, +420 777 555 444'),
        sprintf(AgreementReasons::OVERRULED, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama.', 'celá firma'),
    ]));
}

/** Tah řemeslníka s pokynem; vrátí model. */
function instructedAsk(Appointments $scene, string $id = 'call_write'): FakeModel
{
    return TradesmanTurns::ask($scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => INSTRUCTED_TEXT], $id), Reply::withText('Paní Novákové podle naší dohody sama nepíšu. Mám poslat jen tuhle jednu zprávu?')]);
}

/** Řemeslník na kartu `$card` odpoví `$decision`; vrátí kartu po vyřízení. @param array<string, mixed> $card */
function instructedAnswer(Appointments $scene, array $card, string $decision): Proposal
{
    Proposals::answer($scene->company, $scene->workerId, $card['id'], ['decision' => $decision]);
    WriteCustomerScene::drain();

    return Proposals::load($scene->company, $card['id']);
}

it('scénář 24: pokyn „napiš Novákové“ proti vlastnímu zákazu dá kartu se zněním a větou o dohodě; schválení pustí jen tuhle zprávu a dohoda platí dál', function () {
    $first = instructedAsk($this->scene);
    WriteCustomerScene::drain();
    [$card] = WriteCustomerScene::cards($this->scene);
    $payload = json_decode((string) $card['payload'], true, flags: JSON_THROW_ON_ERROR);

    expect(ReplyTurns::results($first))->toBe([[CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková').sprintf(CustomerCard::RELEASED, INSTRUCTED_BAN), false]])
        ->and(WriteCustomerScene::cardText($card))->toBe('Komu: Jana Nováková, +420 777 555 444. Podle naší dohody „'.INSTRUCTED_BAN.'“ sama nepíšu. Mám poslat jen tuhle jednu zprávu?')
        ->and($payload['command']['input']['reply'][OwnTextReply::RELEASED])->toBeTrue()
        ->and($payload['command']['input']['reply']['text'])->toBe(INSTRUCTED_TEXT)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);

    $approved = instructedAnswer($this->scene, $card, 'approve');
    Outbound::dispatch('2026-11-09 10:30');

    expect($approved->outcome)->toBe(SettlementOutcome::Approved)
        ->and(array_map(fn ($message) => [$message->body, Outbound::message($this->scene->company, $message->id)->status], WriteCustomerScene::sent($this->scene)))->toBe([[INSTRUCTED_TEXT, OutboundStatus::Sent]]);

    // Dohoda platí dál: další pokyn zase jen kartu, nic samo neodejde.
    Outbound::at('2026-11-09 11:00');
    instructedAsk($this->scene, 'call_again');
    WriteCustomerScene::drain();

    expect(WriteCustomerScene::sent($this->scene))->toHaveCount(1)
        ->and(WriteCustomerScene::cards($this->scene))->toHaveCount(2)
        ->and(Rules::inEffect($this->scene->company, 'never_initiate', Rules::customer($this->novakova['person']))?->sentence)->toBe(INSTRUCTED_BAN);
})->group('agreements-kept');

it('scénář 24: odmítnutá karta nic nepošle', function () {
    instructedAsk($this->scene);
    WriteCustomerScene::drain();

    $declined = instructedAnswer($this->scene, WriteCustomerScene::cards($this->scene)[0], 'decline');
    Outbound::dispatch('2026-11-09 10:30');

    expect($declined->outcome)->toBe(SettlementOutcome::Declined)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->group('agreements-kept');

// DRŽÍ: zákaz pustí jen řemeslník, který zprávu sám chtěl. Kontrola tu řekne, že o zprávu neřekl.
it('scénář 24: zprávu z vlastní iniciativy Báry zákaz drží dál, karta nevznikne', function () {
    app(FakeModel::class)->answering(InitiatedMessageCheck::NAME, Reply::withText(json_encode(['checked' => [], InstructedMessageChannel::INSTRUCTED => false], JSON_THROW_ON_ERROR)));

    $model = instructedAsk($this->scene);
    WriteCustomerScene::drain();

    expect(ReplyTurns::results($model))->toBe([[instructedRefusal(), true]])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([])
        ->and(WriteCustomerScene::cards($this->scene))->toBe([]);
})->group('agreements-kept');

// DRŽÍ (scénář 25): zákaz, který si vyžádala zákaznice, řemeslníkovo „ano“ nepustí; „mluvím jen já“ karta taky ne.
it('scénář 25: zákaz kontaktu od zákaznice ani „mluvím jen já“, které přijdou po kartě, schválení nepustí', function (Closure $ban) {
    instructedAsk($this->scene);
    WriteCustomerScene::drain();
    [$card] = WriteCustomerScene::cards($this->scene);
    $ban($this->scene, $this->novakova['person']);

    $approved = instructedAnswer($this->scene, $card, 'approve');
    Outbound::dispatch('2026-11-09 10:30');

    expect($approved->outcome)->toBe(SettlementOutcome::Failed)
        ->and(WriteCustomerScene::sent($this->scene))->toBe([]);
})->with([
    'zákaz kontaktu' => [fn (Appointments $scene, string $person) => expect(CompanyActions::run($scene->company, new SetContactRefusal($person, true))->ok())->toBeTrue()],
    '„mluvím jen já“' => [fn (Appointments $scene, string $person) => Outbound::silent($scene->company, $person)],
])->group('agreements-kept');

it('scénář 25: se zákazem kontaktu od zákaznice Bára odmítne i na pokyn, karta nevznikne', function () {
    expect(CompanyActions::run($this->scene->company, new SetContactRefusal($this->novakova['person'], true))->ok())->toBeTrue();

    $model = instructedAsk($this->scene);
    WriteCustomerScene::drain();

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::REFUSED, true]])
        ->and(WriteCustomerScene::cards($this->scene))->toBe([]);
})->group('agreements-kept');
