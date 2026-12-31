<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\Tools\WriteCustomer\InitiatedText;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Commands\OffersAutonomy;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\AreaGrants;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\StepKind;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * „Příště se neptat“ z karty návrhu (#488), přes API jako telefon. Zakladatel 5. 11. 2026: „Celou oblast (Recommended)“,
 * „Peníze jen v nastavení (Recommended)“; 5. 12. 2026: „vse je dohoda my jen dodame defaulty“.
 *
 * | situace | výsledek |
 * |---|---|
 * | karta podržení Novákové, žádná dohoda o termínech | výpis nabídne potvrzení i s povolením pro ni a pro všechny |
 * | potvrzeno s `customer` | termín domluvený, příště u ní Bára termín domluví sama, u jiného zákazníka se zeptá |
 * | karta zprávy vlastními slovy potvrzená s `everyone` | Bára příště píše sama všem |
 * | firma má v oblasti „zeptej se“ | nová dohoda ji nahradí |
 * | firma má „zeptej se“ o potvrzení přijetí, karta běžné zprávy | volba pro všechny nese větu dohody, kterou ukončí; bez ní odmítnuto |
 * | „zeptej se“ jen u toho zákazníka / firma už povoleno / „mluvím jen já“ / „zeptej se“ v tématu zprávy | jen `customer` / nic / nic / nic |
 * | karta s podpisem (cena, vlastní zpráva), i podepsaná; odpověď „jiný čas“ nebo odmítnutí; jiná oblast; karta bez zákazníka s `customer` | odmítnuto, nezapíše se nic |
 * | stejný klíč podruhé | tentýž výsledek, dohoda jedna |
 * | karta už vyřízená | `already_decided`, dohoda žádná |
 * | vyřízená karta | krok nese, co řemeslník povolil |
 * | karta srážky dvou zákazníků (jeden krok i řetěz, místnost vítěze i poraženého) | volbu nemá, poslaná je odmítnutá (review #2256 B1) |
 * | karta s úkonem u jiného zákazníka, než u kterého čeká, nebo u dvou zákazníků | totéž |
 * | řetěz přesunů jednoho zákazníka v rozhovoru s Bárou | povolení dostane zákazník termínů |
 * | druhá karta s týmž povolením, i potvrzená zároveň | karta se potvrdí, dohoda jedna (L1) |
 * | v noci u „Ráno v …“ | volba jde dát i s ním |
 * | žádost o termín a nepotvrzený termín, kde se kříží dvě dohody (#2537; zprávy drží `CrossingCardTest`) | řeknou proč, nabídnou jen zákazníka a po volbě střet není |
 * | karta cizí firmy; Bára větou za uživatele | 404; odmítnuto |
 */

uses(CleanDatabase::class);

const ALLOW_CARDS_PATH = '/companies/{company}/proposals';

const ALLOW_APPOINTMENTS = ['area' => 'appointments', 'for' => 'customer'];

const ALLOW_TEXT = 'Dobrý den, pošlete nám prosím fotky koupelny.';

beforeEach(function () {
    Outbound::at('2026-11-09 10:00');
    Proposals::registerTestModules();
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->scene = Appointments::scene(Companies::find($this->companyId), workerId: $user->id);
    // Firma bez dohod o samostatnosti: výchozí dohody nové firmy řemeslník zrušil.
    allowLater();
    foreach (allowRules($this) as $rule) {
        Appointments::ok(CompanyActions::run($this->scene->company, new EndRule((string) $rule->versionId), actor: $this->scene->tradesman()));
    }
    allowLater();
});

afterEach(function () {
    HoldTurns::repair();
    Outbound::resetClock();
});

/** O minutu později, na hodinách PHP i databáze: podle databázových se počítá čas odeslání na tlačítku (#2550). */
function allowLater(): void
{
    Outbound::at(now('Europe/Prague')->addMinute()->format('Y-m-d H:i:s'));
}

/** Platné dohody firmy o samostatnosti. @return list<RuleInEffect> */
function allowRules(mixed $test): array
{
    return CompanyContext::run($test->companyId, fn () => array_values(array_filter(app(RulesInEffect::class)->everything(), fn (RuleInEffect $rule) => $rule->kind === AutonomyKind::NAME)));
}

/** Dohoda o samostatnosti, kterou řemeslník potvrdil dřív; další zápis je až po ní. */
function allowAgreed(mixed $test, string $level, ?string $area, ?string $personId = null): void
{
    Rules::id(Rules::agree($test->scene->company, AutonomyKind::NAME, $personId === null ? 'company' : 'person', $personId, Rules::COMPOSED, ['level' => $level, ...($area === null ? [] : ['area' => $area])], actor: $test->scene->tradesman()));
    allowLater();
}

/**
 * Zákazník scény si v tahu vybere čas; ID žádosti o termín, kterou se Bára ptá řemeslníka, nebo `null`, když se neptala.
 * Předání tahu (model testu zákazníkovi neodpoví) se nepočítá.
 */
function allowHeld(mixed $test, Appointments $scene, string $slot = '2026-11-11 09:00'): ?string
{
    $cards = fn (): array => CompanyContext::run($test->companyId, fn () => Proposal::query()->where('type', 'question')->where('payload->kind', 'appointment_request')->pluck('id')->all());
    $before = $cards();
    // Tah se spustí jen nad novou zprávou; výstup předchozího tahu se zapomene, aby nezastoupil tah, který neproběhl.
    RecordingDecision::forget();
    expect(HoldTurns::turn($scene, HoldTurns::input(Appointments::slot($slot), $scene->jobId))->isError)->toBeFalse();

    return array_values(array_diff($cards(), $before))[0] ?? null;
}

/** Karta s vlastním textem Báry pro zákazníka scény. */
function allowMessageCard(mixed $test, ?string $topic = 'messages', ?string $room = null): string
{
    $call = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => ALLOW_TEXT, ...($topic === null ? [] : ['topic' => $topic])], null, OwnTextReply::NAME);

    return Proposals::approval($test->scene->company, $room ?? HoldTurns::room($test->scene), ['type' => $call->name, 'input' => $call->input]);
}

/** Volby „příště se neptat“ karty, jak je dostane telefon. @return list<array<string, mixed>> */
function allowOffered(mixed $test, string $proposal): array
{
    $list = $test->withToken($test->token)->getJson("/api/companies/{$test->companyId}/proposals")->assertOk();
    ApiContract::matches($list, 'GET', ALLOW_CARDS_PATH);
    $card = array_find($list->json('proposals'), fn (array $card) => $card['id'] === $proposal);
    expect($card)->not->toBeNull();

    return array_values(array_filter($card['answer_options'], fn (array $option) => isset($option['allow'])));
}

/** @param array<string, mixed> $answer */
function allowAnswer(mixed $test, string $proposal, array $answer, ?string $key = null): TestResponse
{
    $response = $test->withToken($test->token)->postJson("/api/companies/{$test->companyId}/proposals/{$proposal}/answer", ['answer' => $answer], IdempotencyKey::header($key));
    ApiContract::matches($response, 'POST', ALLOW_CARDS_PATH.'/{proposal}/answer');

    return $response;
}

/** Odmítnutá odpověď nezapsala nic: karta čeká dál a dohoda nevznikla. */
function allowNothingWritten(mixed $test, string $proposal, int $rules = 0): void
{
    $card = Proposals::load($test->scene->company, $proposal);

    expect($card->status)->toBe(ProposalStatus::Pending)
        ->and($card->answer)->toBeNull()
        ->and(allowRules($test))->toHaveCount($rules);
}

it('termín potvrzený s povolením pro zákazníka: příště ho Bára u něj domluví sama, u jiného se zeptá', function () {
    $card = (string) allowHeld($this, $this->scene);
    expect(allowOffered($this, $card))->toBe([
        ['option' => 'confirm', 'allow' => ['area' => 'appointments', 'for' => 'customer']],
        ['option' => 'confirm', 'allow' => ['area' => 'appointments', 'for' => 'everyone']],
    ]);

    allowAnswer($this, $card, ['option' => 'confirm', 'allow' => ALLOW_APPOINTMENTS])->assertOk();
    app(EventConsumers::class)->run();

    $rules = allowRules($this);
    expect($rules)->toHaveCount(1)
        ->and($rules[0])->scopeType->toBe('person')->scopeId->toBe($this->scene->customerId)->origin->toBe(RuleOrigin::Proposal)->originRef->toBe($card)
        ->and($rules[0]->params)->toBe(['level' => 'act', 'topic' => 'appointments'])
        ->and($rules[0]->sentence)->toBe('Ve věcech o termínech jednej sama.')
        ->and(HoldTurns::appointments($this->scene)[0]->state)->toBe(AppointmentState::Agreed);

    allowLater();
    $again = new Appointments($this->scene->company, $this->scene->workerId, $this->scene->customerId, Jobs::create($this->scene->company, $this->scene->customerId));
    Rooms::sms($this->scene->company, '777123456', 'Dobrý den, prosím ještě o zaměření chodby.');
    $other = $this->scene->otherCustomer();

    expect(allowHeld($this, $again, '2026-11-12 09:00'))->toBeNull();
    // Termíny se řadí podle vzniku.
    allowLater();
    expect(allowHeld($this, $other, '2026-11-13 09:00'))->not->toBeNull()
        ->and(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($this->scene)))->toBe([AppointmentState::Agreed, AppointmentState::Agreed, AppointmentState::AwaitingTradesman]);
});

it('zpráva vlastními slovy potvrzená s povolením pro všechny: příště Bára píše sama všem', function () {
    $card = allowMessageCard($this);
    $other = $this->scene->otherCustomer()->customerId;
    $granted = fn (string $type, string $person): bool => app(AreaPermissions::class)->granted(Actor::assistant($this->companyId), $type, [new Target(Person::ref($person), Relation::Subject)]);
    expect(allowOffered($this, $card))->toHaveCount(2)
        ->and($granted(InitiatedText::class, $other))->toBeFalse();

    allowAnswer($this, $card, ['decision' => 'approve', 'allow' => ['area' => 'messages', 'for' => 'everyone']])->assertOk();

    expect($granted(InitiatedText::class, $this->scene->customerId))->toBeTrue()
        ->and($granted(InitiatedText::class, $other))->toBeTrue()
        // Povolila se celá oblast zpráv, nic vedle ní.
        ->and($granted(HoldAppointment::class, $other))->toBeFalse()
        ->and(allowRules($this)[0]->scopeType)->toBe('company');
});

it('potvrzení bez volby kartu jen potvrdí', function () {
    $card = allowMessageCard($this);

    allowAnswer($this, $card, ['decision' => 'approve'])->assertOk();

    expect(allowRules($this))->toBe([]);
});

it('dohodu „zeptej se“ v téže oblasti povolení nahradí', function (string $for, bool $person) {
    allowAgreed($this, 'ask', 'appointments', $person ? $this->scene->customerId : null);
    $card = (string) allowHeld($this, $this->scene);

    allowAnswer($this, $card, ['option' => 'confirm', 'allow' => ['area' => 'appointments', 'for' => $for]])->assertOk();

    expect(array_map(fn (RuleInEffect $rule) => $rule->params['level'], allowRules($this)))->toBe(['act']);
})->with(['firma' => ['everyone', false], 'zákazník' => ['customer', true]]);

it('povolení projde i vedle dohody firmy „ve všem se zeptej“', function () {
    allowAgreed($this, 'ask', null);
    $card = (string) allowHeld($this, $this->scene);

    allowAnswer($this, $card, ['option' => 'confirm', 'allow' => ['area' => 'appointments', 'for' => 'everyone']])->assertOk();

    expect(app(AreaPermissions::class)->granted(Actor::assistant($this->companyId), HoldAppointment::class, [new Target(Person::ref($this->scene->customerId), Relation::Subject)]))->toBeTrue();
});

it('výpis nabídne jen povolení, po kterém by se Bára opravdu neptala', function (Closure $given, ?string $topic, array $for) {
    $given($this);
    $card = allowMessageCard($this, $topic);

    expect(array_column(array_column(allowOffered($this, $card), 'allow'), 'for'))->toBe($for);
})->with([
    'bez dohody' => [fn () => null, 'messages', ['customer', 'everyone']],
    'zpráva bez tématu' => [fn () => null, null, ['customer', 'everyone']],
    'firma „zeptej se“' => [fn ($test) => allowAgreed($test, 'ask', 'messages'), 'messages', ['customer', 'everyone']],
    '„zeptej se“ jen u toho zákazníka' => [fn ($test) => allowAgreed($test, 'ask', 'messages', $test->scene->customerId), 'messages', ['customer']],
    'už povoleno' => [fn ($test) => allowAgreed($test, 'act', 'messages'), 'messages', []],
    '„zeptej se“ v tématu zprávy' => [fn ($test) => allowAgreed($test, 'ask', 'appointments'), 'appointments', []],
    '„zeptej se“ v širší oblasti tématu' => [fn ($test) => allowAgreed($test, 'ask', 'money'), 'quote_follow_ups', []],
    '„zeptej se“ v širší oblasti a potom povolení v tématu' => [function ($test): void {
        allowAgreed($test, 'ask', 'money');
        allowAgreed($test, 'act', 'quote_follow_ups');
    }, 'quote_follow_ups', ['customer', 'everyone']],
    // Potvrzení přijetí patří do zpráv (#56): dohodu o zprávách povolení nahradí. Vlastní „zeptej se“ potvrzení by ukončilo,
    // jeho karta ho proto nenabídne: vzala by řemeslníkovi dohodu, podle které se právě ptá.
    'firma „zeptej se“ o zprávách, téma uvnitř zpráv' => [fn ($test) => allowAgreed($test, 'ask', 'messages'), 'message_receipts', ['customer', 'everyone']],
    '„zeptej se“ v tématu uvnitř zpráv' => [fn ($test) => allowAgreed($test, 'ask', 'message_receipts'), 'message_receipts', []],
    'povolení v širší oblasti tématu' => [fn ($test) => Rules::id(Rules::agree($test->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'money'])), 'quote_follow_ups', ['customer', 'everyone']],
    've všem „zeptej se“, téma uvnitř zpráv' => [fn ($test) => allowAgreed($test, 'ask', null), 'message_receipts', ['customer', 'everyone']],
    // Povolení zpráv „ve všem se zeptej“ u peněz ani termínů nezruší, Bára by se ptala dál (review #2429 kolo 4 S2).
    've všem „zeptej se“, zpráva o penězích' => [fn ($test) => allowAgreed($test, 'ask', null), 'money', []],
    've všem „zeptej se“, zpráva o termínu' => [fn ($test) => allowAgreed($test, 'ask', null), 'appointments', []],
    've všem „zeptej se“, zpráva o ostatním' => [fn ($test) => allowAgreed($test, 'ask', null), 'messages', ['customer', 'everyone']],
    'zprávy „zeptej se“, v tématu mimo ně povoleno' => [function ($test): void {
        allowAgreed($test, 'act', 'appointments');
        allowAgreed($test, 'ask', 'messages');
        // Dvě dohody se kříží (#2470): střet se řeší jen u toho zákazníka, stejně jako u šablony.
    }, 'appointments', ['customer']],
    'zprávy i téma mimo ně „zeptej se“' => [function ($test): void {
        allowAgreed($test, 'ask', 'appointments');
        allowAgreed($test, 'ask', 'messages');
    }, 'appointments', []],
    '„zeptej se“ v jiném tématu' => [fn ($test) => allowAgreed($test, 'ask', 'appointments'), 'messages', ['customer', 'everyone']],
    'zákazník „mluvím jen já“' => [fn ($test) => Outbound::silent($test->scene->company, $test->scene->customerId), 'messages', []],
]);

// Zakladatel 25. 12. 2026: „Nechat, karta řekne, co končí (Doporučeno)“.
it('volba řekne dohodu, kterou povolení ukončí, a bez ní se nezapíše nic', function () {
    allowAgreed($this, 'ask', 'messages');
    allowAgreed($this, 'ask', 'message_receipts');
    $card = allowMessageCard($this);
    $told = ['area' => 'messages', 'for' => 'everyone', 'ends' => ['Ve věcech o potvrzení, že jsi zprávu od zákazníka předala, se nejdřív zeptej.']];
    expect(array_column(allowOffered($this, $card), 'allow'))->toBe([['area' => 'messages', 'for' => 'customer'], $told]);

    allowAnswer($this, $card, ['decision' => 'approve', 'allow' => ['area' => 'messages', 'for' => 'everyone']])->assertUnprocessable()->assertJsonPath('code', 'allow_not_offered');
    allowNothingWritten($this, $card, rules: 2);

    allowAnswer($this, $card, ['decision' => 'approve', 'allow' => $told])->assertOk();
    expect(array_map(fn (RuleInEffect $rule) => $rule->params, allowRules($this)))->toBe([['level' => 'act', 'topic' => 'messages']]);
});

it('karta bez zákazníka nabídne jen povolení pro všechny a povolení pro zákazníka odmítne', function () {
    $hidden = (string) Rooms::hiddenCall($this->scene->company, 'call-1')->roomId;
    $card = allowMessageCard($this, room: $hidden);
    expect(array_column(array_column(allowOffered($this, $card), 'allow'), 'for'))->toBe(['everyone']);

    allowAnswer($this, $card, ['decision' => 'approve', 'allow' => ['area' => 'messages', 'for' => 'customer']])->assertUnprocessable()->assertJsonPath('code', 'allow_not_offered');

    allowNothingWritten($this, $card);
});

it('povolení, které karta nenabízí, odmítne celé: nepotvrdí se nic', function (array $answer, string $code) {
    $card = (string) allowHeld($this, $this->scene);

    allowAnswer($this, $card, $answer)->assertUnprocessable()->assertJsonPath('code', $code);

    allowNothingWritten($this, $card);
})->with([
    'odmítnutí termínu' => [['option' => 'decline', 'allow' => ALLOW_APPOINTMENTS], 'allow_not_offered'],
    'jiný čas' => [['option' => 'propose', 'allow' => ALLOW_APPOINTMENTS], 'allow_not_offered'],
    'vlastní slova' => [['text' => 'Zavolám mu.', 'allow' => ALLOW_APPOINTMENTS], 'allow_not_offered'],
    'jiná oblast' => [['option' => 'confirm', 'allow' => ['area' => 'money', 'for' => 'customer']], 'allow_not_offered'],
    'neznámý rozsah' => [['option' => 'confirm', 'allow' => ['area' => 'appointments', 'for' => 'group']], 'invalid_answer'],
    'jen rozsah bez oblasti' => [['option' => 'confirm', 'allow' => ['for' => 'customer']], 'invalid_answer'],
    'není objekt' => [['option' => 'confirm', 'allow' => 'customer'], 'invalid_answer'],
    'prázdná' => [['option' => 'confirm', 'allow' => null], 'invalid_answer'],
]);

it('změna ceny volbu nemá a odmítne ji i s platným podpisem', function () {
    PriceList::acceptSignatures();
    $company = $this->scene->company;
    $item = PriceList::confirmedItem($company);
    $card = Proposals::approval($company, HoldTurns::room($this->scene), ['type' => 'change_price_list_item_price', 'input' => ['item_id' => $item, 'expected_version' => 2, 'unit_price' => 38000, 'origin' => 'dictation']], text: null);
    $signed = new DeviceSignature(Proposals::load($company, $card)->payload_hash, PriceList::SIGNED);
    expect(allowOffered($this, $card))->toBe([]);

    foreach (['money', 'messages'] as $area) {
        $answer = Proposals::answer($company, $this->scene->workerId, $card, ['decision' => 'approve', 'allow' => ['area' => $area, 'for' => 'everyone']], $signed);
        expect($answer->rejectionCode(''))->toBe('allow_not_offered');
    }
    app(EventConsumers::class)->run();

    allowNothingWritten($this, $card);
    expect(PriceList::load($company, $item)->unit_price)->toBe(35000);
});

it('karta vlastní zprávy s podpisem volbu nemá a odmítne ji i podepsanou, tatáž karta bez podpisu ji má', function () {
    PriceList::acceptSignatures();
    $company = $this->scene->company;
    $call = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => ALLOW_TEXT, 'topic' => 'messages'], null, OwnTextReply::NAME);
    [$signed, $plain] = array_map(fn (bool $signature) => Proposals::approval($company, HoldTurns::room($this->scene), ['type' => $call->name, 'input' => $call->input], requiresSignature: $signature), [true, false]);
    expect(allowOffered($this, $signed))->toBe([])->and(allowOffered($this, $plain))->toHaveCount(2);

    $answer = Proposals::answer($company, $this->scene->workerId, $signed, ['decision' => 'approve', 'allow' => ['area' => 'messages', 'for' => 'customer']], new DeviceSignature(Proposals::load($company, $signed)->payload_hash, PriceList::SIGNED));

    expect($answer->rejectionCode(''))->toBe('allow_not_offered');
    allowNothingWritten($this, $signed);
});

it('volbu mají jen karty termínů, vlastních zpráv a podkladů pro účetní; oblast peněz ji nedá nikdy', function () {
    $offering = array_filter(app(DeferredCommands::class)->all(), fn (DeferredCommand $command) => $command instanceof OffersAutonomy || $command instanceof GrantedByAgreement);
    $names = array_map(fn (DeferredCommand $command) => $command->name(), $offering);

    // Vystavení faktury se k dohodě hlásí, jeho oblast jsou ale peníze a karta chce podpis.
    expect(array_values($names))->toEqualCanonicalizing(['customer_reply', 'confirm_appointment', 'propose_appointment_time', 'move_appointments', 'hold_for_customer', 'cancel_for_tradesman', 'cancel_without_message', 'chain', 'issue_invoice', 'send_accountant_pack'])
        ->and(CompanyContext::run($this->companyId, fn () => app(AreaGrants::class)->offered('accountant_pack', Person::ref($this->scene->customerId))))->toBe(['customer', 'everyone'])
        ->and(CompanyContext::run($this->companyId, fn () => app(AreaGrants::class)->offered('money', Person::ref($this->scene->customerId))))->toBe([])
        ->and(CompanyContext::run($this->companyId, fn () => app(AreaGrants::class)->offered('unknown', null)))->toBe([]);
});

it('stejný klíč nezapíše nic dvakrát, vyřízená karta je „už vyřízeno“', function () {
    $card = (string) allowHeld($this, $this->scene);
    $answer = ['option' => 'confirm', 'allow' => ALLOW_APPOINTMENTS];
    $key = (string) Str::uuid7();

    $first = allowAnswer($this, $card, $answer, $key)->assertOk();
    $second = allowAnswer($this, $card, $answer, $key)->assertOk();

    expect($second->json())->toBe($first->json())
        ->and(allowRules($this))->toHaveCount(1);
    allowAnswer($this, $card, ['option' => 'confirm', 'allow' => ['area' => 'appointments', 'for' => 'everyone']])->assertUnprocessable()->assertJsonPath('code', 'already_decided');
    expect(allowRules($this))->toHaveCount(1);
});

it('krok vyřízené karty nese, co řemeslník povolil, a jeho odpověď zůstane bez značky', function () {
    $allowed = allowMessageCard($this);
    allowAnswer($this, $allowed, ['decision' => 'approve', 'allow' => ['area' => 'messages', 'for' => 'customer']])->assertOk();
    $plain = allowMessageCard($this);
    allowAnswer($this, $plain, ['decision' => 'approve'])->assertOk();
    app(EventConsumers::class)->run();
    $result = fn (string $card): ?array => CompanyContext::run($this->companyId, fn () => AssistantStep::query()->where('proposal_id', $card)->where('kind', '<>', StepKind::Proposed)->sole()->result);

    expect($result($allowed)['allowed'] ?? null)->toEqual(['area' => 'messages', 'for' => 'customer'])
        ->and($result($plain))->not->toHaveKey('allowed')
        ->and(Answer::given(Proposals::load($this->scene->company, $allowed)->answer ?? []))->toBe(['decision' => 'approve']);
});

/** Krok přesunu termínu `$id` (verze 1) na čas `$slot`. @return array{type: string, input: array<string, mixed>} */
function allowMove(string $id, string $slot): array
{
    return ['type' => 'propose_appointment_time', 'input' => ['appointment_id' => $id, 'version' => 1, 'parts' => [IsoTimeRange::toFieldsIn(Appointments::slot($slot), Timezone::fromName(Appointments::TIMEZONE))]]];
}

it('karta srážky dvou zákazníků volbu nemá a poslanou odmítne, ať čeká u kohokoli z nich', function (bool $chain, bool $winnerRoom) {
    $loser = $this->scene->otherCustomer();
    [$first, $second] = array_map(fn (Appointments $side) => $side->held($side->customer(), Appointments::slot('2026-11-11 09:00')), [$this->scene, $loser]);
    $confirm = ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $first, 'version' => 1]];
    $card = Proposals::id(Proposals::raise($this->scene->company, 'question', [
        'kind' => 'collision_resolution', 'text' => 'Čas dostane Novák.', 'reason' => 'Byl první.',
        'appointment_id' => $first, 'version' => 1, 'other_appointment_id' => $second, 'other_version' => 1,
        'command' => $chain ? ['type' => 'chain', 'input' => ['steps' => [allowMove($second, '2026-11-12 09:00'), $confirm]]] : $confirm,
    ], HoldTurns::room($winnerRoom ? $this->scene : $loser)));

    expect(allowOffered($this, $card))->toBe([]);
    allowAnswer($this, $card, ['option' => 'accept', 'allow' => ALLOW_APPOINTMENTS])->assertUnprocessable()->assertJsonPath('code', 'allow_not_offered');

    allowNothingWritten($this, $card);
})->with(['jeden krok' => [false], 'řetěz' => [true]])->with(['místnost vítěze' => [true], 'místnost poraženého' => [false]]);

it('karta s úkonem u jiného zákazníka, než u kterého čeká, nebo u dvou zákazníků volbu nemá', function (bool $both) {
    $other = $this->scene->otherCustomer();
    $moves = [allowMove($this->scene->agreed(Appointments::slot('2026-11-11 09:00')), '2026-11-12 09:00'), allowMove($other->agreed(Appointments::slot('2026-11-11 11:00')), '2026-11-12 11:00')];
    $card = Proposals::approval($this->scene->company, HoldTurns::room($both ? $this->scene : $other), $both ? ['type' => 'chain', 'input' => ['steps' => $moves]] : $moves[0]);

    expect(allowOffered($this, $card))->toBe([]);
    foreach (['customer', 'everyone'] as $for) {
        allowAnswer($this, $card, ['decision' => 'approve', 'allow' => ['area' => 'appointments', 'for' => $for]])->assertUnprocessable()->assertJsonPath('code', 'allow_not_offered');
    }
    allowNothingWritten($this, $card);
})->with(['jiný zákazník' => [false], 'dva zákazníci' => [true]]);

it('řetěz přesunů jednoho zákazníka volbu má a povolení dostane zákazník termínů', function () {
    $moves = array_map(fn (string $day) => allowMove($this->scene->agreed(Appointments::slot("{$day} 09:00")), "{$day} 13:00"), ['2026-11-11', '2026-11-12']);
    $card = Proposals::approval($this->scene->company, HoldTurns::room($this->scene), ['type' => 'chain', 'input' => ['steps' => $moves]]);
    expect(allowOffered($this, $card))->toHaveCount(2);

    allowAnswer($this, $card, ['decision' => 'approve', 'allow' => ALLOW_APPOINTMENTS])->assertOk();

    expect(array_map(fn (RuleInEffect $rule) => $rule->scopeId, allowRules($this)))->toBe([$this->scene->customerId]);
});

it('druhá karta s týmž povolením se ze zastaralého výpisu potvrdí a dohoda zůstane jedna', function (string $for) {
    $cards = [allowMessageCard($this), allowMessageCard($this)];

    foreach ($cards as $card) {
        allowAnswer($this, $card, ['decision' => 'approve', 'allow' => ['area' => 'messages', 'for' => $for]])->assertOk();
    }

    expect(allowRules($this))->toHaveCount(1)
        ->and(array_map(fn (string $card) => Proposals::load($this->scene->company, $card)->status, $cards))->toBe([ProposalStatus::Answered, ProposalStatus::Answered]);
})->with(['customer', 'everyone']);

it('dvě karty potvrzené zároveň s týmž povolením projdou obě a dohoda je jedna', function () {
    $cards = [allowMessageCard($this), allowMessageCard($this)];
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $processes = [];

    try {
        // Zámek rozsahu dohody pustí obě odpovědi až k zápisu povolení a tam je zastaví.
        $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key('rule_scope', implode(':', [$this->companyId, AutonomyKind::NAME, 'person', $this->scene->customerId]))]);
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'allow_card_test'");
            $result = Tests\Support\Proposals::answer(Tests\Support\Companies::find($argv[1]), $argv[2], $argv[3], ['decision' => 'approve', 'send_at' => 'now', 'allow' => ['area' => 'messages', 'for' => 'customer']]);
            echo json_encode([$result->outcome->value, $result->data['code'] ?? null]);
            PHP;
        foreach ($cards as $card) {
            $processes[] = AppProcess::start($script, [$this->companyId, $this->scene->workerId, $card]);
        }
        AppProcess::waitUntilBlocked('allow_card_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect(json_decode($process->getOutput(), true))->toBe(['ok', null], AppProcess::output($process));
    }

    // Procesy píší skutečným časem, ne časem testu.
    Outbound::resetClock();
    expect(allowRules($this))->toHaveCount(1);
});

it('v noci jde povolení dát i s odkladem', function () {
    Outbound::at('2026-11-09 23:00');
    FixedTurnOrigins::allow(InitiatedBy::Tradesman);
    $card = allowMessageCard($this);
    $later = ['decision' => 'approve', 'send_at' => '2026-11-10T07:00:00Z', 'allow' => ['area' => 'messages', 'for' => 'customer']];
    expect(allowOffered($this, $card))->toHaveCount(4)->toContain($later);

    allowAnswer($this, $card, $later)->assertOk();

    expect(allowRules($this))->toHaveCount(1)
        ->and(Answer::given(Proposals::load($this->scene->company, $card)->answer ?? []))->toEqual(['decision' => 'approve', 'send_at' => '2026-11-10T07:00:00Z']);
});

it('kartu cizí firmy s povolením nepotvrdí', function () {
    $card = allowMessageCard($this);
    ['token' => $token, 'company' => $foreign] = CompanyDetailsApi::owner($this);

    $this->withToken($token)->postJson("/api/companies/{$foreign}/proposals/{$card}/answer", ['answer' => ['decision' => 'approve', 'allow' => ['area' => 'messages', 'for' => 'everyone']]], IdempotencyKey::header())->assertNotFound();

    allowNothingWritten($this, $card);
});

it('žádost o termín i dotaz na nepotvrzený termín, kde se kříží dvě dohody: řeknou proč a volba střet u zákazníka vyřeší', function (string $kind) {
    Rules::id(Rules::agree($this->scene->company, AutonomyKind::NAME, 'person', $this->scene->customerId, Rules::COMPOSED, ['level' => 'act']));
    allowLater();
    allowAgreed($this, 'ask', 'appointments');
    if ($kind === 'appointment_request') {
        allowHeld($this, $this->scene);
    } else {
        $this->scene->held($this->scene->tradesman(), Appointments::slot('2026-11-11 13:00'));
        Outbound::at('2026-11-10 14:00');
        foreach (range(1, 2) as $ignored) {
            Appointments::timers();
            app(EventConsumers::class)->run();
        }
    }
    $cards = fn (): array => array_values(array_filter($this->withToken($this->token)->getJson("/api/companies/{$this->companyId}/proposals")->assertOk()->json('proposals'), fn (array $card): bool => $card['type'] === 'question'));
    [$card] = $cards();
    $offered = allowOffered($this, $card['id']);

    expect($card['payload']['kind'])->toBe($kind)
        ->and($card['asks_because'])->toBe('Ptám se, protože se tu kříží dvě naše dohody: „Ve všem jednej sama.“ a „Ve věcech o termínech se nejdřív zeptej.“')
        ->and(array_column($offered, 'allow'))->toBe([ALLOW_APPOINTMENTS]);

    allowAnswer($this, $card['id'], $offered[0])->assertOk();

    $prevailing = array_values(array_filter(allowRules($this), fn (RuleInEffect $rule): bool => $rule->settles !== []));
    expect($cards())->toBe([])
        ->and(array_map(fn (RuleInEffect $rule): array => [$rule->scopeId, $rule->params], $prevailing))->toBe([[$this->scene->customerId, ['level' => 'act', 'topic' => 'appointments']]]);
})->with(['appointment_request', 'appointment_unconfirmed']);

it('Bára povolení za uživatele větou dát nemůže', function () {
    $card = allowMessageCard($this);

    $answered = CompanyActions::run($this->scene->company, new AnswerCardBySentence($card, ['decision' => 'approve', 'allow' => ['area' => 'messages', 'for' => 'everyone']], 'Jo, pošli to.'), actor: $this->scene->assistantFor());

    expect($answered->rejectionCode(''))->toBe('invalid_answer');
    allowNothingWritten($this, $card);
});
