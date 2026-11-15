<?php

namespace App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\DictatedMessage\DictatedMessageCheck;
use App\Domain\Assistant\Decisions\GateDecisions;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\Attempts\AnswerAttempts;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Kontrola zprávy na pokyn řemeslníka proti jeho diktátu (návrh §2.2 V2, #181): tvrzení strany řemeslníka
 * ({@see ClaimKinds::side()}) dají oporu z jeho rozhovoru a kontrolní volání ({@see ClaimCheck}, druh
 * {@see DictatedMessageCheck}) zastaví zprávu, která říká něco, co neřekl. Bez tvrzení zpráva nevznikne:
 * kontrolu nejde obejít tím, že ho model nepošle. Podle druhu tvrzení se nevětví.
 *
 * Pokusy počítá sdílené {@see AnswerAttempts}: neúspěšná volání nástroje v tahu, nejvýš
 * {@see self::MAX_FAILED_CALLS}. Tah řemeslníka chybou nekončí (zákazníkovi z něj nic nejde, zálohou je odpověď
 * řemeslníkovi): s posledním pokusem dostane Bára pokyn to nezkoušet a říct mu, co ve zprávě nesedí; kontrolní
 * volání už neproběhne. Obnovený tah, který přehrává volání s už zapsaným neúspěchem, kontrolu znovu nevolá
 * a druhý pokus za něj neplatí.
 */
final readonly class DictationCheck
{
    /** Strop neúspěšných volání `draft_customer_message` v tahu, stejně jako u odpovědi zákazníkovi (#854). */
    public const int MAX_FAILED_CALLS = 3;

    public const string NO_DICTATION = 'Zprávu opři o to, co ti řemeslník řekl: do claims dej tvrzení s id jeho zprávy.';

    public const string GAVE_UP = 'Karta nevznikla a znovu to nezkoušej: řekni řemeslníkovi, co ze zprávy nešlo opřít o jeho slova, a zeptej se ho, co tam chce.';

    /**
     * Obnovený tah: důvod předchozího neúspěchu kroky neukládají (zpráva, opora tvrzení i založení karty),
     * proto text žádný nehádá.
     */
    public const string NOT_DRAFTED = 'Karta nevznikla. Zkontroluj, že zpráva říká jen to, co řemeslník řekl, a že každé tvrzení má id jeho zprávy, a zavolej nástroj znovu, nebo se ho zeptej.';

    public function __construct(private ClaimKinds $kinds, private ClaimCheck $check, private TurnJournal $journal, private GateDecisions $decisions) {}

    /**
     * Proč zpráva `$text` na kartu nesmí (výsledek pro model), nebo `null`: smí.
     */
    public function refusal(ToolCall $call, ToolRun $run, string $text): ?ToolOutcome
    {
        $turn = $run->turn;
        $attempts = new AnswerAttempts($this->journal, $this->decisions, DraftCustomerMessageTool::NAME, self::MAX_FAILED_CALLS, self::GAVE_UP, endsTurn: false);
        if ($attempts->exhausted($turn)) {
            return ToolOutcome::error(self::GAVE_UP);
        }
        if ($this->journal->steps($turn)->hasResultUnder($run->idempotencyKey)) {
            return $attempts->replayed($turn, self::NOT_DRAFTED);
        }
        $owner = ConversationOwner::of($turn);
        $dictation = $this->dictation($turn->companyId, $owner, ReplyClaims::claims($call));
        if (is_string($dictation)) {
            return $this->failed($attempts, $turn, $dictation);
        }
        $name = CompanyContext::run($turn->companyId, fn (): ?string => TradesmanProfile::accountName($owner));
        $findings = $this->check->findings($turn->companyId, DictatedMessageCheck::NAME, ['message' => $text, 'dictation' => $dictation, ...($name === null ? [] : ['tradesman_name' => $name])]);

        return $findings === [] ? null : $this->failed($attempts, $turn, 'Tohle ve zprávě řemeslník neřekl: '.implode('; ', $findings).'.');
    }

    /**
     * Opory tvrzení v pořadí volání, každá zpráva jednou, nebo proč chybí. Čte v rozhovoru vlastníka tahu a ve
     * firmě tahu, nikdy podle tvrzení modelu. Strana řemeslníka scénář zákazníka nemá, druh ho dostane prázdný.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return list<array<string, mixed>>|string
     */
    private function dictation(string $companyId, string $owner, array $claims): array|string
    {
        if ($claims === []) {
            return self::NO_DICTATION;
        }

        return CompanyContext::run($companyId, fn (): array|string => UserContext::run($owner, function () use ($claims): array|string {
            $supports = [];
            // Totéž tvrzení dvakrát nese jednu oporu; číslo v chybě zůstává pořadím v claims.
            foreach (array_unique($claims, SORT_REGULAR) as $index => $claim) {
                $name = $claim['kind'] ?? null;
                $support = (is_string($name) ? $this->kinds->onSide($name, tradesman: true) : null)?->support($claim, new ScriptContent([], [], [], [], []));
                if ($support === null) {
                    return 'Tvrzení '.($index + 1).' nemá oporu: dej id jeho zprávy, ve které ti to řekl.';
                }
                $supports[] = $support;
            }

            return $supports;
        }));
    }

    /** Neúspěch: s dalším pokusem dostane Bára důvod a výzvu, s posledním pokyn to nezkoušet a důvod. */
    private function failed(AnswerAttempts $attempts, AssistantTurn $turn, string $reason): ToolOutcome
    {
        return $attempts->failed($turn, "Karta nevznikla. {$reason} Oprav to a zavolej nástroj znovu, nebo se ho zeptej.", $reason);
    }
}
