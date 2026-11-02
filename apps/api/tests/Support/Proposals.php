<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplies;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Tests\Support\Proposals\Nudge;
use Tests\Support\Proposals\PollType;
use Tests\Support\Proposals\RecordingReplies;
use Tests\Support\Proposals\TestCommand;

/**
 * Harness pro testy návrhů: vznik za parťáka, odpověď za řemeslníka a čtení v kontextu firmy.
 */
final class Proposals
{
    /**
     * Moduly registrované jen v testu (druh `poll`, krok `nudge`, příkaz `test_command`)
     * a odchozí zprávy (#36), které si pamatují, co dostaly.
     */
    public static function registerTestModules(): void
    {
        app()->tag([PollType::class], ProposalsServiceProvider::TYPES);
        app()->tag([Nudge::class], ProposalsServiceProvider::FOLLOW_UPS);
        app()->tag([TestCommand::class], ProposalsServiceProvider::COMMANDS);
        foreach ([ProposalTypes::class, FollowUps::class, DeferredCommands::class, ProposalSubjects::class] as $registry) {
            app()->forgetInstance($registry);
        }
        app()->bind(CustomerReplies::class, RecordingReplies::class);
        RecordingReplies::$sent = [];
        TestCommand::$executed = [];
    }

    /** Místnost zákazníka, který napsal SMS. */
    public static function room(Company $company, string $phone = '+420777123456'): string
    {
        return Rooms::sms($company, $phone)->roomId ?? throw new \LogicException('Zpráva nevytvořila místnost.');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function raise(Company $company, string $type, array $payload, string $roomId, ?string $key = null, bool $requiresSignature = false): Result
    {
        return self::send($company, self::make($type, $payload, $roomId, $key, $requiresSignature));
    }

    /**
     * Návrh, jak ho založí nástroj v tahu parťáka (nový tah, první volání).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function make(string $type, array $payload, string $roomId, ?string $key = null, bool $requiresSignature = false): RaiseProposal
    {
        $turnId = (string) Str::uuid7();

        return new RaiseProposal(
            type: $type,
            subjectType: 'room',
            subjectId: $roomId,
            payload: $payload,
            idempotencyKey: $key ?? TurnKey::call($turnId, 1, 0),
            requiresSignature: $requiresSignature,
            turnId: $turnId,
            toolCallId: 'toolu_'.Str::random(8),
            agentVersion: 'test-1',
        );
    }

    public static function send(Company $company, RaiseProposal $proposal): Result
    {
        return app(DomainProposals::class)->raise(Actor::assistant($company->id), $proposal);
    }

    /** Otázka s možnostmi; vrátí ID návrhu. */
    public static function question(Company $company, string $roomId): string
    {
        return self::id(self::raise($company, 'question', ['text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], $roomId));
    }

    /**
     * Schválení odloženého příkazu; vrátí ID návrhu.
     *
     * @param  array<string, mixed>  $command
     */
    public static function approval(Company $company, string $roomId, array $command = ['type' => 'test_command', 'input' => []], bool $requiresSignature = false): string
    {
        return self::id(self::raise($company, 'approval', ['text' => 'Poslat Novákovi odpověď?', 'command' => $command], $roomId, requiresSignature: $requiresSignature));
    }

    /** Řemeslník s přijatým členstvím ve firmě; vrátí ID uživatele. */
    public static function tradesman(Company $company): string
    {
        $user = Firmy::user();
        Firmy::clen($company, $user);

        return $user->id;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    public static function answer(Company $company, string $userId, string $proposalId, array $answer, ?DeviceSignature $signed = null, ?string $key = null): Result
    {
        return app(DomainProposals::class)->answer(Actor::tradesman($company->id, $userId), $proposalId, $answer, $key ?? (string) Str::uuid7(), $signed);
    }

    public static function load(Company $company, string $proposalId): Proposal
    {
        return CompanyContext::run($company->id, fn () => Proposal::query()->findOrFail($proposalId));
    }

    /** Jedno spuštění plánovače navazujících kroků. */
    public static function followUp(): void
    {
        Artisan::call('proposals:follow-up');
    }

    public static function id(Result $result): string
    {
        $id = $result->data['proposal_id'] ?? null;

        return is_string($id) ? $id : throw new \UnexpectedValueException("Návrh nevznikl: {$result->outcome->value} {$result->reason}");
    }
}
