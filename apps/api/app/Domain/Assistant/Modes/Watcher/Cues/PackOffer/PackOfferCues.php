<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\PackOffer;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\PackOffers;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use RuntimeException;

/**
 * Nabídka měsíčního balíku účetní je časovaný podnět (#2442; zakladatel 25. 12. 2026: „První pracovní den ráno
 * (Doporučeno)“): hotový balík založí nad firmou podnět `timer` na čas ranní porady prvního pracovního dne měsíce po
 * měsíci balíku, v pásmu firmy. Balík hotový až potom se nabídne hned.
 *
 * Podnět budí myšlení nad firmou, obvykle společně s ranní poradou: jestli balík nabídnout, posoudí Bára podle dohod („balík
 * mi nepřipomínej“ je věta, kterou kód nečte, ADR 0041) a nabídne ho nástrojem `offer_accountant_pack`. Co už není co
 * nabízet, zahodí stráž {@see Guards\PackOffer\PackOfferGuard}. Noc a jeden podnět na balík (`source_ref`) hlídá společná
 * fronta podnětů.
 *
 * TODO(#2442): v úsporném režimu myšlení neběží, podnět zahodí společná stráž a Bára o balíku mlčí. Oznámení od kódu by volný
 *   zákaz obešlo; přijde, až bude zákaz strukturovaná dohoda, kterou kód umí přečíst (zakladatel 27. 12. 2026: „Strukturovaný zákaz“).
 */
final readonly class PackOfferCues implements PackOffers
{
    private const string PREFIX = 'export:';

    private const string SUFFIX = ':offer';

    public function __construct(private Actions $actions, private Briefings $briefings) {}

    public function schedule(CompanyExport $export): void
    {
        [$dueAt, $day] = CompanyContext::run($export->company_id, function () use ($export): array {
            $now = CarbonImmutable::now();
            $first = LocalDate::fromString((string) $export->month)->firstOfNextMonth();
            $dueAt = $this->briefings->at($this->briefings->workdayFrom($first), 'morning', $now)->max($now);

            return [$dueAt, Company::current()->timezone->localDate($dueAt)];
        });
        $recorded = $this->actions->run(Actor::system($export->company_id), new RecordCue(
            CueSubject::COMPANY,
            $export->company_id,
            CueKind::Timer,
            self::PREFIX.$export->id.self::SUFFIX,
            $dueAt->toIso8601ZuluString('microsecond'),
            (string) $day,
        ));
        if (! $recorded->ok()) {
            throw new RuntimeException("Nabídka balíku pro účetní nejde naplánovat: {$recorded->reason}");
        }
    }

    /** ID balíku, ze kterého podnět vznikl; `null`, když `$sourceRef` není podnět nabídky. */
    public static function exportId(string $sourceRef): ?string
    {
        return str_starts_with($sourceRef, self::PREFIX) && str_ends_with($sourceRef, self::SUFFIX)
            ? substr($sourceRef, strlen(self::PREFIX), -strlen(self::SUFFIX))
            : null;
    }
}
