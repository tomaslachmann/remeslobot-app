<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Closure;

/**
 * Podklad kontroly {@see ClaimCheck::TRADESMAN_SAID}: co řemeslník Báře sám napsal v rozhovoru, ze kterého zákazníkovi píše
 * (`write_customer` i nástroje termínů). Dodává ho server, model žádná id neposílá (#2064 D2; zakladatel 21. 12. 2026: „jo jdi
 * doporucenou cestou“): v živých zkouškách id komolil nebo vynechával a správná zpráva kvůli tomu nevznikla. Oporou jsou
 * i dřívější zprávy téhož rozhovoru (zakladatel 17. 12. 2026: „I dřívější zprávy (Doporučeno)“): „Přijdu k ní zítra v osm.“
 * a pak „Jo, napiš jí to.“ Kód text nečte (ADR 0041), co z nich zprávu dokládá, posoudí kontrola.
 *
 * Zprávy tohoto tahu vybírá {@see HisWordsInTurn::inputs()}, dřívější tytéž druhy záznamů před tahem, a obsah každé dává
 * jediná definice opory {@see TradesmanSaidClaim::support()} (jeho slova v rozhovoru vlastníka tahu, otázka, na kterou
 * odpovídal, a čas s kalendářem dnů, {@see TradesmanWords::week()}). Jestli je zpráva z tohoto tahu, nese {@see self::CURRENT}.
 *
 * První podklad je příjemce zprávy ({@see ClaimCheck::RECIPIENT}: jméno a identifikátory zákazníka, jak je o něm Bára dostává z nástrojů,
 * `Person::display_name` a {@see Person::shownIdentifiers()}): jeho slova dokládají tvrzení jen pro toho, o kom mluvil,
 * a kontrola by jinak nepoznala cenu řečenou o jiném (review #2061 S1).
 */
final readonly class TradesmanSaid
{
    /** Kolik jeho zpráv nejvýš, nejnovější napřed: každá zvětší data kontroly (dřív strop odkazů ve volání). */
    public const int LIMIT = 10;

    /** Pole podkladu: je to zpráva z tohoto tahu (`true`), nebo dřívější z téhož rozhovoru (`false`)? */
    public const string CURRENT = 'current';

    public function __construct(private HisWordsInTurn $words, private TradesmanSaidClaim $claim, private EntryKinds $kinds) {}

    /**
     * Příjemce `$personId` (když ho firma má) a nejvýš {@see self::LIMIT} posledních zpráv řemeslníka od nejstarší.
     *
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function of(ToolRun $run, ?string $personId): array
    {
        return self::inConversation($run, function () use ($run, $personId): array {
            $current = array_slice($this->current($run), -self::LIMIT);
            $earlier = $this->earlier($run, self::LIMIT - count($current));

            return [...self::recipient($personId), ...self::facts($earlier, false), ...self::facts($current, true)];
        });
    }

    /** Napsal v tomhle tahu něco on? Tah po neprovedené kartě jeho slova nemá. */
    public function spoke(ToolRun $run): bool
    {
        return self::inConversation($run, fn (): bool => $this->current($run) !== []);
    }

    /**
     * Opory z jeho zpráv tohoto tahu od nejstarší.
     *
     * @return list<array<string, mixed>>
     */
    private function current(ToolRun $run): array
    {
        $supports = [];
        foreach ($this->words->inputs($run) as $input) {
            $support = $this->support($input->id);
            if ($support !== null) {
                $supports[] = $support;
            }
        }

        return $supports;
    }

    /**
     * Opory z nejvýš `$limit` jeho posledních zpráv před tímto tahem, od nejstarší. Záznam bez jeho slov (výsledek karty,
     * kterou nevyřídil on) se do počtu nepočítá.
     *
     * @return list<array<string, mixed>>
     */
    private function earlier(ToolRun $run, int $limit): array
    {
        $after = $run->turn->afterInputId;
        if ($after === null || $limit < 1) {
            return [];
        }
        $entries = ConversationEntry::query()
            ->where('user_id', ConversationOwner::of($run->turn))
            ->whereIn('kind', [...$this->kinds->writtenBy(EntryAuthor::Tradesman), ...$this->kinds->systemInputs()])
            ->where('seq', '<=', ConversationEntry::query()->whereKey($after)->select('seq'))
            ->orderByDesc('seq')->lazy(self::LIMIT);
        $supports = [];
        foreach ($entries as $entry) {
            $support = $this->support($entry->id);
            if ($support !== null && array_unshift($supports, $support) === $limit) {
                break;
            }
        }

        return $supports;
    }

    /** @return array<string, mixed>|null */
    private function support(string $entryId): ?array
    {
        // Scénář zákazníka strana řemeslníka nemá, druh ho dostane prázdný.
        return $this->claim->support(['conversation_entry_id' => $entryId], new ScriptContent([], [], [], [], []));
    }

    /**
     * @param  list<array<string, mixed>>  $supports
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    private static function facts(array $supports, bool $current): array
    {
        return array_map(fn (array $support): array => ['kind' => ClaimCheck::TRADESMAN_SAID, 'content' => [...$support, self::CURRENT => $current]], $supports);
    }

    /**
     * Čte ve firmě tahu a v rozhovoru jeho vlastníka.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private static function inConversation(ToolRun $run, Closure $read): mixed
    {
        return CompanyContext::run($run->turn->companyId, fn () => UserContext::run(ConversationOwner::of($run->turn), $read));
    }

    /**
     * Komu zpráva jde, jak člověka Bára zná z nástrojů (jméno a identifikátory), s rolí zákazníka ({@see ClaimCheck::ROLE}),
     * ať ho kontrola nesplete s řemeslníkem ze `speaks_for`; nic, když ho firma nemá.
     *
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    private static function recipient(?string $personId): array
    {
        $person = $personId === null ? null : Person::query()->with('identifiers')->find($personId);

        return $person === null ? [] : [['kind' => ClaimCheck::RECIPIENT, 'content' => [ClaimCheck::ROLE => ClaimCheck::ROLE_CUSTOMER, 'name' => $person->display_name, 'identifiers' => $person->shownIdentifiers()]]];
    }
}
