<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Gate\ToolGate;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Replies\CustomerOutbox;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Rooms\MessageDirection;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Harness pro testy tahu parťáka: testovací režim, nástroje, počítající brána a odchozí zprávy
 * zapisované do místnosti; čtení tahů, kroků, otázek a odchozích zpráv v kontextu firmy.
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
        app()->bind(CustomerOutbox::class, RecordingOutbox::class);
        TradesmanTestMode::$ended = [];
        LookupTool::$runs = [];
        LookupTool::$crashOnce = false;
        LookupTool::$killOnce = false;
        CountingGate::$decided = [];
        WriteNote::$executed = [];
    }

    /** Jeden běh tahu nad místností, jak ho pouští job; vrátí, jestli zůstaly nezodpovězené vstupy. */
    public static function run(Company $company, string $roomId, AssistantMode $mode = AssistantMode::Customer): bool
    {
        return app(AssistantTurns::class)->run($company->id, RoomTurnSubject::NAME, $roomId, $mode);
    }

    /**
     * @return list<object{id: string, mode: string, state: string, after_input_id: string|null, last_input_id: string, error: string|null, agent_version: string, model: string|null}>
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
     * Otázky řemeslníkovi: text a klíč.
     *
     * @return list<array{text: string, key: string, turn_id: string|null}>
     */
    public static function questions(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->orderBy('created_at')->get()
            ->map(fn (object $p) => ['text' => json_decode($p->payload, true)['text'], 'key' => $p->idempotency_key, 'turn_id' => $p->turn_id])->all());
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
