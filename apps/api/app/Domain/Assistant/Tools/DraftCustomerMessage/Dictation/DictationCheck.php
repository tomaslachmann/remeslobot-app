<?php

namespace App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Outgoing\Dictated\DictatedChannel;
use App\Domain\Assistant\Outgoing\Dictated\FilledTime;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannels;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Kontrola zprávy na pokyn řemeslníka proti jeho diktátu (návrh §2.2 V2, #181): tvrzení strany řemeslníka
 * ({@see ClaimKinds::side()}) dají oporu z jeho rozhovoru a kontrolní volání (jediná kontrola slov řemeslníka
 * {@see InitiatedMessageCheck}, kanál {@see DictatedChannel}, #2064) zastaví zprávu, která říká něco, co neřekl. Bez tvrzení zpráva nevznikne:
 * kontrolu nejde obejít tím, že ho model nepošle. Chybějící tvrzení nebo tvrzení bez id jeho zprávy je formální chyba
 * a pokus na nález neubírá (#1733). Podle druhu tvrzení se nevětví.
 *
 * Tah řemeslníka chybou nekončí (zákazníkovi z něj nic nejde, zálohou je odpověď řemeslníkovi): s posledním pokusem
 * dostane Bára pokyn to nezkoušet a říct mu, co ve zprávě nesedí; kontrolní volání už neproběhne. Obnovený tah, který
 * přehrává volání s už zapsaným neúspěchem, kontrolu znovu nevolá a druhý pokus za něj neplatí.
 */
final readonly class DictationCheck
{
    /** Strop nálezů i formálních neúspěchů nástrojů termínů v tahu dohromady, každý zvlášť (#854, #1733). */
    public const int MAX_FAILED_CALLS = 3;

    public const string NO_DICTATION = 'Zprávu opři o to, co ti řemeslník řekl: do claims dej tvrzení s id jeho zprávy.';

    /**
     * Fakt bez slovníku mechaniky karet (směr #2153). Pokusy mohly dojít nálezem i formální chybou (chybějící místo času),
     * proto příčinu netvrdí a odkazuje na důvody pokusů. TODO(#746): bez evalu.
     */
    public const string GAVE_UP = 'Nic se nepřipravilo a znovu to nezkoušej: řekni řemeslníkovi, že se to nepovedlo a proč (důvod je ve výsledcích těchto pokusů). Jen když ve zprávě něco nemělo oporu v jeho slovech (třeba den nebo hodina, kterou neřekl), zeptej se ho, co tam chce.';

    /**
     * Obnovený tah: důvod předchozího neúspěchu kroky neukládají (zpráva, opora tvrzení i založení karty),
     * proto text žádný nehádá.
     */
    public const string NOT_DRAFTED = 'Nic se nepřipravilo. Zkontroluj, že zpráva říká jen to, co řemeslník řekl, a že každé tvrzení má id jeho zprávy, a zavolej nástroj znovu, nebo se ho zeptej.';

    public function __construct(private ClaimKinds $kinds, private CheckFacts $facts) {}

    /**
     * Proč zpráva `$text` na kartu nesmí (výsledek pro model), nebo `null`: smí. Kontrolu, pokusy a obnovu po pádu dělá
     * šev odchozího textu ({@see OutgoingText}) kanálem {@see DictatedChannel}; tady je jen kontrakt tvrzení.
     *
     * Čas, který do textu doplnil kód (`$time`, nástroje termínů, #2064), jde kontrole zvlášť: zpráva tak, jak ji napsala
     * Bára (s místem), a u místa fráze s původem ({@see FilledTime::evidence()}). Bez něj kontrola dostane `$text`.
     * Podklady mají tvar zahajované zprávy z `write_customer` ({@see basis()}), takže táž věta řemeslníka dostane stejný
     * verdikt, ať zprávu píše kterýkoli nástroj.
     */
    public function refusal(ToolCall $call, ToolRun $run, string $text, ?FilledTime $time = null): ?ToolOutcome
    {
        $verdict = app(OutgoingText::class)->judge(app(OutgoingChannels::class)->get(DictatedChannel::NAME), $run, function () use ($call, $run, $text, $time): Draft|Malformed {
            $claims = ReplyClaims::claims($call);
            $dictation = $this->dictation($run->turn->companyId, ConversationOwner::of($run->turn), $claims);

            return is_string($dictation) ? self::refused($dictation)
                : new Draft($text, $time->written ?? $text, $claims, $this->basis($run->turn, $time->written ?? $text, $dictation, $time));
        });

        return $verdict->draft === null ? $verdict->outcome() : null;
    }

    /**
     * Podklady kontroly ve tvaru zahajované zprávy (`CheckedText`, #2064): text Báry s místem času, podklady od kódu
     * ({@see CheckFacts}, i za koho Bára mluví) a jeho slova jako `tradesman_said` (druh podkladu je jméno druhu
     * tvrzení), u nástrojů termínů i čas od kódu. Tvrzení s frázemi zpráva z jeho slov nemá.
     *
     * TODO(#2064): podklad příjemce (`ClaimCheck::RECIPIENT`), až D2 dá nástrojům termínů oporu ze serveru.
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

    /**
     * Opory tvrzení v pořadí volání, každá zpráva jednou, nebo proč chybí. Čte v rozhovoru vlastníka tahu a ve
     * firmě tahu, nikdy podle tvrzení modelu. Strana řemeslníka scénář zákazníka nemá, druh ho dostane prázdný.
     *
     * @param  list<array<string, mixed>>  $claims
     * @return list<array{kind: string, content: array<string, mixed>}>|string
     */
    private function dictation(string $companyId, string $owner, array $claims): array|string
    {
        if ($claims === []) {
            return self::NO_DICTATION;
        }

        return CompanyContext::run($companyId, fn (): array|string => UserContext::run($owner, function () use ($claims): array|string {
            $supports = [];
            // Totéž tvrzení dvakrát nese jednu oporu; číslo v chybě zůstává pořadím v claims.
            foreach (array_unique($claims, SORT_REGULAR) as $index => $claim) {
                $name = $claim['kind'] ?? null;
                $kind = is_string($name) ? $this->kinds->onSide($name, tradesman: true) : null;
                $support = $kind?->support($claim, new ScriptContent([], [], [], [], []));
                if ($kind === null || $support === null) {
                    return 'Tvrzení '.($index + 1).' nemá oporu: dej id jeho zprávy, ve které ti to řekl.';
                }
                $supports[] = ['kind' => $kind->name(), 'content' => $support];
            }

            return $supports;
        }));
    }
}
