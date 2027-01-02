<?php

namespace App\Domain\Proposals\Types\Approval\Agreements;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\AskedInQuestion;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Preview\PreviewedCrossing;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\Scopes\CompanyWide;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Otázka na jeden střet dvou dohod slovy asistentky (zakladatel 31. 12. 2026: „Bára by měla vysvětlit konkrétní situaci.“):
 * co řemeslník chce, co s tím nejde dohromady, a co má Bára dělat. Skládá se z údajů obou dohod, každý druh řekne svůj kousek
 * ({@see AskedInQuestion}); odpovědi jsou „Jednej sama“ a „Ptej se dál“. Ve firmě z kontextu.
 */
final readonly class CrossingQuestion
{
    private const string WISH = '{Chceš}, abych %s.';

    private const string AGREED = 'Máme ale domluveno, že %s.';

    private const string BOTH = '{Chceš}, abych %s, ale zároveň %s.';

    private const string BOTH_ELSEWHERE = 'Zároveň {chceš}, abych %s.';

    private const string FOR = 'Platí pro: %s.';

    /** Nová dohoda povoluje užší věc, než jakou drží platná. */
    private const string EXCEPTION = 'Mám %s udělat výjimku?';

    private const string ACT_OR_ASK = 'Mám %s jednat {sama}, nebo se ptát dál?';

    /** Obojí je z téže karty a druhá zakazuje psát. */
    private const string BEFORE_SENDING = 'Mám %s posílat {sama}, nebo se {tě} před odesláním zeptat?';

    public function __construct(private AssistantPersonas $personas, private RuleKinds $kinds, private MessageAreas $areas, private ScopeTypes $scopes) {}

    public function of(PreviewedCrossing $crossing): string
    {
        [$new, $other] = $crossing->agreements;
        $persona = $this->personas->of(CompanyContext::active());
        $wants = $persona->tradesmanAddress->pick('chceš', 'chcete');

        return strtr(implode(' ', [...$this->situation($new, $other), $this->question($crossing)]), [
            '{Chceš}' => mb_ucfirst($wants),
            '{chceš}' => $wants,
            '{tě}' => $persona->tradesmanAddress->pick('tě', 'vás'),
            '{sama}' => $persona->gender->pick('sama', 'sám'),
            '{a}' => $persona->gender->pick('a', ''),
        ]);
    }

    /** @return list<string> */
    private function situation(RuleInEffect $new, RuleInEffect $other): array
    {
        [$wish, $against] = [$this->kind($new)->asked($new->params), $this->kind($other)->asked($other->params)];
        $together = $new->saidWith($other);
        [$forNew, $forOther] = [$this->scope($new), $this->scope($other)];
        if ($together && $forNew === $forOther) {
            return [sprintf(self::BOTH, $wish->wished, $against->wished), ...$forNew];
        }

        return [sprintf(self::WISH, $wish->wished), ...$forNew, $together ? sprintf(self::BOTH_ELSEWHERE, $against->wished) : sprintf(self::AGREED, $against->agreed), ...$forOther];
    }

    private function question(PreviewedCrossing $crossing): string
    {
        [$allows, $holds] = [$crossing->crossing->allows, $crossing->crossing->holds];
        [$allowed, $held] = [AreaAgreements::topicOf($allows->params), AreaAgreements::topicOf($holds->params)];
        $area = $this->shared($allowed, $held);
        $unsent = $allows->saidWith($holds) ? $this->kind($holds)->unsent($area) : null;
        if ($unsent !== null) {
            return sprintf(self::BEFORE_SENDING, $unsent);
        }
        $ends = match (true) {
            $crossing->agreements[0] === $allows && $area === $allowed && $allowed !== $held => self::EXCEPTION,
            default => self::ACT_OR_ASK,
        };

        return sprintf($ends, $this->kind($holds)->place($area));
    }

    /** V čem si dohody o oblastech `$one` a `$other` odporují: užší z nich; ze dvou vedle sebe ta, o které zpráva vlastními slovy je. */
    private function shared(?string $one, ?string $other): ?string
    {
        if ($one === null || $other === null) {
            return $one ?? $other;
        }
        if (in_array($other, $this->areas->covering($one), true)) {
            return $one;
        }

        return in_array($one, $this->areas->covering($other), true) || $one === $this->areas->ownTexts() ? $other : $one;
    }

    /** @return list<string> pro koho dohoda platí; u celé firmy nic */
    private function scope(RuleInEffect $rule): array
    {
        $type = $this->scopes->get((string) $rule->scopeType);

        return $type instanceof CompanyWide ? [] : [sprintf(self::FOR, $type->label((string) $rule->scopeId))];
    }

    private function kind(RuleInEffect $rule): AskedInQuestion
    {
        $kind = $this->kinds->get($rule->kind);

        return $kind instanceof AskedInQuestion ? $kind : throw new LogicException("Druh {$rule->kind} neumí říct, co si s jinou dohodou odporuje.");
    }
}
