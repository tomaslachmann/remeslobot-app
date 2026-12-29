<?php

namespace App\Domain\Papers\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Targets\Effect;
use App\Domain\Actions\Targets\HasTargets;
use App\Domain\Actions\Targets\Relation;
use App\Domain\Actions\Targets\Target;
use App\Domain\Papers\Paper;
use App\Domain\Papers\PaperOwner;
use App\Domain\Papers\Papers;
use App\Domain\Papers\Pdf\PaperRenders;
use App\Domain\Rooms\Outbound\TemplateAreas\Papers\InPapersArea;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Uvolní verzi dokumentu k odeslání zákazníkovi (#2288): pod zámkem ověří, že je pořád poslední a má hotové PDF. Zprávu
 * s odkazem posílá příkaz karty hned po ní; co zákazník opravdu dostal, říká zpráva, ne dokument. Verze bez PDF neodejde:
 * po další úpravě by se už nevykreslila a zákazník by na ni čekal marně.
 *
 * Patří do oblasti posílání dokumentů ({@see InPapersArea}): bez dohody, která ho dovolí, čeká na ano řemeslníka
 * (zakladatel 23. 12. 2026: „Napřed karta, dohodou lze povolit (Doporučeno)“).
 */
final readonly class ReleasePaper implements Action, ConcernsCustomer, ConfirmUntilGranted, CustomerNever, HasTargets, InPapersArea
{
    public const string CHANGED = 'paper_changed';

    public const string NOT_READY = 'paper_pdf_not_ready';

    public function __construct(public string $paperId, public string $versionId) {}

    public function customerId(): ?string
    {
        $paper = AggregateLookup::find(Paper::class, $this->paperId);

        return PaperOwner::customerId($paper->job_id, $paper->person_id);
    }

    /** Uvolnění samo nic neposílá: o zprávě s dokumentem rozhodují dohody zvlášť, až při jejím odeslání. */
    public function effect(): Effect
    {
        return Effect::Internal;
    }

    /** Týká se zakázky dokumentu, bez ní jeho člověka; čte je ze záznamu dokumentu. */
    public function targets(): array
    {
        return [new Target(PaperOwner::subject(AggregateLookup::find(Paper::class, $this->paperId)), Relation::Subject)];
    }

    /**
     * @throws Rejection
     * @throws ModelNotFoundException cizí nebo neexistující dokument (404)
     */
    public function handle(ActionContext $context): array
    {
        $paper = LockedAggregate::find(Paper::class, $this->paperId);
        $refusal = self::refusal($paper->id, $this->versionId);
        if ($refusal !== null) {
            throw $refusal;
        }
        if (PaperRenders::pdfOf($this->versionId) === null) {
            throw new Rejection(self::NOT_READY, 'PDF dokumentu ještě není hotové, tak zákazníkovi nic neodešlo.');
        }

        return ['paper_id' => $paper->id, 'version_id' => $this->versionId];
    }

    /** Proč verzi `$versionId` poslat nejde: dokument už není, nebo ho mezitím nahradila novější; jinak `null`. Čte ve firmě volajícího. */
    public static function refusal(string $paperId, string $versionId): ?Rejection
    {
        $paper = Papers::kept()->find($paperId);

        return match (true) {
            ! $paper instanceof Paper => new Rejection(Paper::DISCARDED, 'Dokument už tu není, tak zákazníkovi nic neodešlo.'),
            $paper->latestVersion()->id !== $versionId => new Rejection(self::CHANGED, 'Dokument se mezitím změnil, tak zákazníkovi nic neodešlo.'),
            default => null,
        };
    }
}
