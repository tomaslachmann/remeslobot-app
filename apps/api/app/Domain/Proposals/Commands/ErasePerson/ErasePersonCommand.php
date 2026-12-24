<?php

namespace App\Domain\Proposals\Commands\ErasePerson;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Documents\Billing\UnpaidInvoices;
use App\Domain\Jobs\Job;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\EraseSignedPerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\ErasesOwnCard;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Karta výmazu člověka (#1568, zakladatel: „Bára kartou s Face ID (Doporučeno)“): po souhlasu s podpisem smaže jeho údaje
 * akce {@see EraseSignedPerson} za řemeslníka, který souhlasil. Podpis chce vždy a dohodou schválit nejde
 * (`GrantedByAgreement` nemá): výmaz je nevratný.
 *
 * Vstup nese jen ID: člověka, zakázky, o kterých karta řekla, že je výmaz uzavře nebo že už nepůjdou vyfakturovat
 * ({@see ErasureJobs}), a nezaplacené faktury ({@see UnpaidInvoices}). Když se do souhlasu změní, výmaz se neprovede (`erasure_changed`) a Bára se zeptá znovu: řemeslník
 * by jinak přišel o fakturu, o které mu karta neřekla. Člověka mezitím sloučeného nebo vymazaného odmítne
 * {@see UnmergedPerson}. Zakázka, která vznikne mezi touto kontrolou a výmazem, se uzavře bez upozornění.
 *
 * Text karty nese jméno a názvy zakázek; po výmazu ho s ostatními kartami vyprázdní krok návrhů. Věta o výsledku proto
 * nikoho nejmenuje.
 *
 * TODO(#297): vystavené doklady vymazaného Bára dál najde a dobropis k jeho faktuře už nevystaví. TODO(#1569): až výmaz
 * smaže i tahy rozhovoru o vymazaném s jejich soubory, nebude pravda, že fotky a soubory z rozhovoru zůstanou.
 */
final readonly class ErasePersonCommand implements ComposesText, ErasesOwnCard, LabelsKind, ReportsOutcome
{
    public const string NAME = 'erase_person';

    /** Zakázky člověka se od návrhu změnily. */
    public const string CHANGED = 'erasure_changed';

    public const string CHANGED_TEXT = 'Zakázky nebo faktury tohoto člověka se mezitím změnily, údaje zůstaly.';

    public const string DONE = 'Údaje jsou smazané, vystavené doklady zůstaly.';

    /**
     * Co zmizí a co zůstane, musí sedět s kroky výmazu. Znění schválil zakladatel 23. 12. 2026: přijatá nabídka zůstává
     * (#1569), nepodepsané dokumenty zmizí (#2297). Od výmazu tahů rozhovoru mizí i části rozhovoru s Bárou, kde s údaji
     * pracovala, včetně souborů z nich (zakladatel 24. 12. 2026: „Ano, takhle s #2351 (Doporučeno)“). U zakázky
     * s vystaveným dokladem zůstanou i odeslané nabídky, které zákazník nepřijal (`QuoteBasis`). Karta to neříká, zakladatel
     * 24. 12. 2026 rozhodl znění neměnit („Jak predtim“).
     */
    private const string CARD = 'Smazat údaje: %s? Zmizí jméno, kontakty, zprávy i s fotkami, části našeho rozhovoru, kde jsem s jeho údaji pracovala, poznámky, nepřijaté nabídky a dokumenty psané pro něj. '
        .'Zůstanou vystavené doklady, přijaté nabídky, účtenky a všechno podepsané. Budoucí termíny zruším.%s%s%s Vrátit se to nedá.';

    private const string OPEN = ' Otevřené zakázky uzavřu: %s.';

    private const string UNBILLED = ' Zatím bez faktury: %s. Po smazání už ji vystavit nepůjde.';

    /** Připomínka odchází na kontakt, který výmaz smaže (zakladatel 23. 12. 2026: „Ano, jednou větou (Doporučeno)“). */
    private const string UNPAID = ' Nezaplacené faktury po smazání už zákazníkovi nepřipomenu: %s.';

    /** Kolik zakázek nebo faktur karta vyjmenuje, zbytek řekne počtem. */
    private const int LISTED = 5;

    private const array FIELDS = ['person_id', 'open_job_ids', 'unbilled_job_ids', 'unpaid_invoice_ids'];

    public function __construct(private Actions $actions, private ErasureJobs $jobs) {}

    /** @return array{person_id: string, open_job_ids: list<string>, unbilled_job_ids: list<string>, unpaid_invoice_ids: list<string>} vstup karty založené teď, ve firmě z kontextu */
    public function input(string $personId): array
    {
        return [
            'person_id' => $personId,
            'open_job_ids' => $this->jobs->open($personId),
            'unbilled_job_ids' => $this->jobs->unbilled($personId),
            'unpaid_invoice_ids' => UnpaidInvoices::idsOfCustomer($personId),
        ];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'smazání údajů člověka';
    }

    public function text(array $input): ?string
    {
        try {
            [$personId, $open, $unbilled, $unpaid] = self::fields($input);

            return sprintf(
                self::CARD,
                self::person($personId)->cardLabel(),
                self::listed(self::OPEN, self::titles($open)),
                self::listed(self::UNBILLED, self::titles($unbilled)),
                self::listed(self::UNPAID, UnpaidInvoices::numbers($unpaid)),
            );
        } catch (Rejection|ModelNotFoundException) {
            return null;
        }
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        [$personId] = self::fields($input);
        try {
            self::person($personId);
        } catch (ModelNotFoundException) {
            // Člověk jiné firmy pod RLS neexistuje.
            throw new Rejection('invalid_payload', 'Člověk ve firmě není.');
        }
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        try {
            $personId = CompanyContext::run($command->companyId, fn (): string => $this->unchanged($command->input));
        } catch (Rejection $rejection) {
            return Result::rejected($rejection);
        }

        return $this->actions->run($actor, EraseSignedPerson::fromApproved($command, new ErasePerson($personId)), $command->idempotencyKey, $command->signature);
    }

    public function outcomeNote(Result $result): string
    {
        return self::DONE;
    }

    /** @throws Rejection|ModelNotFoundException člověk je sloučený nebo vymazaný, nebo ve firmě není */
    private static function person(string $personId): Person
    {
        return UnmergedPerson::find($personId)->loadMissing('identifiers');
    }

    /**
     * ID člověka, když pro něj pořád platí, co karta řekla.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection|ModelNotFoundException člověk je mezitím sloučený nebo vymazaný, nebo se změnily jeho zakázky či faktury
     */
    private function unchanged(array $input): string
    {
        [$personId, $open, $unbilled, $unpaid] = self::fields($input);
        self::person($personId);
        if ($this->jobs->open($personId) !== $open || $this->jobs->unbilled($personId) !== $unbilled || UnpaidInvoices::idsOfCustomer($personId) !== $unpaid) {
            throw new Rejection(self::CHANGED, self::CHANGED_TEXT);
        }

        return $personId;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: list<string>, 2: list<string>, 3: list<string>} člověk, otevřené zakázky, zakázky bez faktury, nezaplacené faktury
     *
     * @throws Rejection vstup nemá tvar karty
     */
    private static function fields(array $input): array
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');

        return [PayloadFields::text($input, 'person_id', 'invalid_payload'), self::ids($input['open_job_ids']), self::ids($input['unbilled_job_ids']), self::ids($input['unpaid_invoice_ids'])];
    }

    /**
     * Seznam ID zakázek nebo faktur, i prázdný.
     *
     * @return list<string>
     *
     * @throws Rejection
     */
    private static function ids(mixed $ids): array
    {
        if (! is_array($ids) || ! array_is_list($ids)) {
            throw new Rejection('invalid_payload', 'Zakázky nebo faktury karty nejsou seznam ID.');
        }
        $valid = [];
        foreach ($ids as $id) {
            $valid[] = is_string($id) && Str::isUuid($id) ? $id : throw new Rejection('invalid_payload', 'Zakázky nebo faktury karty nejsou seznam ID.');
        }

        return $valid;
    }

    /**
     * Názvy zakázek `$ids` od nejstarší.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function titles(array $ids): array
    {
        return array_values(Job::query()->whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->get(['id', 'title'])
            ->map(fn (Job $job): string => "„{$job->title}“")->all());
    }

    /**
     * Věta `$sentence` s výčtem `$names`; bez nich nic.
     *
     * @param  list<string>  $names
     */
    private static function listed(string $sentence, array $names): string
    {
        if ($names === []) {
            return '';
        }
        $shown = implode(', ', array_slice($names, 0, self::LISTED));

        return sprintf($sentence, count($names) > self::LISTED ? "{$shown} a další (celkem ".count($names).')' : $shown);
    }
}
