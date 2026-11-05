<?php

namespace App\Domain\Dictation\Passes;

use App\Domain\Ai\Effort;
use App\Domain\Ai\OutputSchema;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StructuredTurns;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Delta\SlotCorrection;
use App\Domain\Crystallization\DictationWindow;
use App\Domain\Crystallization\Discards\DiscardedEntry;
use App\Domain\Crystallization\References\ReferenceCheck;
use App\Domain\Crystallization\Schemas\WindowSchemas;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Crystallization\Stabilizer;
use App\Domain\Crystallization\Transcript\Transcript;
use App\Domain\Crystallization\Transcript\TranscriptSegment;
use App\Domain\Dictation\Corrections\CorrectionHold;
use App\Domain\Dictation\Corrections\OpenCorrection;
use App\Domain\Dictation\Corrections\OpenCorrections;
use Throwable;

/**
 * Průchod diktátu modelem jako tah v režimu `dictation` (ADR 0042, návrh §3.1–3.3): schéma podle
 * bloku ({@see WindowSchemas::next()}), převod odpovědi, kontrola id proti kontextu, stabilizátor.
 * Co převod, kontrola a stabilizátor zahodily, zapíše do tahu (eval to měří). Okno je jeden průchod
 * nad novými segmenty; finální průchod jde přes celý diktát s vyšším úsilím, a když blok ještě nemá
 * druh věty (živost nebyla), napřed se zeptá schématem `Router` a pak schématem druhu. Slot jmenovaný
 * v otevřené opravě neztuhne, i když ho tentýž průchod vyřeší: do dalšího průchodu pak zůstane
 * kandidátem, to je menší chyba, než aby ztuhl kvůli opravě, kterou stabilizátor nakonec odmítl.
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
        private DictationContext $context,
        private CorrectionHold $hold,
    ) {}

    /**
     * Živé okno: model dostane všechny segmenty a ví, které jsou od minula nové.
     *
     * @param  list<TranscriptSegment>  $segments  všechny segmenty diktátu po tomto okně
     * @param  int  $seen  kolik prvních segmentů model už viděl
     * @param  list<OpenCorrection>  $open  otevřené opravy před oknem
     */
    public function window(string $companyId, string $dictationId, Block $block, array $segments, int $seen, ValueContext $context, string $windowId, ?string $afterWindowId, array $open): PassResult
    {
        return $this->turn($companyId, $dictationId, $afterWindowId, $windowId, fn (AssistantTurn $turn) => $this->ask($turn, $block, $segments, $seen, $context, false, $open));
    }

    /**
     * Finální průchod po domluvení přes celý diktát (`effort: medium`, návrh §1.5).
     *
     * @param  non-empty-list<TranscriptSegment>  $segments
     * @param  list<OpenCorrection>  $open  otevřené opravy před průchodem
     */
    public function final(string $companyId, string $dictationId, Block $block, array $segments, ValueContext $context, string $lastInputId, array $open): PassResult
    {
        return $this->turn($companyId, $dictationId, null, $lastInputId, function (AssistantTurn $turn) use ($block, $segments, $context, $open): PassResult {
            if ($block->sentenceKind !== null) {
                return $this->ask($turn, $block, $segments, 0, $context, true, $open);
            }
            $routed = $this->ask($turn, $block, $segments, 0, $context, true, $open);

            return $routed->then($this->ask($turn, $routed->block, $segments, 0, $context, true, $open));
        });
    }

    /** Ukončí tah diktátu, který po pádu požadavku zůstal běžet. */
    public function abandon(string $companyId, string $dictationId): void
    {
        $this->turns->abandon($companyId, self::SUBJECT, $dictationId);
    }

    /**
     * Verze agenta diktátu: instrukce režimu, registr výstupních schémat oken (`Router`
     * a `<Druh>Delta`) a šablona otázky průchodu, tedy to, co skutečně jde modelu.
     */
    public function agentVersion(): string
    {
        return $this->turns->agentVersion(AssistantMode::Dictation, $this->versioned());
    }

    /** @return list<mixed> */
    private function versioned(): array
    {
        return [array_map(fn (OutputSchema $schema) => [$schema->name, $schema->schema], $this->schemas->all()), PassPrompt::template()];
    }

    /**
     * Tah průchodu: založí ho, nechá `$pass` ptát se modelu a ukončí ho; selhání zapíše jako
     * chybu tahu a pustí dál.
     *
     * @param  callable(AssistantTurn): PassResult  $pass
     */
    private function turn(string $companyId, string $dictationId, ?string $after, string $last, callable $pass): PassResult
    {
        $turn = $this->turns->start($companyId, AssistantMode::Dictation, self::SUBJECT, $dictationId, $after, $last, self::SUBJECT, $this->versioned());

        try {
            $result = $pass($turn);
        } catch (Throwable $e) {
            $this->turns->finish($turn, mb_substr($e->getMessage(), 0, 500));

            throw $e;
        }
        $this->turns->finish($turn);

        return $result;
    }

    /**
     * @param  list<TranscriptSegment>  $segments
     * @param  list<OpenCorrection>  $open
     */
    private function ask(AssistantTurn $turn, Block $block, array $segments, int $seen, ValueContext $context, bool $final, array $open): PassResult
    {
        [$company, $known] = $this->context->of($turn->companyId);
        $prompt = $this->turns->prompt(
            AssistantMode::Dictation,
            $company,
            $this->prompt->system($block, $context),
            $this->prompt->message($segments, $seen, $final),
            $this->schemas->next($block),
            $final ? Effort::Medium : null,
        );
        $output = $this->references->filter($this->schemas->read($block, $this->turns->ask($turn, $prompt)), $known);
        $transcript = new Transcript($segments);
        [$delta, $raised, $heldDiscarded] = $this->hold->apply($output, $block, $transcript);
        $result = $this->stabilizer->apply($block, new DictationWindow($transcript, $delta, $context, OpenCorrections::namedSlots([...$open, ...$raised])));
        $discarded = [...$output->discarded, ...$heldDiscarded, ...$result->discarded];

        foreach ($discarded as $entry) {
            $this->turns->discard($turn, $entry->slot, $entry->reason->value);
        }
        $rejected = array_map(fn (DiscardedEntry $entry) => $entry->slot, $result->discarded);

        return new PassResult(
            $result->block,
            $turn->id,
            $raised,
            array_values(array_filter($output->delta->corrections, fn (SlotCorrection $correction) => ! in_array($correction->slot, $rejected, true))),
            $output->remainder,
        );
    }
}
