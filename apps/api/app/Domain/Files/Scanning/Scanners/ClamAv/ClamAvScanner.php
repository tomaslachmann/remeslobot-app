<?php

namespace App\Domain\Files\Scanning\Scanners\ClamAv;

use App\Domain\Files\Scanning\ScannerUnavailable;
use App\Domain\Files\Scanning\ScanVerdict;
use App\Domain\Files\Scanning\VirusScanner;

/**
 * ClamAV (`clamd`) na stejném serveru přes TCP příkazem INSTREAM: soubor neopustí server.
 * Adresa a timeout jsou v `files.clamav`. Neznámá odpověď je výpadek, ne čistý soubor.
 */
final class ClamAvScanner implements VirusScanner
{
    private const int CHUNK = 65536;

    private const string LIMITS_EXCEEDED = 'Heuristics.Limits.Exceeded.';

    public function name(): string
    {
        return 'clamav';
    }

    public function scan(mixed $contents): ScanVerdict
    {
        $host = config('files.clamav.host');
        $port = config('files.clamav.port');
        $timeout = config('files.clamav.timeout');
        $socket = @stream_socket_client(sprintf('tcp://%s:%d', is_string($host) ? $host : '', is_numeric($port) ? (int) $port : 0), $code, $error, is_numeric($timeout) ? (float) $timeout : 30.0);
        if ($socket === false) {
            throw new ScannerUnavailable("ClamAV není dostupný: {$error}");
        }
        try {
            stream_set_timeout($socket, is_numeric($timeout) ? (int) $timeout : 30);
            $this->write($socket, "zINSTREAM\0");
            while (! feof($contents)) {
                $chunk = fread($contents, self::CHUNK);
                if ($chunk === false) {
                    throw new ScannerUnavailable('Obsah souboru nejde přečíst.');
                }
                if ($chunk !== '') {
                    $this->write($socket, pack('N', strlen($chunk)).$chunk);
                }
            }
            $this->write($socket, pack('N', 0));
            $reply = stream_get_contents($socket);
        } finally {
            fclose($socket);
        }

        return self::verdict(is_string($reply) ? rtrim($reply, "\0\n") : '');
    }

    /**
     * Odpověď `stream: OK`, nebo `stream: <signatura> FOUND`; cokoli jiného je výpadek.
     * Signatura `Heuristics.Limits.Exceeded.*` (se zapnutým `AlertExceedsMax`) znamená, že
     * ClamAV obsah kvůli limitům neprohlédl celý: obsah „nejde ověřit“.
     */
    public static function verdict(string $reply): ScanVerdict
    {
        if ($reply === 'stream: OK') {
            return ScanVerdict::clean();
        }
        if (preg_match('/^stream: (.+) FOUND$/', $reply, $found) === 1) {
            return str_starts_with($found[1], self::LIMITS_EXCEEDED) ? ScanVerdict::unverifiable($found[1]) : ScanVerdict::infected($found[1]);
        }

        throw new ScannerUnavailable("ClamAV odpověděl nečekaně: {$reply}");
    }

    /** @param resource $socket */
    private function write($socket, string $data): void
    {
        if (@fwrite($socket, $data) !== strlen($data)) {
            throw new ScannerUnavailable('ClamAV spojení přerušil.');
        }
    }
}
