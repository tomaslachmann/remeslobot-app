<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\NamedRegistry;
use LogicException;

/**
 * Registr druhů návrhů (pod {@see ProposalsServiceProvider::TYPES}).
 *
 * @extends NamedRegistry<ProposalType>
 */
final class ProposalTypes extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Druh návrhu';
    }

    protected function type(): string
    {
        return ProposalType::class;
    }

    /**
     * Druh návrhu `$proposal` uvnitř jeho typu (u schválení odložený příkaz, {@see KindedType}); `null`, když typ
     * druhy nemá, registr ho nezná, nebo obsah dnešní tvar nepřečte.
     */
    public function kindOf(Proposal $proposal): ?string
    {
        $type = $this->find($proposal->type);

        return $type instanceof KindedType ? $type->kind($proposal) : null;
    }

    /** Český popis druhu návrhu `$proposal` pro řemeslníka ({@see KindedType::kindLabel()}); `null` jako u {@see self::kindOf()}. */
    public function kindLabelOf(Proposal $proposal): ?string
    {
        $type = $this->find($proposal->type);

        return $type instanceof KindedType ? $type->kindLabel($proposal) : null;
    }

    /**
     * Odpovědi, které smí Bára za řemeslníka zapsat na kartu `$proposal` podle jeho věty v rozhovoru (#1604, #1809):
     * tytéž, jaké karta nabízí k ťuknutí ({@see ProposalType::answerOptions()}), jen u karty, jejíž druh a obsah odpověď
     * větou dovolí ({@see ClosableInConversationType::sentenceAnswers()}). Jedno místo pro výpis karet modelu i pro akci,
     * která odpověď zapíše. Podpis tu roli nehraje: souhlas s kartou, která ho vyžaduje, odmítne rozhodnutí
     * (`signature_required`) stejně jako ťuknutí bez podpisu. `null`, když se karta větou nevyřizuje, registr druh nezná,
     * nebo obsah dnešní tvar nepřečte.
     */
    public function sentenceAnswersOf(Proposal $proposal): ?AnswerOptions
    {
        $type = $this->find($proposal->type);
        if (! $type instanceof ClosableInConversationType) {
            return null;
        }

        try {
            return $type->sentenceAnswers($proposal);
        } catch (Rejection) {
            return null;
        }
    }

    /**
     * Na co se karta, na kterou smí Bára odpovědět větou ({@see self::sentenceAnswersOf()}), ptá a co znamenají její
     * možnosti, jak to model dostane ve výpisu čekajících karet (review #1855 B1): bez toho by „jo“ mohl zapsat opak
     * ťuknutí. Druh, jehož odpověď předává navazující tah, dá znění pro člověka bez pokynů ({@see RelayedAnswerType::plainQuestion()},
     * #1235) a jen obsah, který ho nemá, své znění pro model ({@see RelayedAnswerType::relayedQuestion()}): pokyny pro tah se
     * zákazníkem do tahu řemeslníka nepatří (review #1855 kolo 2, S1). Ostatní druhy dají znění karty
     * ({@see SpokenAnswerType::spokenQuestion()}). `null` u karty, na kterou se větou neodpovídá, a u karty bez znění
     * (schválení, jehož text skládá aplikace z příkazu: model čte `payload.command`).
     */
    public function sentenceQuestionOf(Proposal $proposal): ?string
    {
        if ($this->sentenceAnswersOf($proposal) === null) {
            return null;
        }
        $type = $this->find($proposal->type);

        return match (true) {
            $type instanceof RelayedAnswerType => $this->relayedQuestionOf($proposal),
            $type instanceof SpokenAnswerType => $type->spokenQuestion($proposal),
            default => null,
        };
    }

    /**
     * Znění karty druhu, jehož odpověď předává navazující tah ({@see RelayedAnswerType}), pro model tahu řemeslníka: jediná
     * definice pořadí. Znění pro člověka bez pokynů ({@see RelayedAnswerType::plainQuestion()}), a jen obsah, který ho nemá,
     * své znění pro model ({@see RelayedAnswerType::relayedQuestion()}). Ostatní druhy `null`.
     */
    public function relayedQuestionOf(Proposal $proposal): ?string
    {
        $type = $this->find($proposal->type);

        return $type instanceof RelayedAnswerType ? $type->plainQuestion($proposal) ?? $type->relayedQuestion($proposal) : null;
    }

    /**
     * Obsah karty `$proposal` pro model ({@see PayloadForModel}); druh, který tu schopnost nemá, a druh, který registr
     * nezná, ho dá, jak je uložený.
     *
     * @return array<string, mixed>
     */
    public function payloadForModelOf(Proposal $proposal): array
    {
        $type = $this->find($proposal->type);

        return $type instanceof PayloadForModel ? $type->payloadForModel($proposal->payload) : $proposal->payload;
    }

    /**
     * Druhy, jejichž návrhy mohou jen informovat ({@see InformsOnly}).
     *
     * @return list<InformsOnly>
     */
    public function informing(): array
    {
        return array_values(array_filter($this->all(), fn (ProposalType $type) => $type instanceof InformsOnly));
    }

    /** Každý navazující krok, který druhy uvádějí, je registrovaný. */
    public function assertFollowUps(FollowUps $followUps): void
    {
        foreach ($this->all() as $type) {
            if ($type->followUp() !== null && $followUps->find($type->followUp()) === null) {
                throw new LogicException("Druh návrhu {$type->name()} uvádí neregistrovaný navazující krok {$type->followUp()}.");
            }
        }
    }
}
