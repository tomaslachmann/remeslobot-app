<?php

namespace App\Domain\Assistant\Outgoing\InstructedMessage;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Outgoing\AsksCheck;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Outgoing\WatcherMessage\WatcherMessageChannel;

/**
 * Vlastní zpráva zákazníkovi z rozhovoru s řemeslníkem (`write_customer` v tahu řemeslníka, #1997): stejná kontrola
 * zahajované zprávy a stejné počítání pokusů jako u Hlídače ({@see WatcherMessageChannel}, skládá se z něj), jen cesta po
 * neúspěchu vede k řemeslníkovi, protože s ním Bára právě mluví (druhý nástroj zprávy není, #2064). Tah chybou nekončí.
 * Slova řemeslníka z okna rozhovoru, které dostal tah, dává kontrole do podkladů server (`tradesman_said`, #1997 díl 2c, #2064 D2).
 *
 * Záloha ({@see fallback()}, #2311; zakladatel 24. 12. 2026: „Ano, nález ukázat na kartě (Doporučeno)“, doslova „při nálezu
 * Vám Bára zprávu ukáže jako kartu s přesným zněním a vyznačeným údajem; po Vašem ‚Ano‘ odejde“): zálohou je totéž znění
 * a nastává hned prvním nálezem kontroly ({@see self::FINDINGS}). Samo neodejde nikdy: nástroj z něj založí zprávu ke
 * schválení i s tím, co v ní kontrola nenašla (`Verdict::$found`), a pošle ji až jeho ano na přesně tohle znění, bez další
 * kontroly. Dřív po nálezu nezůstalo nic, Bára se ptala jen v odpovědi a po jeho „Ano.“ soudila tatáž kontrola znovu
 * z volného textu (živá zkouška: třikrát dokola, zpráva neodešla). Další pokus po nálezu kanál nemá (rozhodl orchestrátor
 * 24. 12. 2026 podle rozhodnutí výš): stál by na tom, že model nástroj zavolá znovu, a mohl by projít jen vypuštěním
 * údaje, který řemeslník chtěl vyřídit. Formální neúspěch (prázdný text, nevyplněné místo) má pokusy jako u Hlídače.
 *
 * Navíc se kontroly ptá, jestli zprávu chtěl řemeslník ({@see self::INSTRUCTED}, #2064 D2, zakladatel 21. 12. 2026:
 * „jo jdi doporucenou cestou“): z jeho slov to pozná ona, ne kód (ADR 0041), a model, který zprávu píše, nic netvrdí.
 */
final readonly class InstructedMessageChannel implements AsksCheck, OutgoingChannel
{
    public const string NAME = 'instructed_message';

    /**
     * Kolik nálezů tah unese: první nechá znění ke schválení ({@see fallback()}). Chyba nástroje bez druhu se počítá jako
     * nález (`AttemptFailure::of()`), takže po ní další zpráva v tahu ke kontrole nejde.
     */
    public const int FINDINGS = 1;

    /** TODO(#746): nový text pro model bez evalu. */
    public const string NO_ATTEMPTS = 'Pokusy na vlastní zprávu zákazníkovi došly, nic neodešlo. Řekni řemeslníkovi, že to neodešlo a proč.';

    /** Otázka pro kontrolu: řekl řemeslník, ať tomuhle zákazníkovi napíše? `false` = vlastní iniciativa Báry. */
    public const string INSTRUCTED = 'instructed';

    /** Popis {@see self::INSTRUCTED}. Nejistota je `false`: vlastní iniciativu drží okno zpráv a strop. TODO(#746): nový text pro model bez evalu. */
    public const string INSTRUCTED_DESCRIPTION = 'true = řemeslník parťákovi v tradesman_said řekl, ať tomuhle zákazníkovi (recipient) napíše, ozve se mu, na něco se ho zeptá nebo mu něco vyřídí, a tahle zpráva to dělá. Pokyn platí, když ho ve zprávě s current true buď řekl („napiš jí, že přijdu zítra v osm“), nebo jí odpověděl na content.question tak, že zpráva má odejít („Ano“ na „Mám jí napsat, že přijdete?“), nebo jí doplnil, na co se ho parťák kvůli dřívějšímu pokynu ptal („V osm“ na „V kolik jí mám napsat, že přijdete?“). Jinak zprávy s current false samy pokyn nejsou, mohl už být splněný; jen z nich poznáš, co „napiš jí to“ znamená. Komu pokyn patří, posuď stejně jako u příjemce: když řemeslník člověka označil jinak než jménem („napiš jeho ženě“), řiď se content.writes_for u recipient a nejistota, kdo to je, důvodem pro false není. false = takový pokyn tam není: řemeslník jen něco oznámil, na něco se zeptal nebo poděkoval a parťák se zákazníkovi ozývá sám od sebe, nebo pokyn patřil někomu jinému. Když nejde poznat, jestli takový pokyn dal, dej false. Když je v podkladech undelivered_message, zpráva zákazníkovi jednou nedošla a jde znovu jinudy: pokyn je i to, že ji má parťák poslat znovu nebo jiným kanálem („pošli jí to e-mailem“). Na posouzení míst v checked tahle odpověď nic nemění.';

    /** Společný základ s Hlídačem: kontrola, počítání pokusů, podklady; jiné jsou jen texty po neúspěchu. */
    public function __construct(private WatcherMessageChannel $base) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function checkKind(): string
    {
        return $this->base->checkKind();
    }

    public function limits(): Limits
    {
        $base = $this->base->limits();

        return new Limits(self::FINDINGS, $base->formal, self::NO_ATTEMPTS, $base->endsTurn);
    }

    public function tally(): Tally
    {
        return $this->base->tally();
    }

    public function unsent(): string
    {
        return $this->base->unsent();
    }

    /** Jen důvod: další pokus po nálezu kanál nemá ({@see self::FINDINGS}), návod k němu by nikdo neplnil. */
    public function finding(string $listed): Malformed
    {
        $reason = (string) $this->base->finding($listed)->reason;

        return new Malformed($reason, $reason);
    }

    public function replayed(): string
    {
        return $this->base->replayed();
    }

    public function checks(RestoredTurn $restored, Draft $draft): bool
    {
        return $this->base->checks($restored, $draft);
    }

    public function evidence(RestoredTurn $restored, Draft $draft): array
    {
        return $this->base->evidence($restored, $draft);
    }

    public function questions(): array
    {
        return [self::INSTRUCTED => self::INSTRUCTED_DESCRIPTION];
    }

    /** Totéž znění; kam jde (ke schválení řemeslníkovi), říká nástroj. */
    public function fallback(AssistantTurn $turn, Draft $draft): string
    {
        return $draft->text;
    }
}
