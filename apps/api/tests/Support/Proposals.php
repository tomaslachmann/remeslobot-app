<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Company\Company;
use App\Domain\Events\EventLog;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Push\Categories\PushCategories;
use App\Domain\Push\PushServiceProvider;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Foundation\Testing\Wormhole;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Proposals\MoneyCommand;
use Tests\Support\Proposals\Nudge;
use Tests\Support\Proposals\PollPush;
use Tests\Support\Proposals\PollType;
use Tests\Support\Proposals\RenameUserCommand;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Proposals\TestCommand;
use Tests\Support\Proposals\TestSubject;
use Tests\Support\Proposals\YesNoContent;
use Tests\Support\Rooms\RecordingOutbound;
use Tests\Support\Signatures\DeviceKey;

/**
 * Harness pro testy návrhů: vznik za parťáka, odpověď za řemeslníka a čtení v kontextu firmy.
 */
final class Proposals
{
    /**
     * Moduly registrované jen v testu (druh `poll`, krok `nudge`, příkazy `test_command`,
     * `test_money`, `test_rename_user`, subjekt `test_subject`, obsah otázky `test_yes_no`)
     * a odchozí zprávy (#36),
     * které si pamatují, co dostaly.
     */
    public static function registerTestModules(): void
    {
        app()->tag([PollType::class], ProposalsServiceProvider::TYPES);
        app()->tag([PollPush::class], PushServiceProvider::CATEGORIES);
        app()->tag([Nudge::class], ProposalsServiceProvider::FOLLOW_UPS);
        app()->tag([TestCommand::class, MoneyCommand::class, RenameUserCommand::class], ProposalsServiceProvider::COMMANDS);
        app()->tag([TestSubject::class], ProposalsServiceProvider::SUBJECTS);
        app()->tag([YesNoContent::class], ProposalsServiceProvider::QUESTION_CONTENTS);
        foreach ([ProposalTypes::class, PushCategories::class, FollowUps::class, DeferredCommands::class, ProposalSubjects::class, QuestionContents::class] as $registry) {
            app()->forgetInstance($registry);
        }
        RecordingOutbound::reset();
        TestCommand::$executed = [];
        TestCommand::$thrown = false;
        Nudge::$failures = 0;
        AcceptSignatures::$messages = [];
    }

    /** Místnost zákazníka, který napsal SMS. */
    public static function room(Company $company, string $phone = '+420777123456'): string
    {
        return Rooms::sms($company, $phone)->roomId ?? throw new LogicException('Zpráva nevytvořila místnost.');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function raise(Company $company, string $type, array $payload, string $roomId, ?string $key = null, bool $requiresSignature = false, string $subjectType = 'room'): Result
    {
        return self::send($company, self::make($type, $payload, $roomId, $key, $requiresSignature, $subjectType));
    }

    /**
     * Návrh, jak ho založí nástroj v tahu parťáka (nový tah, první volání).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function make(string $type, array $payload, string $roomId, ?string $key = null, bool $requiresSignature = false, string $subjectType = 'room', ?string $turnId = null): RaiseProposal
    {
        $turnId ??= (string) Str::uuid7();

        return new RaiseProposal(
            type: $type,
            subjectType: $subjectType,
            subjectId: $roomId,
            payload: $payload,
            idempotencyKey: $key ?? TurnKey::call($turnId, 1, 0),
            requiresSignature: $requiresSignature,
            turnId: $turnId,
            toolCallId: 'toolu_'.Str::random(8),
            agentVersion: 'test-1',
            // Oznámení musí říct, o čem je; co říkají dohody o oblastech, drží `InformTradesmanTest`.
            about: $type === NoticeType::NAME ? About::noArea() : null,
        );
    }

    public static function send(Company $company, RaiseProposal $proposal): Result
    {
        return app(DomainProposals::class)->raise(Actor::assistant($company->id), $proposal);
    }

    /** Otázka s možnostmi; vrátí ID návrhu. */
    public static function question(Company $company, string $roomId): string
    {
        return self::id(self::raise($company, 'question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], $roomId));
    }

    /**
     * Obsah karty řešení srážky (`collision_resolution`, #352): čas dostane `$winner`, `$other` o něj přijde; po souhlasu
     * se potvrdí `$winner`. Obě verze jsou 1.
     *
     * @return array<string, mixed>
     */
    public static function collisionResolution(string $winner, string $other): array
    {
        return [
            'kind' => 'collision_resolution', 'text' => 'Čas dostane Nováková.', 'reason' => 'Byla první.',
            'appointment_id' => $winner, 'version' => 1, 'other_appointment_id' => $other, 'other_version' => 1,
            'command' => ['type' => 'confirm_appointment', 'input' => ['appointment_id' => $winner, 'version' => 1]],
        ];
    }

    /**
     * Schválení odloženého příkazu; vrátí ID návrhu. Příkaz, který text karty skládá ze vstupu
     * („Změň ceník“), dostane `$text` `null`.
     *
     * @param  array<string, mixed>  $command
     */
    public static function approval(Company $company, string $roomId, array $command = ['type' => 'test_command', 'input' => []], bool $requiresSignature = false, ?string $text = 'Poslat Novákovi odpověď?'): string
    {
        return self::id(self::raise($company, 'approval', [...($text === null ? [] : ['text' => $text]), 'command' => $command], $roomId, requiresSignature: $requiresSignature));
    }

    /** Řemeslník s přijatým členstvím ve firmě; vrátí ID uživatele. */
    public static function tradesman(Company $company): string
    {
        $user = Companies::user();
        Companies::addMember($company, $user);

        return $user->id;
    }

    /** Člen firmy s daným jménem účtu; `null` = bez jména. */
    public static function namedTradesman(Company $company, ?string $name): string
    {
        $userId = self::tradesman($company);
        DB::connection(Connections::OWNER)->table('users')->where('id', $userId)->update(['name' => $name]);

        return $userId;
    }

    /**
     * @param  array<string, mixed>  $answer
     */
    public static function answer(Company $company, string $userId, string $proposalId, array $answer, ?DeviceSignature $signed = null, ?string $key = null): Result
    {
        return app(DomainProposals::class)->answer(Actor::tradesman($company->id, $userId), $proposalId, SendAt::tapped($company, $proposalId, $answer), $key ?? (string) Str::uuid7(), $signed);
    }

    /** Souhlas s kartou podepsaný skutečným klíčem nového zařízení řemeslníka. */
    public static function approveSigned(Company $company, string $userId, string $proposalId): Result
    {
        $hash = self::load($company, $proposalId)->payload_hash;
        $answer = SendAt::tapped($company, $proposalId, ['decision' => 'approve']);
        $signature = DeviceKey::registeredFor($userId)->sign(ProposalSignature::message($company->id, $proposalId, $hash, $answer));

        return self::answer($company, $userId, $proposalId, $answer, new DeviceSignature($hash, $signature));
    }

    public static function load(Company $company, string $proposalId): Proposal
    {
        return CompanyContext::run($company->id, fn () => Proposal::query()->findOrFail($proposalId));
    }

    /** Podnět k zamyšlení z vyřízení karty `$proposalId` (`proposal.settled`); `null`, když žádný nevznikl. Konzumenti logu už doběhli. */
    public static function settledCue(Company $company, string $proposalId): ?AssistantCue
    {
        return CompanyContext::run($company->id, function () use ($proposalId) {
            $seq = DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $proposalId)->value('seq');

            return $seq === null ? null : AssistantCue::query()->where('source_ref', app(EventLog::class)->find((int) $seq)->id)->first();
        });
    }

    /**
     * Stažení člověkem: schválení, u kterého plánovač po 24 hodinách nabídne zrušení a řemeslník
     * ho potvrdí. Posune čas testu o 25 hodin; vrátí ID návrhu.
     */
    public static function cancelledByTradesman(Company $company, string $roomId): string
    {
        $approval = self::approval($company, $roomId);
        (new Wormhole(25))->hours();
        self::followUp();
        $cancelled = app(DomainProposals::class)->confirmCancel(Actor::tradesman($company->id, self::tradesman($company)), $approval, (string) Str::uuid7());

        return $cancelled->ok() ? $approval : throw new LogicException('Řemeslník zrušení nepotvrdil.');
    }

    /** Parťák nahradí svou čekající otázku novější (stažení parťákem); vrátí ID nahrazené otázky. */
    public static function supersededByAssistant(Company $company, string $roomId): string
    {
        $question = self::question($company, $roomId);
        $replacement = self::make('question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům? Spěchá to.', 'options' => ['zítra']], $roomId);

        return app(DomainProposals::class)->supersede(Actor::assistant($company->id), $question, $replacement)->ok() ? $question : throw new LogicException('Otázka se nenahradila.');
    }

    /** Jedno spuštění plánovače navazujících kroků. */
    public static function followUp(): void
    {
        Artisan::call('proposals:follow-up');
    }

    public static function id(Result $result): string
    {
        return RaisedProposal::require($result, 'Návrh');
    }
}
