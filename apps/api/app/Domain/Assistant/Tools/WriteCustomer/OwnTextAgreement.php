<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;

/**
 * Dohoda o vlastním textu, který Bára zákazníkovi zahajuje sama ({@see InitiatedText}, #2023): smí ho, a má pak dát
 * řemeslníkovi vědět? Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel
 * zakazat“; 14. 12. 2026 „Jen vlastní zprávy Báry (Doporučeno)“ a „Oznámení po odeslání (Doporučeno)“. Pravidlo
 * oznámení ({@see tells()}) platí i pro šablonu, kterou Bára zahájila sama (#56; zakladatel 17. 12. 2026: „Ano,
 * jedno pravidlo (Doporučeno)“); jestli šablona smí odejít, ale tahle dohoda neřídí.
 *
 * - Tah, který vzal odpověď člena na kartu Hlídače k místnosti zákazníka ({@see AnsweringMember::ofRoom()}), předává
 *   jeho pokyn nebo slova: dohoda ho nedrží (omezuje jen to, co Bára zahajuje sama) a oznámení nevzniká (člen to ví).
 * - Jinak platí nejkonkrétnější dohoda, která se tématu zprávy týká: o tématu, o širší oblasti, do které patří, a když
 *   žádná není, o zprávách (zakladatel 25. 12. 2026: „Platí nejkonkrétnější dohoda“, {@see AutonomyRules::agreedLevel()}).
 * - Oznámení řemeslníkovi o každé zprávě, kterou Bára zahájila sama, ledaže dohoda říká „sama“ (bez dání vědět). Vlastní
 *   text odejde jen při „udělá a dá vědět“ nebo „sama“; šablona taky, řídí ji dohoda její oblasti (#56).
 *
 * Rozhoduje úroveň z dohod: jen ta zná téma a rozliší „sama“ od „dá vědět“. Bez dohody platí port brány
 * ({@see AreaPermissions}; v testech ho zastoupí fake).
 */
final readonly class OwnTextAgreement
{
    /** Kód odmítnutí: nejkonkrétnější dohoda o zprávě říká „zeptej se“. */
    public const string ASKS = 'asks';

    /** Kód odmítnutí: firma dohodu, která by se zprávy týkala, nemá (třeba ji zrušila). */
    public const string UNAGREED = 'unagreed';

    public function __construct(private AreaPermissions $permissions, private AutonomyRules $autonomy, private AnsweringMember $members) {}

    /**
     * Proč vlastní text do místnosti `$room` zákazníka `$personId` s tématem `$topic` neodejde: kód ({@see ASKS},
     * {@see UNAGREED}); `null`, když smí. Bez souhlasu z ní modul psaní režimu udělá kartu se zněním.
     */
    public function refusal(ToolRun $run, string $room, ?string $personId, ?string $topic): ?string
    {
        if ($this->relaysMember($run, $room)) {
            return null;
        }
        $level = $this->autonomy->agreedLevel($run->actor(), InitiatedText::class, $personId, $topic);
        if ($level === null) {
            return $this->permissions->granted($run->actor(), InitiatedText::class, $personId) ? null : self::UNAGREED;
        }

        return AutonomyKind::grants($level) ? null : self::ASKS;
    }

    /**
     * Má řemeslník po odeslání dostat oznámení, komu a co Bára napsala? Ano, ledaže předává jeho slova nebo dohoda říká
     * „sama“. `$type` je typ, jehož oblast rozhoduje: vlastní text, nebo oblast šablony (připomenutí nabídky, #56).
     *
     * @param  class-string  $type
     */
    public function tells(ToolRun $run, string $room, ?string $personId, ?string $topic, string $type = InitiatedText::class): bool
    {
        return ! $this->relaysMember($run, $room)
            && $this->autonomy->agreedLevel($run->actor(), $type, $personId, $topic) !== AutonomyKind::ALONE;
    }

    private function relaysMember(ToolRun $run, string $room): bool
    {
        return $this->members->ofRoom($run->turn, $room) !== null;
    }
}
