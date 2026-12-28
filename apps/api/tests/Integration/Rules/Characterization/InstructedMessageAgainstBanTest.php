<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Tools\AgreementReasons\AgreementReasons;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Rules;

/*
 * Charakterizace dnešního chování (#2536, epik #2533; scénář 24 přílohy ADR 0051): řemeslník Báře řekne „napiš
 * Novákové“ proti vlastní dohodě „Novákové sama nepiš“. První odmítnutí drží i `WriteCustomerApprovalTest` („zákaz
 * kontaktu, „nikdy nezahajuj“ a „mluvím jen já“…“); jednorázové „ano“ dnes existuje jen u zprávy po zrušení termínu
 * (`AppointmentCustomerBansTest`).
 *
 * | Situace | Dnes | Cíl | Etapa |
 * |---|---|---|---|
 * | pokyn „napiš Novákové“ proti jeho vlastnímu zákazu | nic neodejde, karta nevznikne, Bára dostane odmítnutí se zněním dohody (do etapy 2 bez něj) | `deny(releasable)`: Bára dohodu řekne (HOTOVO) | 2 (#2537) |
 * | řemeslník na to řekne „ano, napiš jí“ a Bára to zkusí znovu | zase odmítnuto, nic neodejde: jeho „ano“ zprávu nepustí | „ano“ pustí tuhle jednu zprávu (`one_message`) | 2 (#2537) |
 */

uses(CleanDatabase::class);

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

// Od etapy 2 (#2537): odmítnutí jmenuje dohodu, která zprávu drží, ať ji Bára řemeslníkovi řekne.
// DNES, změní etapa 2 (#2537): zákaz řemeslníka dnes na pokyn pustit nejde, jeho „ano“ nic nezmění.
it('scénář 24: pokyn „napiš Novákové“ proti vlastnímu zákazu Bára odmítne se zněním dohody a jeho „ano, napiš jí“ zprávu nepustí', function () {
    $write = WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => INSTRUCTED_TEXT]);

    $first = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [$write, Reply::withText('Paní Novákové podle naší dohody sama nepíšu. Mám jí i tak napsat?')]);
    $second = TradesmanTurns::ask($this->scene, 'Ano, napiš jí.', [WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => INSTRUCTED_TEXT], 'call_again'), Reply::withText('Nejde to, platí naše dohoda.')]);
    WriteCustomerScene::drain();

    $refused = TradesmanWriting::NEVER.sprintf(AgreementReasons::MET, implode(', ', [
        sprintf(AgreementReasons::ITEM, 'Sama nezahajuj zprávy o ostatním.', 'Jana Nováková, +420 777 555 444'),
        // Zákaz u Novákové je přesnější než povolení pro celou firmu o téže oblasti (#2537, „přesnější vyhraje“).
        sprintf(AgreementReasons::OVERRULED, 'Ve věcech o zprávách zákazníkům vlastními slovy a o potvrzení přijetí jejich zpráv jednej sama.', 'celá firma'),
    ]));
    expect(ReplyTurns::results($first))->toBe([[$refused, true]])
        ->and(ReplyTurns::results($second))->toBe([[$refused, true]])
        ->and(WriteCustomerScene::sent($this->scene))->toBe([])
        ->and(WriteCustomerScene::cards($this->scene))->toBe([]);
})->group('agreements-today');
