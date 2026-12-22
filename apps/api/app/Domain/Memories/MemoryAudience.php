<?php

namespace App\Domain\Memories;

use App\Domain\Company\CompanyRoles;
use App\Domain\Company\Membership;
use Closure;
use Illuminate\Database\Eloquent\Builder;

/**
 * Posluchač paměti (CONTEXT: Paměť; návrh vybavování v #285): před kým Bára mluví, a tedy co si
 * před ním smí vybavit. Každý posluchač nese svou hranici sám; co Bára drží, pro něj čte jen
 * {@see HeldMemories}, takže viditelnost paměti je napsaná jen tady.
 *
 * Paměť o řemeslníkovi patří jednomu členovi firmy a slyší ji jen on (zakladatel 10. 11. 2026:
 * „Ano, jen on sám“): vlastník ani kolega ne, zákazník nikdy.
 *
 * Paměť o penězích (`about_money`, označí ji model při zápisu) slyší jen vlastník firmy (zakladatel
 * 10. 11. 2026, #975: „Peníze v paměti jen majiteli (Recommended)“), stejně jako finance jinde
 * ({@see CompanyRoles::ownerActs()}). Hlídá to {@see hears()} pro každého posluchače: kdo
 * vlastníkem není nebo za žádného člena nejde (firma, zákazník, nikdo), paměť o penězích
 * nedostane. Roli čte až při čtení paměti, takže platí dnešní role, ne ta z doby zápisu.
 */
final readonly class MemoryAudience
{
    /** Původ, se kterým paměť smí zaznít před zákazníkem: řekl ji řemeslník, nebo ji potvrdil. */
    private const array BEFORE_CUSTOMER = [MemoryOrigin::Said->value, MemoryOrigin::FromCustomer->value];

    /**
     * @param  Closure(Builder<Memory>): Builder<Memory>  $boundary
     * @param  (Closure(): bool)|null  $hearsMoney
     */
    private function __construct(
        private Closure $boundary,
        /** Člen firmy, před kterým Bára mluví; `null`, když posluchač členem firmy není. */
        public ?string $memberId = null,
        /** Zákazník, před kterým Bára mluví; `null`, když posluchač známým zákazníkem není. */
        private ?string $customerId = null,
        /** Slyší posluchač paměť o penězích? `null`: nikdy. */
        private ?Closure $hearsMoney = null,
    ) {}

    /**
     * Člen firmy `$userId`: paměť firmy a z pamětí o řemeslníkovi jen ta o něm; paměť o penězích
     * jen jako vlastník firmy.
     */
    public static function member(string $userId): self
    {
        return new self(static fn (Builder $memories): Builder => $memories->where(
            static fn (Builder $heard) => $heard->where('subject_type', '!=', MemorySubject::Tradesman->value)->orWhere('user_id', $userId),
        ), $userId, hearsMoney: static fn (): bool => CompanyRoles::isOwner($userId));
    }

    /** Firma bez konkrétního člena: paměť firmy, o žádném řemeslníkovi nic a o penězích nic. */
    public static function firm(): self
    {
        return new self(static fn (Builder $memories): Builder => $memories->where('subject_type', '!=', MemorySubject::Tradesman->value));
    }

    /**
     * Všichni členové firmy naráz (export dat, #1621: archiv si stáhne kterýkoli z nich). Paměť o řemeslníkovi jen ve
     * firmě s jediným členem, a jen ta o něm: u víc členů by ji slyšel i kolega. Peníze ano, každý člen je vlastník.
     * TODO(#596): až budou role, peníze jen tomu, kdo je smí vidět.
     */
    public static function everyMember(): self
    {
        return new self(static function (Builder $memories): Builder {
            $members = Membership::activeUserIds();
            $only = count($members) === 1 ? $members[0] : null;

            return $memories->where(static function (Builder $heard) use ($only): void {
                $heard->where('subject_type', '!=', MemorySubject::Tradesman->value);
                if ($only !== null) {
                    $heard->orWhere('user_id', $only);
                }
            });
        }, hearsMoney: static fn (): bool => true);
    }

    /**
     * Zákazník `$personId`: jen fakta o něm a o jeho zakázkách, která řemeslník řekl nebo
     * potvrdil. Co si Bára všimla sama nebo ví ze seznámení, před zákazníkem nezazní (zakladatel
     * 10. 11. 2026: „Až po potvrzení“), stejně jako zvyky řemeslníka a paměť bez vazby.
     * Zákazník, o kterém se neví, kdo je (`null`: skryté číslo, místnost bez člověka), neslyší nic.
     * O zakázkách `$withheldJobIds` neslyší nic, ani když se paměť týká i jeho: čekají na kontrolu
     * řemeslníka a Bára na ně u zákazníka nenaváže (#738).
     *
     * @param  list<string>  $withheldJobIds
     */
    public static function customer(?string $personId, array $withheldJobIds = []): self
    {
        if ($personId === null) {
            return self::none();
        }

        return new self(static fn (Builder $memories): Builder => $memories
            ->where('kind', MemoryKind::Fact->value)
            ->whereIn('origin', self::BEFORE_CUSTOMER)
            ->where(static fn (Builder $about) => $about
                ->where('person_id', $personId)
                ->orWhereHas('job', static fn (Builder $jobs) => $jobs->where('customer_person_id', $personId)))
            ->where(static fn (Builder $job) => $job->whereNull('job_id')->orWhereNotIn('job_id', $withheldJobIds)), customerId: $personId);
    }

    /**
     * Patří to, co má Bára před posluchačem v hlavě pořád, k tomuto rozhovoru? U zákazníka ano: je
     * to jiné v každém rozhovoru a nese to subjekt tahu. Ostatním to stojí ve stabilním prefixu.
     */
    public function heldInConversation(): bool
    {
        return $this->customerId !== null;
    }

    /** Smí Bára před posluchačem jmenovat, kdo z firmy jí to řekl? Před zákazníkem ne. */
    public function namesAuthors(): bool
    {
        return $this->customerId === null;
    }

    /** Je člověk `$personId` ten zákazník, před kterým Bára mluví? */
    public function isAboutListener(?string $personId): bool
    {
        return $this->customerId !== null && $personId === $this->customerId;
    }

    /** Nikdo: žádná paměť. */
    public static function none(): self
    {
        return new self(static fn (Builder $memories): Builder => $memories->whereRaw('false'));
    }

    /**
     * Zúží paměti na ty, které posluchač smí slyšet. Volá jen {@see HeldMemories}, ve firmě
     * z `CompanyContext::run()`, takže i role vlastníka se čte v ní.
     *
     * @param  Builder<Memory>  $memories
     * @return Builder<Memory>
     */
    public function hears(Builder $memories): Builder
    {
        $heard = ($this->boundary)($memories);

        return $this->hearsMoney !== null && ($this->hearsMoney)() ? $heard : $heard->where('about_money', false);
    }
}
