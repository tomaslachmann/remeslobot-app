<?php

use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Unsent\UnsentReplyNotice;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\Undelivered;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Co o nedoručené zprávě zákazníkovi (#1592, story #37 UC-6) nese složka myšlení nad místností: co nedošlo, proč a kudy jde
 * člověku napsat. Co s ní Bára udělá, je v `UndeliveredMessageTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | SMS nedošla (`undeliverable`), člověk má i e-mail | `open_items.undelivered_message`: kanál, čas, důvod, autor, text, `reachable_channels` se SMS i e-mailem |
 * | nedošla zpráva řemeslníka (Píšu sám) | `author: tradesman` |
 * | nedošla zpráva s odkazem do portálu | `link: portal` |
 * | o nedoručené odpovědi už řemeslník dostal oznámení „nedošla“ (`UnsentReplyNotice`) | `tradesman_notified: true`; stažené oznámení se nepočítá |
 * | po nedoručené odešla nebo čeká jiná zpráva | ve složce nic (novější ji překryla) |
 * | po nedoručené jen vrácená nebo stažená zpráva | nedoručená ve složce zůstane |
 * | nedoručená starší 14 dní | ve složce nic |
 * | SMS i nový pokus e-mailem nedošly | obě, od nejstarší |
 *
 * „Teď“ je pondělí 9. 11. 2026, okno firmy je otevřené od rána.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
});

afterEach(fn () => Outbound::resetClock());

it('SMS nedošla: složka nese kanál, čas, důvod, autora, text a kanály, kterými jde člověku teď napsat', function () {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);

    $items = Undelivered::items($company, $customer['room']);

    expect($items)->toHaveCount(1)
        ->and($items[0])->toMatchArray([
            'person_id' => $customer['person'],
            'channel' => 'sms',
            'sent_at' => '2026-11-09T10:00:00+01:00',
            'reason' => 'undeliverable',
            'author' => 'assistant',
            'body' => Outbound::message($company, $failed)->body,
        ])
        ->and($items[0])->not->toHaveKeys(['link', 'tradesman_notified', 'initiated_by'])
        ->and($items[0]['reachable_channels'])->toEqualCanonicalizing(['sms', 'email']);
});

it('nedošla zpráva, kterou řemeslník psal sám: autor je řemeslník, ne původ', function () {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);
    Dossiers::patchMessage($failed, ['author_kind' => 'tradesman']);

    expect(Undelivered::items($company, $customer['room'])[0]['author'])->toBe('tradesman');
});

it('nedošla zpráva s odkazem do portálu: složka nese druh odkazu', function () {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);
    Dossiers::patchMessage($failed, ['link_kind' => 'portal', 'link_ref' => (string) Str::uuid7()]);

    expect(Undelivered::items($company, $customer['room'])[0]['link'])->toBe('portal');
});

it('o nedoručené odpovědi už řemeslník ví z oznámení „nedošla“: tradesman_notified; stažené oznámení se nepočítá', function (string $status, bool $notified) {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);
    Dossiers::patchMessage($failed, ['idempotency_key' => 'turn:reply:1:0']);
    $notice = Proposals::id(Proposals::raise($company, NoticeType::NAME, ['text' => 'Zákazníkovi nakonec nedošla moje odpověď.'], $customer['room'], UnsentReplyNotice::key('turn:reply:1:0')));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $notice)->update(['status' => $status]);

    expect(Undelivered::items($company, $customer['room'])[0]['tradesman_notified'] ?? false)->toBe($notified);
})->with([
    'oznámení platí' => ['pending', true],
    'oznámení stažené' => ['withdrawn', false],
]);

it('nedoručenou překryje jen zpráva, která odešla nebo čeká; vrácená ani stažená ne', function (OutboundStatus $later, bool $stays) {
    [$company, $customer] = Undelivered::shop();
    Undelivered::message($company, $customer['room']);
    Undelivered::message($company, $customer['room'], $later, null);

    expect(Undelivered::items($company, $customer['room']))->toHaveCount($stays ? 1 : 0);
})->with([
    'odeslaná' => [OutboundStatus::Sent, false],
    'čekající ve frontě' => [OutboundStatus::Queued, false],
    'nejistá' => [OutboundStatus::Unknown, false],
    'vrácená řemeslníkem' => [OutboundStatus::Undone, true],
    'stažená dispečerem' => [OutboundStatus::Withdrawn, true],
]);

it('zpráva, která odešla před nedoručenou, ji nepřekryje', function () {
    [$company, $customer] = Undelivered::shop();
    Undelivered::message($company, $customer['room'], OutboundStatus::Sent, null);
    Undelivered::message($company, $customer['room']);

    expect(Undelivered::items($company, $customer['room']))->toHaveCount(1);
});

it('nedoručená starší 14 dní ve složce není', function () {
    [$company, $customer] = Undelivered::shop();
    $old = Undelivered::message($company, $customer['room']);
    Dossiers::patchMessage($old, ['created_at' => '2026-10-26 08:59:00+00']);

    expect(Undelivered::items($company, $customer['room']))->toBe([]);
});

it('SMS i nový pokus e-mailem nedošly: ve složce jsou obě, od nejstarší', function () {
    [$company, $customer] = Undelivered::shop();
    Undelivered::message($company, $customer['room']);
    Undelivered::message($company, $customer['room'], reason: 'email_bounced', channel: 'email');

    expect(array_map(fn (array $item) => [$item['channel'], $item['reason']], Undelivered::items($company, $customer['room'])))
        ->toBe([['sms', 'undeliverable'], ['email', 'email_bounced']]);
});
