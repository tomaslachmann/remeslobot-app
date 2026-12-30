<?php

namespace App\Domain\Evals\Kinds\ClaimCheck;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\CheckKinds;
use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Druh `claim_check` (#137): skutečná kontrola textu zákazníkovi (`check`, jméno z {@see CheckKinds}) nad daným
 * textem a podklady (`subject`), bez tahu a bez soudce. Měří samotnou kontrolu: jestli zastaví, co má (`finds`), a pustí
 * správnou odpověď (`finds: []`). Tvar popisuje `evals/README.md`.
 */
final readonly class ClaimCheckKind implements CaseKind
{
    /** Podklady, které kontrola v aplikaci dostane (`CheckedText`). */
    private const array SUBJECT = ['reply', 'claims', 'facts', 'customer_said', 'assistant_said'];

    /** `finds: any`: text neprojde, ale jak má nález znít, případ neříká. */
    private const string ANY = 'any';

    public function __construct(private TurnWorlds $worlds, private CheckKinds $checks, private Container $container) {}

    public function name(): string
    {
        return 'claim_check';
    }

    public function parse(CaseFile $file): EvalCase
    {
        $file->assertKeys(['check', 'subject', 'finds']);
        $subject = Shape::map($file->data['subject'] ?? null, 'subject', self::SUBJECT);
        if (array_diff(self::SUBJECT, array_keys($subject)) !== [] || ! array_key_exists('finds', $file->data)) {
            throw new InvalidArgumentException('Případ `claim_check` potřebuje `finds` a v `subject` všechno, co kontrola dostává: '.implode(', ', self::SUBJECT).'.');
        }

        return new ClaimCheckCase(
            $file->id(),
            $this->checks->get(Shape::string($file->data['check'] ?? null, 'check'))->name(),
            $subject,
            $file->data['finds'] === self::ANY ? null : Shape::strings($file->data['finds'], 'finds'),
            $this->worlds,
            // Kontrola se sestaví až při běhu: model je z konfigurace (`--model`) v tu chvíli.
            fn (): ClaimCheck => $this->container->make(ClaimCheck::class),
        );
    }
}
