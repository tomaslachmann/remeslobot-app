<?php

namespace App\Domain\Proposals\Commands\ResendMessage\Returned;

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TurnCardCap;
use App\Domain\Proposals\Types\Approval\ApprovalPayload;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Returned\ReturnedChange;
use App\Domain\Rooms\Outbound\Returned\ReturnedChanges;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;
use RuntimeException;

/**
 * Bára se po vrácené změně zeptá, jestli zákazníkovi poslat zprávu, která kvůli ní neodešla ({@see ReturnedChanges});
 * sama nic nepošle. Používají ji moduly {@see ReturnedMatter}, které se ptají, a dodají větu. Otázka je karta
 * {@see ResendMessageCommand} navazující na kartu, kterou se změna vrátila (`follows_id`), stejně jako „Mám mu to napsat?“
 * po zrušení termínu: „Ano.“ v další větě patří jí. Po souhlasu odejde tatáž zpráva se vším, co nesla, a před odesláním
 * se znovu přeověří; když mezitím přestala platit, nový pokus nevznikne a karta řekne proč ({@see RequeueMessage}).
 * Podpis nechce: zprávu už řemeslník jednou schválil.
 *
 * Na jednu zprávu se ptá jednou: dokud otázka čeká, nebo když na ni řekl ne, druhá nevznikne. Drží to zámek zprávy,
 * pod kterým jádro modul volá: dvě vrácení naráz se seřadí a druhé otázku prvního už vidí. Čte ve firmě z kontextu
 * volajícího.
 */
final readonly class ReturnedMessageQuestion
{
    /** Konec klíče otázky po vrácené změně: liší ji od „Poslat znovu?“ a „Poslat i tak?“ nad touž zprávou. */
    public const string KEY = ':returned_message';

    /**
     * Založí otázku `$text` na zprávu `$message` zamčenou volajícím ({@see ReturnedMatter::settle()}). Kartu nad denním
     * stropem karet z myšlení dostane večerní porada ({@see Proposals::raise()}); jiné odmítnutí je chyba a nahlásí se,
     * vrácení změny ale nezastaví.
     */
    public function ask(RoomMessage $message, string $text, ReturnedChange $change): void
    {
        if (self::asked($message)->exists()) {
            return;
        }
        $turnId = $change->followsId === null ? null : Proposal::query()->whereKey($change->followsId)->value('turn_id');
        $call = new CommandCall(ResendMessageCommand::NAME, ['message_id' => $message->id, 'person_id' => RoomCustomer::of($message->room_id), 'reason' => $message->status_reason]);
        // Návrhy se berou až tady: jejich typy potřebují registr příkazů, ve kterém jsou i příkazy, které se ptají.
        $raised = app(Proposals::class)->raise(Actor::assistant($message->company_id), new RaiseProposal(
            ApprovalType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ApprovalPayload::of($text, $call),
            $change->key.self::KEY,
            turnId: is_string($turnId) ? $turnId : null,
            followsId: $change->followsId,
        ));
        if (! $raised->ok() && $raised->rejectionCode('') !== TurnCardCap::CODE) {
            report(new RuntimeException("Otázku po vrácené změně na zprávu {$message->id} nešlo založit: {$raised->rejectionCode('')}."));
        }
    }

    /** Čeká otázka na zprávu `$message` na odpověď řemeslníka? */
    public function waits(RoomMessage $message): bool
    {
        return self::asked($message)->whereIn('status', ProposalStatus::open())->exists();
    }

    /**
     * Otázky na zprávu `$message`, které čekají nebo na které řemeslník řekl ne. Schválená se nepočítá: zpráva pak odešla,
     * nebo ji zastavila další změna.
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
