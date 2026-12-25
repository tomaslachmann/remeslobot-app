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
use App\Domain\Proposals\Types\Approval\ApprovalPayload;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\Outbound\Returned\ReturnedMatter;
use App\Domain\Rooms\Outbound\Returned\ReturnedMessages;
use App\Domain\Rooms\Outbound\Returned\ReturnedQuestions;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use Illuminate\Database\Eloquent\Builder;

/**
 * Bára se po vrácené změně zeptá, jestli zákazníkovi poslat zprávu, která kvůli ní neodešla ({@see ReturnedMessages});
 * sama nic nepošle. Používají ji moduly {@see ReturnedMatter}, které se ptají, a dodají větu. Otázka je karta
 * {@see ResendMessageCommand} navazující na kartu, kterou se změna vrátila (`follows_id`), stejně jako „Mám mu to napsat?“
 * po zrušení termínu: „Ano.“ v další větě patří jí. Po souhlasu odejde tatáž zpráva se vším, co nesla, a před odesláním
 * se znovu přeověří. Podpis nechce: zprávu už řemeslník jednou schválil.
 *
 * Na jednu zprávu se ptá jednou: dokud otázka čeká, nebo když na ni řekl ne, druhá nevznikne. Dokud čeká, nemá vedle ní
 * vzniknout ani druhá zpráva z téže šablony ({@see ReturnedQuestions}): řemeslník by rozhodoval dvakrát o tomtéž. Čte ve firmě z kontextu
 * volajícího.
 */
final readonly class ReturnedMessageQuestion implements ReturnedQuestions
{
    /** Konec klíče otázky po vrácené změně: liší ji od „Poslat znovu?“ a „Poslat i tak?“ nad touž kartou. */
    private const string KEY = ':returned_message';

    /** Založí otázku `$text`; parametry viz {@see ReturnedMatter::settle()}. Když založit nejde, nic se neděje: změna je vrácená. */
    public function ask(RoomMessage $message, string $text, Actor $actor, string $key, ?string $followsId): void
    {
        if (self::asked($message)->exists()) {
            return;
        }
        $turnId = $followsId === null ? null : Proposal::query()->whereKey($followsId)->value('turn_id');
        $call = new CommandCall(ResendMessageCommand::NAME, ['message_id' => $message->id, 'person_id' => RoomCustomer::of($message->room_id), 'reason' => $message->status_reason]);
        // Návrhy se berou až tady: jejich typy potřebují registr příkazů, ve kterém jsou i příkazy, které se ptají.
        app(Proposals::class)->raise($actor, new RaiseProposal(
            ApprovalType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            ApprovalPayload::of($text, $call),
            $key.self::KEY,
            turnId: is_string($turnId) ? $turnId : null,
            followsId: $followsId,
        ));
    }

    /** Čeká otázka na zprávu `$message` na odpověď řemeslníka? */
    public function waits(RoomMessage $message): bool
    {
        return self::asked($message)->whereIn('status', ProposalStatus::open())->exists();
    }

    public function waitOn(string $roomId, string $template): bool
    {
        $messages = RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($roomId))->where('template', $template)->pluck('id')->all();

        return $messages !== [] && RoomSubject::openIn($roomId)->where('type', ApprovalType::NAME)
            ->where('payload->command->type', ResendMessageCommand::NAME)->whereIn('payload->command->input->message_id', $messages)
            ->where('idempotency_key', 'like', '%'.self::KEY)->exists();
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
