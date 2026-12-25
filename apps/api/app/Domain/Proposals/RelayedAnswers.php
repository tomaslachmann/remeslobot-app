<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\CarriesMessageText;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;
use Illuminate\Support\Collection;

/**
 * Předaná otázka od zákazníka (#810): kartu Bára položila kvůli zákazníkovi v jeho tahu a odpověď, kterou na ní
 * řemeslník dal, se zákazníkovi předává; kterou odpověď, říká druh návrhu ({@see RelayedAnswerType}). Jedno pravidlo
 * pro navazující tah zákazníka, postřeh ve složce Hlídače (#1216) i podnět po odpovědi (#1218,
 * {@see Events\ProposalSettled}). Původ tahu zná jen port {@see TurnOrigins}, ať Proposals nezávisí na tazích.
 * Čte ve firmě z kontextu volajícího.
 *
 * TODO(#1047): karta z hovoru (režim `phone`) tu není, pravidlo bere jen tah se zákazníkem.
 */
final readonly class RelayedAnswers
{
    public function __construct(private ProposalTypes $types, private TurnOrigins $origins, private NotCarriedOut $notCarriedOut) {}

    /** Má se odpověď z karty předat zákazníkovi? Jen na otázku z jeho tahu; karty z tahu řemeslníka mají cestu do jeho rozhovoru (#761). */
    public function toCustomer(Proposal $proposal): bool
    {
        return $this->relaysAnswer($proposal) && $this->fromCustomerTurn($proposal);
    }

    /**
     * Stejné pravidlo jako u {@see toCustomer()} pro dávku karet, s jedním čtením původu tahů.
     *
     * @param  Collection<int, Proposal>  $cards
     * @return Collection<int, Proposal>
     */
    public function forCustomer(Collection $cards): Collection
    {
        $candidates = $cards->filter(fn (Proposal $card) => $card->turn_id !== null && $this->relaysAnswer($card));
        $ids = array_values(array_unique($candidates->map(fn (Proposal $card): string => (string) $card->turn_id)->all()));
        $customer = array_fill_keys($this->origins->customersAmong($ids), true);

        return $candidates->filter(fn (Proposal $card) => isset($customer[strtolower((string) $card->turn_id)]));
    }

    private function relaysAnswer(Proposal $proposal): bool
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof RelayedAnswerType && $type->relaysAnswer($proposal);
    }

    /**
     * Doručí odpověď zákazníkovi karta, která vznikla z jejího provedení (`follows_id`) a po souhlasu pošle zákazníkovi
     * zprávu ({@see CarriesMessageText}; po slevě ťuknutím karta „Poslat nabídku?“)? Pak je odesílatelem ta karta, ať ji
     * řemeslník schválí, nebo ne, a navazující tah nevznikne: jedna odpověď řemeslníka, jeden odesílatel (#1819, zakladatel
     * 24. 12. 2026: „Ano, opravit hned jako jádro (Doporučeno)“). Dokud ta karta čeká, nepíše zákazníkovi ani nikdo jiný
     * (`AnswerRelay::waiting()`). Karta, která zprávu nenese, odesílatelem není.
     */
    public function sentByCard(Proposal $proposal): bool
    {
        return Proposal::query()->where('follows_id', $proposal->id)->get()->contains(fn (Proposal $card): bool => $this->messageOf($card) !== null);
    }

    /** Znění zprávy, kterou karta po souhlasu pošle zákazníkovi ({@see CarriesMessageText}); `null`, když žádnou nenese. */
    public function messageOf(Proposal $card): ?string
    {
        $type = $this->types->find($card->type);

        return $type instanceof CarriesMessageText ? $type->messageText($card->payload) : null;
    }

    /** Odpověď řemeslníka předávaná zákazníkovi, z jejíhož provedení karta `$card` vznikla (`follows_id`); jinak `null`. */
    public function followedAnswer(Proposal $card): ?Proposal
    {
        $answer = $card->follows_id === null ? null : Proposal::query()->find($card->follows_id);

        return $answer !== null && $this->toCustomer($answer) ? $answer : null;
    }

    /**
     * Měla karta `$card` poslat zákazníkovi odpověď a neposlala ji (#1819, zakladatel 25. 12. 2026 k „ne“ na kartě zprávy)?
     * Karta nese zprávu ({@see self::messageOf()}), neprovedla se ({@see NotCarriedOut}) a zákazník se na něco ptal: karta
     * odkazuje na jeho zprávu, nebo na odpověď, kterou mu předává ({@see self::followedAnswer()}). Jestli zákazník
     * pořád čeká, říká až `UnsentMessages`: mezitím mu mohl někdo odpovědět.
     */
    public function answerNotSent(Proposal $card): bool
    {
        return ! $card->erased() && $this->messageOf($card) !== null && $this->notCarriedOut->is($card)
            && ($this->refersToCustomerMessage($card) || $this->followedAnswer($card) !== null);
    }

    private function refersToCustomerMessage(Proposal $card): bool
    {
        try {
            return $this->types->find($card->type)?->customerInputId($card) !== null;
        } catch (Rejection) {
            // Obsah, který dnešní tvar nepřečte, na zprávu neodkazuje.
            return false;
        }
    }

    /** O čem řemeslník odpověděl, jak to říká obsah karty ({@see RelayedAnswerType::relayedTopic()}); `null` = téma karta nemá. */
    public function topic(Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type);

        return $type instanceof RelayedAnswerType ? $type->relayedTopic($proposal) : null;
    }

    /** Založila návrh Bára v tahu se zákazníkem (režim `customer`)? Návrh bez tahu ne. */
    public function fromCustomerTurn(Proposal $proposal): bool
    {
        return $proposal->turn_id !== null && $this->origins->fromCustomer($proposal->turn_id);
    }
}
