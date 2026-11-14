<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\PaidRecheck;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;

/*
 * Oznámení AI (ADR 0033) přes skutečného dispečera (`ClaimMessage`): první zpráva parťáka
 * v každém kanálu místnosti začíná oznámením, i když v jiném kanálu už zákazníkovi něco došlo.
 * Eval ho nehlídá (#174): text modelu zákazník nedostane, oznámení přidává kód.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

const DISCLOSED_HANDOFF = 'Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.';

const PLAIN_HANDOFF = 'Tohle vám řekne řemeslník sám, napíšu mu to.';

it('po doručené SMS nese oznámení AI první e-mail, další e-mail už ne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $reply = fn (string $input) => Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $input));

    $sms = $reply($customer['input']);
    Outbound::dispatch('2026-11-03 10:02');
    $firstEmail = $reply(Outbound::write($a, $customer, 'email'));
    Outbound::dispatch('2026-11-03 10:04');
    $secondEmail = $reply(Outbound::write($a, $customer, 'email'));
    Outbound::dispatch('2026-11-03 10:06');

    $sent = fn (RoomMessage $message) => Outbound::message($a, $message->id);
    expect(array_map(fn (RoomMessage $message) => [$message->channel, $message->status, $message->ai_disclosure, $message->body], array_map($sent, [$sms, $firstEmail, $secondEmail])))->toBe([
        ['sms', OutboundStatus::Sent, true, DISCLOSED_HANDOFF],
        ['email', OutboundStatus::Sent, true, DISCLOSED_HANDOFF],
        ['email', OutboundStatus::Sent, false, PLAIN_HANDOFF],
    ]);
});

it('první připomínka termínu pozdraví jen představením, ne ještě svým textem', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');

    $reminder = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::appointmentReminder('2026-11-05 12:00'), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $reminder->id))
        ->status->toBe(OutboundStatus::Sent)
        ->ai_disclosure->toBeTrue()
        ->body->toStartWith('Dobrý den, jsem Bára, AI asistentka řemeslníka. Připomínám nabídnutý termín ')
        ->and(substr_count(Outbound::message($a, $reminder->id)->body, 'Dobrý den'))->toBe(1);
});

it('připomínka bez představení začíná nové téma pozdravem, odpověď v rozhovoru ho nedostane', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $first = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');
    $reply = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    $reminder = Outbound::queued($a, Outbound::send($a, $customer['room'], Outbound::appointmentReminder('2026-11-05 12:00'), InitiatedBy::Assistant));

    Outbound::dispatch('2026-11-03 10:04');

    expect(Outbound::message($a, $first->id)->ai_disclosure)->toBeTrue()
        ->and(Outbound::message($a, $reply->id)->body)->toBe(PLAIN_HANDOFF)
        ->and(Outbound::message($a, $reminder->id))
        ->status->toBe(OutboundStatus::Sent)
        ->ai_disclosure->toBeFalse()
        ->body->toBe('Dobrý den. Připomínám nabídnutý termín pondělí 9. 11. v 9:00. Hodí se vám? Potvrďte ho prosím, ať ho můžu držet.');
});

/*
 * Dvě zprávy kanálu těsně po sobě (#756 A4, rozhodnutí zakladatele 14. 11. 2026): zatímco se první
 * zpráva parťáka odesílá, druhá počká ve frontě a o oznámení se rozhodne až po výsledku první.
 * Kanálem je e-mail s testovacím poskytovatelem. Souběžný worker je druhý běh dispečera nad
 * čekající zprávou uvnitř odesílání té první; zprávy jsou zařazené o 10 s po sobě, ať plánovač
 * bere první tu dřívější.
 */

/**
 * Zatímco poskytovatel přebírá první odesílanou zprávu, souběžný worker zkusí odeslat zprávu
 * `$other` (ani jedna ještě nedošla). Odesílaná zpráva u poskytovatele dopadne `$outcome`.
 * Vrátí stav `$other` hned po souběžném pokusu.
 *
 * @return Closure(): ?OutboundStatus
 */
function disclosureRace(Company $company, string $other, string $outcome = 'sent'): Closure
{
    $seen = null;
    TestTransport::$sending = function () use ($company, $other, $outcome, &$seen): string {
        TestTransport::$sending = null;
        app(Dispatcher::class)->dispatchQueued($company->id, $other);
        $seen = Outbound::message($company, $other)->status;

        return $outcome;
    };

    return function () use (&$seen): ?OutboundStatus {
        return $seen;
    };
}

it('dvě zprávy Báry těsně po sobě, první doručená: oznámení nese jen první, druhá počká, než první odejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    $first = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::at('2026-11-03 10:00:10');
    $second = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    $whileFirst = disclosureRace($a, $second->id);

    Outbound::dispatch('2026-11-03 10:02');

    expect($whileFirst())->toBe(OutboundStatus::Queued)
        ->and(array_map(fn (OutgoingMessage $sent) => [$sent->messageId, $sent->body], TestTransport::$sent))->toBe([
            [$first->id, DISCLOSED_HANDOFF],
            [$second->id, PLAIN_HANDOFF],
        ])
        ->and(Outbound::message($a, $second->id))->status->toBe(OutboundStatus::Sent)->ai_disclosure->toBeFalse();
});

it('první skončí neodeslaná nebo nejistá: oznámení nese druhá, která odejde, nikdy žádná bez něj', function (string $outcome, OutboundStatus $status) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    $first = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::at('2026-11-03 10:00:10');
    $second = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    $whileFirst = disclosureRace($a, $second->id, $outcome);

    Outbound::dispatch('2026-11-03 10:02');

    expect($whileFirst())->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $first->id)->status)->toBe($status)
        ->and(Outbound::message($a, $second->id))
        ->status->toBe(OutboundStatus::Sent)
        ->ai_disclosure->toBeTrue()
        ->body->toBe(DISCLOSED_HANDOFF);
})->with([
    'neodešla (failed)' => ['failed', OutboundStatus::Failed],
    'neví se, jestli došla (unknown)' => ['timeout', OutboundStatus::Unknown],
]);

it('první stažená před odesláním: oznámení nese další zpráva, která odejde', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    $reminder = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    PaidRecheck::$paid = [$reminder->id];
    Outbound::dispatch('2026-11-03 10:02');
    Outbound::at('2026-11-03 10:03');
    $reply = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));

    Outbound::dispatch('2026-11-03 10:05');

    expect(Outbound::message($a, $reminder->id))->status->toBe(OutboundStatus::Withdrawn)->ai_disclosure->toBeFalse()
        ->and(Outbound::message($a, $reply->id))->status->toBe(OutboundStatus::Sent)->body->toBe(DISCLOSED_HANDOFF);
});

it('zpráva, kterou řemeslník napsal sám, oznámení nenese a na odesílanou zprávu Báry nečeká', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    $reply = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::at('2026-11-03 10:00:10');
    $own = Outbound::queued($a, app(TradesmanMessages::class)->write(Outbound::tradesman($a), $customer['room'], 'Zítra v osm jsem u vás.', 'email', 'own-1'));
    $whileReply = disclosureRace($a, $own->id);

    Outbound::dispatch('2026-11-03 10:02');

    expect($whileReply())->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $own->id))->ai_disclosure->toBeFalse()->body->toBe('Zítra v osm jsem u vás.')
        ->and(Outbound::message($a, $reply->id))->body->toBe(DISCLOSED_HANDOFF);
});

it('worker po převzetí první zprávy padne: druhá čeká, po vypršení odesílání odejde s oznámením', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    $first = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::at('2026-11-03 10:00:10');
    $second = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    // Worker zprávu převzal a před odesláním padl: zůstane `dispatching`.
    Outbound::at('2026-11-03 10:02');
    expect(CompanyActions::run($a, new ClaimMessage($first->id))->data['outcome'] ?? null)->toBe('dispatching')
        // V záznamu příkazu je vidět, proč zpráva zůstala ve frontě.
        ->and(CompanyActions::run($a, new ClaimMessage($second->id))->data)
        ->toEqual(['outcome' => 'skipped', 'status' => OutboundStatus::Queued->value, 'reason' => ClaimMessage::AWAITS_DISCLOSURE]);

    Outbound::dispatch('2026-11-03 10:03');
    $waiting = Outbound::message($a, $second->id)->status;
    Outbound::dispatch('2026-11-03 10:08');

    expect($waiting)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $first->id)->status)->toBe(OutboundStatus::Unknown)
        ->and(Outbound::message($a, $second->id))
        ->status->toBe(OutboundStatus::Sent)
        ->body->toBe(DISCLOSED_HANDOFF);
});

/*
 * Na co zpráva nečeká (#756 A4): čeká jen zpráva, která oznámení dluží, a jen na odesílanou zprávu
 * parťáka téhož kanálu. Jinak odejde hned při souběžném pokusu.
 */

it('po doručené zprávě Báry další nečeká na odesílanou: oznámení už nedluží', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    $reply = fn () => Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    $first = $reply();
    Outbound::dispatch('2026-11-03 10:02');
    Outbound::at('2026-11-03 10:03');
    $second = $reply();
    Outbound::at('2026-11-03 10:03:10');
    $third = $reply();
    $whileSecond = disclosureRace($a, $third->id);

    Outbound::dispatch('2026-11-03 10:05');

    expect($whileSecond())->toBe(OutboundStatus::Sent)
        ->and(array_map(fn (RoomMessage $message) => Outbound::message($a, $message->id)->body, [$first, $second, $third]))
        ->toBe([DISCLOSED_HANDOFF, PLAIN_HANDOFF, PLAIN_HANDOFF]);
});

it('zpráva Báry nečeká na odesílanou zprávu Báry v jiném kanálu: oznámení dluží každý kanál zvlášť', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    $email = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, Outbound::write($a, $customer, 'email')));
    Outbound::at('2026-11-03 10:00:10');
    $sms = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    $whileEmail = disclosureRace($a, $sms->id);

    Outbound::dispatch('2026-11-03 10:02');

    expect($whileEmail())->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $email->id))->channel->toBe('email')->body->toBe(DISCLOSED_HANDOFF)
        ->and(Outbound::message($a, $sms->id))->channel->toBe('sms')->body->toBe(DISCLOSED_HANDOFF);
});

it('zpráva Báry nečeká na odesílanou zprávu, kterou řemeslník napsal sám', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    $own = Outbound::queued($a, app(TradesmanMessages::class)->write(Outbound::tradesman($a), $customer['room'], 'Zítra v osm jsem u vás.', 'email', 'own-1'));
    Outbound::at('2026-11-03 10:00:10');
    $reply = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    $whileOwn = disclosureRace($a, $reply->id);

    Outbound::dispatch('2026-11-03 10:02');

    expect($whileOwn())->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $own->id))->status->toBe(OutboundStatus::Sent)->body->toBe('Zítra v osm jsem u vás.')
        ->and(Outbound::message($a, $reply->id))->body->toBe(DISCLOSED_HANDOFF);
});

it('nový pokus zprávy, která oznámení už nese, na odesílanou zprávu Báry nečeká', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    $unknown = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:02');
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute + 2));
    }
    $asked = Outbound::proposals($a)[0];
    Proposals::answer($a, Proposals::tradesman($a), $asked->id, ['decision' => 'approve']);
    TestTransport::$send = 'sent';
    Outbound::at('2026-11-03 10:30');
    // Nejistá zpráva se nepočítá jako doručená: další zpráva Báry oznámení dluží a odesílá se jako první.
    $next = Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::at('2026-11-03 10:30:10');
    expect(CompanyActions::run($a, new RequeueMessage($unknown->id, $asked->id))->ok())->toBeTrue();
    $whileNext = disclosureRace($a, $unknown->id);

    Outbound::dispatch('2026-11-03 10:33');

    expect($whileNext())->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $unknown->id))->attempt->toBe(2)->ai_disclosure->toBeTrue()->body->toBe(DISCLOSED_HANDOFF)
        ->and(Outbound::message($a, $next->id))->status->toBe(OutboundStatus::Sent)->body->toBe(DISCLOSED_HANDOFF);
});
