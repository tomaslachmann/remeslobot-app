<?php

namespace App\Domain\Assistant\Tools\WriteCustomer;

use App\Domain\Actions\Risk\AreaPermissions;
use App\Domain\Assistant\InitiatedMessage\Writing\OwnTextRuling;
use App\Domain\Assistant\Modes\Watcher\Answers\AnsweringMember;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Rooms\Outbound\ContactPerson\ContactThread;
use App\Domain\Rooms\Outbound\Stops\InitiatedActs;
use App\Domain\Rules\Authorization\Act;
use App\Domain\Rules\Authorization\Decision;
use App\Domain\Rules\Authorization\Execution;
use App\Domain\Rules\Authorization\Inform;
use App\Domain\Rules\Authorization\TypeAuthorization;

/**
 * Dohody o vlastním textu, který Bára zákazníkovi zahajuje sama ({@see InitiatedText}, #2023): smí ho, a má pak dát
 * řemeslníkovi vědět? Zakladatel 5. 12. 2026: „ber to tak, ze kazda akce je i autoriazce dohoda. tzn muze to uziovatel
 * zakazat“; 14. 12. 2026 „Jen vlastní zprávy Báry (Doporučeno)“ a „Oznámení po odeslání (Doporučeno)“. Pravidlo
 * oznámení ({@see notifies()}) platí i pro šablonu, kterou Bára zahájila sama (#56; zakladatel 17. 12. 2026: „Ano,
 * jedno pravidlo (Doporučeno)“); jestli šablona smí odejít, ale tahle dohoda neřídí.
 *
 * O textu rozhodují dohody jednou na volání ({@see self::ruling()}, ADR 0051), nad úkonem, který ze zprávy skládá
 * jedno místo pro nástroj, kartu i frontu ({@see InitiatedActs::ownText()}): oblast typu, téma, které označila Bára
 * (nedůvěryhodné: drží ho každý zákaz), zakázka zprávy a všichni dotčení lidé (příjemce, zákazník místnosti, zákazníci,
 * za které příjemce píše). Text bez zakázky má rozsah nejistý: může se týkat kterékoli otevřené zakázky zákazníka
 * ({@see Act::$scopeCertain}). Z jednoho rozhodnutí čte pojistka zákaz a karta „zeptej se“ i své „proč“
 * ({@see OwnTextRuling}); oznámení se ptá na informování nad týmž úkonem ({@see self::notifies()}).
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
    public function __construct(private AreaPermissions $permissions, private TypeAuthorization $agreements, private AnsweringMember $members, private InitiatedActs $acts, private ContactThread $thread) {}

    /**
     * Co dohody říkají o vlastním textu pro cíl `$target` (místnost, příjemce a zakázka z modulu psaní) s tématem
     * `$topic`. Zakázku, kterou navrhl model nebo nad kterou Hlídač přemýšlí (`job_proposed` cíle), potvrzuje řemeslník,
     * když na ní záleží ({@see OwnTextRuling::confirmsJob()}); zakázku z dokumentu a znovu posílané zprávy dal záznam.
     * Čte ve firmě tahu.
     *
     * @param  array{room_id: string, person_id: ?string, job_id: ?string, job_proposed?: bool}  $target
     */
    public function ruling(ToolRun $run, array $target, ?string $topic): OwnTextRuling
    {
        ['room_id' => $room, 'job_id' => $job] = $target;
        $replyTo = $this->thread->inputOf($room, $target['person_id']);
        $decision = $this->decision($run, $room, $replyTo, $topic, $job, InitiatedText::class, $act);
        // Typ bez oblasti dohody neposuzují; lidi zprávy potřebuje pojistka i tak.
        $act ??= $this->acts->ownText($room, $replyTo, $topic, $job);
        $relays = $this->relaysMember($run, $room);
        // Bez dohody, která o provedení mluví, platí port brány, a to pro každého z lidí úkonu.
        $asks = ! $relays && $decision->execution === Execution::RequireApproval
            && ($decision->reason(Execution::RequireApproval) !== null || ! array_all([...$act->others, $act->customerId], fn (?string $each): bool => $this->permissions->granted($run->actor(), InitiatedText::class, $each)));
        $proposed = $job !== null && ($target['job_proposed'] ?? false) && $decision->execution !== Execution::Deny;

        return new OwnTextRuling($decision, $asks, $proposed ? $this->decision($run, $room, $replyTo, $topic, null, InitiatedText::class) : null, $act->others);
    }

    /**
     * Má řemeslník po odeslání dostat oznámení, komu a co Bára napsala? Ano, ledaže předává jeho slova nebo dohody říkají
     * jinak ({@see Decision::$inform}); ptá se nad úkonem se všemi lidmi zprávy jako {@see self::ruling()}, zakázku informování
     * nečte. `$type` je typ, jehož oblast
     * rozhoduje: vlastní text, nebo oblast šablony (připomenutí nabídky, #56).
     *
     * @param  class-string  $type
     */
    public function notifies(ToolRun $run, string $room, ?string $personId, ?string $topic, string $type = InitiatedText::class): bool
    {
        return ! $this->relaysMember($run, $room) && $this->decision($run, $room, $this->thread->inputOf($room, $personId), $topic, null, $type)->inform === Inform::Alert;
    }

    /**
     * Rozhodnutí dohod o zprávě do místnosti `$room` jako odpovědi na vstup `$replyTo` (určuje příjemce), kterou Bára
     * zahajuje sama, s oblastí typu `$type`. Do `$act` dá úkon, který dohody posuzovaly.
     *
     * @param  class-string  $type
     */
    private function decision(ToolRun $run, string $room, ?string $replyTo, ?string $topic, ?string $jobId, string $type, ?Act &$act = null): Decision
    {
        return $this->agreements->decide($run->actor(), $type, function (string $area, bool $needsSignature) use ($room, $replyTo, $topic, $jobId, &$act): Act {
            return $act = $this->acts->ownText($room, $replyTo, $topic, $jobId, $area, $needsSignature);
        });
    }

    private function relaysMember(ToolRun $run, string $room): bool
    {
        return $this->members->ofRoom($run->turn, $room) !== null;
    }
}
