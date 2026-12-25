<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Modes\Customer\InFlight\AnswersWaiting;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Na žádost, na kterou řemeslník odpověděl a zpráva s odpovědí čeká na jeho schválení, se ho Bára neptá podruhé (#1819,
 * živé přehrání PR #2361 K4d). Na „tak co ta sleva?“ přiložila tvrzení `handoff` s týmž tématem, nabídkou i procentem ve
 * 4 ze 6 tahů, i když čekající zprávu viděla. Rozhodují údaje tvrzení, text kód nečte (ADR 0041).
 *
 * | Odpověď řemeslníka a co zákaznice (tvrzení `handoff`) chce teď | Řemeslník dostane |
 * |---|---|
 * | sleva ťuknutím (čeká karta „Poslat nabídku?“) nebo větou (čeká zpráva navazujícího tahu); táž sleva, i bez procenta | jen „Znovu píše zákazník.“, čekající zpráva čeká dál |
 * | totéž vedle jiné odpovědi | odpověď odejde, jen „Znovu píše zákazník.“ |
 * | jiné procento | novou otázku |
 * | jiné téma | novou otázku |
 * | táž sleva, ale čekající zprávu nová odpověď ruší | novou otázku, čekající se stáhne |
 * | táž sleva, zprávu už řemeslník schválil | novou otázku |
 *
 * Že řemeslník odpověděl a na co, vidí tah stejně po ťuknutí i po větě.
 */

uses(CleanDatabase::class);

const ARO_PHONE = '+420777555444';

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Rules::messagesDefault($this->company);
    app(EventConsumers::class)->run();
    $customer = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', ARO_PHONE, 'Dostanu slevu 10 %?');
    $this->room = $customer['room'];
    $this->quote = CompanyActions::run($this->company, new CreateQuote(Jobs::create($this->company, $customer['person']), Quotes::content()))->data['quote_id'];
    expect(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    BlindFake::knows($this->quote, 'nabídka z přípravy testu; v rozhovoru je id z výsledku get_job_details');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [aroHandoff($this)])]);
    Turns::run($this->company, $this->room);
    $this->handoff = aroQuestions($this)[0];
    // Odpověď je pozdější než odeslaná nabídka i na zastavených hodinách databáze.
    Outbound::at('2026-11-09 10:30');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** @return array<string, mixed> tvrzení, že slevu (nebo jiné téma) rozhodne řemeslník */
function aroHandoff(mixed $test, ?int $discount = 1000, string $topic = 'discount'): array
{
    return ['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => $discount, 'quote_id' => $test->quote];
}

/** @return list<string> ID otázek řemeslníkovi v pořadí vzniku */
function aroQuestions(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('proposals')->where('type', 'question')->orderBy('created_at')->orderBy('id')->pluck('id')->all());
}

/** @return list<string> texty oznámení „Znovu píše zákazník.“ */
function aroBack(mixed $test): array
{
    return array_values(array_filter(CardAnswers::notices($test->company), fn (string $text): bool => $text === TurnQuestion::CUSTOMER_BACK));
}

/** Řemeslník slevu dal a zpráva s ní čeká na jeho schválení; vrátí ID čekající karty. */
function aroAnswered(mixed $test, string $how): string
{
    if ($how === 'ťuknutím') {
        CardAnswers::answer($test->scene, $test->handoff, ['option' => 'Po slevě 10 %: 6 300 Kč']);
    } else {
        FollowUpTurns::close($test->scene, $test->handoff, 'Ano, těch 10 % jí dej.');
        FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Pan Hájek vám slevu 10 % dá.', [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);
    }

    return FollowUpTurns::cards($test->company)[0]->id;
}

/** Zákaznice se ozve znovu a Bára odpoví `$text` s `$claims`. */
function aroAsksAgain(mixed $test, array $claims, string $text = 'Zeptám se.', ?bool $stands = true): FakeModel
{
    Outbound::at('2026-11-09 11:00');
    Rooms::sms($test->company, ARO_PHONE, 'Tak co ta sleva, víte už něco?');
    $model = FakeModel::swap([ReplyTurns::call($text, $claims, stands: $stands), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);

    return $model;
}

function aroStatus(mixed $test, string $card): ProposalStatus
{
    return Proposals::load($test->company, $card)->status;
}

it('táž sleva znovu, zatímco zpráva s odpovědí čeká: nová otázka nevznikne, řemeslník ví, že se zákaznice ozvala, a zpráva čeká dál', function (string $how, ?int $discount) {
    $waiting = aroAnswered($this, $how);

    $model = aroAsksAgain($this, [aroHandoff($this, $discount)]);
    $system = FollowUpTurns::turnPrompt($model)->system;

    expect(aroQuestions($this))->toBe([$this->handoff])
        ->and(aroBack($this))->toHaveCount(1)
        ->and(aroStatus($this, $waiting))->toBe(ProposalStatus::Pending)
        ->and(FollowUpTurns::cards($this->company))->toHaveCount(1)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        // Fakt o odpovědi vidí tah stejně, ať řemeslník ťukl, nebo odpověděl větou.
        ->and($system)->toContain('"answers_waiting_to_send":[{"id":"'.$this->handoff.'","topic_kind":"discount"')->toContain(AnswersWaiting::STATUS);
})->with(['ťuknutím' => 'ťuknutím', 'větou' => 'větou'])->with(['stejné procento' => 1000, 'bez procenta' => null]);

it('vedle jiné odpovědi: ta odejde a řemeslník druhou otázku k téže slevě nedostane', function () {
    aroAnswered($this, 'větou');

    aroAsksAgain($this, [['kind' => 'info', 'topic_id' => 'company_profile'], aroHandoff($this)], 'Kde se bude pracovat? A {claim:2}.');

    expect(aroQuestions($this))->toBe([$this->handoff])
        ->and(aroBack($this))->toHaveCount(1)
        ->and(array_last(FollowUpTurns::outbound($this->company, $this->room)))->toStartWith('Kde se bude pracovat?');
});

it('nová věc se neztratí: jiné procento nebo jiné téma založí novou otázku', function (int|string $wanted) {
    aroAnswered($this, 'větou');

    aroAsksAgain($this, [is_int($wanted) ? aroHandoff($this, $wanted) : aroHandoff($this, null, $wanted)]);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroBack($this))->toBe([]);
})->with(['15 %' => 1500, 'termín' => 'work_date']);

it('táž sleva, ale čekající zprávu nová odpověď ruší: řemeslník dostane otázku, ať nezůstane bez obojího', function () {
    $waiting = aroAnswered($this, 'větou');

    aroAsksAgain($this, [aroHandoff($this)], stands: false);

    expect(aroQuestions($this))->toHaveCount(2)
        ->and(aroStatus($this, $waiting))->toBe(ProposalStatus::Withdrawn);
});

it('zprávu už řemeslník schválil: další žádost o slevu je nová otázka', function () {
    CardAnswers::answer($this->scene, aroAnswered($this, 'větou'), ['decision' => 'approve']);

    aroAsksAgain($this, [aroHandoff($this)], stands: null);

    expect(aroQuestions($this))->toHaveCount(2);
});
