<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Proposals\Internal\Decisions;

/**
 * Kartu, kterou Bára založila z pokynu řemeslníka, vyřídí dohoda o samostatnosti místo něj (#1613 část C; zakladatel
 * 8. 12. 2026: „Kartu schválí dohoda (Doporučeno)“: „Bára založí stejnou kartu jako dnes a odpověď na ni zapíše dohoda
 * místo řemeslníka. Provedení, pořadí kroků a hlášení selhání zůstávají.“). Odpověď je jedna z odpovědí karty ve tvaru
 * odpovědi z karty a zapíše se stejným rozhodnutím ({@see Decisions::answerByAgreement()}), takže příkaz karty provede
 * vykonavatel stejně jako po ťuknutí; vedle odpovědi zůstane znak, že odpověděla dohoda, ne on.
 *
 * Jestli dohoda platí, rozhodne brána dohod pro typ akce, kterou příkaz karty provede (`$grantedType`), a zákazníka,
 * kterého se týká, stejně jako u akce, kterou by Bára provedla sama ({@see RiskPolicy}: povolení oblasti). Žádný výchozí
 * stav v kódu (zakladatel 5. 12. 2026: „vse je dohoda my jen dodame defaulty“): bez platné dohody akce nic nezapíše
 * (`not_granted`) a karta čeká na řemeslníka. Souhlas s kartou, která chce podpis, neprojde (`signature_required`).
 * Třída `FreeForUser` jako odpověď větou: akce sama nic neposílá a jedná jen ten, kdo jedná za uživatele.
 */
final readonly class AnswerCardByAgreement implements Action, ConcernsNoCustomer, FreeForUser
{
    public const string NOT_GRANTED = 'not_granted';

    public function __construct(
        public string $proposalId,
        /** @var array<string, mixed> jedna z odpovědí karty ve tvaru odpovědi z karty */
        public array $answer,
        /** @var class-string typ akce, kterou příkaz karty provede; o jeho oblasti rozhoduje dohoda */
        public string $grantedType,
        /** Zákazník, kterého se karta týká (rozsah dohody); `null` = jen dohody firmy. */
        public ?string $personId,
        /** Čeká na výsledek karty tah, který ji založil? Říká to volající. */
        public bool $awaitedInTurn = false,
    ) {}

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if (! app(RiskPolicy::class)->decide($context->actor, $this->grantedType, $this->personId)->granted) {
            throw new Rejection(self::NOT_GRANTED, 'Dohoda tenhle úkon nepovoluje, karta čeká na řemeslníka.');
        }

        return Decisions::answerByAgreement($context, $this->proposalId, $this->answer, $this->awaitedInTurn);
    }
}
