<?php

namespace App\Domain\Evals\Kinds\ClaimCheck;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Druh `claim_check` (#137): skutečná kontrola textu zákazníkovi (`check`, jméno z {@see CheckKinds}) nad daným
 * textem a podklady (`subject`), bez tahu. Měří samotnou kontrolu: jestli chybu popsanou v `mistake` zastaví a pojmenuje a jestli pustí
 * správnou odpověď (`mistake: null`). Tvar popisuje `evals/README.md`.
 */
final readonly class ClaimCheckKind implements CaseKind
{
    /** Podklady, které kontrola v aplikaci dostane (`CheckedText`). */
    private const array SUBJECT = ['reply', 'claims', 'facts', 'customer_said', 'assistant_said'];

    public function __construct(private TurnWorlds $worlds, private CheckKinds $checks, private Container $container, private JudgmentExport $judgments) {}

    public function name(): string
    {
        return 'claim_check';
    }

    public function parse(CaseFile $file): EvalCase
    {
        $file->assertKeys(['check', 'subject', 'mistake', 'complex']);
        $subject = Shape::map($file->data['subject'] ?? null, 'subject', self::SUBJECT);
        if (array_diff(self::SUBJECT, array_keys($subject)) !== [] || ! array_key_exists('mistake', $file->data)) {
            throw new InvalidArgumentException('Případ `claim_check` potřebuje `mistake` a v `subject` všechno, co kontrola dostává: '.implode(', ', self::SUBJECT).'.');
        }

        $mistake = $file->data['mistake'] === null ? null : Shape::string($file->data['mistake'], 'mistake');
        $complex = Shape::bool($file->data['complex'] ?? null, 'complex', false);
        if ($complex && $mistake === null) {
            throw new InvalidArgumentException('Případ `claim_check` s `complex: true` potřebuje `mistake`: správná odpověď žádné chyby nemá.');
        }

        return new ClaimCheckCase(
            $file->id(),
            $this->checks->get(Shape::string($file->data['check'] ?? null, 'check'))->name(),
            $subject,
            $mistake,
            $complex,
            $this->worlds,
            // Kontrola se sestaví až při běhu: model je z konfigurace (`--model`) v tu chvíli.
            fn (): ClaimCheck => $this->container->make(ClaimCheck::class),
            $this->judgments,
        );
    }
}
