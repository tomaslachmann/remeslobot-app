<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\Stops\StopPeople;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\Reason;
use App\Domain\Rules\Authorization\TypeAuthorization;

/**
 * Dohody o vlastním textu, který Bára zákazníkovi zahajuje sama ({@see InitiatedText}, #2023): smí ho, a má pak dát
 * řemeslníkovi vědět? Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel
 * zakazat“; 14. 12. 2026 „Jen vlastní zprávy Báry (Doporučeno)“ a „Oznámení po odeslání (Doporučeno)“. Pravidlo
 * oznámení ({@see notifies()}) platí i pro šablonu, kterou Bára zahájila sama (#56; zakladatel 17. 12. 2026: „Ano,
 * jedno pravidlo (Doporučeno)“); jestli šablona smí odejít, ale tahle dohoda neřídí.
 *
 * O textu rozhodují dohody jednou, nad celým úkonem ({@see Decision()}, ADR 0051): oblast typu, téma, které označila
 * Bára (nedůvěryhodné: drží ho každý zákaz), zakázka zprávy a všichni dotčení lidé (příjemce, zákazník místnosti,
 * zákazníci, za které příjemce píše, {@see StopPeople::ofText()}). Text bez zakázky má rozsah nejistý: může se týkat
 * kterékoli otevřené zakázky zákazníka ({@see Act::$scopeCertain}). Z jednoho rozhodnutí čte pojistka zákaz, karta
 * „zeptej se“ a oznámení informování.
 *
 * - Tah, který vzal odpověď člena na kartu Hlídače k místnosti zákazníka ({@see AnsweringMember::ofRoom()}), předává
 *   jeho pokyn nebo slova: samostatnost ho nedrží (omezuje jen to, co Bára zahajuje sama) a oznámení nevzniká (člen to
 *   ví). Zákaz ho drží dál.
 * - Jinak platí nejkonkrétnější dohoda, která se tématu zprávy týká (zakladatel 25. 12. 2026:
 *   „Platí nejkonkrétnější dohoda“), a kde se dohody kříží, přísnější; rozhodují dohody na jednom místě ({@see TypeAuthorization}).
 * - Oznámení řemeslníkovi o každé zprávě, kterou Bára zahájila sama, ledaže dohoda o komunikaci říká jinak (ADR 0051).
 *   Vlastní text odejde jen při „jednej sama“; šablona taky, řídí ji dohoda její oblasti (#56).
 *
 * Když o zprávě žádná dohoda nemluví, platí port brány ({@see AreaPermissions}; v testech ho zastoupí fake).
 */
final readonly class OwnTextAgreement
{
    public function __construct(private AreaPermissions $permissions, private TypeAuthorization $agreements, private AnsweringMember $members) {}

    /**
     * Rozhodnutí dohod o vlastním textu pro cíl `$target` (místnost, příjemce a zakázka z modulu psaní) s tématem
     * `$topic`. Čte ve firmě tahu.
     *
     * @param  array{room_id: string, person_id: ?string, job_id: ?string}  $target
     */
    public function decision(ToolRun $run, array $target, ?string $topic): Decision
    {
        return $this->agreements->decide($run->actor(), InitiatedText::class, function (string $area, bool $needsSignature) use ($target, $topic): Act {
            $room = $target['room_id'];
            $others = app(StopPeople::class)->ofText($room, app(ContactThread::class)->inputOf($room, $target['person_id']));
            $act = Act::initiatedMessage($area, $topic, false, RoomCustomer::of($room), $others, $target['job_id'], $needsSignature);

            return $target['job_id'] === null ? $act->withUncertainScope() : $act;
        });
    }

    /**
     * Dohody na otevřených zakázkách zákazníka (i na té navržené), které by zprávu cíli `$target` podržely, kdyby se nevědělo, které
     * zakázky se týká ({@see Reason::$scopeUncertain}); prázdné u zprávy bez zakázky. Zakázku, kterou navrhla Bára
     * (tah řemeslníka), pak řemeslník potvrzuje na kartě: špatně zvolená zakázka by zákaz té druhé obešla (zakladatel
     * 27. 12. 2026: „Potvrdit na kartě (Recommended)“).
     *
     * @param  array{room_id: string, person_id: ?string, job_id: ?string}  $target
     * @return list<Reason>
     */
    public function elsewhere(ToolRun $run, array $target, ?string $topic): array
    {
        if ($target['job_id'] === null) {
            return [];
        }

        return array_values(array_filter($this->decision($run, [...$target, 'job_id' => null], $topic)->reasons, fn (Reason $reason): bool => $reason->scopeUncertain && ! $reason->overruled));
    }

    /**
     * Potřebuje vlastní text souhlas řemeslníka? Ano, když ho dohody samy nedovolí ({@see Decision()}); modul psaní
     * z něj pak udělá kartu se zněním. Zákaz kartu nemá, čte ho pojistka modulu psaní.
     *
     * @param  array{room_id: string, person_id: ?string, job_id: ?string}  $target
     */
    public function needsApproval(ToolRun $run, array $target, ?string $topic): bool
    {
        if ($this->relaysMember($run, $target['room_id'])) {
            return false;
        }
        $decision = $this->decision($run, $target, $topic);

        return $decision->execution === Execution::RequireApproval
            && (array_any($decision->reasons, fn (Reason $reason): bool => $reason->says !== null) || ! $this->permissions->granted($run->actor(), InitiatedText::class, $target['person_id']));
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
        return ! $this->relaysMember($run, $room) && $this->agreements->decide($run->actor(), $type, fn (string $area, bool $needsSignature): Act => Act::initiatedMessage($area, $topic, false, $personId, needsSignedAgreement: $needsSignature))->inform === Inform::Alert;
    }

    private function relaysMember(ToolRun $run, string $room): bool
    {
        return $this->members->ofRoom($run->turn, $room) !== null;
    }
}
