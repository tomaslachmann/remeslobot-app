<?php

namespace App\Domain\Sms\Usage;

use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Command;

/**
 * Souhrn měření SMS na firmu za měsíc pro provozovatele (#1035). Jen čte; ukáže firmu (ID), počet SMS, částí a cenu,
 * žádné číslo ani text.
 */
final class SmsUsageCommand extends Command
{
    /** Pásmo, podle kterého se pozná letošní měsíc: dny v měření jsou dny firem a pilotní firmy jsou v Praze. */
    private const string TIMEZONE = 'Europe/Prague';

    protected $signature = 'sms:usage {month? : měsíc ve tvaru RRRR-MM, výchozí je letošní}';

    protected $description = 'Počet SMS, částí a cena za měsíc na firmu (jen sledování, nic se neomezuje). Jen čte.';

    public function handle(MonthlySmsUsage $usage): int
    {
        $argument = $this->argument('month');
        $month = is_string($argument) ? self::month($argument) : CarbonImmutable::now(self::TIMEZONE)->startOfMonth();
        if ($month === null) {
            $this->components->error('Měsíc zadej ve tvaru RRRR-MM, třeba 2026-12.');

            return self::FAILURE;
        }

        $this->table(['Firma', 'SMS', 'Části', 'Cena', 'Bez ceny'], array_map(fn (CompanySmsUsage $row) => [
            $row->companyId, $row->messages, $row->parts, self::cost($row->costMicro), $row->unpriced,
        ], $usage->forMonth($month)));

        return self::SUCCESS;
    }

    private static function month(string $value): ?CarbonImmutable
    {
        try {
            $month = CarbonImmutable::createFromFormat('!Y-m', $value);
        } catch (InvalidFormatException) {
            return null;
        }

        return $month instanceof CarbonImmutable && $month->format('Y-m') === $value ? $month : null;
    }

    /** @param  array<string, int>  $costMicro */
    private static function cost(array $costMicro): string
    {
        $parts = [];
        foreach ($costMicro as $currency => $micro) {
            $parts[] = sprintf('%d.%06d %s', intdiv($micro, 1_000_000), $micro % 1_000_000, $currency);
        }

        return $parts === [] ? '-' : implode(', ', $parts);
    }
}
