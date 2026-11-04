<?php

use App\Domain\Files\Scanning\Scanners\ClamAv\ClamAvScanner;
use App\Domain\Files\Scanning\Scanners\Fake\FakeScanner;
use App\Domain\Files\Scanning\ScannerUnavailable;
use App\Domain\Files\ScanStatus;
use Tests\Support\AppProcess;
use Tests\Support\Files\FileFixtures;

/**
 * Napodobenina `clamd` v samostatném procesu: přijme jedno spojení s INSTREAM a odpoví jako
 * ClamAV (EICAR = FOUND, jinak OK). Port zapíše na výstup.
 */
const FAKE_CLAMD = <<<'PHP'
    $server = stream_socket_server('tcp://127.0.0.1:0');
    echo parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT)."\n";
    $client = stream_socket_accept($server, 10);
    $command = fread($client, 10);
    $data = '';
    while (true) {
        $length = unpack('N', stream_get_contents($client, 4))[1];
        if ($length === 0) {
            break;
        }
        $data .= stream_get_contents($client, $length);
    }
    $reply = $command !== "zINSTREAM\0" ? 'UNKNOWN COMMAND' : (str_contains($data, 'EICAR-STANDARD') ? 'stream: Eicar-Test-Signature FOUND' : 'stream: OK');
    fwrite($client, $reply."\0");
    fclose($client);
    PHP;

function scanWithFakeClamd(string $contents): mixed
{
    $process = AppProcess::start(FAKE_CLAMD);
    // Port musí být celé číslo: PHP vypíše nezachycenou výjimku také na výstup a ta portem není.
    $port = AppProcess::waitUntil(
        fn () => filter_var($process->getOutput(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
        [$process],
        'Falešný clamd nevypsal port',
    );
    config(['files.clamav.host' => '127.0.0.1', 'files.clamav.port' => $port]);
    try {
        $verdict = (new ClamAvScanner)->scan(FileFixtures::stream($contents));
    } catch (Throwable $e) {
        // Hlavní zprávou zůstane chyba skeneru; výstup clamd za ní ukáže, jestli ji nezpůsobil
        // jeho pád. Clamd, kterému skener nedokončil protokol, spadne taky, ale až druhotně.
        $process->wait();
        throw new RuntimeException($e->getMessage()."\n".AppProcess::output($process), previous: $e);
    }
    // Skener doběhl: spadne-li clamd přesto, test ukáže jeho výstup.
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

    return $verdict;
}

it('pošle obsah příkazem INSTREAM po částech a pozná čistý i zavirovaný soubor', function () {
    expect(scanWithFakeClamd(str_repeat('a', 200000))->isClean())->toBeTrue();
    $infected = scanWithFakeClamd(FakeScanner::EICAR);
    expect($infected->status)->toBe(ScanStatus::Infected)->and($infected->signature)->toBe('Eicar-Test-Signature');
});

it('nedostupný ClamAV je výpadek, ne čistý soubor', function () {
    config(['files.clamav.host' => '127.0.0.1', 'files.clamav.port' => 1, 'files.clamav.timeout' => 2]);

    expect(fn () => (new ClamAvScanner)->scan(FileFixtures::stream('obsah')))->toThrow(ScannerUnavailable::class);
});

it('obsah nad limity skeneru je „nejde ověřit“, ne virus ani čistý', function () {
    $verdict = ClamAvScanner::verdict('stream: Heuristics.Limits.Exceeded.MaxFileSize FOUND');

    expect($verdict->status)->toBe(ScanStatus::Unverifiable)->and($verdict->signature)->toBe('Heuristics.Limits.Exceeded.MaxFileSize');
});

it('neznámou odpověď bere jako výpadek', function (string $reply) {
    expect(fn () => ClamAvScanner::verdict($reply))->toThrow(ScannerUnavailable::class);
})->with(['', 'INSTREAM size limit exceeded. ERROR', 'stream: lstat() failed ERROR']);
