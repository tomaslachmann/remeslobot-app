<?php

namespace App\Domain\Dictation;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\CallTimeout;
use App\Support\Locks\SharedLocks;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;

/**
 * Zámek diktátu: okna jednoho diktátu i jeho konec se zpracují sériově (návrh §3.1, M3), takže
 * model nikdy nedostane starší blok, než po předchozím okně, a okno, které přijde za novějším,
 * se pozná podle `seq`. Zámek je ve sdílené databázové cache ({@see SharedLocks}), aby platil
 * napříč procesy API.
 *
 * Okno, které zámek nedostane, počká, až doběhne předchozí; když nedoběhne do `$wait` sekund,
 * je to odmítnutí `dictation_busy` a gateway okno pošle znovu. Zámek vyprší po {@see ttl()}
 * sekundách, aby po pádu procesu diktát nezůstal zamčený. Kdyby přesto vypršel uprostřed práce,
 * zápis okna i konce ověří, že se diktát mezitím nezměnil (`RecordWindow`, `FinishDictation`).
 */
final readonly class DictationLock
{
    /** Kolik volání modelu nejvýš běží pod jedním zámkem (finální průchod: Router a druh věty). */
    public const int CALLS = 2;

    /** Rezerva na zápisy kolem volání modelu, v sekundách (moje volba). */
    public const int RESERVE = 30;

    /** Jak dlouho čeká okno na předchozí (moje volba). */
    public const int WAIT = 15;

    public function __construct(private int $wait = self::WAIT) {}

    /** Jak dlouho drží zámek nejvýš jedno okno nebo konec: timeout volání × počet volání + rezerva. */
    public static function ttl(): int
    {
        return CallTimeout::seconds() * self::CALLS + self::RESERVE;
    }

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
        try {
            return SharedLocks::lock(self::key($companyId, $dictationId), self::ttl())->block($this->wait, $work);
        } catch (LockTimeoutException) {
            throw new Rejection('dictation_busy', 'Předchozí okno diktátu ještě běží.');
        }
    }

    public static function key(string $companyId, string $dictationId): string
    {
        return "dictation:{$companyId}:{$dictationId}";
    }
}
