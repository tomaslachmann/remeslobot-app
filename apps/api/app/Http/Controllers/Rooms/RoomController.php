<?php

namespace App\Http\Controllers\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\PersonContact;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Rooms\RoomMessagesRequest;
use App\Http\Requests\Rooms\RoomReplyModeRequest;
use App\Http\Requests\Rooms\WriteRoomMessageRequest;
use App\Http\Resources\Rooms\RoomMessageResource;
use App\Http\Resources\Rooms\RoomMessagesResource;
use App\Http\Resources\Rooms\RoomResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Místnost se zákazníkem v aplikaci (#183): kdo v ní je, na které zakázky jde historii zúžit,
 * historie zpráv s autorem a kanálem, „Píšu sám“ (#180), „Vrátit“ čekající zprávy (#464) a režim
 * „mluvím jen já“ (#182). Čte
 * se ve firmě z požadavku; místnost ani zakázka jiné firmy pod RLS neexistuje (404).
 * TODO(#596): omezení čtení a akcí podle rolí.
 */
final class RoomController extends Controller
{
    public function __construct(
        private readonly RoomTimeline $timeline,
        private readonly JobLookup $jobs,
        private readonly PersonContact $contact,
        private readonly TradesmanMessages $messages,
    ) {}

    /**
     * Místnost: člověk, se kterým se v ní mluví, a zakázky, na které jde historii zúžit.
     *
     * Číst ji mohou všichni aktivní členové firmy.
     *
     * Zakázky jsou všechny zakázky člověka místnosti (i uzavřené) a zakázky, o kterých se
     * v místnosti mluvilo, od nejnovější. Místnost bez člověka (skryté číslo) má `person` null.
     * `channels` jsou kanály, kterými jde zákazníkovi teď napsat (bez hovoru a bez kanálů, kterými
     * zpráva nedojde). `reply_channel` je výchozí z nich, kanál, kterým zákazník psal naposledy;
     * null, když jím teď doručit nejde. Když člověk místnosti ještě nenapsal, nabízí místnost kanály jeho zapsaného
     * kontaktu a výchozí je první z nich (#1926). `morning_at` je okamžik, kdy by
     * zpráva „Píšu sám“ s volbou „Ráno v …“ odešla (začátek okna zpráv firmy); jen mezi 22:00
     * a 06:00 času firmy; jinak chybí, i když firma okno zpráv vypnula (#465). `sign_off` je podpis čtoucího člena
     * („Jan Hájek, Hájek podlahy“, u účtu bez jména jen firma, firma stejná jako jméno se vynechá), který „Píšu sám“ ukáže
     * na konci textu, dokud je zpráva v místnosti první: člověk nenapsal a žádná zpráva mu nedošla ani nečeká (#1591).
     * Psaní ho k textu nepřidává, odejde, co aplikace pošle; jinak chybí. `assigned_rooms` jsou původní místnosti bez
     * člověka přiřazené do téhle, od naposledy přiřazené: jejich přiřazení jde vrátit (#479); bez nich chybí.
     */
    public function show(string $company, string $room): RoomResource
    {
        $found = RoomRedirect::resolve(strtolower($room));
        $person = $found->person_id === null ? null : Person::query()->find($found->person_id);

        return new RoomResource($found, $person, $this->jobsOf($found), $this->contact->ofLastWriter($found->id), $this->messages->morning(Company::current()), app(FirstContact::class)->signOff($found->id, UserContext::active()), RoomRedirect::assignedTo($found->id));
    }

    /**
     * Historie místnosti od nejstarší zprávy, napříč zakázkami a kanály.
     *
     * Číst ji mohou všichni aktivní členové firmy.
     *
     * Bez `before_id` přijde nejnovějších `limit` zpráv (výchozí 50, nejvýš 100); starší načte
     * další čtení s `before_id` první vrácené zprávy. S `job_id` jsou to jen zprávy kapitoly té
     * zakázky. Zakázka, která do místnosti nepatří, i `before_id` zprávy odjinud jsou 404.
     * Odchozí zpráva nese svůj stav (`status`): nedoručená a stažená v historii jsou, ať
     * řemeslník ví, co k zákazníkovi nedošlo; vrácenou zprávu historie nemá.
     */
    public function messages(RoomMessagesRequest $request, string $company, string $room): RoomMessagesResource
    {
        $found = RoomRedirect::resolve(strtolower($room));
        $jobId = $request->jobId();
        $beforeId = $request->beforeId();
        if ($jobId !== null && ! in_array($jobId, array_map(fn (Job $job) => $job->id, $this->jobsOf($found)), true)) {
            throw new NotFoundHttpException;
        }
        if ($beforeId !== null && ! $this->timeline->contains($found->id, $beforeId)) {
            throw new NotFoundHttpException;
        }
        $messages = $this->timeline->history($found->id, $jobId, $beforeId, $request->limit());
        (new Collection($messages))->load('author.identifiers');

        return new RoomMessagesResource($messages);
    }

    /**
     * Píšu sám: řemeslník napíše zákazníkovi sám, bez parťáka.
     *
     * Psát mohou všichni aktivní členové firmy.
     *
     * Text odejde přesně tak, jak přišel, ani o znak jinak (bez ořezu mezer i oznámení AI), pod
     * jménem řemeslníka (`author_kind` `tradesman`). Do stropu zpráv, které parťák zahajuje, se
     * nepočítá. `channel` vybere kanál z `channels` místnosti; bez něj jde zpráva výchozím kanálem
     * (`reply_channel` místnosti): kanálem, kterým zákazník psal naposledy, a když ještě nenapsal, na zapsaný kontakt. Odpověď (201) je zařazená zpráva ve
     * tvaru historie: mailem a SMS odejde po minutě na vrácení, výlohou hned; tiché hodiny ji
     * nedrží. S `morning` true („Ráno v …“, #465) počká na začátek okna zpráv firmy (`morning_at`
     * místnosti) a do té doby jde vrátit (`undo_until`); když je okno otevřené, odejde jako bez
     * volby, a firma s vypnutým oknem zpráv volbu odmítne `initiation_closed`. Kanál mimo nabídku
     * (i výchozí, kterým doručit nejde) je odmítnutí
     * `unreachable_channel`, kanál hovoru `spoken_in_call`, neznámý kanál `unknown_channel`,
     * místnost bez zprávy od zákazníka a bez zapsaného kontaktu `no_reply_channel`. Opakovaný požadavek se stejným
     * `Idempotency-Key` zprávu nepošle znovu a vrátí tutéž (201), i když zákazník mezitím napsal
     * další zprávu nebo se místnost přesměrovala. Odmítnutý pokus vrátí stejný klíč znovu stejně
     * odmítnutý, i když by zpráva teď projít mohla: poslat ji jde až s novým klíčem. Když už je
     * zpráva zařazená, je jiný text, jiný výslovně vybraný kanál, jiná volba `morning` nebo jiný
     * člen firmy se stejným klíčem `idempotency_key_reused`.
     *
     * @throws Rejection
     */
    public function write(WriteRoomMessageRequest $request, string $company, string $room): JsonResponse
    {
        $found = RoomRedirect::resolve(strtolower($room));
        $result = $this->messages->write(
            Actor::tradesman(strtolower($company), UserContext::active()),
            $found->id,
            $request->text(),
            $request->channel(),
            RequireIdempotencyKey::key($request),
            $request->morning(),
        );
        if (! $result->ok()) {
            // Zařazení verzi nehlídá, neúspěch je vždy odmítnutí (422).
            throw ActionFailure::rejection($result);
        }

        $id = $result->data['message_id'] ?? throw new LogicException('Zařazení zprávy nevrátilo její ID.');

        // Opakovaný požadavek po výmazu člověka (#73) zprávu už nenajde.
        return (new RoomMessageResource(RoomMessage::query()->find($id) ?? throw new NotFoundHttpException))->response()->setStatusCode(201);
    }

    /**
     * Vrátit: řemeslník zastaví čekající odchozí zprávu místnosti dřív, než odejde.
     *
     * Vrátit ji mohou všichni aktivní členové firmy.
     *
     * Platí pro každou zprávu, která čeká ve frontě (`status` `queued`, do kdy říká `undo_until`):
     * tu, kterou napsal kdokoli z firmy, i schválenou odpověď parťáka. Odpověď je vrácená zpráva
     * ve tvaru historie se stavem `undone` a s textem, aby ho šlo opravit a poslat znovu; v historii
     * už není. Nový pokus zprávy, o které se neví, jestli došla, zruší „Vrátit“ jen sám: odpověď má
     * stav `unknown` a zpráva v historii zůstane jako možná doručená.
     * Zprávu, kterou dispečer už vzal k odeslání, vrátit nejde (`already_dispatched`),
     * zprávu, která nečeká a neodejde, taky ne (`not_queued`). Zpráva jiné místnosti je 404.
     * Opakovaný požadavek se stejným `Idempotency-Key` vrátí totéž.
     *
     * @throws Rejection
     */
    public function undo(Request $request, Actions $actions, string $company, string $room, string $message): RoomMessageResource
    {
        $found = RoomRedirect::resolve(strtolower($room));
        $id = strtolower($message);
        if (! $this->timeline->contains($found->id, $id)) {
            throw new NotFoundHttpException;
        }
        $result = $actions->run(Actor::tradesman(strtolower($company), UserContext::active()), new UndoMessage($id), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            // Vrácení verzi nehlídá (zprávu čte pod zámkem řádku), neúspěch je vždy odmítnutí (422).
            throw ActionFailure::rejection($result);
        }

        // Opakovaný požadavek po výmazu člověka (#73) zprávu už nenajde.
        return new RoomMessageResource(RoomMessage::query()->find($id) ?? throw new NotFoundHttpException);
    }

    /**
     * Mluvím jen já: řemeslník zapne (`silent`) nebo vypne (`normal`) režim člověka místnosti.
     *
     * Přepnout ho mohou všichni aktivní členové firmy.
     *
     * V režimu `silent` parťák zákazníkovi sám nic neodpoví: zákazník dostane jen šablonu předání
     * a odpověď parťáka jde řemeslníkovi jako karta ke schválení (invariant návrhu §1.3). Režim patří
     * člověku, platí tedy i v místnosti, kam se mu píše po přiřazení. Odpověď je místnost ve tvaru
     * hlavičky (jako čtení místnosti) s novým `reply_mode`; stejný režim znovu nic nemění. Místnost
     * bez člověka (skryté číslo) režim nemá: odmítnutí `room_without_person`. Opakovaný požadavek se
     * stejným `Idempotency-Key` vrátí místnost v aktuálním stavu.
     *
     * @throws Rejection
     */
    public function replyMode(RoomReplyModeRequest $request, Actions $actions, string $company, string $room): RoomResource
    {
        $found = RoomRedirect::resolve(strtolower($room));
        if ($found->person_id === null) {
            throw new Rejection('room_without_person', 'V místnosti zatím není člověk, režim nemá komu nastavit.');
        }
        $action = new SetReplyMode($found->person_id, $request->mode());
        $result = $actions->run(Actor::tradesman(strtolower($company), UserContext::active()), $action, RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            // Člověk je pod zámkem řádku, neúspěch je vždy odmítnutí (422).
            throw ActionFailure::rejection($result);
        }

        return $this->show($company, $found->id);
    }

    /** @return list<Job> */
    private function jobsOf(Room $room): array
    {
        return $this->jobs->inRoom($room->person_id, $this->timeline->jobIds($room->id));
    }
}
