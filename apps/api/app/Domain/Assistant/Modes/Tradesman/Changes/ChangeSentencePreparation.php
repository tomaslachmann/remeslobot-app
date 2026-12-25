<?php

namespace App\Domain\Assistant\Modes\Tradesman\Changes;

use App\Domain\Ai\ModelFailed;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Company\Company;
use App\Domain\Conversation\Changes\ChangesSince;
use App\Domain\Conversation\Changes\ChangesSinceSeen;
use App\Domain\Conversation\Changes\Prepared\PreparedSentences;
use App\Domain\People\ErasureLedger\ErasureLedger;
use App\Domain\SpendingCap\Degradations\ChangeSentence\ChangeSentenceDegradation;
use App\Domain\SpendingCap\Degradations\Degradations;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Log;

/**
 * Připraví větu o změnách předem (#461): nad aktuálními změnami od Minule ji složí tah `tradesman`
 * ({@see ChangeSentenceWriter}) a uloží s otiskem změn, aby ji `GET …/conversation/day` vrátil
 * hned, bez čekání na model. Model se nevolá, když věta z tahu není potřeba (nic se nestalo,
 * úplný start), když pro tytéž změny už je, nad denním stropem pokusů ani nad měkkým stropem útraty
 * firmy ({@see ChangeSentenceDegradation}). Selhání modelu nic nerozbije: řemeslník dostane větu z kódu.
 */
final readonly class ChangeSentencePreparation
{
    /** Nejvýš tolik pokusů o větu z tahu na rozhovor a den firmy (moje rozhodnutí, #461: kód hlídá peníze). */
    public const int DAILY_LIMIT = 20;

    /**
     * Příprava po nové věci smí jen tolik pokusů (#461, review): zbytek do denního stropu je pro
     * otevření aplikace, aby ho rušný den nevyčerpal na větách, které nikdo neviděl.
     */
    public const int BACKGROUND_LIMIT = self::DAILY_LIMIT - 5;

    public function __construct(
        private ChangesSinceSeen $changes,
        private PreparedSentences $prepared,
        private ChangeSentenceWriter $writer,
        private Degradations $degradations,
    ) {}

    /**
     * Skládá větu z tahu jen tam, kde se od Minule něco stalo (vize 5.1). Bez věcí i při úplném
     * startu (zakladatel 4. 11. 2026 v #220) mluví věta z kódu.
     */
    public static function needed(ChangesSince $changes): bool
    {
        return $changes->started && $changes->things > 0;
    }

    /**
     * Věta z tahu, která platí pro aktuální změny v rozhovoru uživatele `$userId` (nová, nebo už
     * připravená), nebo `null` (není potřeba, uživatel není aktivní člen, strop `$limit`, měkký strop
     * útraty firmy, selhání modelu).
     */
    public function prepare(string $companyId, string $userId, int $limit = self::DAILY_LIMIT): ?string
    {
        $owner = ConversationOwner::active($companyId, $userId);
        if ($owner === null) {
            return null;
        }
        $draft = CompanyContext::run($companyId, fn () => UserContext::run($owner, fn () => $this->draft($limit)));

        return $draft instanceof SentenceDraft ? $this->compose($companyId, $owner, $draft) : $draft;
    }

    /** Věta, která pro aktuální změny už platí, `null`, když se skládat nemá, nebo podklad pro model. */
    private function draft(int $limit): string|SentenceDraft|null
    {
        // První čtení: výmaz, který proběhne až po něm, uložení věty odmítne.
        $erasuresBefore = ErasureLedger::count();
        $today = Company::current()->today();
        $changes = $this->changes->find($today);
        if (! self::needed($changes)) {
            return null;
        }
        $kept = $this->prepared->matching($changes, $today);
        if ($kept !== null) {
            return $kept;
        }
        // Nad stropem útraty se pokus nespotřebuje. Pokus se počítá před voláním modelu, takže do
        // stropu patří i ten, který selže.
        if (! $this->degradations->runs(ChangeSentenceDegradation::NAME, Company::current()->id) || ! $this->prepared->reserve($today, $limit)) {
            return null;
        }

        return new SentenceDraft($today, $changes, $this->writer->prompt($changes, $today), $erasuresBefore);
    }

    /** Model mimo transakci (volání trvá), pak uloží větu s otiskem změn, nad kterými vznikla. */
    private function compose(string $companyId, string $userId, SentenceDraft $draft): ?string
    {
        try {
            $sentence = $this->writer->write($companyId, $draft->prompt);
        } catch (ModelFailed $e) {
            Log::warning('Větu o změnách se nepodařilo složit, platí věta z kódu.', ['company_id' => $companyId, 'user_id' => $userId, 'exception' => $e]);

            return null;
        }
        if ($sentence === null) {
            Log::warning('Model vrátil místo věty o změnách nepoužitelnou odpověď, platí věta z kódu.', ['company_id' => $companyId, 'user_id' => $userId]);

            return null;
        }
        $kept = CompanyContext::run($companyId, fn () => UserContext::run($userId, fn () => $this->prepared->keep($draft->changes, $draft->today, $sentence, $draft->erasuresBefore)));

        return $kept->ok() ? $sentence : null;
    }
}
