<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\InitiatedMessage\Writing\LiftableBan;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\Reason;
use App\Support\Tenancy\CompanyContext;

/**
 * Dohoda o vlastním textu, který Bára zákazníkovi zahajuje sama ({@see InitiatedText}, #2023): smí ho, a má pak dát
 * řemeslníkovi vědět? Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel
 * zakazat“; 14. 12. 2026 „Jen vlastní zprávy Báry (Doporučeno)“ a „Oznámení po odeslání (Doporučeno)“. Pravidlo
 * oznámení ({@see notifies()}) platí i pro šablonu, kterou Bára zahájila sama (#56; zakladatel 17. 12. 2026: „Ano,
 * jedno pravidlo (Doporučeno)“); jestli šablona smí odejít, ale tahle dohoda neřídí.
 *
 * - Tah, který vzal odpověď člena na kartu Hlídače k místnosti zákazníka ({@see AnsweringMember::ofRoom()}), předává
 *   jeho pokyn nebo slova: dohoda ho nedrží (omezuje jen to, co Bára zahajuje sama) a oznámení nevzniká (člen to ví).
 * - Jinak platí nejkonkrétnější dohoda, která se tématu zprávy týká (zakladatel 25. 12. 2026:
 *   „Platí nejkonkrétnější dohoda“), a kde se dohody kříží, přísnější; rozhodují dohody na jednom místě ({@see Authorization}).
 * - Oznámení řemeslníkovi o každé zprávě, kterou Bára zahájila sama, ledaže dohoda o komunikaci říká jinak (ADR 0051).
 *   Vlastní text odejde jen při „jednej sama“; šablona taky, řídí ji dohoda její oblasti (#56).
 *
 * Zákaz („nikdy nezahajuj“) drží pojistka nástroje před touhle otázkou. Zákaz, který se střetl s jinou dohodou, už
 * zákazem není: Bára se zeptá kartou jako u „zeptej se“.
 *
 * Když o zprávě žádná dohoda nemluví, Bára se zeptá kartou.
 *
 * @phpstan-import-type Target from CustomerWriting
 */
final readonly class OwnTextAgreement
{
    /** Kód odmítnutí: dohoda, která o zprávě rozhoduje, říká „zeptej se“. */
    public const string ASKS = 'asks';

    /** Kód odmítnutí: firma dohodu, která by se zprávy týkala, nemá (třeba ji zrušila). */
    public const string UNAGREED = 'unagreed';

    public function __construct(private AnsweringMember $members, private MessageActs $acts, private Authorization $authorization, private StopPeople $people, private ContactThread $thread) {}

    /**
     * Proč vlastní text do místnosti `$room` příjemci `$personId` s tématem `$topic` o zakázce `$jobId` neodejde: kód
     * ({@see ASKS}, {@see UNAGREED}); `null`, když smí. Bez souhlasu z ní modul psaní režimu udělá kartu se zněním.
     * Rozhoduje se o témž úkonu, o jakém pojistka nástroje a fronta ({@see MessageActs::initiated()}). Zakázku, kterou Bára
     * jen navrhla (`$proposed`), pojistka bere, jako by ji řemeslník potvrdil; tady potvrzená není, takže zpráva, kterou
     * drží zákaz jiné otevřené zakázky nebo pouští jen povolení té navržené, jde na kartu. Zákaz drží i předání jeho slov.
     */
    public function refusal(ToolRun $run, string $room, ?string $personId, ?string $topic, ?string $jobId, bool $proposed): ?string
    {
        $decision = $this->decision($run, $room, $personId, null, $topic, $jobId, $proposed);

        return match (true) {
            $decision->allowed(), $decision->denial() === null && $this->relaysMember($run, $room) => null,
            $decision->holding() !== null => self::ASKS,
            default => self::UNAGREED,
        };
    }

    /**
     * Zákaz jen na některé z otevřených zakázek, když zpráva `$target` svou zakázku neříká (scénář 14; zakladatel 30. 12. 2026:
     * „jednu kartu s jednorázovým souhlasem“); `null`, když takový není nebo platí i zákaz, který se zprávy týká jistě.
     *
     * @param  Target  $target
     */
    public function uncertainBan(ToolRun $run, array $target, ?string $topic): ?LiftableBan
    {
        $ban = $target['job_id'] === null ? $this->decision($run, $target['room_id'], $target['person_id'], null, $topic, null, false)->denial() : null;

        return $ban?->target->possible === true ? new LiftableBan($ban->rule->sentence) : null;
    }

    /**
     * Dohody, kvůli kterým se Bára na zprávu `$target` zeptá, bez těch, které se střetly ({@see Decision::crossings()}).
     *
     * @param  Target  $target
     * @return list<Reason>
     */
    public function holding(ToolRun $run, array $target, ?string $topic): array
    {
        $reasons = $this->decision($run, $target['room_id'], $target['person_id'], null, $topic, $target['job_id'], $target['job_proposed'])->reasons;

        return array_values(array_filter($reasons, fn (Reason $reason): bool => ! $reason->conflicts && $reason->decides()?->stricterThan(Execution::Allow) === true));
    }

    /**
     * Má řemeslník po odeslání dostat oznámení, komu a co Bára napsala? Ano, ledaže předává jeho slova nebo dohody říkají,
     * že stačí deník ({@see Decision::$inform}). Se šablonou `$template` jde o zprávu z ní (připomenutí nabídky, #56),
     * jinak o vlastní text s tématem `$topic`.
     */
    public function notifies(ToolRun $run, string $room, ?string $personId, ?string $topic, ?string $template = null): bool
    {
        return ! $this->relaysMember($run, $room) && $this->decision($run, $room, $personId, $template, $topic, null, false)->inform === Inform::Alert;
    }

    /** Rozhodnutí o téže zprávě, jakou zařadí fronta ({@see MessageActs::initiated()}): všichni lidé, jejichž zákazy ji drží ({@see StopPeople::ofText()}). */
    private function decision(ToolRun $run, string $room, ?string $personId, ?string $template, ?string $topic, ?string $jobId, bool $proposed): Decision
    {
        return CompanyContext::run($run->turn->companyId, function () use ($room, $personId, $template, $topic, $jobId, $proposed): Decision {
            $also = $this->people->ofText($room, $this->thread->inputOf($room, $personId));

            return $this->authorization->decide($this->acts->initiated($room, $also, $template, $topic, $jobId === null ? null : Job::ref($jobId), ownText: $template === null, confirmed: ! $proposed));
        });
    }

    private function relaysMember(ToolRun $run, string $room): bool
    {
        return $this->members->ofRoom($run->turn, $room) !== null;
    }
}
