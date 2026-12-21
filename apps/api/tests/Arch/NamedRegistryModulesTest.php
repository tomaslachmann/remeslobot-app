<?php

use App\Domain\Ai\Internal\Driver;
use App\Support\Registry\NamedRegistry;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

test('jádro domény neodkazuje na konkrétní moduly pojmenovaných registrů', function () {
    // Jinak jsou varianty v podsložkách složky registru a jádrem je zbytek domény.
    $modulePaths = [
        'Contacts/Classification/ContactClassifier.php' => 'Classification/Rules',
        'Evals/Cases/CaseKinds.php' => 'Kinds',
        'Files/Scanning/VirusScanners.php' => 'Scanning/Scanners',
        'Proposals/Types/Question/QuestionContents.php' => 'Contents',
    ];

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
    // operací a druhů uvnitř nástrojů mají další, protože přerostl i ten (#525).
    $wiring = [
        'Assistant' => ['AssistantServiceProvider.php', 'Tools/TurnToolsServiceProvider.php', 'Tools/TurnToolOperationsServiceProvider.php', 'Tools/TurnToolRegistriesServiceProvider.php'],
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
        'Rooms/Outbound/Settings/SetWeekendReminders.php: Outbound/Windows/Weekends/WeekendWindow' => 'WeekendWindow::NAME omezuje uvolnění zpráv na víkendové připomínky po jejich povolení. Nastavení se přesune k dohodám a privilegiím (TODO(#194)).',
        'Rooms/Outbound/Tradesman/TradesmanText.php: Outbound/Windows/Company/CompanyWindow' => 'CompanyWindow::NAME je pevné výchozí okno pro text, který řemeslník napsal sám.',
    ];

    // Složky variant tvoří dohromady hranici jádra. Pravidla krystalizace
    // nejsou NamedRegistry, ale jejich dosavadní kontrola zůstává součástí skupiny.
    $modulesByCore = ['Crystallization' => ['Rules']];

    $files = PhpFiles::under('app');
    foreach (array_keys($files) as $path) {
        if (! is_subclass_of(PhpFiles::classOf($path), NamedRegistry::class)) {
            continue;
        }

        expect($path)->toStartWith('app/Domain/');
        $registry = substr($path, strlen('app/Domain/'));
        // Ovladače leží v různých složkách, proto je níže kontrolujeme podle rozhraní.
        if ($registry === 'Ai/Internal/Drivers.php') {
            continue;
        }

        [$domain] = explode('/', $registry, 2);
        $core = $nestedCore[$registry] ?? $domain;
        $modules = $modulePaths[$registry] ?? dirname(substr($registry, strlen($core) + 1));
        expect($modules === '.')->toBeFalse("Registr {$registry} musí mít určenou složku variant.");
        $modulesByCore[$core][] = $modules;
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
        ->and(array_values(array_diff($expected, $violations)))->toBe([], 'Zastaralé výjimky.');

    foreach ($exceptions as $reference => $reason) {
        [$file, $module] = explode(': ', $reference, 2);
        [$domain] = explode('/', $file, 2);
        $class = preg_quote(PhpFiles::classOf("app/Domain/{$domain}/{$module}"), '~');
        $short = preg_quote(basename($module), '~');
        $code = PhpFiles::withoutComments($files["app/Domain/{$file}"]);
        // Odstraň pouze běžný import této třídy, alias by obešel kontrolu krátkého jména.
        $code = preg_replace('~^\h*use\s+\\\\?'.$class.'\s*;~mi', '', $code);
        $name = '\s*::\s*NAME\b';

        // TODO(#538): Odhalit větvení přes ::NAME i přes literály v jádře Outbound.
        $pattern = "~\b(?i:{$short})\b(?!{$name})~";
        expect(preg_match($pattern, $code))->toBe(0, "{$reference}: {$reason}")
            ->and($code)->toMatch("~\b(?i:{$short})\b{$name}~", "Výjimka bez použití ::NAME: {$reference}");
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

        foreach ($drivers as $definition => $class) {
            // TODO(#538): Rozpoznat i relativní odkazy na třídy ovladačů.
            if ($path !== $definition && stripos($code, $class) !== false) {
                $violations[] = "{$path}: {$class}";
            }
        }
    }

    expect($drivers)->not->toBeEmpty()
        ->and($violations)->toBe([]);
});
