<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Agreement\AgreementClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Kinds\Free\FreeKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Tvrzení `agreement` přes šev tahu s fake modelem (#1220, návrh fáze v #1207 „U7“): model pošle jen ID dohody,
 * větu a rozsah dá kód z volných dohod, které pro zákazníka tahu platí, a dostane je kontrolní volání. Odpověď
 * s ním odejde sama jako u `info`. Dohoda jiného zákazníka, jiné firmy, nahrazená nebo vymyšlená oporu nedá.
 * Že nepodepře cenu, slevu, termín ani dostupnost, posuzuje kontrola: tady se hlídá, že to kontrola má v zadání.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

const AGREEMENT_PHONE = '+420777123456';

/**
 * Místnost zákazníka z čísla {@see AGREEMENT_PHONE} a ID jeho člověka; tah nad první zprávou ještě neběží.
 *
 * @return array{string, string}
 */
function agreementRoom(Company $company): array
{
    $received = Rooms::sms($company, AGREEMENT_PHONE, 'Vymalovali byste mi potom i obývák?');

    return [(string) $received->roomId, (string) $received->senderPersonId];
}

it('kontrola dostane větu a rozsah dohody a odejde přesně text Báry', function () {
    $company = Companies::create('Hájek podlahy');
    [$room, $customer] = agreementRoom($company);
    $forEveryone = Rules::id(Rules::agree($company, FreeKind::NAME, 'company', null, 'Malování nedělám, jen podlahy.'));
    $forHer = Rules::id(Rules::agree($company, FreeKind::NAME, 'person', $customer, 'Paní Horákové po práci vždycky uklidím.'));
    $text = 'Malování pan Hájek nedělá, jen podlahy. Po práci vám uklidí.';
    $model = FakeModel::swap([
        ReplyTurns::call($text, [['kind' => 'agreement', 'agreement_id' => $forEveryone], ['kind' => 'agreement', 'agreement_id' => strtoupper($forHer)]]),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0])['claims'])->toBe([
        ['kind' => 'agreement', 'sentence' => 'Malování nedělám, jen podlahy.', 'scope' => 'company'],
        ['kind' => 'agreement', 'sentence' => 'Paní Horákové po práci vždycky uklidím.', 'scope' => 'person'],
    ])
        ->and(Turns::outbound($company, $room))->toBe([['channel' => 'sms', 'body' => $text]])
        ->and(Turns::handoffs($company))->toBe([]);
});

it('cena jiná než v dohodě neodejde, ani když by ji opakování kontroly nenašlo (#2381)', function () {
    $company = Companies::create('Hájek podlahy');
    [$room] = agreementRoom($company);
    $id = Rules::id(Rules::agree($company, FreeKind::NAME, 'company', null, 'Doprava po Brně stojí 450 Kč.'));
    $model = FakeModel::swap([
        ReplyTurns::call('Doprava po Brně stojí 540 Kč.', [['kind' => 'agreement', 'agreement_id' => $id]]),
        ReplyTurns::checkFinds('540 Kč'),
        ReplyTurns::repeatWouldPass(Reply::withText('Konec.')),
        ReplyTurns::forcedFails(),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('dohoda, která pro zákazníka neplatí, oporu nedá: chyba bez kontrolního volání a opravený pokus odejde', function (Closure $agreement) {
    $company = Companies::create('Hájek podlahy');
    [$room, $customer] = agreementRoom($company);
    $id = $agreement($company, $customer);
    BlindFake::knows($id, 'test chyby: dohoda, která pro zákazníka neplatí (jiného zákazníka, nahrazená, jiné firmy, vymyšlená), v promptu není; fake ji posílá schválně');
    $model = FakeModel::swap([
        ReplyTurns::call('Malování nedělá.', [['kind' => 'agreement', 'agreement_id' => $id]]),
        ReplyTurns::call('Zeptám se pana Hájka.', [], 'call_second'),
        ReplyTurns::checkPasses(),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($company, $room);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('Tvrzení 1 nemá oporu, nic neodešlo.')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe(['Zeptám se pana Hájka.']);
})->with([
    'jiného zákazníka' => [fn (Company $company) => Rules::id(Rules::agree($company, FreeKind::NAME, 'person', People::create($company, 'Eva Malá', '777123457'), 'Malování nedělám.'))],
    'nahrazená' => [function (Company $company) {
        $old = Rules::id(Rules::agree($company, FreeKind::NAME, 'company', null, 'Malování nedělám.'));
        Rules::agree($company, FreeKind::NAME, 'company', null, 'Malování dělám po svých podlahách.', supersedes: $old);

        return $old;
    }],
    'jiné firmy' => [fn () => Rules::id(Rules::agree(Companies::create('Malíři'), FreeKind::NAME, 'company', null, 'Malování nedělám.'))],
    'vymyšlená' => [fn () => (string) Str::uuid7()],
    'bez ID' => [fn () => 'malování'],
]);

it('bez člověka místnosti platí jen dohody pro všechny a věta podstrčená v tvrzení se nepoužije', function () {
    $company = Companies::create('Hájek podlahy');
    [, $customer] = agreementRoom($company);
    $forEveryone = Rules::id(Rules::agree($company, FreeKind::NAME, 'company', null, 'Malování nedělám.'));
    $forHer = Rules::id(Rules::agree($company, FreeKind::NAME, 'person', $customer, 'Paní Horákové volej jen odpoledne.'));
    $claim = app(AgreementClaim::class);
    $support = fn (string $id, ?string $person) => CompanyContext::run($company->id, fn () => $claim->support(
        ['kind' => 'agreement', 'agreement_id' => $id, 'sentence' => 'Sleva 50 %.'],
        new ScriptContent([], [], [], [], [], $person),
    ));

    expect($support($forEveryone, null))->toBe(['sentence' => 'Malování nedělám.', 'scope' => 'company'])
        ->and($support($forHer, null))->toBeNull()
        ->and($support($forHer, $customer))->toBe(['sentence' => 'Paní Horákové volej jen odpoledne.', 'scope' => 'person']);
});

it('nástroj nabízí druh mezi tvrzeními a kontrola ví, že dohoda podepře jen svou cenu a lhůtu, ne slevu, termín, dostupnost ani slib, a neprozradí ji', function () {
    $schema = json_decode(app(ReplyCustomerTool::class)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    // Společná větev `{kind, id}` (#1965): vlastní větev by přetáhla rozpočet strict schémat režimu customer.
    $agreement = array_values(array_filter($schema['properties']['claims']['items']['anyOf'], fn (array $kind) => in_array('agreement', $kind['properties']['kind']['enum'], true)));

    expect($agreement)->toHaveCount(1)
        ->and($agreement[0]['required'])->toBe(['kind', 'id'])
        ->and($agreement[0]['additionalProperties'])->toBeFalse()
        ->and(app(ClaimKinds::class)->internalClaim(['kind' => 'agreement', 'id' => 'dohoda']))->toBe(['kind' => 'agreement', 'agreement_id' => 'dohoda'])
        ->and((new CustomerReplyCheck)->instructions())->toContain('Tvrzení agreement')->toContain('Podpírá i cenu a lhůtu, ale jen tu, kterou sentence sama obsahuje')
        ->toContain('Cena nebo lhůta, která v sentence není, je jiná než v sentence nebo patří k jiné práci, než o které sentence mluví, je nález')
        ->toContain('Slevu, konkrétní termín (den nebo čas), dostupnost ani slib nad rámec sentence nepodpírá, slevu ani když je v sentence')
        ->toContain('slib konkrétního kroku řemeslníka (že se ozve, zavolá, napíše, potvrdí) potřebuje oporu')
        ->toContain('Prozrazení znění nebo důvodu takové interní dohody zákazníkovi je nález')
        ->and($agreement[0]['properties']['id']['description'])->toContain('agreement: id dohody s řemeslníkem z kontextu')->toContain('Cenu a lhůtu dokládá jen tu, kterou věta dohody sama obsahuje')
        ->toContain('Slevu, konkrétní termín, dostupnost ani slib nad rámec věty dohody nedokládá');
});
