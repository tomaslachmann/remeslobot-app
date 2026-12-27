<?php

namespace App\Domain\Assistant\Context\Dossier\Subjects;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Events\CueSubject;
use App\Domain\Memories\Recall\Touched;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rules\RuleTarget;
use App\Support\Registry\Named;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Subjekt složky (CONTEXT: Složka, Myslící tah; ADR 0044): člověk přes jeho místnost, zakázka, nebo
 * celá firma. Modul v podsložce `Subjects/<Subjekt>` pod jménem druhu subjektu podnětu
 * ({@see CueSubject}); {@see Dossier} se podle druhu nevětví, jen se modulu zeptá, na koho se dívá.
 *
 * Ohnisko (`Focus`) říká, kdo to je (`who`, jak to Bára o člověku nebo zakázce ví, ne řádky tabulek),
 * a kde hledat zbytek: místnost se zprávami, kapitolu zakázky, návrhy řemeslníkovi, paměť a dohody.
 * `subject_ids` jsou všechna ID, pod kterými se o subjektu mohlo rozhodovat (spojené místnosti, #619).
 * Otevřené věci z něj čtou moduly agregátů ({@see OpenItemSource}). `company_wide` má jen firma (porada):
 * moduly, které čtou věci napříč lidmi, se zapnou jen podle něj.
 *
 * @phpstan-type Focus array{who: array<string, mixed>, subject_ids: list<string>, person_id: string|null, job_id: string|null, room_id: string|null, proposal_subject: SubjectRef|null, memory: list<Touched>, rule_target: RuleTarget, company_wide?: true}
 */
interface DossierSubject extends Named
{
    /**
     * Ohnisko subjektu `$subjectId` ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return Focus
     *
     * @throws ModelNotFoundException subjekt ve firmě není (cizí firma, neexistuje): 404
     */
    public function focus(string $subjectId): array;

    /**
     * Zakázka, které subjekt je: tu nese zpráva zákazníkovi z tahu nad ním (`room_messages.job_id`, #137) a skládá se
     * z ní i `job_id` ohniska. Subjekt, který zakázkou není, `null`. Nic nečte.
     */
    public function jobId(string $subjectId): ?string;
}
