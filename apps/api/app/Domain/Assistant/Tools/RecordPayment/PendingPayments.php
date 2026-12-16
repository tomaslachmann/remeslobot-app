<?php

namespace App\Domain\Assistant\Tools\RecordPayment;

use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use Illuminate\Database\Eloquent\Builder;

/**
 * Čekající karty platby k dokladu (#52 část B, review #1415 L1). Táž platba z téže zprávy kartu nepřidá: platbu zapíše
 * jednou klíč ze zprávy. Karta k témuž dokladu z jiné zprávy může být tatáž platba řečená znovu, nebo další splátka;
 * to pozná model, ne kód: bez `another_instalment` dostane radu zeptat se, s ním vznikne druhá karta. Čekající karty se
 * hledají v celé firmě, ne jen v rozhovoru tahu (review #2057 S1): karta z otázky myšlení i karta z rozhovoru jiného
 * uživatele je tatáž platba k témuž dokladu.
 *
 * @phpstan-import-type PaymentInput from PaymentTarget
 */
final class PendingPayments
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string ALREADY_PENDING = PaymentTarget::NOT_RECORDED.'k dokladu %s už na řemeslníka čeká karta platby na %s z dřívější zprávy. '
        .'Zeptej se ho, jestli jde o další splátku, nebo o tutéž platbu. Jen u další splátky zavolej nástroj znovu s another_instalment: true.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string WAITING_ON_ANSWER = PaymentTarget::NOT_RECORDED.'k dokladu %s už na řemeslníka čeká karta platby na %s. '
        .'Druhou nezakládej a na platbu se ho znovu neptej, potvrdí ji sám.';

    private const string REST = 'celý zbytek';

    /**
     * Proč kartu nezaložit, nebo `null`.
     *
     * @param  PaymentInput  $payment
     */
    public static function refusal(array $payment, bool $anotherInstalment): ?ToolOutcome
    {
        $pending = self::pending($payment['document_id'])->get();
        $sameMessage = $pending->filter(fn (Proposal $proposal) => data_get($proposal->payload, 'command.input.message_id') === $payment['message_id']);
        $same = $sameMessage->first(fn (Proposal $proposal) => data_get($proposal->payload, 'command.input.amount') === $payment['amount']);
        if ($same !== null) {
            // Táž platba už čeká: výsledek nese text té karty, ne jiné (#1685).
            return CardInResult::waiting((new ToolOutcome(ProposeDecision::PENDING))->waitingCard($same->id), $same);
        }
        $earlier = $pending->first(fn (Proposal $proposal) => data_get($proposal->payload, 'command.input.message_id') !== $payment['message_id']);
        if ($earlier === null || $anotherInstalment) {
            return null;
        }

        return self::waiting(self::ALREADY_PENDING, $payment, $earlier);
    }

    /**
     * Proč kartu platby z odpovědi na otázku myšlení nezaložit, nebo `null` (#1520): čeká-li k dokladu karta platby
     * v kterémkoli rozhovoru firmy (i ta, kterou řemeslník založil větou), druhá nevznikne. Táž platba z téže
     * odpovědi vrátí text své karty, jako v rozhovoru.
     *
     * @param  PaymentInput  $payment
     */
    public static function onAnswer(array $payment): ?ToolOutcome
    {
        $pending = self::pending($payment['document_id'])->get();
        $same = $pending->first(fn (Proposal $proposal) => data_get($proposal->payload, 'command.input.message_id') === $payment['message_id']
            && data_get($proposal->payload, 'command.input.amount') === $payment['amount']);
        if ($same !== null) {
            return CardInResult::waiting((new ToolOutcome(ProposeDecision::PENDING))->waitingCard($same->id), $same);
        }
        $other = $pending->first();

        return $other === null ? null : self::waiting(self::WAITING_ON_ANSWER, $payment, $other);
    }

    /** @return Builder<Proposal> čekající karty platby k dokladu */
    private static function pending(string $documentId): Builder
    {
        return Proposal::query()->where('type', ApprovalType::NAME)->where('status', ProposalStatus::Pending)
            ->where('payload->command->type', RecordPaymentCommand::NAME)
            ->where('payload->command->input->document_id', $documentId);
    }

    /**
     * Rada `$text` s číslem dokladu a částkou čekající karty `$card`.
     *
     * @param  PaymentInput  $payment
     */
    private static function waiting(string $text, array $payment, Proposal $card): ToolOutcome
    {
        $amount = data_get($card->payload, 'command.input.amount');

        return ToolOutcome::error(sprintf(
            $text,
            IssuedPayment::of(Document::query()->findOrFail($payment['document_id']))->documentNumber,
            is_int($amount) ? SpokenAmount::of($amount) : self::REST,
        ));
    }
}
