<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Podklad kontroly {@see ClaimCheck::TRADESMAN_SAID} (#1997 díl 2c): co řemeslník Báře v tomhle tahu sám napsal a ona
 * to zákazníkovi předává zprávou z rozhovoru s ním („napiš jí, že přijdu zítra v osm“). Kód text nečte (ADR 0041): model
 * odkáže na jeho zprávy jejich `id` a kód ověří strukturu. Opora je jen zpráva, kterou tah dostal jako jeho vstup
 * ({@see HisWordsInTurn::inputs()}, stejný výběr jako u zápisu termínu na jeho slovo), a jen ta, kterou napsal on
 * v rozhovoru vlastníka tahu ({@see TradesmanSaidClaim::support()}: jeho slova, u odpovědi na kartu i otázka). Starší zpráva,
 * zpráva z cizího rozhovoru, podvržené ID i odpověď Báry oporou nejsou a dopadnou stejně: model se nedozví, jestli
 * cizí záznam existuje. Zpráva tohoto tahu je i ta, na kterou se tah obnovil. Čas zprávy (`at`) dává opora tvrzení
 * s kalendářem dnů od toho dne ({@see TradesmanWords::week()}), stejně jako u nástrojů termínů: podle něj jediná
 * kontrola slov řemeslníka posoudí převod „zítra“ na den (#2064).
 *
 * První podklad je příjemce zprávy ({@see ClaimCheck::RECIPIENT}: jméno a identifikátory zákazníka, jak je o něm Bára dostává z nástrojů,
 * `Person::display_name` a {@see Person::shownIdentifiers()}): jeho slova dokládají tvrzení jen pro toho, o kom mluvil,
 * a v tahu s víc zákazníky by kontrola jinak nepoznala cenu řečenou o jiném (review #2061 S1).
 */
final readonly class TradesmanSaid
{
    /** `%d` je pořadí odkazu ve volání. TODO(#746): nový text pro model bez evalu. */
    public const string NOT_IN_TURN = 'Nic neodešlo: odkaz %d v tradesman_message_ids není jeho zpráva z tohoto tahu. Dej jen id jeho zpráv z tohoto tahu (pole id u vstupu). Co ti řekl dřív, nech ho zopakovat.';

    public function __construct(private HisWordsInTurn $words, private TradesmanSaidClaim $claim) {}

    /**
     * Příjemce `$personId` (když ho firma má) a podklady z jeho zpráv `$ids` v pořadí volání, každá jednou (ID bez ohledu na velikost
     * písmen), nebo text chyby pro model, když některé ID není jeho zpráva z tohoto tahu; číslo v chybě je pořadí v `$ids`.
     *
     * @param  list<string>  $ids
     * @return list<array{kind: string, content: array<string, mixed>}>|string
     */
    public function of(ToolRun $run, array $ids, ?string $personId): array|string
    {
        if ($ids === []) {
            return [];
        }
        $inputs = $this->inputs($run);
        $turn = $run->turn;

        return CompanyContext::run($turn->companyId, fn (): array|string => UserContext::run(ConversationOwner::of($turn), function () use ($ids, $inputs, $personId): array|string {
            $facts = self::recipient($personId);
            $seen = [];
            foreach ($ids as $index => $id) {
                $key = strtolower($id);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $input = $inputs[$key] ?? null;
                $fact = $input === null ? null : $this->fact($input);
                if ($fact === null) {
                    return sprintf(self::NOT_IN_TURN, $index + 1);
                }
                $facts[] = $fact;
            }

            return $facts;
        }));
    }

    /**
     * Odkazuje aspoň jedno z `$ids` na jeho zprávu z tohoto tahu, kterou napsal on v rozhovoru vlastníka tahu? Podle toho
     * jde zpráva na jeho pokyn s původem `tradesman` (návrh #2064 díl 2: pokyn je odkaz, ne tvrzení modelu). Stejný výběr
     * jako opora ({@see of()}); neplatné ID tu nic neodmítá, jen nedokládá pokyn.
     *
     * @param  list<string>  $ids
     */
    public function instructs(ToolRun $run, array $ids): bool
    {
        if ($ids === []) {
            return false;
        }
        $inputs = $this->inputs($run);
        $turn = $run->turn;

        return CompanyContext::run($turn->companyId, fn (): bool => UserContext::run(ConversationOwner::of($turn), function () use ($ids, $inputs): bool {
            foreach ($ids as $id) {
                $input = $inputs[strtolower($id)] ?? null;
                if ($input !== null && $this->fact($input) !== null) {
                    return true;
                }
            }

            return false;
        }));
    }

    /**
     * Jeho vstupy z tohoto tahu podle ID malými písmeny.
     *
     * @return array<string, TurnInput>
     */
    private function inputs(ToolRun $run): array
    {
        $inputs = [];
        foreach ($this->words->inputs($run) as $input) {
            $inputs[strtolower($input->id)] = $input;
        }

        return $inputs;
    }

    /**
     * Podklad z jeho vstupu, když ho napsal on v rozhovoru vlastníka tahu; jinak `null`.
     *
     * @return array{kind: string, content: array<string, mixed>}|null
     */
    private function fact(TurnInput $input): ?array
    {
        // Scénář zákazníka strana řemeslníka nemá, druh ho dostane prázdný (stejně jako `DictationCheck`).
        $support = $this->claim->support(['conversation_entry_id' => $input->id], new ScriptContent([], [], [], [], []));
        // Čas jeho slov (`at` s kalendářem) dává opora sama, stejně jako nástrojům termínů (jedna kontrola, #2064).

        return $support === null ? null : ['kind' => ClaimCheck::TRADESMAN_SAID, 'content' => $support];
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
