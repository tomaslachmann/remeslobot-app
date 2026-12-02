<?php

namespace App\Domain\Assistant\Tools\CheckedText;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Text zákazníkovi po kontrole (návrh §2.2), sdílené jádro (#1281 A1): tvrzení ověřená scénářem, strop verdiktu
 * z brány, kontrakt zástupných míst a kontrolní volání. Projde jen celé. Tvrzení bez opory a porušený kontrakt
 * jsou chyby kontraktu (kontrola neběží, nic neodejde), strop z brány a nález kontroly jsou nálezy. Místnost,
 * druh kontroly, pokusy a to, jestli text odejde hned, dává volající ({@see CheckedTextScope}). Dnes je to
 * odpověď `reply_customer` (`ReplyDraft`), po ní nástroj myšlení (#1281 A2). Nic neposílá.
 *
 * Hotový text je `text` s doplněnými frázemi (zákazník ho dostane a řemeslník ho na kartě vidí), `draft` (text
 * modelu se zástupnými místy `{claim:n}`) a `claims` (tvrzení v interním tvaru).
 *
 * Jak nástroj svému textu říká (odpověď, zpráva), dává volající ({@see CheckedTextScope::$unsent}): nález stropu brány
 * i nález kontroly jím začínají. TODO(#1281): konec tahu v {@see unsupported()} („věc převezme řemeslník“) popisuje
 * zálohu předání, kterou myšlení nemá; text bez tvrzení (A2) se k němu nedostane, s tvrzeními z myšlení (A4) ho dá volající.
 *
 * Bere se z kontejneru až při volání (registr rozhodnutí brány závisí na nástrojích).
 */
final readonly class CheckedText
{
    /** Výzva za slovy volajícího ({@see CheckedTextScope::$unsent}), když text neprošel a model má další pokus. */
    public const string REWRITE = ', přepiš ji a zavolej nástroj znovu.';

    /**
     * Výzva za nálezem kontroly (#1723): opora je jen z tohoto tahu ({@see CheckFacts}), paměť nástrojů ji nedává,
     * takže nález nejdřív vede k novému čtení a vypuštění je až druhá možnost (zakladatel 1. 12. 2026: „Ano, jako
     * u peněz (Doporučeno)“). Mluví jen o paměti: oporu dávají i tvrzení ověřená scénářem a podklady bez nástroje
     * (slova řemeslníka, otázka řemeslníkovi), u myšlení hlavně slova z karty. Obecně, bez jmen nástrojů; „ji“
     * navazuje na slovo volajícího ({@see CheckedTextScope::$unsent}).
     */
    public const string REREAD = 'Paměť z dřívějších tahů oporu nedává. Když ten údaj umíš zjistit nástrojem, nejdřív si ho teď přečti znovu a řiď se výsledkem; jinak to vynech (na otázku zákazníkovi tvrzení nepotřebuješ), nebo se na to zeptej řemeslníka. Pak ji přepiš a zavolej nástroj znovu.';

    public function __construct(private ReplyClaims $replyClaims, private ClaimCheck $check, private CheckFacts $facts) {}

    /**
     * Text po kontrole, nebo proč neprošel (s dalším pokusem, nebo s koncem tahu).
     *
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    public function of(ToolCall $call, ToolRun $run, CheckedTextScope $scope): array|ToolOutcome
    {
        $turn = $run->turn;
        [$script, $claims] = $this->replyClaims->inRoom($call, $turn, $scope->roomId, $scope->channel);
        $phrases = [];
        $supports = [];
        $facts = $this->facts->of($turn);
        $delivered = array_column($facts, 'kind');

        foreach ($claims as $index => ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            // Tvrzení s `rests_on` platí jen v tahu, který ten druh podkladu doopravdy dostal. Konkrétní věc z tahu
            // (třeba termín, který Bára v tahu potvrdila) hlídá schopnost druhu `HappenedInTurn` už v `ReplyClaims`.
            if ($kind === null || $support === null || ! in_array($support['rests_on'] ?? null, [null, ...$delivered], true)) {
                $advice = $kind instanceof GuidesRetry ? CompanyContext::run($turn->companyId, fn () => $kind->retryAdvice($claim, $script)) : null;

                return $advice === null ? $this->unsupported($turn, $scope, $index + 1, $kind) : $scope->attempts->malformed($turn, $advice);
            }
            $phrase = CompanyContext::run($turn->companyId, fn () => $kind->phrase($claim, $script));
            $phrases[] = $phrase;
            $supports[] = ['kind' => $kind->name(), ...$support, ...($phrase === null ? [] : ['phrase' => $phrase])];
        }
        if ($scope->sends && $this->aboveGate($claims, $run, $scope->roomId)) {
            return $scope->attempts->finding($turn, $scope->unsent.self::REWRITE, "{$scope->unsent}.");
        }
        $input = $call->input['text'] ?? null;
        $draft = is_string($input) ? $input : '';
        $text = new ClaimText($draft, $phrases);
        $violation = $text->violation();

        return $violation === null
            ? $this->afterCheck($turn, $scope, ['text' => $text->rendered(), 'draft' => $draft, 'claims' => array_column($claims, 'claim')], $supports, $facts, $call->input['topic'] ?? null)
            : $scope->attempts->malformed($turn, $violation);
    }

    /**
     * Tvrzení slibují víc, než brána pustila? Brána rozhodla nad svým snímkem scénáře; když položka
     * mezi bránou a nástrojem (i po obnově tahu) dostala oporu, rozhodnutí tříd rizika tvrzení teď
     * přesáhne strop verdiktu z brány a text neodejde. Bez stropu platí nejpřísnější (fail-closed).
     *
     * @param  list<array{claim: array<string, mixed>, kind: ClaimKind|null, support: array<string, mixed>|null}>  $claims
     */
    private function aboveGate(array $claims, ToolRun $run, string $roomId): bool
    {
        $actor = $run->actor();
        $person = CompanyContext::run($run->turn->companyId, fn () => RoomCustomer::of($roomId));
        $decision = $this->replyClaims->decision($claims, $actor, $person);

        return $decision !== null && ($actor->ceiling ?? VerdictCeiling::freeOnly())->refusal($decision) !== null;
    }

    /**
     * Tvrzení `$number` nemá oporu: druh rozhodne, jestli model dostane další pokus, nebo tah hned
     * skončí zálohou předání ({@see ClaimKind::endsTurnWithoutSupport()}).
     */
    private function unsupported(AssistantTurn $turn, CheckedTextScope $scope, int $number, ?ClaimKind $kind): ToolOutcome
    {
        if ($kind?->endsTurnWithoutSupport() === true) {
            return ToolOutcome::endingError("Tvrzení {$number} není ve scénáři, zákazník ho neuslyší. Nic neodešlo, věc převezme řemeslník.");
        }

        return $scope->attempts->malformed($turn, "Tvrzení {$number} nemá oporu, nic neodešlo. Oprav ho, nebo se na to zeptej řemeslníka.", "Tvrzení {$number} nemá oporu.");
    }

    /**
     * Kontrola dostane text Báry se zástupnými místy, tvrzení ověřená kódem i s frázemi, podklady od kódu
     * ({@see CheckFacts}), zprávy zákazníka z místnosti textu (#1208) a co mu Bára dřív poslala, aby poznala opravu
     * (#84): posuzuje jen, co Bára napsala sama.
     * Výtka Báru nevede k dalšímu tvrzení: na otázku zákazníkovi žádné nepotřebuje (#854).
     *
     * @param  array{text: string, draft: string, claims: list<array<string, mixed>>}  $reply
     * @param  list<array<string, mixed>>  $supports
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
     * @param  mixed  $topic  čeho se zahajovaný text týká, jak to Bára označila (#260); kontrola ověří, že s textem sedí
     * @return array{text: string, draft: string, claims: list<array<string, mixed>>}|ToolOutcome
     */
    private function afterCheck(AssistantTurn $turn, CheckedTextScope $scope, array $reply, array $supports, array $facts, mixed $topic): array|ToolOutcome
    {
        $findings = $this->check->findings($turn->companyId, $scope->checkKind, [
            ...(is_string($topic) ? ['topic' => $topic] : []),
            'reply' => $reply['draft'],
            'claims' => $supports,
            'facts' => $facts,
            'customer_said' => $this->facts->customerSaidIn($turn, $scope->roomId),
            'assistant_said' => $this->facts->assistantSaidIn($turn, $scope->roomId),
        ]);

        if ($findings === []) {
            return $reply;
        }
        $reason = "{$scope->unsent}, tohle v ní nemá oporu: ".implode('; ', $findings).'.';

        return $scope->attempts->finding($turn, "{$reason} ".self::REREAD, $reason);
    }
}
