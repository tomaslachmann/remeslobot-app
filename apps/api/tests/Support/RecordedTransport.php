<?php

namespace Tests\Support;

use App\Domain\Ai\Internal\Provider\ProviderRequest;
use App\Domain\Ai\Internal\Transport\SseEvent;
use App\Domain\Ai\Internal\Transport\SseReader;
use App\Domain\Ai\Internal\Transport\Transport;
use Generator;
use GuzzleHttp\Psr7\Utils;

/**
 * Transport, který místo poskytovatele přehraje nahraný stream (SSE ze souboru) a zapamatuje si
 * odeslané requesty. Jediná podvržená část adaptéru v kontraktovém testu překladačů.
 */
final class RecordedTransport implements Transport
{
    /** @var list<ProviderRequest> */
    public array $sent = [];

    public function __construct(private readonly string $sseFile) {}

    /**
     * @return Generator<int, SseEvent>
     */
    public function stream(ProviderRequest $request): Generator
    {
        $this->sent[] = $request;

        yield from SseReader::read(Utils::streamFor((string) file_get_contents($this->sseFile)));
    }
}
