<?php

namespace App\Domain\Proposals\Commands\SendQuote\Original;

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Approval\ApprovalPayload;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Builder;

/**
 * Řemeslník zahodil úpravu nabídky a zpráva s původní kvůli ní zákazníkovi neodešla ({@see UnsentOriginal}): Bára se
 * zeptá, jestli mu ji má poslat (zakladatel 25. 12. 2026: „Nabídnout poslat původní (Doporučeno)“). Sama nic nepošle.
 * Otázka je karta {@see ResendMessageCommand} navazující na odmítnutou kartu (`follows_id`), stejně jako „Mám mu to napsat?“
 * po zrušení termínu: „Ano.“ v další větě patří jí. Po souhlasu odejde tatáž zpráva se vším, co nesla, a před odesláním
 * se znovu přeověří. Podpis nechce: tuhle verzi už řemeslník podepsal.
 *
 * Na jednu zprávu se ptá jednou: dokud otázka čeká, nebo když na ni řekl ne, druhá nevznikne.
 */
final readonly class OriginalQuoteQuestion
{
    /** Zpráva „Posílám nabídku“; doplní částku, zákazníka a platnost, jak je říkají karty nabídky. */
    public const string QUOTE = 'Původní nabídku na %s (%s)%s zákazník nedostal. Mám mu ji poslat?';

    /** Odpověď s cenou; doplní zákazníka a znění zprávy. */
    public const string REPLY = 'Původní nabídka zase platí, ale zákazník (%2$s) nedostal zprávu s její cenou: „%4$s“ Mám mu ji poslat?';

    /** Fakt pro Báru, dokud otázka čeká. TODO(#746): text pro model bez evalu. */
    public const string NOTE = ' Zpráva s původní cenou, která mu neodešla, je připravená a čeká na slovo řemeslníka: má mu odejít?';

    public function __construct(private UnsentOriginal $unsent) {}

    /**
     * Otázka po odmítnuté kartě `$refused`, když zpráva s verzí `$original` neodešla. `$about` je částka, zákazník a platnost
     * verze. Když založit nejde, nic se neděje: úprava je zahozená a co neodešlo, řekne věta odmítnutí.
     *
     * @param  array{string, string, string}  $about
     */
    public function ask(ApprovedCommand $refused, QuoteRevision $original, array $about): void
    {
        $prepared = CompanyContext::run($refused->companyId, function () use ($refused, $original): ?array {
            $message = $this->unsent->of($original);

            return $message === null || self::asked($message)->exists() ? null
                : [$message, RoomCustomer::of($message->room_id), Proposal::query()->whereKey($refused->proposalId)->value('turn_id')];
        });
        if ($prepared === null) {
            return;
        }
        [$message, $personId, $turnId] = $prepared;
        $text = sprintf($message->idempotency_key === QuoteSentMessage::key($original->id) ? self::QUOTE : self::REPLY, ...[...$about, $message->body]);
        $call = new CommandCall(ResendMessageCommand::NAME, ['message_id' => $message->id, 'person_id' => $personId, 'reason' => $message->status_reason]);
        // Návrhy se berou až tady: jejich typy potřebují registr příkazů, ve kterém je i odeslání nabídky.
        app(Proposals::class)->raise(Actor::assistantFor($refused->companyId, $refused->approvedBy), new RaiseProposal(
            ApprovalType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ApprovalPayload::of($text, $call),
            "{$refused->idempotencyKey}:original",
            turnId: is_string($turnId) ? $turnId : null,
            followsId: $refused->proposalId,
        ));
    }

    /** {@see self::NOTE}, dokud otázka na zprávu s verzí `$original` čeká; jinak nic. Čte ve firmě z kontextu volajícího. */
    public function note(QuoteRevision $original): string
    {
        $message = $this->unsent->of($original);

        return $message !== null && self::asked($message)->whereIn('status', ProposalStatus::open())->exists() ? self::NOTE : '';
    }

    /**
     * Otázky na zprávu `$message`, které čekají nebo na které řemeslník řekl ne. Schválená se nepočítá: zpráva pak odešla,
     * nebo ji zastavila další úprava.
     *
     * @return Builder<Proposal>
     */
    private static function asked(RoomMessage $message): Builder
    {
        return Proposal::query()->where('type', ApprovalType::NAME)
            ->where('payload->command->type', ResendMessageCommand::NAME)->where('payload->command->input->message_id', $message->id)
            ->where(fn (Builder $card) => $card->whereIn('status', ProposalStatus::open())->orWhere('outcome', SettlementOutcome::Declined));
    }
}
