<?php

namespace App\Domain\Assistant\Tools\EnquiryBrief;

use App\Domain\Actions\Actions;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Briefs\BriefSide;

/**
 * Společný zápis poptávky pro nástroje obou stran (#1197, #715: strany nástroje nesdílejí): schéma
 * `job_id`, `about`, `open` s popisy strany a provedení akcí {@see KeepEnquiryBrief}. Výsledek pro model
 * text zápisu neopakuje: zápis není opora pro tvrzení a do výsledků nástrojů se nevrací.
 */
final class EnquiryBriefWrite
{
    public const string WRITTEN = 'Zápis poptávky (job_id %s) je přepsaný. Je to podklad pro řemeslníka a další tahy, ne opora pro cenu, čas ani slib.';

    /** Schéma nástroje: popisy říká strana, tvar a strop délky jsou společné; `$side` je popis volitelného výběru strany zápisu. */
    public static function schema(string $job, string $about, string $open, ?string $side = null): string
    {
        $text = fn (string $description) => ['type' => 'string', 'maxLength' => KeepEnquiryBrief::MAX_LENGTH, 'description' => $description];

        return json_encode([
            'type' => 'object',
            'properties' => [
                'job_id' => ['type' => 'string', 'description' => $job],
                'about' => $text($about),
                'open' => $text($open),
                ...($side === null ? [] : ['side' => ['type' => 'string', 'enum' => array_column(BriefSide::cases(), 'value'), 'description' => $side]]),
            ],
            'required' => ['job_id', 'about', 'open'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** Přepíše zápis strany `$side` zakázky `$jobId`, kterou nástroj strany ověřil (#1580: zákazník píše část pro zákazníka, firma zápis firmy). */
    public static function run(ToolCall $call, ToolRun $run, string $jobId, BriefSide $side): ToolOutcome
    {
        $about = $call->input['about'] ?? null;
        $open = $call->input['open'] ?? null;
        $brief = new KeepEnquiryBrief($jobId, is_string($about) ? $about : '', is_string($open) ? $open : '', $side);
        $result = app(Actions::class)->run($run->actor(), $brief, $run->idempotencyKey);

        return ToolOutcome::fromAction($result, $result->ok() ? sprintf(self::WRITTEN, $jobId) : "Zápis se neuložil: {$result->reason}");
    }
}
