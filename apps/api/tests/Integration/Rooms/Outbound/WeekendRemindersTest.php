<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Weekend\WeekendQuestion;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\Outbound\Settings\SetWeekendReminders;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\WeekendReminderAgreement;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Výslovně zakázaný víkend a připomínka termínu (#36, zakladatel 3. 11. 2026 k review #186:
 * „jestli vyslovne zakazal, tak se ho zeptame jestli to plati i na tyhle veci atd. privilegia
 * davame vpodstate na vse“ a „Hned při zdržení (Doporučeno)“). Připomínka o víkendu neodejde,
 * Bára se zeptá hned při zdržení a jednou za firmu; odpověď je dohoda firmy (#1619). Po „smí“ odejde ještě
 * zdržená připomínka, po „ponechat“ ne. Otázku zakládá konzument, proto bez obalující transakce.
 * 7. a 14. 11. 2026 jsou soboty.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** Firma s oknem Po–Pá 8–18 a výslovně zakázaným víkendem. */
function companyWithForbiddenWeekend(): Company
{
    $a = Companies::create('Hájek podlahy');
    Outbound::window($a, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []]);

    return $a;
}

/** Připomínka termínu zákazníkovi `$customer` s lhůtou `$validUntil`, zařazená teď. */
function weekendReminder(Company $company, array $customer, string $validUntil): string
{
    return Outbound::queued($company, Outbound::send($company, $customer['room'], Outbound::appointmentReminder($validUntil), InitiatedBy::Assistant))->id;
}

/** Odpověď řemeslníka z dohody firmy; `null` = neodpověděl. */
function weekendAnswer(Company $company): ?bool
{
    return CompanyContext::run($company->id, fn () => app(WeekendReminderAgreement::class)->allowed());
}

/** Řemeslník odpoví na poslední otázku o víkendu a odpověď se provede. */
function answerWeekendQuestion(Company $company, string $option): void
{
    $questions = Outbound::proposals($company);
    Proposals::answer($company, Proposals::tradesman($company), $questions[count($questions) - 1]->id, ['option' => $option]);
    app(EventConsumers::class)->run();
}

/** Řemeslník v čase `$at` ukončí platnou dohodu o připomínkách o víkendu. */
function endWeekendAgreement(Company $company, string $at): void
{
    Outbound::at($at);
    $agreement = Rules::inEffect($company, 'weekend_reminders', new RuleTarget);
    expect(CompanyActions::run($company, new EndRule((string) $agreement?->versionId), actor: Rules::tradesman($company))->ok())->toBeTrue();
}

/** Běh plánovače v čase `$at` a po něm konzument otázek. */
function dispatchAndAsk(string $at): void
{
    Outbound::dispatch($at);
    app(EventConsumers::class)->run();
}

/** Zaseknutý konzument otázek firmy (B-1 z review #186, kolo 5: konflikt klíče druhé otázky). */
function blockedQuestions(Company $company): int
{
    return DB::connection(Connections::OWNER)->table('event_consumer_blocks')->where('company_id', $company->id)->where('consumer', 'rooms.outbound_questions')->count();
}

it('zakázaný víkend ve dvou místnostech: hned při zdržení jedna otázka a žádná blokace; po „smí“ odejdou obě připomínky ještě ve lhůtě i další o víkendu', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    $dvorak = Outbound::customer($a, 'sms', '+420602111222');
    $first = weekendReminder($a, $novak, '2026-11-07 12:00');
    $second = weekendReminder($a, $dvorak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();
    $questions = Outbound::proposals($a);

    expect($questions)->toHaveCount(1)
        ->and($questions[0])->type->toBe('question')->payload->toEqual(['kind' => 'weekend_reminders'])
        ->and(blockedQuestions($a))->toBe(0)
        ->and(Outbound::sms())->toBe([]);

    Proposals::answer($a, Proposals::tradesman($a), $questions[0]->id, ['option' => 'allow']);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-07 10:30');
    Outbound::at('2026-11-14 10:00');
    $next = Outbound::queued($a, Outbound::send($a, $novak['room'], Outbound::appointmentReminder('2026-11-14 12:00'), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-14 10:01');

    expect(weekendAnswer($a))->toBeTrue()
        ->and(Outbound::message($a, $first)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($a, $second)->status)->toBe(OutboundStatus::Sent)
        ->and($next->held_until)->toBeNull()
        ->and(Outbound::message($a, $next->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and(blockedQuestions($a))->toBe(0);
});

it('řemeslník odpoví „ponechat“: zdržená připomínka neodejde, ve lhůtě se stáhne a další zakázaný víkend se už neptá', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    $first = weekendReminder($a, $novak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();

    Proposals::answer($a, Proposals::tradesman($a), Outbound::proposals($a)[0]->id, ['option' => 'keep']);
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-07 10:30');
    $waiting = Outbound::message($a, $first)->status;
    Outbound::dispatch('2026-11-07 12:00');
    Outbound::at('2026-11-14 10:00');
    $dvorak = Outbound::customer($a, 'sms', '+420602111222');
    $second = weekendReminder($a, $dvorak, '2026-11-14 12:00');
    Outbound::dispatch('2026-11-14 10:30');
    // Uprostřed lhůty: zákaz platí, zpráva čeká až do jejího konce (12:00 v Praze).
    $midway = Outbound::message($a, $second);
    $sentMidway = Outbound::sms();
    Outbound::dispatch('2026-11-14 12:00');
    app(EventConsumers::class)->run();

    expect(weekendAnswer($a))->toBeFalse()
        ->and($midway->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::zulu($midway->held_until))->toBe('2026-11-14 11:00')
        ->and($sentMidway)->toBe([])
        ->and($waiting)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $first))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('past_valid_until')
        ->and(Outbound::sms())->toBe([])
        // O druhém víkendu si okno o otázku ani neřeklo.
        ->and(CompanyActions::events($a, 'room.message_held'))->toHaveCount(1)
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and(blockedQuestions($a))->toBe(0);
});

it('řemeslník odpoví „ponechat“ a další připomínka se zdrží dřív, než se odpověď provede: otázka zůstane jedna', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    $dvorak = Outbound::customer($a, 'sms', '+420602111222');
    weekendReminder($a, $novak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();

    Proposals::answer($a, Proposals::tradesman($a), Outbound::proposals($a)[0]->id, ['option' => 'keep']);
    $second = weekendReminder($a, $dvorak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();
    // Zdržení zapsané před odpovědí, které se zpracuje až po jejím provedení.
    $late = CompanyContext::run($a->id, fn () => app(WeekendQuestion::class)->ask(Outbound::message($a, $second), 2, null, null));

    expect(weekendAnswer($a))->toBeFalse()
        ->and($late)->toBeNull()
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and(blockedQuestions($a))->toBe(0);
});

it('řemeslník dohodu z odpovědi ukončí: další připomínka o zakázaném víkendu neodejde a Bára se zeptá znovu', function (string $answer) {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    weekendReminder($a, $novak, '2026-11-07 10:15');
    app(EventConsumers::class)->run();
    Proposals::answer($a, Proposals::tradesman($a), Outbound::proposals($a)[0]->id, ['option' => $answer]);
    app(EventConsumers::class)->run();
    $agreement = Rules::inEffect($a, 'weekend_reminders', new RuleTarget);

    Outbound::at('2026-11-07 11:00');
    CompanyActions::run($a, new EndRule((string) $agreement?->versionId), actor: Rules::tradesman($a));
    Outbound::at('2026-11-14 10:00');
    $next = weekendReminder($a, $novak, '2026-11-14 12:00');
    app(EventConsumers::class)->run();
    Outbound::dispatch('2026-11-14 10:30');

    expect($agreement)->not->toBeNull()
        ->and(weekendAnswer($a))->toBeNull()
        ->and(Outbound::message($a, $next)->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::proposals($a))->toHaveCount(2)
        ->and(blockedQuestions($a))->toBe(0);
})->with(['smí' => 'allow', 'ponechat' => 'keep']);

/*
 * Změna dohody a zprávy, které kvůli víkendu čekají (#1619, zakladatel 27. 12. 2026: „Zeptat se znovu (Recommended)“):
 *
 * | případ | výsledek |
 * |---|---|
 * | na zprávu se Bára už ptala, „smí“, ukončení dřív, než odešla | neodejde, Bára se na ni zeptá znovu |
 * | „platí i pro ně“, ukončení ve lhůtě | neodejde, Bára se zeptá hned, ne až u další připomínky |
 * | ukončení v pátek, zpráva čeká na sobotu | zeptá se už v pátek |
 * | nové „smí“ | zdržená zpráva odejde ve lhůtě |
 * | víc zdržených zpráv, opakovaný běh | jedna otázka |
 * | ukončení po lhůtě | zpráva se stáhne, bez otázky |
 * | mail, který čekal déle než den, a „smí“ | odejde, nepropadne stářím |
 * | zpráva stihne pondělí | po ukončení počká na pondělí, bez otázky |
 */

it('ukončená dohoda: na zdrženou připomínku, na kterou se Bára už ptala, se zeptá znovu a pošle ji až po novém „smí“', function (string $answer) {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $novak = Outbound::customer($a, 'sms');
    $message = weekendReminder($a, $novak, '2026-11-07 12:00');
    app(EventConsumers::class)->run();
    answerWeekendQuestion($a, $answer);

    if ($answer === 'keep') {
        // Zákaz platí i pro ně: zpráva už zase čeká na konec lhůty, ne na běh plánovače.
        dispatchAndAsk('2026-11-07 10:04');
        expect(Outbound::zulu(Outbound::message($a, $message)->held_until))->toBe('2026-11-07 11:00');
    }
    // Řemeslník si to rozmyslí dřív, než zpráva stihla odejít; podruhé stejně (třetí otázka).
    endWeekendAgreement($a, '2026-11-07 10:05');
    dispatchAndAsk('2026-11-07 10:06');
    $second = count(Outbound::proposals($a));
    answerWeekendQuestion($a, $answer);
    endWeekendAgreement($a, '2026-11-07 10:10');
    dispatchAndAsk('2026-11-07 10:11');
    dispatchAndAsk('2026-11-07 10:12');
    $third = count(Outbound::proposals($a));
    $sentBefore = Outbound::sms();
    $waiting = Outbound::message($a, $message)->status;
    answerWeekendQuestion($a, 'allow');
    Outbound::dispatch('2026-11-07 10:20');

    expect($second)->toBe(2)
        ->and($third)->toBe(3)
        ->and($sentBefore)->toBe([])
        ->and($waiting)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($a, $message)->status)->toBe(OutboundStatus::Sent)
        ->and(blockedQuestions($a))->toBe(0);
})->with(['smí' => 'allow', 'ponechat' => 'keep']);

it('ukončení v pátek večer: na připomínky čekající na sobotu se Bára zeptá hned, jednou za firmu; v sobotu bez odpovědi neodejdou a po lhůtě se stáhnou', function () {
    [$a, $b] = [companyWithForbiddenWeekend(), companyWithForbiddenWeekend()];
    Outbound::at('2026-11-06 19:00');
    $messages = [];
    foreach ([$a, $b] as $company) {
        CompanyActions::run($company, new SetWeekendReminders(true), actor: Rules::tradesman($company));
        $messages[$company->id] = array_map(
            fn (string $phone): string => weekendReminder($company, Outbound::customer($company, 'sms', $phone), '2026-11-07 12:00'),
            ['+420602111222', '+420602111333'],
        );
    }
    $held = Outbound::zulu(Outbound::message($a, $messages[$a->id][0])->held_until);
    $ordinary = Outbound::initiated($a);

    endWeekendAgreement($a, '2026-11-06 23:00');
    $untouched = Outbound::message($a, $ordinary->id);
    dispatchAndAsk('2026-11-06 23:01');
    $onFriday = count(Outbound::proposals($a));
    dispatchAndAsk('2026-11-06 23:02');
    dispatchAndAsk('2026-11-07 08:30');
    $statuses = array_map(fn (string $id) => Outbound::message($a, $id)->status, $messages[$a->id]);
    $other = array_map(fn (string $id) => Outbound::message($b, $id)->status, $messages[$b->id]);
    dispatchAndAsk('2026-11-07 12:00');

    expect($held)->toBe('2026-11-07 07:00')
        ->and($onFriday)->toBe(1)
        ->and($statuses)->toBe([OutboundStatus::Queued, OutboundStatus::Queued])
        // Zprávy v obyčejném okně firmy se dohoda netýká.
        ->and(Outbound::zulu($untouched->held_until))->toBe('2026-11-09 07:00')
        // Druhé firmě dohoda platí dál.
        ->and($other)->toBe([OutboundStatus::Sent, OutboundStatus::Sent])
        ->and(Outbound::sms())->toHaveCount(2)
        ->and(Outbound::message($a, $messages[$a->id][0])->status_reason)->toBe('past_valid_until')
        ->and(Outbound::proposals($a))->toHaveCount(1)
        ->and(Outbound::proposals($b))->toBe([]);
});

it('ukončení až po lhůtě zdržené připomínky: stáhne se a Bára se na ni neptá', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $message = weekendReminder($a, Outbound::customer($a, 'sms'), '2026-11-07 10:30');
    app(EventConsumers::class)->run();
    answerWeekendQuestion($a, 'keep');

    endWeekendAgreement($a, '2026-11-07 10:30');
    dispatchAndAsk('2026-11-07 10:31');

    expect(Outbound::message($a, $message))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('past_valid_until')
        ->and(Outbound::proposals($a))->toHaveCount(1);
});

it('připomínka mailem, která čekala déle než den, po „smí“ odejde a nepropadne stářím', function (bool $endedMeanwhile) {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-06 19:00');
    $message = weekendReminder($a, Outbound::customer($a, 'email'), '2026-11-08 18:00');
    app(EventConsumers::class)->run();
    Outbound::at('2026-11-08 10:00');
    if ($endedMeanwhile) {
        answerWeekendQuestion($a, 'keep');
        dispatchAndAsk('2026-11-08 10:01');
        endWeekendAgreement($a, '2026-11-08 10:05');
        dispatchAndAsk('2026-11-08 10:06');
        expect(Outbound::message($a, $message)->status)->toBe(OutboundStatus::Queued);
    }
    answerWeekendQuestion($a, 'allow');
    dispatchAndAsk('2026-11-08 10:20');

    expect(Outbound::message($a, $message)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::proposals($a))->toHaveCount($endedMeanwhile ? 2 : 1);
})->with(['hned „smí“' => false, '„ponechat“, ukončení a nové „smí“' => true]);

it('stažená otázka se opakovaným zpracováním téhož zdržení nevrátí, ani když se mezitím změní jiná dohoda; nový pokus zprávy se zeptá', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-07 10:00');
    $message = weekendReminder($a, Outbound::customer($a, 'sms'), '2026-11-07 12:00');
    app(EventConsumers::class)->run();
    answerWeekendQuestion($a, 'keep');
    endWeekendAgreement($a, '2026-11-07 10:05');
    dispatchAndAsk('2026-11-07 10:06');
    $ask = fn (int $attempt) => CompanyContext::run($a->id, fn () => app(WeekendQuestion::class)->ask(Outbound::message($a, $message), $attempt, null, null));
    $asked = Outbound::proposals($a);
    CompanyActions::run($a, new WithdrawProposal($asked[1]->id), actor: Actor::assistant($a->id));

    Outbound::at('2026-11-07 10:10');
    Rules::messagesDefault($a);
    $ask(1);
    $repeated = count(Outbound::proposals($a));
    $ask(2);

    expect($asked)->toHaveCount(2)
        ->and($repeated)->toBe(2)
        ->and(Outbound::proposals($a))->toHaveCount(3);
});

it('nové „smí“ v noci: připomínka zahájená Bárou počká na ráno za zdí', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-06 23:00');
    $message = weekendReminder($a, Outbound::customer($a, 'sms'), '2026-11-07 12:00');
    app(EventConsumers::class)->run();
    answerWeekendQuestion($a, 'allow');
    dispatchAndAsk('2026-11-06 23:10');
    $atNight = Outbound::sms();
    dispatchAndAsk('2026-11-07 08:00');

    expect($atNight)->toBe([])
        ->and(Outbound::message($a, $message)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::proposals($a))->toHaveCount(1);
});

it('ukončená dohoda a připomínka s lhůtou až v pondělí: počká na pondělí ráno a odejde bez otázky', function () {
    $a = companyWithForbiddenWeekend();
    Outbound::at('2026-11-06 19:00');
    CompanyActions::run($a, new SetWeekendReminders(true), actor: Rules::tradesman($a));
    $message = weekendReminder($a, Outbound::customer($a, 'sms'), '2026-11-09 08:30');

    endWeekendAgreement($a, '2026-11-06 20:00');
    dispatchAndAsk('2026-11-06 20:01');
    dispatchAndAsk('2026-11-07 10:00');
    $held = Outbound::zulu(Outbound::message($a, $message)->held_until);
    dispatchAndAsk('2026-11-09 08:00');

    expect($held)->toBe('2026-11-09 07:00')
        ->and(Outbound::message($a, $message)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::proposals($a))->toBe([]);
});
