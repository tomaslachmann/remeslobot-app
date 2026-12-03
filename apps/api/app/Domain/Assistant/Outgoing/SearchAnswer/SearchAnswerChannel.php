<?php

namespace App\Domain\Assistant\Outgoing\SearchAnswer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\StepTally;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchThread;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Tools\AnswerSearch\AnswerSearchTool;
use App\Domain\Assistant\Tools\GetTotal\GetTotalTool;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Drawer\Records\RecordKinds;
use App\Support\Tenancy\CompanyContext;

/**
 * Věta řemeslníkovi u hledání v šuplíku (`answer_search`, #845, #930): nález a jeden další pokus
 * ({@see AnswerSearchTool::MAX_FINDINGS}), formální neúspěchy (kontrakt míst `{total:n}`, neznámá adresa záznamu) zvlášť
 * ({@see AnswerSearchTool::MAX_FAILED_CALLS}, #1733). Když pokusy dojdou, tah končí; po posledním nálezu se záznamy pod
 * větou dostane řemeslník větu bez čísel složenou kódem.
 *
 * Návrh nese v podkladech (`basis`) řádky záznamů pod větou (`records`), jestli je mezi nimi druh, který se sčítá
 * (`measured`), součty, jak je kontrola cituje (`totals`), a toho, kdo se ptá (`actor`).
 *
 * Kontrola běží u věty s penězi a u každého hledání, které navazuje na dřívější odpověď ve vlákně (#1734): z historie
 * může Bára zopakovat nebo upravit dřívější číslo bez nového čtení. Rozhoduje, co tah opravdu dostal (obnovený rozhovor,
 * {@see TurnRestore::prompt()}), ne nové čtení vlákna; rozhovor, který nejde obnovit, kontrolu spustí. Oporu dávají jen
 * záznamy pod větou, součty a výsledky nástrojů z tohoto tahu, dřívější věty ve vlákně ne.
 */
final readonly class SearchAnswerChannel implements OutgoingChannel
{
    public const string NAME = 'search_answer';

    /** Jak šev říká větě, která neprošla. */
    private const string UNSENT = 'Věta se neuložila';

    private const string UNSUPPORTED = 'Věta se neuložila, tohle v ní nemá oporu: %s. Vynech to, nebo částku dej přes {total:n}, a zavolej nástroj znovu.';

    private const string NOT_SAVED = 'Věta se neuložila, je v ní něco bez opory. Vynech to, nebo částku dej přes {total:n}, a zavolej nástroj znovu.';

    public function __construct(
        private RecordKinds $kinds,
        private TurnJournal $journal,
        private AssistantPersonas $personas,
        private TurnRestore $restore,
        private CheckFacts $facts,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function checkKind(): string
    {
        return SearchAnswerCheck::NAME;
    }

    public function limits(): Limits
    {
        return new Limits(AnswerSearchTool::MAX_FINDINGS, AnswerSearchTool::MAX_FAILED_CALLS, AnswerSearchTool::NO_ATTEMPTS, endsTurn: true);
    }

    public function tally(): Tally
    {
        return new StepTally(AnswerSearchTool::NAME);
    }

    public function unsent(): string
    {
        return self::UNSENT;
    }

    /** Po vyčerpaných pokusech dostane Bára jen větu o nich, bez nálezu. */
    public function finding(string $listed): Malformed
    {
        return new Malformed(sprintf(self::UNSUPPORTED, $listed));
    }

    /** Důvod přehraného neúspěchu kroky neukládají, text žádný nehádá; platí pro nález i formální chybu. */
    public function replayed(): string
    {
        return self::NOT_SAVED;
    }

    /**
     * Věta s penězi (pod ní je druh, který se sčítá, použila součet, nebo tah sečetl peníze přes {@see GetTotalTool}),
     * nebo hledání navazuje na dřívější odpověď ve vlákně ({@see DrawerSearchThread::in()}). První hledání bez peněz
     * jde bez kontroly.
     */
    public function checks(AssistantTurn $turn, Draft $draft): bool
    {
        return $draft->basis['measured'] || $draft->basis['totals'] !== [] || $this->journal->steps($turn)->succeeded(GetTotalTool::NAME) || $this->followsUp($turn);
    }

    /** Tah dostal historii vlákna; rozhovor, který nejde obnovit, se bere jako navazující. */
    private function followsUp(AssistantTurn $turn): bool
    {
        $prompt = $this->restore->prompt($turn);

        return $prompt === null || DrawerSearchThread::in($prompt);
    }

    /**
     * Věta, dnešek firmy, součty, celé záznamy pod větou (řádek nemusí nést všechno, co Bára v záznamu četla a smí
     * říct) a výsledky nástrojů z tohoto tahu ({@see CheckFacts::results()}). Kontrola dostane záznam tak, jak ho četla
     * Bára ({@see RecordKinds::readForModel()}), za toho, kdo se ptá. Historie vlákna tu není: oporu nedává.
     */
    public function evidence(AssistantTurn $turn, Draft $draft): array
    {
        /** @var Actor $actor */
        $actor = $draft->basis['actor'];

        return CompanyContext::run($turn->companyId, fn (): array => [
            'sentence' => $draft->written,
            'today' => TurnClock::now()->format('Y-m-d'),
            'totals' => $draft->basis['totals'],
            'records' => array_values(array_filter(array_map(
                fn (string $address): ?array => $this->cited($address, $actor),
                array_map(strval(...), array_keys(self::records($draft))),
            ))),
            'results' => $this->facts->results($turn),
        ]);
    }

    /**
     * Řádky záznamů pod větou podle adres, jak je návrh nese.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function records(Draft $draft): array
    {
        /** @var array<string, array<string, mixed>> $records */
        $records = $draft->basis['records'];

        return $records;
    }

    /**
     * Záznam tak, jak ho četla Bára. Adresu už přečetl nástroj ({@see RecordKinds::row()}) za téhož člověka, takže
     * odmítnutí tu nenastane; kdyby ano, kontrola záznam nedostane a věta bez opory neprojde.
     *
     * @return array<string, mixed>|null
     */
    private function cited(string $address, Actor $actor): ?array
    {
        try {
            return $this->kinds->readForModel($address, $actor);
        } catch (Rejection) {
            return null;
        }
    }

    /** Věta bez čísel, složená kódem, když jsou pod ní záznamy; bez nich jen konec tahu. */
    public function fallback(AssistantTurn $turn, Draft $draft): ?string
    {
        if (self::records($draft) === []) {
            return null;
        }
        $persona = CompanyContext::run($turn->companyId, fn () => $this->personas->of($turn->companyId));

        return $persona->gender->pick('Našla jsem to, ', 'Našel jsem to, ').$persona->tradesmanAddress->pick('podívej se dolů.', 'podívejte se dolů.');
    }
}
