<?php

namespace App\Domain\Quotes\Pdf;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Jobs\JobCustomer;
use App\Domain\Quotes\PersonErasure\QuotesErasureStep;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteBasis;
use App\Domain\Quotes\QuoteRevision;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Záznamy renderu PDF odeslaných verzí nabídky (#2008; vzor `RenderedHandoverPdf::ready()`): jediné místo, které zná
 * tabulku `quote_renders` mimo zápis akcí. Volá se v kontextu firmy.
 */
final class QuoteRenders
{
    /** Má verze hotový render? */
    public static function exists(string $revisionId): bool
    {
        return DB::table('quote_renders')->where('revision_id', $revisionId)->exists();
    }

    /**
     * Smaže záznamy PDF nabídek `$quotes` pro výmaz jejich zákazníka ({@see QuotesErasureStep}); soubory pak smaže krok
     * souborů. PDF verze, která je podkladem, zůstane; u přijaté ho databáze smazat nedá. Volající drží zámek nabídek,
     * takže zápis renderu, který právě běžel, už doběhl a jeho PDF zmizí taky.
     *
     * @param  Collection<int, Quote>  $quotes
     * @param  array<string, string>  $basis  {@see QuoteBasis::revisionsOf()}
     */
    public static function erase(Collection $quotes, array $basis): void
    {
        $revisions = QuoteRevision::query()->whereIn('quote_id', $quotes->modelKeys())
            ->whereNotIn('id', array_values($basis))->select('id');
        DB::table('quote_renders')->whereIn('revision_id', $revisions)->delete();
    }

    /**
     * Nabídka pod zámkem a její verze; `null`, když je mezitím smazal výmaz zákazníka (odeslaná verze jinak nezmizí).
     * Vzor `PaperRenders::lock()`.
     *
     * @return array{Quote, QuoteRevision}|null
     */
    public static function lock(string $revisionId): ?array
    {
        try {
            $quote = LockedAggregate::find(Quote::class, AggregateLookup::find(QuoteRevision::class, $revisionId)->quote_id);

            return [$quote, QuoteRevision::query()->findOrFail($revisionId)];
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    /** Smazal výmaz zákazníka PDF téhle verze, takže už vzniknout nesmí? */
    public static function erased(QuoteRevision $revision): bool
    {
        $quote = Quote::query()->findOrFail($revision->quote_id);

        return JobCustomer::erased($quote->job_id) && ! in_array($revision->id, QuoteBasis::revisionsOf([$quote]), true);
    }
}
