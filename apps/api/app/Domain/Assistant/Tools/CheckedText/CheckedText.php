<?php

namespace App\Domain\Assistant\Tools\CheckedText;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Facts\MessageRecipient;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\Placeholders\ClaimText;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\GuidesRetry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedWordsClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Units\Money\StatesMoney;
use App\Support\Tenancy\CompanyContext;

/**
 * Návrh textu zákazníkovi (návrh §2.2), sdílený pro `reply_customer` a `write_customer` (#1281 A1): tvrzení ověřená
 * scénářem, strop verdiktu z brány a kontrakt zástupných míst. Vrátí návrh pro šev odchozího textu ({@see OutgoingText})
 * i s podklady kontroly, nebo formální chybu ({@see Malformed}), nebo konec tahu bez pokusu. Tvrzení bez opory
 * a porušený kontrakt jsou formální chyby (kontrola neběží, nic neodejde); strop z brány je nález ({@see Draft::$aboveGate}).
 * Kontrolu, pokusy a znění nálezu má šev. Místnost, kanál scénáře a to, jestli text odejde hned, dává volající
 * ({@see CheckedTextScope}), stejně jako podklady kontroly z volání, které jdou k podkladům tahu. Nic neposílá.
 *
 * Hotový návrh je `text` s doplněnými frázemi (zákazník ho dostane a řemeslník ho na kartě vidí), `written` (text
 * modelu se zástupnými místy `{claim:n}`) a `claims` (tvrzení v interním tvaru).
 *
 * TODO(#1281): konec tahu v {@see unsupported()} („věc převezme řemeslník“) popisuje zálohu předání, kterou myšlení
 * nemá; text bez tvrzení (A2) se k němu nedostane, s tvrzeními z myšlení (A4) ho dá volající.
 *
 * Návrh nese i to, jestli text mluví o penězích ({@see Draft::$money}): podle značky tvrzení nebo označené oblasti, ne
 * podle znění. Rozpor kontroly a jejího opakování pak text nepustí (#2381).
 *
 * Bere se z kontejneru až při volání (registr rozhodnutí brány závisí na nástrojích).
 */
final readonly class CheckedText
{
    public function __construct(private ReplyClaims $replyClaims, private CheckFacts $facts, private MessageRecipient $recipient, private TemplateAreas $areas) {}

    /**
     * Návrh pro šev, formální chyba, nebo konec tahu (tvrzení bez opory, které tah končí).
     */
    public function of(ToolCall $call, ToolRun $run, CheckedTextScope $scope): Draft|Malformed|ToolOutcome
    {
        $turn = $run->turn;
        [$script, $claims] = $this->replyClaims->inRoom($call, $turn, $scope->roomId, $scope->channel);
        $phrases = [];
        $supports = [];
        $markers = [];
        $facts = $this->withRecipient([...$this->facts->of($turn), ...$scope->facts], $turn, $scope);
        $delivered = array_column($facts, 'kind');
        $input = $call->input['text'] ?? null;
        $draft = is_string($input) ? $input : '';

        foreach ($claims as $index => ['claim' => $claim, 'kind' => $kind, 'support' => $support]) {
            // Tvrzení s `rests_on` platí jen v tahu, který ten druh podkladu doopravdy dostal. Konkrétní věc z tahu
            // (třeba termín, který Bára v tahu potvrdila) hlídá schopnost druhu `HappenedInTurn` už v `ReplyClaims`.
            if ($kind === null || $support === null || ! in_array($support['rests_on'] ?? null, [null, ...$delivered], true)) {
                $advice = $kind instanceof GuidesRetry ? CompanyContext::run($turn->companyId, fn () => $kind->retryAdvice($claim, $script)) : null;

                return $advice === null ? $this->unsupported($index + 1, $kind) : new Malformed($advice);
            }
            $phrase = CompanyContext::run($turn->companyId, fn () => $kind->phrase($claim, $script));
            $phrases[] = $phrase;
            $supports[] = ['kind' => $kind->name(), ...$support, ...($phrase === null ? [] : ['phrase' => $phrase])];
            $marker = $kind instanceof RelayedWordsClaim ? $kind->marker() : null;
            $markers += $marker === null ? [] : [$marker => true];
        }
        $facts = self::marked($facts, $markers);
        if ($scope->sends && $this->aboveGate($claims, $run, $scope->roomId)) {
            return new Draft($draft, $draft, aboveGate: true);
        }
        $text = new ClaimText($draft, $phrases);
        $topic = $call->input['topic'] ?? null;
        $money = array_any($claims, fn (array $claim): bool => $claim['kind'] instanceof StatesMoney) || $this->moneyTopic($topic);
        $violation = $text->violation();

        return $violation === null
            ? new Draft($text->rendered(), $draft, array_column($claims, 'claim'), $this->basis($turn, $scope, $draft, $supports, $facts, $topic), money: $money)
            : new Malformed($violation);
    }

    /**
     * Označila Bára text jako zprávu o penězích? Ptá se značky oblasti ({@see StatesMoney}), i té širší, do které užší
     * oblast patří (připomínání nabídek, {@see TemplateAreas::covering()}).
     */
    private function moneyTopic(mixed $topic): bool
    {
        return is_string($topic) && array_any($this->areas->covering($topic), fn (string $name): bool => $this->areas->find($name) instanceof StatesMoney);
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
    private function unsupported(int $number, ?ClaimKind $kind): Malformed|ToolOutcome
    {
        if ($kind?->endsTurnWithoutSupport() === true) {
            return ToolOutcome::endingError("Tvrzení {$number} není ve scénáři, zákazník ho neuslyší. Nic neodešlo, věc převezme řemeslník.");
        }

        return new Malformed("Tvrzení {$number} nemá oporu, nic neodešlo. Oprav ho, nebo se na to zeptej řemeslníka.", "Tvrzení {$number} nemá oporu.");
    }

    /**
     * Podklady i s příjemcem textu ({@see MessageRecipient}), když nesou slova řemeslníka z karet: jen podle něj kontrola
     * pozná, co z nich patří tomuhle zákazníkovi. Bez jeho slov příjemce nic nedokládá a nečte se; podklady z volání
     * (`write_customer` z rozhovoru s řemeslníkem) ho už nesou samy. Kdo to je, říká pravidlo odeslání ({@see Addressee::recipient()}).
     *
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    private function withRecipient(array $facts, AssistantTurn $turn, CheckedTextScope $scope): array
    {
        $kinds = array_column($facts, 'kind');
        if (! in_array(ClaimCheck::TRADESMAN_WORDS, $kinds, true) || in_array(ClaimCheck::RECIPIENT, $kinds, true)) {
            return $facts;
        }
        $personId = $scope->contactPersonId ?? Addressee::recipient($turn->companyId, $scope->roomId, $turn->lastInputId)->personId;

        return [...$facts, ...CompanyContext::run($turn->companyId, fn (): array => $this->recipient->of($personId))];
    }

    /**
     * Podklady, kde slova řemeslníka nesou, která tvrzení o nich Bára přiložila ({@see RelayedWordsClaim::marker()}): ví to
     * kód, a kontrola je proto v `claims` nehledá.
     *
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
     * @param  array<string, true>  $markers
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    private static function marked(array $facts, array $markers): array
    {
        return array_map(fn (array $fact): array => $fact['kind'] === ClaimCheck::TRADESMAN_WORDS
            ? [...$fact, 'content' => [...$fact['content'], ...$markers]]
            : $fact, $facts);
    }

    /**
     * Podklady kontroly: text Báry se zástupnými místy, tvrzení ověřená kódem i s frázemi, podklady od kódu
     * ({@see CheckFacts}), zprávy zákazníka z místnosti textu (#1208) a co mu Bára dřív poslala, aby kontrola poznala
     * opravu (#84): posuzuje jen, co Bára napsala sama.
     *
     * @param  list<array<string, mixed>>  $supports
     * @param  list<array{kind: string, content: array<string, mixed>}>  $facts
     * @param  mixed  $topic  čeho se zahajovaný text týká, jak to Bára označila (#260); kontrola ověří, že s textem sedí
     * @return array<string, mixed>
     */
    private function basis(AssistantTurn $turn, CheckedTextScope $scope, string $draft, array $supports, array $facts, mixed $topic): array
    {
        return [
            ...(is_string($topic) ? ['topic' => $topic] : []),
            'reply' => $draft,
            'claims' => $supports,
            'facts' => $facts,
            'customer_said' => $this->facts->customerSaidIn($turn, $scope->roomId, $scope->contactPersonId),
            'assistant_said' => $this->facts->assistantSaidIn($turn, $scope->roomId, $scope->contactPersonId),
        ];
    }
}
