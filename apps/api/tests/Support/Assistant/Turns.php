<?php

namespace Tests\Support\Assistant;

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Text;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Rooms\MessageDirection;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\Rooms\RecordingOutbound;

/**
 * Harness pro testy tahu parťáka: testovací režim, nástroje, počítající brána a odchozí zprávy
 * zapisované do místnosti; čtení tahů, kroků, návrhů předání a odchozích zpráv v kontextu firmy.
 */
final class Turns
{
    public static function registerTestModules(): void
    {
        app()->tag([TradesmanTestMode::class], AssistantServiceProvider::MODES);
        app()->tag([NoteTool::class, LookupTool::class], AssistantServiceProvider::TOOLS);
        app()->forgetInstance(TurnModes::class);
        app()->forgetInstance(TurnTools::class);
        app()->bind(ToolGate::class, CountingGate::class);
        RecordingOutbound::reset();
        TradesmanTestMode::reset();
        LookupTool::$runs = [];
        LookupTool::$crashes = 0;
        LookupTool::$killOnce = false;
        CountingGate::$decided = [];
        WriteNote::$executed = [];
    }

    /** Text první zprávy rozhovoru, který dostal model (vstupy tahu v obalu). */
    public static function inputsOf(Prompt $prompt): string
    {
        $block = $prompt->messages[0]->content[0];

        return $block instanceof Text ? $block->text : throw new LogicException('První zpráva tahu není text.');
    }

    /** Jeden běh tahu nad místností, jak ho pouští job; vrátí, jestli zůstaly nezodpovězené vstupy. */
    public static function run(Company $company, string $roomId, AssistantMode $mode = AssistantMode::Customer): bool
    {
        return app(AssistantTurns::class)->run($company->id, RoomTurnSubject::NAME, $roomId, $mode);
    }

    /**
     * @return list<object{id: string, mode: string, state: string, after_input_id: string|null, last_input_id: string, error: string|null, agent_version: string, model: string|null, attempts: int}>
     */
    public static function all(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('assistant_turns')->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /**
     * Kroky tahů firmy jako „druh:rozhodnutí“ v pořadí.
     *
     * @return list<string>
     */
    public static function steps(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('assistant_turn_steps')->orderBy('created_at')->orderBy('seq')->get()
            ->map(fn (object $step) => $step->kind.($step->gate_decision === null ? '' : ':'.$step->gate_decision))->all());
    }

    /**
     * Návrhy předání řemeslníkovi: obsah, klíč a tah.
     *
     * @return list<array{payload: array<string, mixed>, key: string, turn_id: string|null}>
     */
    public static function handoffs(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'handoff')->orderBy('created_at')->get()
            ->map(fn (object $p) => ['payload' => json_decode($p->payload, true), 'key' => $p->idempotency_key, 'turn_id' => $p->turn_id])->all());
    }

    /** Obsah návrhu předání z tahu `$turn` (odkazy a kód důvodu). */
    public static function handoff(object $turn, string $reason, bool $customerNotified, array $pendingTools = []): array
    {
        return [
            'payload' => [
                'reason' => $reason,
                'after_input_id' => $turn->after_input_id,
                'last_input_id' => $turn->last_input_id,
                'pending_tools' => $pendingTools,
                'customer_notified' => $customerNotified,
            ],
            'key' => "turn:{$turn->id}:handoff",
            'turn_id' => $turn->id,
        ];
    }

    /**
     * Odchozí zprávy místnosti: kanál a text.
     *
     * @return list<array{channel: string, body: string}>
     */
    public static function outbound(Company $company, string $roomId): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $roomId)
            ->where('direction', MessageDirection::Outbound->value)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (object $m) => ['channel' => $m->channel, 'body' => $m->body])->all());
    }

    /** Kolikrát se akce zápisového nástroje opravdu provedla (napříč procesy). */
    public static function notesWritten(Company $company): int
    {
        return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', WriteNote::class)->count());
    }
}
