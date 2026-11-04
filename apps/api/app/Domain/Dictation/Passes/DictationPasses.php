<?php

namespace App\Domain\Dictation\Passes;

use App\Domain\Ai\Effort;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StructuredTurns;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\DictationWindow;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\Discards\DiscardReason;
use App\Domain\Crystallization\References\ReferenceCheck;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Stabilizer;
use App\Domain\Crystallization\Transcript\Transcript;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use Throwable;

/**
 * Průchod diktátu modelem jako tah v režimu `dictation` (ADR 0042, návrh §3.1–3.3): schéma podle
 * bloku ({@see WindowSchemas::next()}), převod odpovědi, kontrola id proti kontextu, stabilizátor.
 * Co převod, kontrola a stabilizátor zahodily, zapíše do tahu (eval to měří). Okno je jeden průchod
 * nad novými segmenty; finální průchod jde přes celý diktát s vyšším úsilím, a když blok ještě nemá
 * druh věty (živost nebyla), napřed se zeptá schématem `Router` a pak schématem druhu.
 */
final readonly class DictationPasses
{
    /** Subjekt tahu diktátu (`assistant_turns.subject_type`) a jeho podnět. */
    public const string SUBJECT = 'dictation';

    public function __construct(
        private StructuredTurns $turns,
        private WindowSchemas $schemas,
        private ReferenceCheck $references,
        private Stabilizer $stabilizer,
        private PassPrompt $prompt,
    ) {}

    /**
     * Živé okno: model dostane všechny segmenty a ví, které jsou od minula nové.
     *
     * @param  list<TranscriptSegment>  $segments  všechny segmenty diktátu po tomto okně
     * @param  int  $seen  kolik prvních segmentů model už viděl
     */
    public function window(string $companyId, string $dictationId, Block $block, array $segments, int $seen, ValueContext $context, string $windowId, ?string $afterWindowId): PassResult
    {
        return $this->turn($companyId, $dictationId, $afterWindowId, $windowId, fn (AssistantTurn $turn) => $this->ask($turn, $block, $segments, $seen, $context, false));
    }

    /**
     * Finální průchod po domluvení přes celý diktát (`effort: medium`, návrh §1.5).
     *
     * @param  non-empty-list<TranscriptSegment>  $segments
     */
    public function final(string $companyId, string $dictationId, Block $block, array $segments, ValueContext $context, string $lastInputId): PassResult
    {
        return $this->turn($companyId, $dictationId, null, $lastInputId, function (AssistantTurn $turn) use ($block, $segments, $context): PassResult {
            $routed = $block->sentenceKind === null ? $this->ask($turn, $block, $segments, 0, $context, true) : null;
            $result = $this->ask($turn, $routed->block ?? $block, $segments, 0, $context, true);

            return new PassResult($result->block, $turn->id, [...$routed->corrections ?? [], ...$result->corrections], $result->remainder);
        });
    }

    /**
     * Tah průchodu: založí ho, nechá `$pass` ptát se modelu a ukončí ho; selhání zapíše jako
     * chybu tahu a pustí dál.
     *
     * @param  callable(AssistantTurn): PassResult  $pass
     */
    private function turn(string $companyId, string $dictationId, ?string $after, string $last, callable $pass): PassResult
    {
        $turn = $this->turns->start($companyId, AssistantMode::Dictation, self::SUBJECT, $dictationId, $after, $last, self::SUBJECT);

        try {
            $result = $pass($turn);
        } catch (Throwable $e) {
            $this->turns->finish($turn, mb_substr($e->getMessage(), 0, 500));

            throw $e;
        }
        $this->turns->finish($turn);

        return $result;
    }

    /** @param  list<TranscriptSegment>  $segments */
    private function ask(AssistantTurn $turn, Block $block, array $segments, int $seen, ValueContext $context, bool $final): PassResult
    {
        [$company, $known] = DictationContext::of($turn->companyId);
        $prompt = $this->turns->prompt(
            AssistantMode::Dictation,
            $company,
            $this->prompt->system($block, $context),
            $this->prompt->message($segments, $seen, $final),
            $this->schemas->next($block),
            $final ? Effort::Medium : null,
        );
        $output = $this->references->filter($this->schemas->read($block, $this->turns->ask($turn, $prompt)), $known);
        $result = $this->stabilizer->apply($block, new DictationWindow(new Transcript($segments), $output->delta, $context));

        foreach ([...$output->discarded, ...$result->discarded] as $entry) {
            $this->turns->discard($turn, $entry->slot, $entry->reason->value);
        }
        $ambiguous = array_values(array_map(
            fn (DiscardedEntry $entry) => $entry->slot,
            array_filter($output->discarded, fn (DiscardedEntry $entry) => $entry->reason === DiscardReason::CorrectionMultipleSlots),
        ));

        return new PassResult($result->block, $turn->id, $ambiguous === [] ? [] : [$ambiguous], $output->remainder);
    }
}
