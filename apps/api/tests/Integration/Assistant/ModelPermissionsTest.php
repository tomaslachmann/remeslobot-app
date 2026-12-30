<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Rules;

/*
 * Co model čte o své samostatnosti (#56; zakladatel 25. 12. 2026: „Dohody musi vsude fungovat stejne i hlidac“): dohoda o
 * samostatnosti je oprávnění pro bránu, ne pokyn pro model (`AutonomyRules::forModel()`).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | tah řemeslníka a složka myšlení | tatáž povolení a zákazy; „zeptej se“ ani jako úroveň, ani jako věta dohody; zákaz jen jednou, větou se neopakuje |
 * | dohoda o odpovědích zákazníkům (vynucuje ji brána a fronta) | jako věta v žádném režimu |
 * | zákaz o penězích s výjimkou pro nabídky | mezi zákazy jen peníze |
 * | zákaz o penězích bez výjimky, nabídky a termíny „sama“ | nabídky jsou ve střetu (#2548): Bára se ptá, takže nejsou ani mezi povoleními, ani mezi zákazy |
 * | totéž a řemeslník u střetu řekl „Jednej sama“ | nabídky mezi povoleními, peníze mezi zákazy |
 * | zákaz o penězích, nabídky „sama“ jen z výchozí dohody | střet to není: peníze i nabídky jen mezi zákazy |
 * | dohoda jiného druhu ve složce myšlení | dál jako věta |
 * | tah zákazníka | „zeptej se“ v žádné podobě; přehled nedostane (#586) |
 */

uses(CleanDatabase::class);

/** Ve všem se ptá, termíny a nabídky sama; o penězích nepíše, nabídky ale připomíná. Naposled „u podkladů pro účetní se ptej“. */
function modelPermissionsAgreed(Company $company): void
{
    // Dohody vznikly před chvílí: začátek tahu zákazníka je čas databáze, který se v testu neposouvá.
    test()->travel(-10)->minutes();
    $agree = function (string $kind, array $params) use ($company): void {
        test()->travel(1)->minutes();
        Rules::id(Rules::agree($company, $kind, 'company', null, Rules::COMPOSED, $params));
    };
    $agree('autonomy', ['level' => 'ask']);
    $agree('autonomy', ['level' => 'act', 'area' => 'appointments']);
    $agree('autonomy', ['level' => 'act', 'area' => 'quote_follow_ups']);
    $agree('never_initiate', ['forbids' => true, 'topic' => 'money']);
    $agree('never_initiate', ['forbids' => false, 'topic' => 'quote_follow_ups']);
    $agree('autonomy', ['level' => 'ask', 'area' => 'accountant_pack']);
    $agree('customer_replies', ['show_first' => false]);
    Rules::id(Rules::agree($company, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));
    test()->travelBack();
}

/** Celý podklad volání kromě nástrojů. */
function modelPermissionsText(Prompt $prompt): string
{
    return implode("\n", array_map(fn (PrefixSegment $segment) => $segment->text, $prompt->stablePrefix)).$prompt->system;
}

/** Ani úroveň, ani věta dohody „zeptej se“, ani „mi napřed ukaž“ z dohody o odpovědích. */
function modelPermissionsWithoutAsk(string $text): void
{
    expect($text)->not->toContain('"level":"ask"')
        ->not->toContain('"allows"')
        ->not->toContain('se nejdřív zeptej')
        ->not->toContain('`ask`')
        ->not->toContain('jen co potřebuje můj souhlas');
}

it('tah řemeslníka a složka myšlení nesou tatáž povolení a zákazy, „zeptej se“ ne', function () {
    $scene = Appointments::scene();
    modelPermissionsAgreed($scene->company);

    $prompt = TradesmanTurns::ask($scene, 'Co smíš dělat sama?', [Reply::withText('Podívám se.')])->prompts()[0];
    $tradesman = json_decode((string) strtok(strstr($prompt->system, '{"known_so_far":') ?: '', "\n"), true, flags: JSON_THROW_ON_ERROR);
    $dossier = Dossiers::of($scene->company, CueSubject::COMPANY, $scene->company->id);
    $text = Dossiers::text($scene->company, CueSubject::COMPANY, $scene->company->id);

    foreach ([$tradesman, $dossier] as $facts) {
        expect($facts['autonomy'])->toBe([
            ['area' => 'appointments', 'level' => 'act'],
            ['area' => 'quote_follow_ups', 'level' => 'act'],
        ])->and($facts['never_initiate'])->toBe(['money']);
    }
    modelPermissionsWithoutAsk(modelPermissionsText($prompt));
    modelPermissionsWithoutAsk($text);
    // Ani povolení, ani zákaz se větou s pokynem neopakuje, ostatní dohody ano.
    expect($text)->not->toContain('jednej sama')->not->toContain('ahajovat zprávy')->not->toContain('nezahajuj')->toContain('„Nabídky urguj po pěti dnech.“ Řiď se tím');
});

it('nabídky „sama“ a později zákaz o penězích: tah řemeslníka i složka myšlení řeknou totéž, co brána', function (string $origin, bool $settled, array $allowed, array $forbidden) {
    $scene = Appointments::scene();
    Rules::id(Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));
    $remind = Rules::id(Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'act', 'area' => 'quote_follow_ups'], origin: $origin));
    Rules::id(Rules::agree($scene->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => 'money'], settles: $settled ? [$remind] : []));

    $prompt = TradesmanTurns::ask($scene, 'Co smíš dělat sama?', [Reply::withText('Podívám se.')])->prompts()[0];
    $tradesman = json_decode((string) strtok(strstr($prompt->system, '{"known_so_far":') ?: '', "\n"), true, flags: JSON_THROW_ON_ERROR);

    foreach ([$tradesman, Dossiers::of($scene->company, CueSubject::COMPANY, $scene->company->id)] as $facts) {
        expect(array_column($facts['autonomy'], 'area'))->toBe($allowed)
            ->and($facts['never_initiate'])->toBe($forbidden);
    }
})->with([
    'střet bez rozhodnutí' => ['sentence', false, ['appointments'], ['money']],
    'řemeslník řekl „Jednej sama“' => ['sentence', true, ['appointments', 'quote_follow_ups'], ['money']],
    'povolení jen výchozí' => ['default', false, ['appointments'], ['money', 'quote_follow_ups']],
]);

it('tah zákazníka „zeptej se“ nečte v žádné podobě', function () {
    Turns::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $company = Appointments::scene()->company;
    modelPermissionsAgreed($company);
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([ReplyTurns::call('Dobrý den, kde se oprava bude dělat?'), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);
    $text = modelPermissionsText($model->prompts()[0]);

    modelPermissionsWithoutAsk($text);
    expect($text)->toContain('Nabídky urguj po pěti dnech.')->not->toContain('"autonomy":')->not->toContain('"never_initiate":');
});
