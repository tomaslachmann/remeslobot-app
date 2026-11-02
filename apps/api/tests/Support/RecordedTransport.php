<?php

namespace Tests\Support;

use App\Domain\Ai\Internal\Provider\ProviderRequest;
use App\Domain\Ai\Internal\Transport\SseEvent;
use App\Domain\Ai\Internal\Transport\SseReader;
use App\Domain\Ai\Internal\Transport\Transport;
use Generator;
use GuzzleHttp\Psr7\Utils;

/**
 * Transport, který místo poskytovatele přehraje připravené streamy (SSE) a zapamatuje si
 * odeslané requesty. N-té volání dostane n-tý stream, další volání poslední. Jediná podvržená
 * část adaptéru v testech překladačů.
 */
final class RecordedTransport implements Transport
{
    /** @var list<ProviderRequest> */
    public array $sent = [];

    /** @var list<string> */
    private readonly array $streams;

    public function __construct(string ...$streams)
    {
        $this->streams = array_values($streams);
    }

    /**
     * Nahraný stream ze souboru (`tests/Fixtures/Ai/{format}/{scenario}.sse`).
     */
    public static function fixture(string $format, string $scenario): self
    {
        return new self(self::read($format, $scenario));
    }

    public static function read(string $format, string $scenario): string
    {
        return (string) file_get_contents(base_path("tests/Fixtures/Ai/{$format}/{$scenario}.sse"));
    }

    /**
     * @return Generator<int, SseEvent>
     */
    public function stream(ProviderRequest $request): Generator
    {
        $this->sent[] = $request;

        yield from SseReader::read(Utils::streamFor($this->streams[min(count($this->sent), count($this->streams)) - 1]));
    }
}
