<?php

namespace App\Domain\Assistant\PhonePoc;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FallbackReason;
use Illuminate\Support\Facades\Config;

/**
 * Spike #1006 (dočasné): nastavení hovoru z `config/phone_poc.php`. Jména modulů (režim, subjekt tahu,
 * kanál, nástroje psané odpovědi) drží konfigurace, kód spiku je nezná.
 */
final readonly class PhonePocSettings
{
    /**
     * @param  list<string>  $writtenOnlyTools
     */
    public function __construct(
        public AssistantMode $mode,
        public string $subject,
        public string $channel,
        public array $writtenOnlyTools,
        public FallbackReason $handoffReason,
    ) {}

    public static function fromConfig(): self
    {
        return new self(
            AssistantMode::from(Config::string('phone_poc.mode')),
            Config::string('phone_poc.subject'),
            Config::string('phone_poc.channel'),
            array_values(array_filter(Config::array('phone_poc.written_only_tools'), 'is_string')),
            FallbackReason::from(Config::string('phone_poc.handoff_reason')),
        );
    }

    /** Dostane model hlasové vrstvy nástroj `$tool`? Nástroj na psanou odpověď ne. */
    public function offers(string $tool): bool
    {
        return array_search($tool, $this->writtenOnlyTools, true) === false;
    }
}
