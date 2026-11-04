<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Harness pro testy rozhovoru: zápis záznamu za aktéra v kontextu uživatele, jemuž rozhovor
 * patří (tak, jak píše tah parťáka #219), a čtení přímo z tabulky pod RLS.
 */
final class Conversations
{
    /**
     * Připíše záznam do rozhovoru `$userId` za `$actor` v `UserContext` uživatele `$context`
     * (bez něj vlastníka rozhovoru).
     *
     * @param  array<string, mixed>  $body
     */
    public static function append(Actor $actor, string $userId, string $kind, array $body, ?string $proposalId = null, ?string $stepId = null, ?string $context = null, ?string $entryId = null, ?string $turnId = null): Result
    {
        $entry = new AppendEntry($entryId ?? (string) Str::uuid7(), $userId, $kind, $body, $proposalId, $stepId, $turnId);

        return UserContext::run($context ?? $userId, fn () => app(Conversation::class)->append($actor, $entry));
    }

    /**
     * Obsah platného bloku (prázdné volno na jeden den) pro testy, kterým jde o záznam, ne o druh bloku.
     *
     * @return array{type: string, slots: array<string, mixed>}
     */
    public static function block(): array
    {
        return ['type' => 'free_time', 'slots' => ['from' => '2026-11-05', 'to' => '2026-11-05', 'windows' => [], 'unknown' => []]];
    }

    /** Text parťáka, který jedná za uživatele, do jeho rozhovoru. */
    public static function assistantText(Company $company, string $userId, string $text = 'Hotovo, fakturu mám připravenou.'): Result
    {
        return self::append(Actor::assistantFor($company->id, $userId), $userId, 'text_assistant', ['text' => $text]);
    }

    /** `$count` odpovědí parťáka do rozhovoru uživatele (každá je jedna věc). */
    public static function assistantTexts(Company $company, string $userId, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            self::assistantText($company, $userId, "Hotovo {$i}.");
        }
    }

    /**
     * Počet záznamů, které vidí uživatel `$viewer` ve firmě `$company` (RLS firmy i uživatele).
     */
    public static function visible(Company $company, string $viewer): int
    {
        return UserContext::run($viewer, fn () => CompanyContext::run($company->id, fn () => DB::table('conversation_entries')->count()));
    }

    /** @return list<array{type: string, payload: array<string, mixed>}> */
    public static function events(string $companyId): array
    {
        return CompanyContext::run($companyId, fn () => DB::table('domain_events')
            ->where('type', 'conversation_entry.added')->orderBy('seq')->get(['type', 'payload'])
            ->map(fn (object $event) => ['type' => $event->type, 'payload' => json_decode($event->payload, true)])->all());
    }
}
