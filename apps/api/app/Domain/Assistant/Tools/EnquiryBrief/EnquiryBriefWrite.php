<?php

namespace App\Domain\Assistant\Tools\EnquiryBrief;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;

/**
 * Společný zápis poptávky pro nástroje obou stran (#1197): schéma `job_id`, `about`, `open` s popisy strany
 * a provedení akcí {@see KeepEnquiryBrief}. Výsledek pro model text zápisu neopakuje: zápis není podklad
 * pro tvrzení a do výsledků nástrojů se nevrací.
 */
final class EnquiryBriefWrite
{
    public const string WRITTEN = 'Zápis poptávky (job_id %s) je přepsaný. Je to podklad pro řemeslníka a další tahy, ne opora pro cenu, čas ani slib.';

    /** Schéma nástroje: popisy říká strana, tvar a strop délky jsou společné. */
    public static function schema(string $job, string $about, string $open): string
    {
        $text = fn (string $description) => ['type' => 'string', 'maxLength' => KeepEnquiryBrief::MAX_LENGTH, 'description' => $description];

        return json_encode([
            'type' => 'object',
            'properties' => ['job_id' => ['type' => 'string', 'description' => $job], 'about' => $text($about), 'open' => $text($open)],
            'required' => ['job_id', 'about', 'open'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** Přepíše zápis zakázky `$jobId`, kterou nástroj strany ověřil. */
    public static function run(ToolCall $call, ToolRun $run, string $jobId): ToolOutcome
    {
        $text = fn (string $key): string => is_string($call->input[$key] ?? null) ? $call->input[$key] : '';
        $result = app(Actions::class)->run($run->actor(), new KeepEnquiryBrief($jobId, $text('about'), $text('open')), $run->idempotencyKey);

        return ToolOutcome::fromAction($result, $result->ok() ? sprintf(self::WRITTEN, $jobId) : "Zápis se neuložil: {$result->reason}");
    }
}
