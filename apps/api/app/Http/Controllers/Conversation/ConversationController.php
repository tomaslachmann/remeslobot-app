<?php

namespace App\Http\Controllers\Conversation;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\FileUser\ConversationFiles;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Domain\Conversation\Speech\SpokenReply;
use App\Domain\Files\FileRejected;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Users\AccessTokens;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Conversation\ConversationDayRequest;
use App\Http\Requests\Conversation\ConversationEntriesRequest;
use App\Http\Requests\Conversation\FileRequest;
use App\Http\Requests\Conversation\MessageRequest;
use App\Http\Requests\Conversation\SeenRequest;
use App\Http\Resources\Conversation\ConversationDayResource;
use App\Http\Resources\Conversation\ConversationEntriesResource;
use App\Http\Resources\Conversation\ConversationEntryResource;
use App\Http\Resources\Conversation\ConversationSeenResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\JsonResponse;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Rozhovor přihlášeného uživatele s parťákem ve firmě. Každý člen firmy vidí jen svůj rozhovor.
 */
final class ConversationController extends Controller
{
    /**
     * Jeden den rozhovoru (den je stránka) se záznamy v pořadí rozhovoru.
     *
     * Bez `date` je to dnešek firmy (v jejím časovém pásmu); odpověď vždy říká, který den vrací.
     * Nad stránkou je v `previous_day` poslední dřívější den, kdy byla nějaká věc, složený do
     * jednoho řádku (`line`, třeba „pátek · 5 věcí“); `null`, když takový den není. Věc je každý
     * záznam, který nenapsal řemeslník sám.
     *
     * U dneška je v `changes.sentence` jedna věta o tom, co se změnilo: od Minule (`seen_seq`,
     * poslední záznam, který řemeslník viděl na obrazovce, poslaný na `PUT …/conversation/seen`),
     * a dokud Minule není, od začátku dneška (`seen_seq` i `seen_on` jsou null). `waiting` jsou
     * všechny otevřené návrhy firmy, i starší. U jiného dne je `changes` null.
     *
     * Když se od Minule něco stalo, větu složil parťák předem nad seznamem změn a jmenuje lidi
     * a věci. Na parťáka se nečeká: dokud věta pro aktuální změny není hotová, je tu věta z počtů,
     * nikdy prázdno. Věta sama do `things` nepatří.
     *
     * Otázky, které ten den Bára nahradila novější (CONTEXT: Nahrazení otázky), jsou v
     * `superseded_proposals`, nahrazení nepřidává záznam a neposouvá `seq`. Zůstávají tu i po
     * odpovědi na nástupce, po restartu aplikace a při čtení staršího dne s `date`. Prázdný seznam
     * znamená, že ten den žádná otázka nahrazena nebyla. Den, kde byla jen stopa, `previous_day` nenabídne.
     */
    public function day(ConversationDayRequest $request, Conversation $conversation): ConversationDayResource
    {
        return new ConversationDayResource($conversation->page($request->day()));
    }

    /**
     * Řemeslník viděl na obrazovce svůj rozhovor po záznam `seq` (Minule).
     *
     * Aplikace posílá `seq` posledního záznamu, který řemeslník skutečně viděl na obrazovce, ne
     * okamžik otevření: když aplikaci jen otevře a hned zavře, věta o změnách v
     * `GET …/conversation/day` ho příště upozorní znovu. Minule se posouvá jen dopředu: starší
     * `seq` nic nezmění a odpověď vrátí to platné. `seq` začíná od 1; `seq`, který v rozhovoru
     * není, je odmítnutí `unknown_seq`.
     *
     * @throws Rejection
     */
    public function seen(SeenRequest $request, Conversation $conversation, string $company): ConversationSeenResource
    {
        $result = $conversation->markSeen(Actor::tradesman($company, UserContext::active()), $request->seq(), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }
        $seq = $result->data['seen_seq'] ?? null;

        return new ConversationSeenResource(is_int($seq) ? $seq : throw new LogicException('Výsledek MarkSeen nese seen_seq.'));
    }

    /**
     * Záznamy rozhovoru po kurzoru `after_seq`, napříč dny, od nejstaršího.
     *
     * Dočtení po výpadku spojení nebo po konci streamu: aplikace pošle `seq` posledního záznamu,
     * který má, a dostane, co přibylo (nejvýš `limit`, výchozí a nejvyšší 100). Když přijde plný
     * počet, čte dál po posledním.
     */
    public function entries(ConversationEntriesRequest $request, Conversation $conversation): ConversationEntriesResource
    {
        return new ConversationEntriesResource($conversation->after($request->afterSeq(), $request->limit()));
    }

    /**
     * Co se z uložené odpovědi parťáka přečte nahlas (#2446) a jakým hlasem.
     *
     * Volá služba `voice` pod tokenem řemeslníka, než text převede na zvuk; `text` ještě nese značky tučného
     * a seznamů. Záznam z cizího rozhovoru, záznam, který se nečte (karta, blok, text řemeslníka, vymazaný),
     * i parťák bez vybraného hlasu jsou 404. V úsporném režimu firmy (#2471, #2475) je to odmítnutí
     * `read_aloud_reduced_mode` s důvodem: text se nevydá, takže placená syntéza nezačne.
     *
     * @throws Rejection
     */
    public function speech(string $company, string $entry): JsonResponse
    {
        $record = ConversationEntry::query()->where('user_id', UserContext::active())->findOrFail($entry);
        $reply = SpokenReply::of($record) ?? throw new NotFoundHttpException;
        $blocked = SpokenReply::blockedFor($record->company_id);
        if ($blocked !== null) {
            throw new Rejection(SpokenReply::REDUCED_MODE, $blocked);
        }

        return response()->json([
            'user_id' => $record->user_id,
            'text' => $reply->text,
            'voice' => $reply->voice,
            'language' => $reply->language,
        ]);
    }

    /**
     * Zpráva řemeslníka parťákovi do jeho rozhovoru.
     *
     * ID záznamu vygeneruje aplikace (UUIDv7) a je zároveň klíčem idempotence: opakovaný
     * požadavek po výpadku vrátí tentýž záznam a druhý nezaloží. Stejné ID s jiným textem je
     * odmítnutí `entry_id_taken`. Odpověď parťáka (tah v režimu `tradesman`) tu ještě nevzniká.
     *
     * Z místnosti zákazníka (diktát „Diktuju“, #1212) pošle aplikace i `room_id`. Parťák ji dostane
     * u zprávy a zprávu zákazníkovi té místnosti připraví i tehdy, když zákazník nemá jméno; stejně jako
     * jinde jde zpráva zákazníkovi až po schválení karty a po kontrole proti diktátu. Místnost,
     * která v dané firmě není, je 404 a nic se nezapíše. Stejné ID záznamu s jinou místností je
     * odmítnutí `entry_id_taken`.
     *
     * @throws Rejection
     */
    public function message(MessageRequest $request, Conversation $conversation, AccessTokens $tokens, string $company, string $entry): ConversationEntryResource
    {
        $userId = UserContext::active();
        $room = $request->roomId();
        // Zařízení, ze kterého píše, ví server z tokenu (#1633); Bára ho u zprávy potřebuje, aplikace ho neposílá.
        $device = $tokens->deviceId((string) $request->bearerToken());
        // Místnost jiné firmy tu není vidět (RLS), takže skončí 404 dřív, než se cokoli zapíše.
        if ($room !== null) {
            CompanyContext::run(strtolower($company), fn () => RoomRedirect::resolve($room));
        }
        $result = $conversation->append(
            Actor::tradesman($company, $userId),
            new AppendEntry(strtolower($entry), $userId, TextUserKind::NAME, [
                'text' => $request->string('text')->value(),
                ...($room === null ? [] : [TextUserKind::ROOM => $room]),
                ...($device === null ? [] : [TextUserKind::DEVICE => $device]),
            ]),
        );
        if (! $result->ok()) {
            // Zápis záznamu verzi nehlídá, takže neúspěch je vždy odmítnutí (422), nikdy 409.
            throw ActionFailure::rejection($result);
        }

        // Akce otevřela vlastní transakci; záznam pro odpověď se čte v kontextu téže firmy.
        return new ConversationEntryResource(CompanyContext::run(strtolower($company), fn () => ConversationEntry::query()->findOrFail($result->data['entry_id'])));
    }

    /**
     * Soubor řemeslníka parťákovi do jeho rozhovoru (#504), třeba fotka účtenky, volitelně s větou
     * `text`. Pošle ho vlastník i člen firmy, každý do svého rozhovoru. Soubor se uloží do souborů
     * firmy a připíše se záznam druhu `file_user`; aplikace v něm vidí jen větu. Kontrola virů běží
     * až po uložení, do té doby soubor čeká.
     *
     * Klíčem idempotence je `{entry}` jako u zprávy: opakovaný požadavek se stejným souborem vrátí
     * uložený záznam, jiný soubor nebo věta se stejným ID je `entry_id_taken`. Do rozhovoru jde jen obrázek
     * (JPEG, PNG, HEIC, WebP) do 20 MB: jiný povolený typ (video, PDF) je `file_type_not_accepted`,
     * nepovolený `invalid_file_content`, větší `file_too_large`, během noční údržby kontroly virů
     * `file_maintenance` (zkusit za chvíli). Soubor nad 25 MB a požadavek nad 26 MB odmítne server dřív
     * (413 `file_too_large`).
     *
     * @throws Rejection
     * @throws FileRejected
     * @throws PostTooLargeException
     */
    public function file(FileRequest $request, ConversationFiles $files, string $company, string $entry): ConversationEntryResource
    {
        $company = strtolower($company);
        $userId = $request->user()?->getAuthIdentifier();
        if (! is_string($userId)) {
            throw new LogicException('Uživatele ověřuje middleware user.');
        }
        $contents = $request->contents();
        try {
            $result = $files->append(Actor::tradesman($company, $userId), $entry, $contents, $request->caption());
        } finally {
            fclose($contents);
        }
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        // Endpoint běží mimo transakci i mimo kontext uživatele; záznam se čte v obou.
        return new ConversationEntryResource(CompanyContext::run($company, fn () => UserContext::run(
            $userId,
            fn () => ConversationEntry::query()->findOrFail(self::entryId($result)),
        )));
    }

    private static function entryId(Result $result): string
    {
        $id = $result->data['entry_id'] ?? null;

        return is_string($id) ? $id : throw new LogicException('Zápis záznamu nevrátil jeho ID.');
    }
}
