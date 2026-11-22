<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Kinds\NeverInitiate\NeverInitiateRules;
use App\Domain\Rules\RuleTarget;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zastaví zprávu nastavení zákazníka místnosti? Jedno místo pravidel pro zařazení (`QueueMessage`, odmítnutí
 * s kódem, {@see self::of()}) i převzetí k odeslání ({@see ClaimMessage}, stažení s důvodem), takže zpráva
 * zařazená před změnou neodejde, ať má jakýkoli původ:
 * - zákaz kontaktu (#1038, {@see self::refusal()}): zákazník řekl „nepište mi“ a zprávu s původem, který zákaz
 *   drží ({@see MessageOrigin::stoppedByContactRefusal()}), nedostane v žádném kanálu. Otázka řemeslníkovi k ní
 *   není, „Poslat i tak?“ by ji stáhlo znovu; převzetí ho proto kontroluje hned, před stářím, přeověřením
 *   a tichými hodinami, které by se řemeslníka ptaly zbytečně;
 * - režim „mluvím jen já“ (#1175, {@see self::silent()}): zpráva, která v něm ven nesmí (`allowed_when_silent`),
 *   se stáhne s otázkou téhož jména; převzetí ho kontroluje až po přeověření, ať se kartou nestane zpráva,
 *   kterou by přeověření tiše zahodilo.
 *
 * - dohoda „nikdy nezahajuj“ (#260, {@see self::agreement()}): zahajovanou zprávu, kterou platná dohoda pro zákazníka
 *   zakazuje, zákazník nedostane; kód {@see ClaimMessage::AGREEMENT_FORBIDS}, bez otázky řemeslníkovi (dohodu dal on).
 *   Převzetí ji kontroluje hned po zákazu kontaktu, ať se řemeslník na zprávu, která odejít nemůže, neptá.
 *
 * Zákaz má přednost: šablona předání, kterou režim pouští, zákazníkovi se zákazem neodejde. Místnost bez člověka
 * (skryté číslo) nastavení nemá; dohodu pro celou firmu ano.
 */
final readonly class CustomerStop
{
    private function __construct(
        /** Kód odmítnutí při zařazení a důvod stažení při převzetí. */
        public string $reason,
        /** Modul otázky řemeslníkovi, kterou stažení zakládá, nebo `null`. */
        public ?string $ask,
        public string $text,
        /** Kanonická věta dohody „nikdy nezahajuj“, která zprávu zastavila, nebo `null`. */
        public ?string $sentence = null,
    ) {}

    /**
     * Všechna pravidla pro zařazení, zákaz první; `$template` je šablona zprávy, nebo `null`.
     *
     * @throws ModelNotFoundException
     */
    public static function of(string $roomId, MessageOrigin $origin, bool $allowedWhenSilent, ?string $template): ?self
    {
        return self::refusal($roomId, $origin) ?? self::agreement($roomId, $origin, $template) ?? self::silent($roomId, $allowedWhenSilent);
    }

    /** @throws ModelNotFoundException */
    public static function refusal(string $roomId, MessageOrigin $origin): ?self
    {
        return $origin->stoppedByContactRefusal() && RoomCustomer::refused($roomId)
            ? new self(ClaimMessage::CONTACT_REFUSED, null, 'Zákazník nechce, aby mu parťák sám psal: odpoví mu, jen když napíše nebo zavolá sám.')
            : null;
    }

    /**
     * Dohoda „nikdy nezahajuj“ pro zákazníka místnosti (#260). Týká se jen zprávy, kterou parťák zahajuje: té, kterou
     * počítá strop zahajovaných zpráv ({@see MessageOrigin::countsTowardLimit()}); odpověď, předání a zprávu řemeslníka
     * nedrží. Oblast zprávy je téma její šablony (`$template`, {@see MessageTemplate::topic()}, {@see TemplateArea}).
     * Zprávu bez známé oblasti (vlastní text po kontrole, šablona bez tématu, šablona, kterou registr nezná) drží každý
     * zákaz (orchestrátor 22. 11. 2026: „Při pochybnosti se zpráva zastaví“); převzetí kvůli neznámé šabloně nespadne.
     * TODO(#260): oblast, kterou u vlastního textu označí Bára (zakladatel 22. 11. 2026: „Bára oblast označí“).
     *
     * @throws ModelNotFoundException
     */
    public static function agreement(string $roomId, MessageOrigin $origin, ?string $template): ?self
    {
        if (! $origin->countsTowardLimit()) {
            return null;
        }
        $area = $template === null ? null : app(MessageTemplates::class)->find($template)?->topic();
        $forbidding = app(NeverInitiateRules::class)->forbidding(RuleTarget::forCustomer(RoomCustomer::person($roomId)), $area === null ? null : (new $area)->name());

        return $forbidding === null ? null : new self(ClaimMessage::AGREEMENT_FORBIDS, null, "Tomuhle zákazníkovi parťák sám nepíše, řemeslník to s ním má domluvené: {$forbidding->sentence}", $forbidding->sentence);
    }

    /** @throws ModelNotFoundException */
    public static function silent(string $roomId, bool $allowedWhenSilent): ?self
    {
        return ! $allowedWhenSilent && RoomCustomer::silent($roomId)
            ? new self(ClaimMessage::SILENT_MODE, ClaimMessage::SILENT_MODE, 'Zákazník je v režimu „mluvím jen já“: dostane jen šablonu předání.')
            : null;
    }
}
