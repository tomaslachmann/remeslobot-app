<?php

use App\Support\Registry\NamedRegistry;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryModules;

test('jádro domény neodkazuje na konkrétní moduly pojmenovaných registrů', function () {
    // Jinak jsou varianty v podsložkách složky registru a jádrem je zbytek domény.
    $modulePaths = [
        'Evals/Cases/CaseKinds.php' => 'Kinds',
        'Files/Scanning/VirusScanners.php' => 'Scanning/Scanners',
        'Proposals/Types/Question/QuestionContents.php' => 'Contents',
    ];

    // Vnořený registr patří do jedné varianty nadřazeného registru. Jeho jádro
    // kontrolujeme zvlášť, jinak by nadřazená kontrola celou variantu přeskočila.
    $nestedCore = [
        'Evals/Kinds/Turn/Fixtures/Fixtures.php' => 'Evals/Kinds/Turn',
        'Evals/Kinds/Turn/Outcome/OutcomeChecks.php' => 'Evals/Kinds/Turn',
        'Proposals/Types/Question/QuestionContents.php' => 'Proposals/Types/Question',
    ];

    $skipped = [
        // Ovladače jsou v Transport/<provider> i v samostatné Fake. Kontrola podle jedné
        // složky by minula Fake nebo počítala i sdílený transport a překladače jako varianty.
        'Ai/Internal/Drivers.php',
    ];

    // Výpočty dokladů fungují bez kontejneru: varianty registruje sám registr.
    $wiring = [
        'Documents' => ['PriceBases/PriceBases.php', 'VatModes/VatModes.php'],
    ];

    $exceptions = [
        'Appointments/Lifecycle/Lifecycle.php: Timers/ReleaseUnconfirmed/ReleaseUnconfirmed' => 'ReleaseUnconfirmed::NAME je klíč časovače pro přechod Extend v AwaitingCustomer; stavová tabulka nevolá implementaci časovače.',
        'Rooms/Outbound/Actions/ClaimMessage.php: Outbound/Questions/Limit/LimitQuestion' => 'LimitQuestion::NAME ukládá klíč otázky pro vyčerpaný limit.',
        'Rooms/Outbound/Actions/ClaimMessage.php: Outbound/Questions/Resend/ResendQuestion' => 'ResendQuestion::NAME ukládá klíč otázky při expiraci a opakovaném neúspěchu kontroly.',
        'Rooms/Outbound/Dispatch/Dispatcher.php: Outbound/Questions/Resend/ResendQuestion' => 'ResendQuestion::NAME vybírá přes registr otázku pro opětovné odeslání po neúspěšném doručení.',
        'Rooms/Outbound/ApprovedReply.php: Outbound/Windows/Company/CompanyWindow' => 'CompanyWindow::NAME je pevné výchozí okno schválené odpovědi.',
        'Rooms/Outbound/MessageTemplate.php: Outbound/Windows/Company/CompanyWindow' => 'CompanyWindow::NAME je pevné výchozí okno šablony; specializovaná šablona může klíč přepsat.',
        'Rooms/Outbound/Settings/SetWeekendReminders.php: Outbound/Windows/Weekends/WeekendWindow' => 'WeekendWindow::NAME omezuje uvolnění zpráv na víkendové připomínky po jejich povolení.',
        'Rooms/Outbound/Tradesman/TradesmanText.php: Outbound/Windows/Company/CompanyWindow' => 'CompanyWindow::NAME je pevné výchozí okno pro text na pokyn řemeslníka.',
    ];

    // Složky variant tvoří dohromady hranici jádra. Pravidla krystalizace
    // nejsou NamedRegistry, ale jejich dosavadní kontrola zůstává součástí skupiny.
    $modulesByCore = ['Crystallization' => ['Rules']];

    foreach (array_keys(PhpFiles::under('app')) as $path) {
        if (! is_subclass_of(PhpFiles::classOf($path), NamedRegistry::class)) {
            continue;
        }

        expect($path)->toStartWith('app/Domain/');
        $registry = substr($path, strlen('app/Domain/'));
        if (in_array($registry, $skipped, true)) {
            continue;
        }

        [$domain] = explode('/', $registry, 2);
        $core = $nestedCore[$registry] ?? $domain;
        $modules = $modulePaths[$registry] ?? dirname(substr($registry, strlen($core) + 1));
        expect($modules)->not->toBe('.', "Registr {$registry} musí mít určenou složku variant.");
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
        $allowed = str_contains($core, '/') ? [] : [$core.'ServiceProvider.php', ...($wiring[$core] ?? [])];

        foreach (RegistryModules::moduleClassesInCore("app/Domain/{$core}", $modules, $allowed) as $reference) {
            $violations[] = "{$core}/{$reference}";
        }
    }

    $expected = array_keys($exceptions);
    sort($expected);
    sort($violations);
    expect($violations)->toBe($expected);
});
