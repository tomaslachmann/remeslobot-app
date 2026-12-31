<?php

use App\Domain\Ai\Internal\Driver;
use Tests\Support\Arch\ClassReferences;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;
use Tests\Support\Arch\RegistryVariants;

test('jádro domény neodkazuje na konkrétní moduly pojmenovaných registrů', function () {
    // Vnořený registr patří do jedné varianty nadřazeného registru. Jeho jádro
    // kontrolujeme zvlášť, jinak by nadřazená kontrola celou variantu přeskočila.
    $nestedCore = [
        'Assistant/Modes/Customer/Channels/ChannelInstructionsRegistry.php' => 'Assistant/Modes/Customer',
        'Assistant/Modes/Watcher/Cues/Guards/CueGuards.php' => 'Assistant/Modes/Watcher/Cues',
        'Assistant/Tools/Calculate/Operations/CalculationOperations.php' => 'Assistant/Tools/Calculate',
        'Assistant/Tools/CalculateDate/Operations/CalendarOperations.php' => 'Assistant/Tools/CalculateDate',
        'Assistant/Tools/ProposeBankAccount/Operations/BankAccountOperations.php' => 'Assistant/Tools/ProposeBankAccount',
        'Assistant/Tools/ProposeCollisionResolution/Sides/CollisionSides.php' => 'Assistant/Tools/ProposeCollisionResolution',
        'Assistant/Tools/RecordPerson/Operations/PersonOperations.php' => 'Assistant/Tools/RecordPerson',
        'Assistant/Tools/Remember/Subjects/RememberSubjects.php' => 'Assistant/Tools/Remember',
        'Assistant/Tools/ReplyCustomer/Claims/ClaimKinds.php' => 'Assistant/Tools/ReplyCustomer',
        'Assistant/Tools/ReplyCustomer/Claims/Handoff/Topics/HandoffTopics.php' => 'Assistant/Tools/ReplyCustomer/Claims/Handoff',
        'Assistant/Tools/SendCustomerTemplate/Offers/TemplateOffers.php' => 'Assistant/Tools/SendCustomerTemplate',
        'Assistant/Tools/UpdateJobContact/Operations/JobContactOperations.php' => 'Assistant/Tools/UpdateJobContact',
        'Drawer/Records/Jobs/Sentences/JobSentences.php' => 'Drawer/Records/Jobs',
        'Evals/Kinds/Turn/Fixtures/Fixtures.php' => 'Evals/Kinds/Turn',
        'Evals/Kinds/Turn/Outcome/OutcomeChecks.php' => 'Evals/Kinds/Turn',
        'Proposals/Commands/CustomerReply/Contents/ReplyContents.php' => 'Proposals/Commands/CustomerReply',
        'Proposals/Types/Question/QuestionContents.php' => 'Proposals/Types/Question',
        'Rooms/Channels/Storefront/Authors/StorefrontAuthors.php' => 'Rooms/Channels/Storefront',
    ];

    // Výpočty dokladů fungují bez kontejneru: režimy DPH a základy ceny registruje sám registr,
    // typy dokladu service provider (#48).
    // Nástroje tahu skládá vlastní service provider vedle registru nástrojů: ten doménový přerostl strop délky; registry
    // operací a druhů uvnitř nástrojů mají další, protože přerostl i ten (#525). Kroky brány mají vlastní ze stejného důvodu (#1446).
    $wiring = [
        'Assistant' => ['AssistantServiceProvider.php', 'Gate/GateServiceProvider.php', 'Tools/TurnToolsServiceProvider.php', 'Tools/TurnToolOperationsServiceProvider.php', 'Tools/TurnToolRegistriesServiceProvider.php'],
        'Documents' => ['DocumentsServiceProvider.php', 'PriceBases/PriceBases.php', 'VatModes/VatModes.php'],
    ];

    $exceptions = [
        'Appointments/Lifecycle/Lifecycle.php: Timers/ReleaseUnconfirmed/ReleaseUnconfirmed' => 'ReleaseUnconfirmed::NAME je klíč časovače pro přechod Extend v AwaitingCustomer; stavová tabulka nevolá implementaci časovače.',
        'Proposals/Actions/WithdrawProposal.php: Withdrawals/System/SystemWithdrawal' => 'SystemWithdrawal je pevný výchozí důvod stažení parťákem, kterému volající důvod nedal (#1717 A3): jediné místo, přes které jdou všechna stažení bez člověka.',
        'Rooms/Outbound/Actions/RequeueOverInitiatedLimit.php: Outbound/Limits/Initiated/InitiatedLimit' => 'Akce je určena jen pro strop zahajovaných zpráv (příkaz SendOverInitiatedLimit): InitiatedLimit::NAME je kód stažení, který smí schválit, a kód výjimky, který uloží do limit_waiver.',
        'Rooms/Outbound/Actions/ClaimMessage.php: Outbound/Questions/Resend/ResendQuestion' => 'ResendQuestion::NAME ukládá klíč otázky při expiraci a při neúspěšném přeověření opakovaného pokusu.',
        'Rooms/Outbound/Dispatch/Dispatcher.php: Outbound/Questions/Resend/ResendQuestion' => 'ResendQuestion::NAME vybírá přes registr otázku, když se ani po dohledání neví, jestli zpráva došla.',
        'Rooms/Outbound/ApprovedReply.php: Outbound/Windows/Company/CompanyWindow' => 'CompanyWindow::NAME je pevné výchozí okno schválené odpovědi.',
        'Rooms/Outbound/CheckedReply.php: Outbound/Windows/Company/CompanyWindow' => 'CompanyWindow::NAME je pevné výchozí okno odpovědi po kontrole.',
        'Rooms/Outbound/Templates/MessageTemplate.php: Outbound/Windows/Company/CompanyWindow' => 'CompanyWindow::NAME je pevné výchozí okno šablony; specializovaná šablona může klíč přepsat.',
        'Rooms/Outbound/Tradesman/TradesmanText.php: Outbound/Windows/Company/CompanyWindow' => 'CompanyWindow::NAME je pevné výchozí okno pro text, který řemeslník napsal sám.',
        'Rules/Activities/DefaultActivityAgreement.php: Kinds/Activity/ActivityKind' => 'ActivityKind::NAME je druh, který pomocník migrací zapisuje; jiný druh dohody o činnosti není (#2540).',
        'Rules/Activities/DefaultActivityAgreement.php: Scopes/Company/CompanyScopeType' => 'CompanyScopeType::NAME je pevný rozsah: dohoda o činnosti je jen pro celou firmu (#2540).',
        'Rules/Kinds/CompanyAgreement.php: Scopes/Company/CompanyScopeType' => 'CompanyScopeType::NAME je pevný rozsah: zápis je jen pro dohody, které jsou pro celou firmu jedny.',
    ];

    // Výjimky, které `::NAME` navíc porovnávají. Každá další je větvení podle druhu.
    $compared = [
        'Rooms/Outbound/Actions/RequeueOverInitiatedLimit.php: Outbound/Limits/Initiated/InitiatedLimit' => 'Vstupní podmínka akce, ne větev: zprávu staženou z jiného důvodu než stropem zahajovaných zpráv akce odmítne (not_resendable).',
    ];

    // Složky variant tvoří dohromady hranici jádra. Pravidla krystalizace
    // nejsou NamedRegistry, ale jejich dosavadní kontrola zůstává součástí skupiny.
    $modulesByCore = ['Crystallization' => ['Rules']];

    // Složku variant určuje registr ({@see RegistryVariants}), jádrem je zbytek domény.
    foreach (RegistryVariants::folders() as $registry => $folder) {
        [$domain] = explode('/', $registry, 2);
        $core = $nestedCore[$registry] ?? $domain;
        expect($folder === $core)->toBeFalse("Registr {$registry} musí mít určenou složku variant.");
        $modulesByCore[$core][] = substr($folder, strlen($core) + 1);
    }

    $violations = [];
    foreach ($modulesByCore as $core => $modules) {
        $modules = array_values(array_unique($modules));
        foreach ($modules as $outer) {
            foreach ($modules as $inner) {
                expect(str_starts_with($inner, $outer.'/'))->toBeFalse(
                    "Registr {$core}/{$inner} by se skryl v {$outer}; určete jeho vlastní jádro.",
                );
            }
        }

        // Service provider skládá varianty na úrovni domény.
        $allowed = str_contains($core, '/') ? [] : ($wiring[$core] ?? [$core.'ServiceProvider.php']);

        foreach (RegistryModules::moduleClassesInCore("app/Domain/{$core}", $modules, $allowed) as $reference) {
            $violations[] = "{$core}/{$reference}";
        }
    }

    $expected = array_keys($exceptions);
    expect(array_values(array_diff($violations, $expected)))->toBe([], 'Nové odkazy na třídy variant.')
        ->and(array_values(array_diff($expected, $violations)))->toBe([], 'Zastaralé výjimky.')
        ->and(array_diff_key($compared, $exceptions))->toBe([], 'Porovnání bez výjimky.');

    foreach ($exceptions as $reference => $reason) {
        [$file, $module] = explode(': ', $reference, 2);
        [$domain] = explode('/', $file, 2);
        $class = PhpFiles::classOf("app/Domain/{$domain}/{$module}");
        $uses = [];

        foreach (ClassReferences::in((string) file_get_contents(PhpFiles::root()."/app/Domain/{$file}")) as $found) {
            if (strcasecmp($found['class'], $class) === 0 && $found['use'] !== ClassReferences::IMPORTED) {
                $uses[] = $found['use'];
            }
        }

        // Přípustné je jen `::NAME` jako hodnota: porovnání, rameno `match` i klíč pole je větvení podle druhu.
        // TODO(#538): Odhalit i literály jmen variant v jádře Outbound.
        $allowed = isset($compared[$reference]) ? [ClassReferences::COMPARED, ClassReferences::NAME] : [ClassReferences::NAME];
        sort($uses);
        expect(array_values(array_unique($uses)))->toBe($allowed, "{$reference}: {$reason}");
    }
});

test('konkrétní ovladače AI zná jen jejich vlastní soubor a service provider', function () {
    $dir = 'app/Domain/Ai';
    $drivers = [];
    foreach (array_keys(PhpFiles::under("{$dir}/Internal")) as $path) {
        $class = PhpFiles::classOf($path);
        if (is_subclass_of($class, Driver::class) && (new ReflectionClass($class))->isInstantiable()) {
            $drivers[$path] = $class;
        }
    }

    $violations = [];
    foreach (PhpFiles::under($dir) as $path => $code) {
        if ($path === "{$dir}/AiServiceProvider.php") {
            continue;
        }

        // Jména přeložená podle `namespace` a `use`: i relativní `Fake\FakeDriver`.
        $classes = array_map(strtolower(...), array_column(ClassReferences::in($code), 'class'));

        foreach ($drivers as $definition => $class) {
            if ($path !== $definition && in_array(strtolower($class), $classes, true)) {
                $violations[] = "{$path}: {$class}";
            }
        }
    }

    expect($drivers)->not->toBeEmpty()
        ->and($violations)->toBe([]);
});
