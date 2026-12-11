<?php

namespace Tests\Support\Assistant;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\FollowsTradesmanAnswer;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Support\Tenancy\CompanyContext;

/**
 * Nástroj Hlídače registrovaný jen v testu se značkou {@see FollowsTradesmanAnswer} (#1927): přepíše stav zakázky
 * `job_id` na `agreed` skutečnou akcí `OverrideJobStatus` (`CustomerNever` + `FreeForUser`) za aktéra volání a tvrdí, že
 * navazuje na odpověď na kartu `card_id`. Bez `card_id` nenavazuje na nic. Aktéry, za které běžel, si zapíše.
 */
final class AnswerFollowingTool implements FollowsTradesmanAnswer
{
    public const string NAME = 'test_follow_answer';

    /** @var list<Actor> */
    public static array $actors = [];

    public static function register(): void
    {
        app()->bind('test.answer_following_tool', fn () => new self);
        app()->tag(['test.answer_following_tool'], AssistantServiceProvider::TOOLS);
        app()->forgetInstance(TurnTools::class);
        self::$actors = [];
    }

    /**
     * Volání, které navazuje na odpověď na kartu `$card` (bez ní nenavazuje) a přepíše stav zakázky `$job`.
     *
     * @return array{card_id?: string, job_id: string}
     */
    public static function input(string $job, ?string $card = null): array
    {
        return [...($card === null ? [] : ['card_id' => $card]), 'job_id' => $job];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, 'Testovací přepis stavu zakázky po odpovědi řemeslníka.', '{"type":"object","properties":{"card_id":{"type":"string"},"job_id":{"type":"string"}},"required":["job_id"]}');
    }

    public function riskType(): string
    {
        return OverrideJobStatus::class;
    }

    public function answerRef(ToolCall $call): ?array
    {
        $card = $call->input['card_id'] ?? null;

        return is_string($card) ? ['cardId' => $card, 'jobId' => self::job($call)] : null;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): null
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Watcher];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        self::$actors[] = $run->actor();
        $job = CompanyContext::run($run->turn->companyId, fn () => Job::query()->findOrFail(self::job($call)));
        $result = app(Actions::class)->run($run->actor(), new OverrideJobStatus($job->id, JobStatus::Agreed, $job->version), $run->idempotencyKey);

        return ToolOutcome::fromAction($result, $result->ok() ? 'Hotovo.' : "Neprovedeno: {$result->reason}");
    }

    private static function job(ToolCall $call): string
    {
        $job = $call->input['job_id'] ?? null;

        return is_string($job) ? $job : '';
    }
}
