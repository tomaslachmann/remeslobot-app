<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Podklad kontroly {@see ClaimCheck::TRADESMAN_SAID} (#1997 díl 2c): co řemeslník Báře v tomhle tahu sám napsal a ona
 * to zákazníkovi předává zprávou z rozhovoru s ním („napiš jí, že přijdu zítra v osm“). Kód text nečte (ADR 0041): model
 * odkáže na jeho zprávy jejich `id` a kód ověří strukturu. Opora je jen zpráva, kterou tah dostal jako jeho vstup
 * ({@see HisWordsInTurn::inputs()}, stejný výběr jako u zápisu termínu na jeho slovo), a jen ta, kterou napsal on
 * v rozhovoru vlastníka tahu ({@see TradesmanSaidClaim::support()}: jeho slova, u odpovědi na kartu i otázka). Starší zpráva,
 * zpráva z cizího rozhovoru, podvržené ID i odpověď Báry oporou nejsou a dopadnou stejně: model se nedozví, jestli
 * cizí záznam existuje. Zpráva tohoto tahu je i ta, na kterou se tah obnovil. Čas zprávy (`at`) má stejný tvar jako
 * čas odpovědi na kartu ({@see TradesmanWords::moment()}): podle něj kontrola posoudí převod „zítra“ na den.
 */
final readonly class TradesmanSaid
{
    /** `%d` je pořadí odkazu ve volání. TODO(#746): nový text pro model bez evalu. */
    public const string NOT_IN_TURN = 'Nic neodešlo: odkaz %d v tradesman_said není jeho zpráva z tohoto tahu. Dej jen id jeho zpráv z tohoto tahu (pole id u vstupu). Co ti řekl dřív, nech ho zopakovat, nebo to připrav na kartu se zněním (draft_customer_message).';

    public function __construct(private HisWordsInTurn $words, private TradesmanSaidClaim $claim) {}

    /**
     * Podklady z jeho zpráv `$ids` v pořadí volání, každá jednou, nebo text chyby pro model, když některé ID není jeho
     * zpráva z tohoto tahu.
     *
     * @param  list<string>  $ids
     * @return list<array{kind: string, content: array<string, mixed>}>|string
     */
    public function of(ToolRun $run, array $ids): array|string
    {
        if ($ids === []) {
            return [];
        }
        $inputs = [];
        foreach ($this->words->inputs($run) as $input) {
            $inputs[strtolower($input->id)] = $input;
        }
        $turn = $run->turn;

        return CompanyContext::run($turn->companyId, fn (): array|string => UserContext::run(ConversationOwner::of($turn), function () use ($ids, $inputs): array|string {
            $facts = [];
            foreach (array_values(array_unique($ids)) as $index => $id) {
                $input = $inputs[strtolower($id)] ?? null;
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
     * Podklad z jeho vstupu, když ho napsal on v rozhovoru vlastníka tahu; jinak `null`.
     *
     * @return array{kind: string, content: array<string, mixed>}|null
     */
    private function fact(TurnInput $input): ?array
    {
        // Scénář zákazníka strana řemeslníka nemá, druh ho dostane prázdný (stejně jako `DictationCheck`).
        $support = $this->claim->support(['conversation_entry_id' => $input->id], new ScriptContent([], [], [], [], []));

        return $support === null ? null : ['kind' => ClaimCheck::TRADESMAN_SAID, 'content' => [...$support, 'at' => TradesmanWords::moment($input->receivedAt, TurnClock::timezone())]];
    }
}
