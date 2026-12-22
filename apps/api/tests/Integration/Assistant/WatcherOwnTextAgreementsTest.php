<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Notice\TemplateNotice;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Rules;

/*
 * Vlastní text, který Hlídač zákazníkovi zahajuje sama, pod dohodou o zprávách (#2023), přes skutečné výchozí dohody
 * nové firmy (`DefaultAgreements`, jak je zapisuje registrace) a produkční povolení (`AutonomyRules`, žádné
 * `GrantedAreas`). Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel
 * zakazat“; 14. 12. 2026 „Jen vlastní zprávy Báry (Doporučeno)“ a „Oznámení po odeslání (Doporučeno)“. Přísnější
 * téma rozhodl orchestrátor 14. 12. 2026. Předání slov řemeslníka po odpovědi na kartu hlídá `WatcherRelaysWordsTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | firma s výchozími dohodami (jako po registraci) | zpráva odejde a řemeslník dostane oznámení s jejím textem |
 * | věta výchozí dohody o zprávách | „Ve věcech o zprávách zákazníkům vlastními slovy jednej sama a dej vědět.“ |
 * | dohoda o zprávách „sama“ | zpráva odejde bez oznámení |
 * | dohoda o zprávách „zeptej se“ pro celou firmu | odmítnuto (`ASK_FIRST`) bez kontroly, zákazníkovi nic, žádná karta |
 * | firma bez dohody o zprávách (založená před ní) | odmítnuto pravdivě (`NO_AGREEMENT`), netvrdí, že dohoda je |
 * | zpráva o termínu, termíny „zeptej se“ | odmítnuto (`ASK_FIRST`): platí přísnější dohoda tématu |
 * | zpráva o penězích, „u peněz se nejdřív zeptej“ (zakladatel 22. 12. 2026: „Ano, a říct to slovy (Doporučeno)“) | odmítnuto (`ASK_FIRST`) |
 * | zpráva o penězích, peníze „sama“, zprávy „zeptej se“ | odmítnuto (`ASK_FIRST`): dohoda o fakturách zprávy nepouští |
 * | zpráva o ostatním, „u peněz se nejdřív zeptej“ | odejde |
 * | zpráva o penězích (peníze dohodu nemají) | odejde: oblast tématu bez dohody nic nemění |
 *
 * „Teď“ je pondělí 9. 11. 2026, okno firmy je otevřené od rána.
 */

uses(CleanDatabase::class);

const AGREED_OWN_TEXT = 'Poslal jste už ty fotky koupelny? Bez nich to pan Hájek nenacení.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->customer = Outbound::customer($this->company, 'sms');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Výchozí dohody nové firmy zapsané stejnou akcí jako při registraci; vrátí ID verzí podle oblasti.
 *
 * @return array<string, string>
 */
function agreedOwnTextDefaults(Company $company): array
{
    $ids = [];
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        $ids[(string) $agreement->params['area']] = Rules::id(CompanyActions::run($company, $agreement, actor: Rules::tradesman($company)));
    }

    return $ids;
}

/** Výchozí dohoda oblasti `$area` nahrazená úrovní `$level` pro celou firmu. @param array<string, string> $defaults */
function agreedOwnTextLevel(Company $company, array $defaults, string $area, string $level): void
{
    // Změna až po zápisu výchozí dohody: verze, která v tutéž chvíli vznikla i skončila, neprojde.
    Outbound::at('2026-11-09 10:01');
    Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => $area], supersedes: $defaults[$area]));
}

/** Dohoda o penězích s úrovní `$level` pro celou firmu; výchozí dohodu peníze nemají. */
function agreedOwnTextMoney(Company $company, string $level): void
{
    Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level, 'area' => 'money']));
}

/** Myslící tah nad místností `$room`, ve kterém Bára napíše vlastní text s tématem `$topic`; vrátí model. */
function agreedOwnTextThought(Company $company, string $room, string $topic = 'messages', bool $passes = true): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => AGREED_OWN_TEXT, 'topic' => $topic], id: 'call_write'), $passes ? ReplyTurns::checkPasses() : ReplyTurns::silent()]);
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @return list<string> těla odchozích zpráv místnosti */
function agreedOwnTextSent(Company $company, string $room): array
{
    return array_map(fn ($message) => $message->body, Outbound::outgoing($company, $room));
}

/** @return list<array{string, mixed}> druh a text karet firmy */
function agreedOwnTextCards(Company $company): array
{
    return array_map(fn ($card) => [$card->type, $card->payload['text'] ?? null], Outbound::proposals($company));
}

it('firma s výchozími dohodami jako po registraci: Hlídač napíše zákazníkovi a řemeslník dostane oznámení, co a komu napsala', function () {
    agreedOwnTextDefaults($this->company);

    agreedOwnTextThought($this->company, $this->customer['room']);

    $notice = sprintf(app(CustomerPersonas::class)->of($this->company->id)->gender->pick(...TemplateNotice::SENT), AGREED_OWN_TEXT);
    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(agreedOwnTextCards($this->company))->toBe([['notice', $notice]])
        ->and(Outbound::proposals($this->company)[0]->subject_id)->toBe($this->customer['room']);
});

it('dohoda o zprávách „sama“: zpráva odejde a oznámení nevznikne', function () {
    agreedOwnTextLevel($this->company, agreedOwnTextDefaults($this->company), 'messages', 'alone');

    agreedOwnTextThought($this->company, $this->customer['room']);

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(agreedOwnTextCards($this->company))->toBe([]);
});

it('odmítnutí bez kontroly: zákazník nic nedostane, karta nevznikne a důvod mluví pravdu o dohodě', function (Closure $agreements, string $topic, string $refusal) {
    $agreements($this->company);

    $model = agreedOwnTextThought($this->company, $this->customer['room'], $topic, passes: false);

    expect(ReplyTurns::results($model)[0])->toBe([$refusal, true])
        ->and(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([])
        ->and(agreedOwnTextCards($this->company))->toBe([]);
})->with([
    'zprávy „zeptej se“ pro celou firmu' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'messages', 'ask'), 'messages', OwnTextAgreement::ASK_FIRST],
    'firma bez dohody o zprávách' => [fn (Company $company) => null, 'messages', OwnTextAgreement::NO_AGREEMENT],
    'zpráva o termínu, termíny „zeptej se“' => [fn (Company $company) => agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'appointments', 'ask'), 'appointments', OwnTextAgreement::ASK_FIRST],
    'zpráva o penězích, peníze „zeptej se“' => [function (Company $company): void {
        agreedOwnTextDefaults($company);
        agreedOwnTextMoney($company, 'ask');
    }, 'money', OwnTextAgreement::ASK_FIRST],
    'zpráva o penězích, peníze „sama“, zprávy „zeptej se“' => [function (Company $company): void {
        agreedOwnTextLevel($company, agreedOwnTextDefaults($company), 'messages', 'ask');
        agreedOwnTextMoney($company, 'alone');
    }, 'money', OwnTextAgreement::ASK_FIRST],
]);

it('zpráva o penězích: peníze dohodu nemají, takže přísnější nejsou a zpráva odejde podle dohody o zprávách', function () {
    agreedOwnTextDefaults($this->company);

    agreedOwnTextThought($this->company, $this->customer['room'], 'money');

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT])
        ->and(array_column(agreedOwnTextCards($this->company), 0))->toBe(['notice']);
});

it('„u peněz se nejdřív zeptej“ drží jen zprávy o penězích, ostatní odejdou', function () {
    agreedOwnTextDefaults($this->company);
    agreedOwnTextMoney($this->company, 'ask');

    agreedOwnTextThought($this->company, $this->customer['room']);

    expect(agreedOwnTextSent($this->company, $this->customer['room']))->toBe([AGREED_OWN_TEXT]);
});

it('výchozí dohoda o zprávách říká pravdu: jen zprávy vlastními slovy, ne „věci o ostatním“', function () {
    $id = agreedOwnTextDefaults($this->company)['messages'];

    expect(Rules::version($this->company, $id)->canonical_sentence)->toBe('Ve věcech o zprávách zákazníkům vlastními slovy jednej sama a dej vědět.');
});
