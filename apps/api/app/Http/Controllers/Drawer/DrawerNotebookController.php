<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Sections\Notebook\Notebook;
use App\Domain\Notebook\Actions\ChangeNotebookEntryState;
use App\Domain\Notebook\NotebookEntry;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Drawer\ChangeNotebookEntryStateRequest;
use App\Http\Resources\Drawer\DrawerNotebookEntryResource;
use App\Http\Resources\Drawer\DrawerNotebookResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/** Přihrádka Zápisník (#1584): seznamy věcí a odškrtnutí ťuknutím; zapisuje a ruší se přes Báru. */
final class DrawerNotebookController extends Controller
{
    /**
     * Seznamy Zápisníku s věcmi.
     *
     * Seznamy si pojmenovává řemeslník nebo Bára (třeba Nákup, Půjčovna), pevné druhy nejsou. Napřed jsou seznamy
     * s otevřenými věcmi podle jména, pak seznamy jen s hotovými. V seznamu jsou napřed otevřené věci od nejstarší
     * (`open_count` jich je), na konci hotové od naposledy odškrtnuté; hotových ukáže přihrádka nejvýš sto
     * naposledy odškrtnutých ve všech seznamech dohromady, `done_count` je jejich počet v seznamu celkem
     * (starší jsou ve výpisu záznamů druhu `notebook`). Zrušené věci se neukazují. Věc nese adresu záznamu
     * (`notebook/…`), text, množství s jednotkou (`amount`), `state` (`open`, `done`), původ, zakázku
     * (adresa `jobs/…` a její název) a `version`.
     */
    public function show(Notebook $notebook): DrawerNotebookResource
    {
        return new DrawerNotebookResource($notebook->overview());
    }

    /**
     * Odškrtne věc, nebo ji vrátí (ťuknutí).
     *
     * `state` je cílový stav: `done` věc odškrtne, `open` ji vrátí; zrušit ji jde jen větou. Je to táž akce jako věta
     * „lepidlo mám“, takže věc, která už v cílovém stavu je (třeba ji mezitím odškrtl telefon), se nemění a odpověď
     * ji vrátí, jak je. Zrušená věc je odmítnutí `entry_cancelled`, vrácení věci, která už je otevřená znovu,
     * `already_open`. Věc jiné firmy nebo neexistující je 404. Odpověď je věc, jak je po ťuknutí.
     *
     * @throws Rejection
     */
    public function state(ChangeNotebookEntryStateRequest $request, Actions $actions, string $company, string $entry): DrawerNotebookEntryResource
    {
        $company = strtolower($company);
        $entry = strtolower($entry);
        // Aplikace jen odškrtává a vrací; zrušenou věc (zruší a vrátí ji jen věta) odmítne dřív, než se akce zavolá. Neexistující nebo cizí věc je 404.
        $current = CompanyContext::run($company, fn () => AggregateLookup::find(NotebookEntry::class, $entry));
        if ($current->state === NotebookEntry::CANCELLED) {
            throw new Rejection('entry_cancelled', 'Tahle věc je zrušená, odškrtnout ani vrátit ji tady nejde.');
        }
        $result = $actions->run(Actor::tradesman($company, UserContext::active()), new ChangeNotebookEntryState($entry, $request->state()), RequireIdempotencyKey::key($request));
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        // Akce otevřela vlastní transakci; věc pro odpověď se čte v kontextu téže firmy. Při souběhu dvou ťuknutí může
        // odpověď ukázat stav po tom druhém; aplikace si ho tak vezme, jaký doopravdy je.
        return new DrawerNotebookEntryResource(CompanyContext::run($company, fn () => Notebook::entry(AggregateLookup::find(NotebookEntry::class, $entry)->loadMissing('job'))));
    }
}
