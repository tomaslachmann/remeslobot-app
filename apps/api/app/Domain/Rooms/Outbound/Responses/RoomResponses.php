<?php

namespace App\Domain\Rooms\Outbound\Responses;

use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Co zákazník v místnosti od nás už má (#1182): podle stavu a původu odchozích zpráv, ne podle jejich textu
 * (ADR 0041). Počítají se jen zprávy, které mu zůstaly ({@see RoomMessage::kept()}): odešly, nebo na odeslání čekají;
 * vrácené, stažené a nedoručené ({@see OutboundStatus::dropped()}) ne. Místnost bere i se sloučenými
 * ({@see RoomRedirect::merged()}). Šablona, kterou řemeslník schválil na kartě, reakcí, jeho zprávou ani odpovědí není
 * ({@see RoomMessage::withoutApprovedTemplates()}). Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class RoomResponses
{
    public function __construct(private MessageOrigins $origins) {}

    /**
     * Dostal zákazník na svou zprávu `$inputId`, nebo na kteroukoli pozdější, už nějakou reakci: odpověď, šablonu tahu
     * nebo zprávu řemeslníka? Zpráva, kterou parťák zahajuje sám (potvrzení termínu, připomínka), reakcí není, i když
     * míří na jeho poslední zprávu: zahajované jsou právě původy, které drží strop ({@see MessageOrigins::limited()}, ADR 0041).
     */
    public function respondedTo(string $roomId, string $inputId): bool
    {
        $rooms = RoomRedirect::merged($roomId);
        $inputs = RoomMessage::query()->select('id')->whereIn('room_id', $rooms)->where('direction', MessageDirection::Inbound)
            ->whereRaw('(created_at, id) >= (select created_at, id from room_messages where id = ?)', [$inputId]);

        return Addressee::sameRecipient(self::kept(), $roomId, $inputId)->whereIn('room_id', $rooms)->whereNotIn('initiated_by', $this->origins->limited())
            ->whereIn('reply_to_id', $inputs)->exists();
    }

    /**
     * Napsal řemeslník zákazníkovi po jeho zprávě `$inputId` sám ({@see MessageOrigins::tradesmanWritten()})? Jeho
     * zpráva se k žádné příchozí neváže, píše do místnosti. Odpověď parťáka, ani schválená z karty, se nepočítá:
     * ta kryje jen zprávu, na kterou míří ({@see respondedTo()}), a po `$inputId` mohla odejít k jiné, starší (#83).
     */
    public function tradesmanWroteAfter(string $roomId, string $inputId): bool
    {
        return self::kept()->whereIn('room_id', RoomRedirect::merged($roomId))->whereIn('initiated_by', $this->origins->tradesmanWritten())
            ->whereRaw('(created_at, id) > (select created_at, id from room_messages where id = ?)', [$inputId])
            ->exists();
    }

    /**
     * Čeká zákazník od poslední zprávy se šablonou `$template` pořád na odpověď? Má ji a po ní mu nepřišla zpráva,
     * která zprávy zákazníka kryje ({@see MessageOrigins::answering()}: odpověď, i schválená z karty, nebo zpráva
     * řemeslníka). Šablona předání ani „ověřím a ozvu se“ odpovědí nejsou (#529). Ptá se za autora vstupu `$inputId` (`null` =
     * člověk místnosti): co v téže místnosti dostal zákazník, není odpověď jeho kontaktní osobě ani naopak (#137).
     */
    public function awaitsAnswerAfter(string $roomId, string $template, ?string $inputId): bool
    {
        $rooms = RoomRedirect::merged($roomId);
        $last = Addressee::sameRecipient(RoomMessage::keptTemplate($template), $roomId, $inputId)->whereIn('room_id', $rooms)->orderByDesc('created_at')->orderByDesc('id')->value('id');

        return is_string($last) && Addressee::sameRecipient(self::kept(), $roomId, $inputId)->whereIn('room_id', $rooms)->whereIn('initiated_by', $this->origins->answering())
            ->whereRaw('(created_at, id) > (select created_at, id from room_messages where id = ?)', [$last])
            ->doesntExist();
    }

    /**
     * Odpověděl někdo autorovi zprávy `$inputId` potom, co ji napsal, když odpověď na ni nesla karta vyřízená `$settledAt`
     * (#1819)? Odpovídají jen původy {@see MessageOrigins::answering()}: připomínka, šablona předání ani „ověřím a ozvu se“ ne.
     * Zpráva od řemeslníka ({@see MessageOrigins::tradesmanWritten()}) platí kdykoli po dotazu. Odpověď parťáka až od
     * vyřízení karty: dokud karta čekala, mohla zákazníkovi říct jen to, že se odpověď připravuje (kdyby ji nahradila,
     * karta by byla stažená).
     */
    public function answeredBeside(string $roomId, string $inputId, CarbonInterface $settledAt): bool
    {
        return Addressee::sameRecipient(self::kept(), $roomId, $inputId)->whereIn('room_id', RoomRedirect::merged($roomId))->whereIn('initiated_by', $this->origins->answering())
            ->whereRaw('(created_at, id) > (select created_at, id from room_messages where id = ?)', [$inputId])
            ->where(fn (Builder $message) => $message->whereIn('initiated_by', $this->origins->tradesmanWritten())
                ->orWhere('created_at', '>=', $settledAt->toImmutable()->utc()->format('Y-m-d H:i:s.uP')))
            ->exists();
    }

    /**
     * Zprávy, které zákazníkovi zůstaly, bez schválených šablon: jediný výběr všech otázek.
     *
     * @return Builder<RoomMessage>
     */
    private static function kept(): Builder
    {
        return RoomMessage::withoutApprovedTemplates(RoomMessage::kept());
    }
}
