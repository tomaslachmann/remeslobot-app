<?php

namespace App\Domain\Crystallization\Schemas;

use App\Domain\Ai\OutputSchema;
use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Output\DeltaReader;
use App\Domain\Crystallization\Output\WindowOutput;
use App\Domain\Crystallization\Sentences\SentenceKinds;

/**
 * Které schéma model v dalším okně vyplní a jak se jeho výstup převede (ADR 0042): blok bez
 * druhu věty dostane {@see Router}, jinak `<Druh>Delta` druhu, který model vrátil naposledy.
 * Druh si blok nese ze stabilizátoru, takže přepnutí platí od dalšího okna.
 *
 * TODO(#268): okno diktátu pošle modelu {@see next()} v režimu `dictation` a odpověď převede
 * {@see read()} se stejným blokem.
 */
final readonly class WindowSchemas
{
    public function __construct(
        private SentenceKinds $kinds,
        private Router $router,
        private DeltaSchema $schema,
        private DeltaReader $reader,
    ) {}

    public function next(Block $block): OutputSchema
    {
        return $block->sentenceKind === null ? $this->router->schema() : $this->schema->for($this->kinds->get($block->sentenceKind));
    }

    /** @param  array<string, mixed>  $output  výstup podle {@see next()} téhož bloku, ověřený portem */
    public function read(Block $block, array $output): WindowOutput
    {
        return $block->sentenceKind === null ? $this->router->read($output) : $this->reader->read($output);
    }
}
