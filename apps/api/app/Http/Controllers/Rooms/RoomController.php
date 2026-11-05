<?php

namespace App\Http\Controllers\Rooms;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\MembershipRole;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobLookup;
use App\Domain\People\Person;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Http\Controllers\Controller;
use App\Http\Middleware\ActForCompany;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Rooms\RoomMessagesRequest;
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
 * historie zpráv s autorem a kanálem, „Píšu sám“ (#180) a „Vrátit“ čekající zprávy (#464). Čte
 * se ve firmě z požadavku; místnost ani zakázka jiné firmy pod RLS neexistuje (404). Člen firmy
 * dostane 404 taky ({@see self::room()}).
 */
final class RoomController extends Controller
{
    public function __construct(
        private readonly RoomTimeline $timeline,
        private readonly JobLookup $jobs,
        private readonly CustomerOutbox $outbox,
    ) {}

    /**
     * Místnost: člověk, se kterým se v ní mluví, a zakázky, na které jde historii zúžit.
     *
     * Zakázky jsou všechny zakázky člověka místnosti (i uzavřené) a zakázky, o kterých se
     * v místnosti mluvilo, od nejnovější. Místnost bez člověka (skryté číslo) má `person` null.
     * `channels` jsou kanály, kterými jde zákazníkovi teď napsat (bez hovoru a bez kanálů, kterými
     * zpráva nedojde). `reply_channel` je výchozí z nich, kanál, kterým zákazník psal naposledy;
     * null, když jím teď doručit nejde nebo zákazník nic nenapsal.
     */
    public function show(Request $request, string $company, string $room): RoomResource
    {
        $found = self::room($request, $room);
        $person = $found->person_id === null ? null : Person::query()->find($found->person_id);

        return new RoomResource($found, $person, $this->jobsOf($found), $this->outbox->offer($found->id));
    }

    /**
     * Historie místnosti od nejstarší zprávy, napříč zakázkami a kanály.
     *
     * Bez `before_id` přijde nejnovějších `limit` zpráv (výchozí 50, nejvýš 100); starší načte
     * další čtení s `before_id` první vrácené zprávy. S `job_id` jsou to jen zprávy kapitoly té
     * zakázky. Zakázka, která do místnosti nepatří, i `before_id` zprávy odjinud jsou 404.
     * Odchozí zpráva nese svůj stav (`status`): nedoručená a stažená v historii jsou, ať
     * řemeslník ví, co k zákazníkovi nedošlo; zprávu, kterou sám vrátil, historie nemá.
     */
    public function messages(RoomMessagesRequest $request, string $company, string $room): RoomMessagesResource
    {
        $found = self::room($request, $room);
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
     * Text odejde přesně tak, jak přišel, ani o znak jinak (bez ořezu mezer i oznámení AI), pod
     * jménem řemeslníka (`author_kind` `tradesman`). Do stropu zpráv, které parťák zahajuje, se
     * nepočítá a tiché hodiny ho nedrží. `channel` vybere kanál z `channels` místnosti; bez něj
     * jde zpráva kanálem, kterým zákazník psal naposledy (`reply_channel` místnosti). Odpověď
     * (201) je zařazená zpráva ve tvaru historie: mailem a SMS odejde po minutě na vrácení,
     * výlohou hned. Kanál mimo nabídku (i výchozí, kterým doručit nejde) je odmítnutí
     * `unreachable_channel`, kanál hovoru `spoken_in_call`, neznámý kanál `unknown_channel`,
     * místnost bez zprávy od zákazníka `no_reply_channel`. Opakovaný požadavek se stejným
     * `Idempotency-Key` zprávu nepošle znovu a vrátí tutéž (201).
     *
     * @throws Rejection
     */
    public function write(WriteRoomMessageRequest $request, TradesmanMessages $messages, string $company, string $room): JsonResponse
    {
        $found = self::room($request, $room);
        $result = $messages->write(
            Actor::tradesman(strtolower($company), UserContext::active()),
            $found->id,
            $request->text(),
            $request->channel(),
            RequireIdempotencyKey::key($request),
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
     * Platí pro každou zprávu, která čeká ve frontě (`status` `queued`, do kdy říká `undo_until`):
     * tu, kterou napsal sám, i schválenou odpověď parťáka. Odpověď je vrácená zpráva ve tvaru
     * historie se stavem `undone` a s textem, aby ho šlo opravit a poslat znovu; v historii už
     * není. Zprávu, kterou dispečer už vzal k odeslání, vrátit nejde (`already_dispatched`),
     * zprávu, která nečeká a neodejde, taky ne (`not_queued`). Zpráva jiné místnosti je 404.
     * Opakovaný požadavek se stejným `Idempotency-Key` vrátí totéž.
     *
     * @throws Rejection
     */
    public function undo(Request $request, Actions $actions, string $company, string $room, string $message): RoomMessageResource
    {
        $found = self::room($request, $room);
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
     * Místnost firmy pro vlastníka. Člen „vidí jen zakázky, ke kterým je přiřazený“ (CONTEXT:
     * Člen) a přiřazení zatím není, takže nevidí žádnou: 404 jako cizí místnost (ADR 0038).
     * TODO(#456): člen uvidí místnosti a historii svých přiřazených zakázek.
     */
    private static function room(Request $request, string $id): Room
    {
        if (ActForCompany::role($request) !== MembershipRole::Owner) {
            throw new NotFoundHttpException;
        }

        return RoomRedirect::resolve(strtolower($id));
    }

    /** @return list<Job> */
    private function jobsOf(Room $room): array
    {
        return $this->jobs->inRoom($room->person_id, $this->timeline->jobIds($room->id));
    }
}
