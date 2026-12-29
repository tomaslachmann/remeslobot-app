<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Outbound\Acts\MessageActs;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Authorization\Authorization;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\Topic;
use App\Domain\Rules\Authorization\TypeAuthorization;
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
 *   „Platí nejkonkrétnější dohoda“), a kde se dohody kříží, přísnější; rozhodují dohody na jednom místě ({@see TypeAuthorization}).
 * - Oznámení řemeslníkovi o každé zprávě, kterou Bára zahájila sama, ledaže dohoda o komunikaci říká jinak (ADR 0051).
 *   Vlastní text odejde jen při „jednej sama“; šablona taky, řídí ji dohoda její oblasti (#56).
 *
 * Zákaz („nikdy nezahajuj“) drží pojistka nástroje před touhle otázkou. Zákaz, který se střetl s jinou dohodou, už
 * zákazem není: Bára se zeptá kartou jako u „zeptej se“.
 *
 * Rozhodnutí z dohod zná téma i to, jestli dát vědět. Když o zprávě žádná dohoda nemluví, platí port brány
 * ({@see AreaPermissions}; v testech ho zastoupí fake).
 */
final readonly class OwnTextAgreement
{
    /** Kód odmítnutí: dohoda, která o zprávě rozhoduje, říká „zeptej se“. */
    public const string ASKS = 'asks';

    /** Kód odmítnutí: firma dohodu, která by se zprávy týkala, nemá (třeba ji zrušila). */
    public const string UNAGREED = 'unagreed';

    public function __construct(private AreaPermissions $permissions, private TypeAuthorization $agreements, private AnsweringMember $members, private MessageActs $acts, private Authorization $authorization) {}

    /**
     * Proč vlastní text do místnosti `$room` příjemci `$personId` s tématem `$topic` o zakázce `$jobId` neodejde: kód
     * ({@see ASKS}, {@see UNAGREED}); `null`, když smí. Bez souhlasu z ní modul psaní režimu udělá kartu se zněním.
     * Rozhoduje se o témž úkonu, o jakém pojistka nástroje a fronta ({@see MessageActs::initiated()}).
     */
    public function refusal(ToolRun $run, string $room, ?string $personId, ?string $topic, ?string $jobId): ?string
    {
        if ($this->relaysMember($run, $room)) {
            return null;
        }
        $also = $personId === null || $personId === RoomCustomer::of($room) ? [] : [$personId];
        $decision = CompanyContext::run($run->turn->companyId, fn (): Decision => $this->authorization->decide($this->acts->initiated($room, $also, null, $topic, $jobId === null ? null : Job::ref($jobId), ownText: true)));
        if ($decision->allowed()) {
            return null;
        }
        if ($decision->holding() !== null) {
            return self::ASKS;
        }

        return $this->permissions->granted($run->actor(), InitiatedText::class, RiskPolicy::concerning($personId)) ? null : self::UNAGREED;
    }

    /**
     * Má řemeslník po odeslání dostat oznámení, komu a co Bára napsala? Ano, ledaže předává jeho slova nebo dohody říkají,
     * že stačí deník ({@see Decision::$inform}). `$type` je typ, jehož oblast rozhoduje: vlastní text, nebo oblast šablony
     * (připomenutí nabídky, #56).
     *
     * @param  class-string  $type
     */
    public function notifies(ToolRun $run, string $room, ?string $personId, ?string $topic, string $type = InitiatedText::class): bool
    {
        return ! $this->relaysMember($run, $room) && $this->decision($run, $type, $personId, $topic)->inform === Inform::Alert;
    }

    /** @param  class-string  $type */
    private function decision(ToolRun $run, string $type, ?string $personId, ?string $topic): Decision
    {
        return $this->agreements->decide($run->actor(), $type, RiskPolicy::concerning($personId), Effect::Outward, $topic === null ? [] : [new Topic($topic, trusted: false)]);
    }

    private function relaysMember(ToolRun $run, string $room): bool
    {
        return $this->members->ofRoom($run->turn, $room) !== null;
    }
}
