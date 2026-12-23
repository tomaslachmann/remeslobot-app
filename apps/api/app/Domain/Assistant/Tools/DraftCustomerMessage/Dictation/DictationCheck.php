<?php

namespace App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Outgoing\Dictated\DictatedChannel;
use App\Domain\Assistant\Outgoing\Dictated\FilledTime;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;

/**
 * Kontrola zprávy na pokyn řemeslníka proti jeho diktátu (návrh §2.2 V2, #181): oporu z jeho rozhovoru dá server
 * ({@see TradesmanSaid}, stejná jako u `write_customer`; model žádná id neposílá, #2064 D2) a kontrolní volání (jediná kontrola slov řemeslníka
 * {@see InitiatedMessageCheck}, kanál {@see DictatedChannel}, #2064) zastaví zprávu, která říká něco, co neřekl.
 * Formální chyba (nevyplněné místo v textu) pokus na nález neubírá (#1733).
 *
 * Tah řemeslníka chybou nekončí (zákazníkovi z něj nic nejde, zálohou je odpověď řemeslníkovi): s posledním pokusem
 * dostane Bára pokyn to nezkoušet a říct mu, co ve zprávě nesedí; kontrolní volání už neproběhne. Obnovený tah, který
 * přehrává volání s už zapsaným neúspěchem, kontrolu znovu nevolá a druhý pokus za něj neplatí.
 */
final readonly class DictationCheck
{
    /** Strop nálezů i formálních neúspěchů nástrojů termínů v tahu dohromady, každý zvlášť (#854, #1733). */
    public const int MAX_FAILED_CALLS = 3;

    /**
     * Fakt bez slovníku mechaniky karet (směr #2153). Pokusy mohly dojít nálezem i formální chybou (chybějící místo času),
     * proto příčinu netvrdí a odkazuje na důvody pokusů. TODO(#746): bez evalu.
     */
    public const string GAVE_UP = 'Nic se nepřipravilo a znovu to nezkoušej: řekni řemeslníkovi, že se to nepovedlo a proč (důvod je ve výsledcích těchto pokusů). Jen když ve zprávě něco nemělo oporu v jeho slovech (třeba den nebo hodina, kterou neřekl), zeptej se ho, co tam chce.';

    /**
     * Obnovený tah: důvod předchozího neúspěchu kroky neukládají (zpráva, její opora i založení karty),
     * proto text žádný nehádá.
     */
    public const string NOT_DRAFTED = 'Nic se nepřipravilo. Zkontroluj, že zpráva říká jen to, co řemeslník řekl, a zavolej nástroj znovu, nebo se ho zeptej.';

    public function __construct(private TradesmanSaid $said, private CheckFacts $facts) {}

    /**
     * Proč zpráva `$text` zákazníkovi `$personId` na kartu nesmí (výsledek pro model), nebo `null`: smí. Kontrolu, pokusy a obnovu po pádu dělá
     * šev odchozího textu ({@see OutgoingText}) kanálem {@see DictatedChannel}; tady jsou jen podklady.
     *
     * Čas, který do textu doplnil kód (`$time`, nástroje termínů, #2064), jde kontrole zvlášť: zpráva tak, jak ji napsala
     * Bára (s místem), a u místa fráze s původem ({@see FilledTime::evidence()}). Bez něj kontrola dostane `$text`.
     * Podklady mají tvar zahajované zprávy z `write_customer` ({@see basis()}), takže táž věta řemeslníka dostane stejný
     * verdikt, ať zprávu píše kterýkoli nástroj.
     */
    public function refusal(ToolRun $run, ?string $personId, string $text, ?FilledTime $time = null): ?ToolOutcome
    {
        $verdict = app(OutgoingText::class)->judge(app(OutgoingChannels::class)->get(DictatedChannel::NAME), $run, fn (): Draft => new Draft(
            $text, $time->written ?? $text, [], $this->basis($run->turn, $time->written ?? $text, $this->said->of($run, $personId), $time),
        ));

        return $verdict->draft === null ? $verdict->outcome() : null;
    }

    /**
     * Podklady kontroly ve tvaru zahajované zprávy (`CheckedText`, #2064): text Báry s místem času, podklady od kódu
     * ({@see CheckFacts}, i za koho Bára mluví), příjemce a jeho slova
     * ({@see TradesmanSaid}), u nástrojů termínů i čas od kódu. Tvrzení s frázemi zpráva z jeho slov nemá.
     *
     * @param  list<array{kind: string, content: array<string, mixed>}>  $said
     * @return array<string, mixed>
     */
    private function basis(AssistantTurn $turn, string $written, array $said, ?FilledTime $time): array
    {
        return ['reply' => $written, 'claims' => [], 'facts' => [...$this->facts->of($turn), ...$said], ...($time === null ? [] : ['times' => [$time->evidence()]])];
    }

    /** Neúspěch: s dalším pokusem dostane Bára důvod a výzvu, s posledním pokyn to nezkoušet a důvod. */
    public static function refused(string $reason): Malformed
    {
        return new Malformed("Nic se nepřipravilo. {$reason} Oprav to a zavolej nástroj znovu, nebo se ho zeptej.", $reason);
    }
}
