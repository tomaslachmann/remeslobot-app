<?php

namespace App\Domain\Email\Drivers;

use App\Domain\Email\EmailMessage;
use App\Domain\Email\EmailServiceProvider;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Support\Registry\Named;

/**
 * Ovladač portu e-mailu (#244): modul v podsložce `Drivers` registrovaný pod {@see EmailServiceProvider::DRIVERS},
 * vybírá se jménem v `email.driver`: falešný (`fake`) nebo Amazon SES (`ses`, #2005).
 *
 * Ovladač nehází výjimku kvůli odpovědi poskytovatele ani výpadku spojení: vrátí výsledek (přijato s ID u
 * poskytovatele, odmítnuto s kódem, nebo se neví). Text e-mailu, adresa příjemce ani klíč nesmí být ve výjimce ani v logu.
 */
interface EmailDriver extends Named
{
    public function send(EmailMessage $message): DispatchResult;

    /** Dojde e-mail příjemci? Bez doručujícího ovladače kanál e-mailu místnosti příjemce nedosáhne. */
    public function delivers(): bool;

    /**
     * Adresa parťáka firmy, ze které ovladač posílá; firma bez adresy vrátí `null`. TODO(#242): skutečná adresa
     * Báry přijde s příjmem e-mailu; falešný ovladač má smyšlenou, SES jednu z konfigurace.
     */
    public function senderAddress(string $companyId): ?string;
}
