<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Company\Company;
use App\Support\Time\IsoTimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Včerejší rozhodnutí myslících tahů nad čímkoli ve firmě pro poradu (#263): kde Bára včera mlčela
 * a kde si řekla „podívám se znovu“. Porada podle nich pozná, co dnes zkontrolovat. Den je den firmy.
 * Jen složka firmy (`company_wide`).
 */
final readonly class YesterdayDecisions implements OpenItemSource
{
    public const string NAME = 'yesterday_decisions';

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if (! isset($focus['company_wide'])) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $yesterday = $timezone->localDate($now)->previous();

        $rows = DB::table('assistant_decisions')
            ->where('local_date', (string) $yesterday)
            ->whereIn('kind', ['silent', 'revisit'])
            ->orderBy('created_at')->orderBy('id')
            ->limit($limit)
            ->get(['subject_type', 'subject_id', 'kind', 'reason', 'note', 'revisit_at']);

        return array_values($rows->map(fn (object $decision) => [
            'subject_type' => $decision->subject_type,
            'subject_id' => $decision->subject_id,
            'kind' => $decision->kind,
            'reason' => $decision->reason,
            ...($decision->note === null ? [] : ['note' => $decision->note]),
            ...($decision->revisit_at === null ? [] : ['look_again_at' => IsoTimeRange::instantIn(CarbonImmutable::parse((string) $decision->revisit_at), $timezone)]),
        ])->all());
    }
}
