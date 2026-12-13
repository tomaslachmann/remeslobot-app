<?php

use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGrantedRisk;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Actions\Risk\RequestUntilGranted\RequestUntilGranted;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\People\Actions\CreatePerson;
use Tests\Support\Arch\ActionTypes;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\UndeclaredCommit;
use Tests\Support\Risk\UndeclaredJobWrite;

/*
 * Odvozená třída rizika (#212, ADR 0041): třída je statická deklarace na typu akce (značka
 * třídy, nebo odvození z typu jako `RequiresSignature`), nikdy argument modelu. Třídy jsou
 * moduly v `Actions/Risk/<Třída>`; jádro akcí se podle třídy nevětví.
 */
const RISK_DIR = 'app/Domain/Actions';

/**
 * Moduly tříd rizika z jejich podsložek (bez kontejneru: architektonický test aplikaci nespouští).
 *
 * @return list<RiskClass>
 */
function riskClassModules(): array
{
    $modules = [];

    foreach (array_keys(PhpFiles::under(RISK_DIR.'/Risk')) as $path) {
        $class = new ReflectionClass(PhpFiles::classOf($path));

        if ($class->isInstantiable() && $class->implementsInterface(RiskClass::class)) {
            $modules[] = $class->newInstance();
        }
    }

    return $modules;
}

test('odvozená třída rizika: každý typ akce nad daty firmy deklaruje aspoň jednu třídu', function () {
    $modules = riskClassModules();
    $undeclared = [];

    foreach (ActionTypes::company() as $type) {
        $claimed = array_filter($modules, fn (RiskClass $module) => array_filter($module->markers(), fn (string $marker) => is_a($type, $marker, true)) !== []);

        if ($claimed === []) {
            $undeclared[] = $type;
        }
    }

    expect(array_map(fn (RiskClass $module) => $module->name(), $modules))->toEqualCanonicalizing(['free', 'free_for_user', 'confirm_until_granted', 'request_until_granted', 'always_confirm', 'always_propose', 'customer_never'])
        ->and($undeclared)->toBe([]);
});

test('jádro akcí nezná jména tříd rizika, jen rozhraní a registr', function () {
    $names = RegistryModules::names(RISK_DIR, ['Risk']);

    expect($names)->toContain('free', 'customer_never')
        ->and(RegistryModules::literalsInCore(RISK_DIR, ['Risk'], $names))->toBe([]);
});

/**
 * Typy, které se ptají na povolení nebo potvrzení (`ConfirmUntilGranted`, `RequestUntilGranted`,
 * `RequiresSignature`, `AlwaysConfirm`, a `FreeForUser`, který se parťáka v rozhovoru se zákazníkem ptá jako
 * `ConfirmUntilGranted`) a nedeklarují právě jedno z `ConcernsCustomer` a `ConcernsNoCustomer`.
 * `FreeForUser` s `CustomerNever` (data lidí) parťák v rozhovoru se zákazníkem nedostane nikdy,
 * takže zákazníka deklarovat nemusí (review #348, kolo 2, L1).
 *
 * @param  list<class-string>  $types
 * @return list<class-string>
 */
function undeclaredCustomers(array $types): array
{
    $asks = fn (string $type): bool => array_filter([ConfirmUntilGranted::class, RequestUntilGranted::class, RequiresSignature::class, AlwaysConfirm::class], fn (string $marker) => is_a($type, $marker, true)) !== []
        || (is_a($type, FreeForUser::class, true) && ! is_a($type, CustomerNever::class, true));

    return array_values(array_filter($types, fn (string $type) => $asks($type) && is_a($type, ConcernsCustomer::class, true) === is_a($type, ConcernsNoCustomer::class, true)));
}

test('rozsah zákazníka (review #348 S3): každá akce, která se ptá na povolení nebo potvrzení, deklaruje zákazníka, nebo výslovně žádného', function () {
    expect(undeclaredCustomers(ActionTypes::company()))->toBe([]);
});

test('test deklarace zákazníka umí selhat: akce bez deklarace neprojde', function () {
    expect(undeclaredCustomers([UndeclaredCommit::class, CommitToCustomer::class, UndeclaredJobWrite::class, CreatePerson::class]))->toBe([UndeclaredCommit::class, UndeclaredJobWrite::class]);
});

/*
 * Povolení oblasti nahrazuje podpis jen u příkazů z tohoto seznamu (#275, zakladatel 5. 11. 2026).
 * Dnes je v něm jen vystavení faktury (#48). Každý přidaný příkaz je vidět v diffu a v review.
 * Příkaz „vždy na potvrzení“ (sleva, dobropis) mezi ně patřit nesmí, brána by ho stejně jen navrhla.
 */
test('povolení nahrazuje podpis jen u schváleného seznamu příkazů a žádný z nich není AlwaysConfirm', function () {
    $approved = [IssueDocument::class];
    $replacing = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, GrantReplacesSignature::class, true)));

    expect($replacing)->toEqualCanonicalizing($approved)
        ->and(array_values(array_filter($replacing, fn (string $type) => is_a($type, AlwaysConfirm::class, true))))->toBe([]);
});

test('podpis není vlastnost akce: nepatří do vstupu, který se porovnává při opakování', function () {
    $signed = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, RequiresSignature::class, true)));

    expect($signed)->not->toBe([])
        ->and(array_values(array_filter($signed, fn (string $type) => property_exists($type, 'signature'))))->toBe([]);
});

/*
 * `Actor::actsWithGrant()` nese příznak brány pro typ nástroje, ne rozhodnutí akce samé. Spolehnout
 * se na něj jde jen u akcí `ConfirmUntilGranted` a `RequestUntilGranted`: ty pod stropem s povolením
 * projdou jen s vlastním povolením pro svůj typ i zákazníka (review #348, kolo 2, L2). V termínech
 * ho čte jediný bod, strana parťáka (`AssistantParty`); pevná hranice i přechod do domluveného se
 * ptají jí (#753). Dál ho čte třída rizika `RequestUntilGranted`, která tu pojistku drží (#345),
 * a `Actions::run` u `GrantReplacesSignature`: taková akce má `RequiresSignature`, tedy vždy
 * `ConfirmUntilGranted` (#275). Akce termínu s `CustomerNever` (zápis domluveného mimo aplikaci, #1598) parťák
 * na straně zákazníka vůbec neprovede, ani pod stropem s povolením, takže příznak povolení u ní nic neotevře.
 * `Proposer::chosenBy()` z něj bere jen zapsaný původ času u podržení a jiného času (obě akce na povolení, #1615):
 * původ „vybrala Bára“ nic neotevře, potvrzení za zákazníka v rozhovoru naopak zavře.
 */
test('příznak povolení čtou jen strana parťáka v termínech a Actions::run a všechny akce termínů jsou ConfirmUntilGranted, RequestUntilGranted, nebo zákazníkovi zakázané', function () {
    $readers = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => str_contains($code, 'actsWithGrant()')));
    $appointmentActions = array_filter(ActionTypes::company(), fn (string $type) => str_starts_with($type, 'App\\Domain\\Appointments\\Actions\\'));

    $allowed = ['app/Domain/Actions/Actor.php', 'app/Domain/Actions/Actions.php', 'app/Domain/Actions/Risk/RequestUntilGranted/RequestUntilGrantedRisk.php', 'app/Domain/Appointments/Parties/Assistant/AssistantParty.php', 'app/Domain/Appointments/Proposer.php'];

    expect(array_values(array_diff($readers, $allowed)))->toBe([])
        ->and(is_a(GrantReplacesSignature::class, RequiresSignature::class, true))->toBeTrue()
        ->and((new ConfirmUntilGrantedRisk)->markers())->toContain(RequiresSignature::class)
        ->and($appointmentActions)->not->toBe([])
        ->and(array_values(array_filter($appointmentActions, fn (string $type) => ! is_a($type, ConfirmUntilGranted::class, true) && ! is_a($type, RequestUntilGranted::class, true) && ! is_a($type, CustomerNever::class, true))))->toBe([]);
});

/*
 * Poptávka z rozhovoru se zákazníkem je volná jen v nástroji podržení termínu (rozhodnutí
 * manažera G5 k #345) a v nástroji nové poptávky (#445, zakladatel: „Ano, z každé nové žádosti“).
 * Zakládá ji jediné sdílené místo poptávky, které ty nástroje používají (#1188). Jinde se zakázka
 * zakládá přes `CreateJob`, který parťák v rozhovoru se zákazníkem dostane jen s povolením.
 */
test('volnou poptávku OpenEnquiry zakládá jen sdílené místo poptávky', function () {
    $creators = array_keys(array_filter(PhpFiles::under('app'), fn (string $code) => preg_match('~\bnew\s+(?:\\\\?App\\\\Domain\\\\Jobs\\\\Actions\\\\)?OpenEnquiry\s*\(~', PhpFiles::withoutComments($code)) === 1));

    expect($creators)->toBe(['app/Domain/Assistant/Tools/EnquiryOfTurn/EnquiryOfTurn.php']);
});
