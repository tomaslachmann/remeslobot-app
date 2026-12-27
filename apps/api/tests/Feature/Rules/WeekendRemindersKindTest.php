<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Settings\SetWeekendReminders;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\WeekendReminderAgreement;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Připomínky o zakázaném víkendu jako dohoda firmy (`weekend_reminders`, #1619): zapisuje ji odpověď řemeslníka
 * (`SetWeekendReminders`), čte `WeekendReminderAgreement`. Otázka a odchod zpráv: WeekendRemindersTest, zámek: OutboundSettingsLockTest.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | neodpověděl | dohoda není, odpověď `null` |
 * | odpověděl „smí“ / „platí i pro ně“ | dohoda firmy s větou z kódu, původ návrh parťáka |
 * | stejná odpověď znovu | táž verze, nic nového |
 * | opačná odpověď | nová verze nahradí starou, platí jen ona |
 * | odpověď jménem parťáka nebo systému | odmítnutí, nic |
 * | ukončení dohody | karta řekne, že se Bára zeptá |
 * | uložená dohoda bez odpovědi | čtení selže a zaloguje se, `null` tiše nevrátí |
 * | dohoda s jiným tvarem, pro člověka | odmítnutí |
 * | jiná firma | odpověď nevidí |
 */

function weekendAllowed(Company $company): ?bool
{
    return CompanyContext::run($company->id, fn () => app(WeekendReminderAgreement::class)->allowed());
}

/** Odpověď řemeslníka; vrátí ID verze dohody. */
function answerWeekend(Company $company, bool $allowed): string
{
    return Rules::id(CompanyActions::run($company, new SetWeekendReminders($allowed), actor: Rules::tradesman($company)));
}

it('odpověď řemeslníka je dohoda firmy s větou z kódu; jiná firma ji nevidí', function (bool $allowed, string $sentence) {
    [$a, $b] = Companies::two();
    $before = weekendAllowed($a);

    $id = answerWeekend($a, $allowed);

    expect($before)->toBeNull()
        ->and(weekendAllowed($a))->toBe($allowed)
        ->and(weekendAllowed($b))->toBeNull()
        ->and(Rules::stored($a, $id))->toMatchArray(['kind' => 'weekend_reminders', 'scope_type' => 'company', 'scope_id' => $a->id, 'origin' => 'proposal', 'canonical_sentence' => $sentence])
        ->and(json_decode(Rules::stored($a, $id)['params'], true))->toBe(['allowed' => $allowed]);
})->with([
    'smí' => [true, 'Připomínky termínů zákazníkům smí chodit i o víkendu.'],
    'zákaz platí i pro ně' => [false, 'Zákaz víkendu platí i pro připomínky termínů.'],
]);

it('stejná odpověď nic nezmění, opačná platnou dohodu nahradí', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-11-04 08:00');
    $first = answerWeekend($a, false);
    $same = answerWeekend($a, false);
    $this->travelTo('2026-11-04 09:00');

    $changed = answerWeekend($a, true);

    expect($same)->toBe($first)
        ->and($changed)->not->toBe($first)
        ->and(weekendAllowed($a))->toBeTrue()
        ->and(Rules::stored($a, $changed)['supersedes_id'])->toBe($first)
        ->and(Rules::count($a))->toBe(2)
        ->and(Rules::count($a, 'rules'))->toBe(1);
});

it('dohodu nezapíše parťák ani systém', function () {
    $a = Companies::create('Hájek podlahy');
    $action = new SetWeekendReminders(true);

    expect(CompanyActions::run($a, $action, actor: Actor::assistantFor($a->id, (string) Outbound::tradesman($a)->id))->data['code'] ?? null)->toBe('tradesman_only')
        ->and(CompanyActions::run($a, $action)->data['code'] ?? null)->toBe('tradesman_only')
        ->and(Rules::count($a))->toBe(0);
});

it('po ukončení dohody se Bára zeptá: karta ukončení neslíbí jinou dohodu', function () {
    $a = Companies::create('Hájek podlahy');
    answerWeekend($a, true);
    $rule = Rules::inEffect($a, 'weekend_reminders', new RuleTarget) ?? throw new LogicException('Dohoda neplatí.');

    expect(CompanyContext::run($a->id, fn () => app(RuleBook::class)->after($rule)))->toBe(['sentences' => [], 'asks' => true, 'members' => false]);
});

it('uložená dohoda bez odpovědi shodí čtení a zaloguje se', function () {
    $a = Companies::create('Hájek podlahy');
    Rules::run($a, new InsertRow('rule_versions', Rules::row($a, Rules::identity($a), 'weekend_reminders', 'Zákaz víkendu platí i pro připomínky termínů.', '[2026-01-01 00:00:00+00,)')));
    Log::spy();

    expect(fn () => weekendAllowed($a))->toThrow(UnexpectedValueException::class);
    Log::shouldHaveReceived('error')->once();
});

it('dohoda potřebuje jen ano/ne', function (array $params) {
    $a = Companies::create('Hájek podlahy');

    expect(Rules::agree($a, 'weekend_reminders', 'company', null, Rules::COMPOSED, $params)->data['code'] ?? null)->toBe('invalid_rule_params')
        ->and(Rules::count($a))->toBe(0);
})->with([
    'nic' => [[]],
    'text místo ano/ne' => [['allowed' => 'ano']],
    'klíč navíc' => [['allowed' => true, 'week' => []]],
]);

it('dohoda platí jen pro celou firmu', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');

    expect(Rules::agree($a, 'weekend_reminders', 'person', $novak, Rules::COMPOSED, ['allowed' => true])->data['code'] ?? null)->toBe('scope_not_allowed');
});
