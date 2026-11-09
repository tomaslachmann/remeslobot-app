<?php

namespace App\Domain\Rooms\Outbound\Windows;

use App\Domain\Actions\ActionContext;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Events\MessageHeld;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;

/**
 * Otázka řemeslníkovi na širší okno ({@see MessageWindow::wider()}): jen když zprávu do její
 * platnosti nepustí právě její okno a širší okno by ji pustilo (zeď 22–06 platí v obou).
 * Ptá se jen hned při zdržení (zařazení i převzetí, rozhodnutí zakladatele 3. 11. 2026 k review
 * #186: „Hned při zdržení (Doporučeno)“); stažení po platnosti se už neptá.
 */
final readonly class WindowQuestion
{
    public function __construct(private QuietHours $quietHours) {}

    /** Jméno otázky ({@see Widening::$question}), nebo `null` = není se nač ptát. */
    private function of(Company $company, MessageWindow $window, CarbonImmutable $from, ?CarbonImmutable $until): ?string
    {
        if ($until === null) {
            return null;
        }
        $wider = $window->wider($company);

        if ($wider === null) {
            return null;
        }
        $current = $this->quietHours->opensAt($company, $from, $window->of($company));
        $widened = $this->quietHours->opensAt($company, $from, $wider->window);

        return ($current === null || $current >= $until) && $widened !== null && $widened < $until ? $wider->question : null;
    }

    /** Zeptá se Bára řemeslníka na širší okno u zprávy zdržené od `$from` s platností `$until`? */
    public function asks(Company $company, MessageWindow $window, CarbonImmutable $from, ?CarbonImmutable $until): bool
    {
        return $this->of($company, $window, $from, $until) !== null;
    }

    /** Zdržená zpráva: když je se nač ptát, zapíše událost, ze které otázku založí konzument. */
    public function askIfHeld(ActionContext $context, Company $company, MessageWindow $window, RoomMessage $message, CarbonImmutable $from): void
    {
        $ask = $this->of($company, $window, $from, $message->valid_until);

        if ($ask !== null) {
            $context->record(MessageHeld::class, $message->id, ['room_id' => $message->room_id, 'attempt' => $message->attempt, 'ask' => $ask]);
        }
    }
}
