<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Company\Company;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ScriptClock;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Známé údaje a jedna karta na zprávu (#1990) přes šev tahu s fake modelem. Zakladatel 13. 12. 2026: známé údaje
 * „Zopakuje sama (Doporučeno)“ (co zákazník dostal nebo co je domluvené, smí Bára zopakovat bez karty; dohody řídí jen
 * nové věci) a dvě karty na jednu SMS „Jedna karta na zprávu (Doporučeno)“ (Bára se zeptá na to, co neví, a odpoví
 * vcelku, až to ví). Nabídku testuje `QuoteClaimTest`, fakturu `InvoiceClaimTest`, odmítnutí slevy
 * `RelayWithoutExtraCardTest`. Brána tu jede bez povolení oblastí.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | domluvený termín bez dohody | odejde hned, bez karty a bez oznámení; na třídu termínu se brána neptá |
 * | čas, který čeká na odpověď zákazníka | dál karta (`SlotAppointmentClaimTest`, práce o víc částech) |
 * | domluvený termín vedle nové ceny | cena rozhodne (povolení v rozsahu zákazníka): karta |
 * | domluvený termín vedle volného času | odejde hned jako samotný volný čas (#1789) |
 * | předání slevy vedle ceny, která by šla na kartu | jen otázka řemeslníkovi, karta s odpovědí nevznikne, zákazník šablonu předání |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

const KFR_AGREED_PHRASE = 've čtvrtek 12. listopadu ve 14:00';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    PriceList::acceptSignatures();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ScriptClock::pin(Appointments::at('2026-11-09 10:00'));
    GrantedAreas::install(false);
});

afterEach(fn () => Turns::repairInserts());

/** Domluvený termín zákazníka scény ve čtvrtek 12. 11. ve 14:00. */
function kfrAgreed(Appointments $scene): string
{
    $id = $scene->agreed(Appointments::slot('2026-11-12 14:00'));
    BlindFake::knows($id, 'termín z přípravy testu; v rozhovoru je z výsledku get_job_details');

    return $id;
}

/** @return list<array{string, string}> karty s odpovědí zákazníkovi: místnost a stav, od nejstarší */
function kfrReplyCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->where('payload->command->type', 'customer_reply')
        ->orderBy('created_at')->get(['subject_id', 'status'])->map(fn (object $card) => [$card->subject_id, $card->status])->all());
}

it('domluvený termín zopakuje Bára sama: bez dohody odejde hned, bez karty a bez oznámení', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $id = kfrAgreed($scene);
    FakeModel::swap([ReplyTurns::call('Pan Novák přijede {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $id]]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);

    expect(Turns::steps($scene->company))->not->toContain('gate_decision:propose')->not->toContain('gate_decision:execute_and_notify')
        ->and(GrantedAreas::$asked)->not->toContain(AppointmentClaim::class)
        ->and(HoldTurns::otherProposals($scene))->toBe([])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe(['Pan Novák přijede '.KFR_AGREED_PHRASE.'.']);
});

it('domluvený termín vedle nové ceny: o odpovědi rozhodne cena v rozsahu zákazníka a jde na kartu', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $id = kfrAgreed($scene);
    FakeModel::swap([ReplyTurns::call('Přijedeme {claim:1}, pokládka vyjde {claim:2}.', [['kind' => 'appointment', 'appointment_id' => $id], PriceList::replyClaim($scene->company, $scene->tradesman())]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $scopes = array_map(fn (int $i) => GrantedAreas::$scopes[$i], array_keys(GrantedAreas::$asked, PriceClaim::class, true));

    expect(Turns::steps($scene->company))->toContain('gate_decision:propose')
        ->and(GrantedAreas::$asked)->not->toContain(AppointmentClaim::class)
        ->and(array_values(array_unique($scopes)))->toBe([$scene->customerId])
        ->and(kfrReplyCards($scene->company))->toBe([[$room, ProposalStatus::Pending->value]])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::PENDING_TEXT]);
});

it('domluvený termín vedle volného času: odejde hned jako samotný volný čas (#1789), známý údaj ho nezpřísní', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $id = kfrAgreed($scene);
    $slot = app(Script::class)->for($scene->company->id, $scene->customerId, 'sms', Appointments::at('2026-11-09 10:00'))->slots[1];
    FakeModel::swap([ReplyTurns::call('Přijedeme {claim:1}, na lištu mám čas {claim:2}.', [['kind' => 'appointment', 'appointment_id' => $id], ['kind' => 'slot', 'slot_id' => $slot->id]]), ReplyTurns::checkPasses()]);

    Turns::run($scene->company, $room);
    $bodies = array_column(Turns::outbound($scene->company, $room), 'body');

    expect(Turns::steps($scene->company))->not->toContain('gate_decision:propose')
        ->and(GrantedAreas::$asked)->not->toContain(AppointmentClaim::class)->not->toContain(SlotClaim::class)
        ->and(kfrReplyCards($scene->company))->toBe([])
        ->and($bodies)->toHaveCount(1)
        ->and($bodies[0])->toStartWith('Přijedeme '.KFR_AGREED_PHRASE.', na lištu mám čas ');
});

it('jedna karta na zprávu: předání slevy vedle ceny, která by šla na kartu, je jen otázka a zákazník dostane šablonu předání', function () {
    $scene = Appointments::scene();
    $room = HoldTurns::room($scene);
    $handoff = ['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => null];
    $model = FakeModel::swap([ReplyTurns::call('Pokládka vyjde {claim:1}, {claim:2}.', [PriceList::replyClaim($scene->company, $scene->tradesman()), $handoff]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($scene->company, $room);

    expect(kfrReplyCards($scene->company))->toBe([])
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(Turns::handoffs($scene->company))->toHaveCount(1)
        ->and(Turns::handoffs($scene->company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 1000])
        ->and(array_column(Turns::outbound($scene->company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and($model->remaining())->toBe(1);
});
