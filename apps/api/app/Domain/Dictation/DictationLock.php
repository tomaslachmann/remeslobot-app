<?php

namespace App\Domain\Dictation;

use App\Domain\Actions\Rejection;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use LogicException;

/**
 * Zámek diktátu: okna jednoho diktátu i jeho konec se zpracují sériově (návrh §3.1, M3), takže
 * model nikdy nedostane starší blok, než po předchozím okně, a okno, které přijde za novějším,
 * se pozná podle `seq`. Zámek je ve sdílené databázové cache (`cache.lock_store`) jako zámek
 * tahu, aby platil napříč procesy API.
 *
 * Okno, které zámek nedostane, počká, až doběhne předchozí; když nedoběhne do `$wait` sekund,
 * je to odmítnutí `dictation_busy` a gateway okno pošle znovu. Zámek vyprší po {@see self::TTL}
 * sekundách, aby po pádu procesu diktát nezůstal zamčený.
 */
final readonly class DictationLock
{
    /** Jak dlouho drží zámek nejvýš jedno okno (volání modelu i zápis), než vyprší (moje volba). */
    public const int TTL = 60;

    /** Jak dlouho čeká okno na předchozí (moje volba). */
    public const int WAIT = 15;

    public function __construct(private int $wait = self::WAIT) {}

    /**
     * Provede `$work` pod zámkem diktátu.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @throws Rejection `dictation_busy`, když předchozí okno nedoběhlo včas
     *
     * @param-immediately-invoked-callable $work
     */
    public function hold(string $companyId, string $dictationId, Closure $work): mixed
    {
        $store = Cache::store(config()->string('cache.lock_store'))->getStore();
        $lock = $store instanceof LockProvider
            ? $store->lock("dictation:{$companyId}:{$dictationId}", self::TTL)
            : throw new LogicException('Úložiště zámků (cache.lock_store) zámky neumí.');

        try {
            return $lock->block($this->wait, $work);
        } catch (LockTimeoutException) {
            throw new Rejection('dictation_busy', 'Předchozí okno diktátu ještě běží.');
        }
    }
}
