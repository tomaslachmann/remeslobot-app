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
 * oznámení ({@see tells()}) platí i pro neutrální šablonu, kterou Bára zahájila sama (#56; zakladatel 17. 12. 2026: „Ano,
 * jedno pravidlo (Doporučeno)“); jestli šablona smí odejít, ale tahle dohoda neřídí.
 *
 * - Tah, který vzal odpověď člena na kartu Hlídače k místnosti zákazníka ({@see AnsweringMember::ofRoom()}), předává
 *   jeho pokyn nebo slova: dohoda ho nedrží (omezuje jen to, co Bára zahajuje sama) a oznámení nevzniká (člen to ví).
 * - Jinak rozhoduje povolení oblasti zpráv ({@see AreaPermissions}); má-li dohodu i oblast tématu zprávy a je přísnější
 *   (termíny „zeptej se“), platí ta (rozhodl orchestrátor 14. 12. 2026, {@see AutonomyRules::agreedLevel()}).
 * - Oznámení řemeslníkovi o každé zprávě, kterou Bára zahájila sama, ledaže dohoda říká „sama“ (bez dání vědět). Vlastní
 *   text odejde jen při „udělá a dá vědět“ nebo „sama“; neutrální šablona (#56) odejde i bez dohody nebo při „zeptej se“
 *   (rozhodnutí 5. 11. 2026), a řemeslník se pak o ní dozví.
 *
 * Povolení se čte přes port brány (v testech ho zastoupí fake), úroveň z dohod: jen ta rozliší „sama“ od „dá vědět“,
 * chybějící dohodu od „zeptej se“ a přísnější téma.
 */
final readonly class OwnTextAgreement
{
    /** Kód odmítnutí: dohoda (zpráv nebo tématu zprávy) říká „zeptej se“. */
    public const string ASKS = 'asks';

    /** Kód odmítnutí: firma dohodu o zprávách nemá (vznikla před výchozí dohodou nebo ji zrušila). */
    public const string UNAGREED = 'unagreed';

    /** Text Hlídače ke kódu {@see ASKS} (#2023); tah řemeslníka má vlastní. TODO(#746): nový text pro model bez evalu. */
    public const string ASK_FIRST = 'Podle dohody s řemeslníkem se ho na tuhle zprávu zákazníkovi nejdřív zeptáš: sama ji nezahájíš, nic neodešlo. Zeptej se ho (ask_for_decision); až odpoví, zprávu pošleš. Nebo mlč.';

    /** Text Hlídače ke kódu {@see UNAGREED}; tah řemeslníka má vlastní. TODO(#746): nový text pro model bez evalu. */
    public const string NO_AGREEMENT = 'Vlastní zprávu zákazníkovi sama nezahájíš: s řemeslníkem na to nemáš dohodu, nic neodešlo. Zeptej se ho (ask_for_decision); až odpoví, zprávu pošleš. Nebo mlč.';

    public function __construct(private AreaPermissions $permissions, private AutonomyRules $autonomy, private AnsweringMember $members) {}

    /**
     * Proč vlastní text do místnosti `$room` zákazníka `$personId` s tématem `$topic` neodejde: kód ({@see ASKS},
     * {@see UNAGREED}), ke kterému text pro model dodá modul psaní režimu; `null`, když smí.
     */
    public function refusal(ToolRun $run, string $room, ?string $personId, ?string $topic): ?string
    {
        if ($this->relaysMember($run, $room)) {
            return null;
        }
        $level = $this->autonomy->agreedLevel($run->actor(), InitiatedText::class, $personId, $topic);
        if (! $this->permissions->granted($run->actor(), InitiatedText::class, $personId)) {
            return $level === null ? self::UNAGREED : self::ASKS;
        }

        return $level === null || AutonomyKind::grants($level) ? null : self::ASKS;
    }

    /** Má řemeslník po odeslání dostat oznámení, komu a co Bára napsala? Ano, ledaže předává jeho slova nebo dohoda říká „sama“. */
    public function tells(ToolRun $run, string $room, ?string $personId, ?string $topic): bool
    {
        return ! $this->relaysMember($run, $room)
            && $this->autonomy->agreedLevel($run->actor(), InitiatedText::class, $personId, $topic) !== AutonomyKind::ALONE;
    }

    private function relaysMember(ToolRun $run, string $room): bool
    {
        return $this->members->ofRoom($run->turn, $room) !== null;
    }
}
