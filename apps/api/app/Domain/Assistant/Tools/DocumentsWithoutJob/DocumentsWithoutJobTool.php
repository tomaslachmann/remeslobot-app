<?php

namespace App\Domain\Assistant\Tools\DocumentsWithoutJob;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobDetails\Documents\JobDocuments;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Čtecí nástroj zákazníka `list_documents_without_job()` (#1919): vystavené doklady přímo na zákazníka tahu bez
 * zakázky (ADR 0002) ({@see DocumentBilling::issuedForPerson()}) ve stejném tvaru i s obsahem jako doklady
 * v `get_job_details` ({@see JobDocuments}, #635: stejné pravidlo pro obě cesty). Částku a splatnost zákazníkovi řekne
 * jen tvrzení `invoice` v `reply_customer`, které je skládá kód. Doklady jeho zakázek jsou v `get_job_details`.
 *
 * Zákazník je vždy zákazník místnosti tahu, nikdy argument modelu; nástroj žádný argument nemá. Čte pod RLS firmy
 * tahu, místnost bez člověka dá prázdný výsledek. Model dostane nejvýš {@see self::MAX_LISTED} naposledy vystavených a
 * větu `note`, když se nevešly, jako výpis kalendáře (review #1923 L3). Třída rizika je čtení (značka `Free`). Režim jen zákazník: telefon
 * nemá `reply_customer`, kterým by částku řekl (moje volba k #1919).
 */
final readonly class DocumentsWithoutJobTool implements Free, TurnTool
{
    public const string NAME = 'list_documents_without_job';

    /**
     * Kolik dokladů nejvýš model dostane, aby se výsledek vešel do paměti zákazníka (moje volba, review #1923 L3). S obsahem
     * dokladů (#635) má jeden doklad s položkou kolem 350 znaků, proto 8 místo 20 (strop výsledku je 3 000 znaků).
     */
    public const int MAX_LISTED = 8;

    public const string MORE = 'Dokladů je víc, než se vejde, vidíš posledních '.self::MAX_LISTED.' vystavených.';

    private const string DESCRIPTION = 'Vystavené doklady zákazníka z místnosti, které nepatří k žádné zakázce (id, doc_type, tištěné číslo, stav úhrady), nejvýš '.self::MAX_LISTED.' naposledy vystavených, '
        .'i s obsahem: '.JobDocuments::CONTENT.' '
        .'Doklady u zakázek najdeš v get_job_details. Stav none označuje doklad bez vlastní úhrady. '
        .'Pro tvrzení v reply_customer vezmi invoice_id jen z id dokladu s doc_type invoice. '
        .JobDocuments::SAY_BY_CLAIM;

    public function __construct(private TurnModes $modes) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{}}');
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return CompanyContext::run($turn->companyId, fn () => RoomCustomer::of($turn->subjectId));
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Customer];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return CompanyContext::run($run->turn->companyId, function () use ($run) {
            $customerId = RoomCustomer::of($run->turn->subjectId);

            $documents = $customerId === null ? [] : DocumentBilling::issuedForPerson($customerId);

            return SourcedResult::of(self::NAME, [
                'documents' => JobDocuments::of(array_slice($documents, -self::MAX_LISTED), Company::current()->today(), $this->modes->toolTimesOf($run->turn->mode)),
                ...(count($documents) > self::MAX_LISTED ? ['note' => self::MORE] : []),
            ]);
        });
    }
}
