<?php

namespace App\Domain\Users\Erasure;

use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Files\CompanyFolder;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Domain\Users\Erasure\FollowUps\ErasureFollowUps;
use App\Support\Logging\ThrottledAlert;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Výmaz účtů po ochranné lhůtě ({@see AccountDeletion}, #1627, ADR 0040): uživatel a jeho firma, ve které nikdo další
 * není, i s doklady a soubory. Na rozdíl od výmazu člověka po firmě nezbyde kostra, proto nejde po krocích domén:
 * databázi smaže jednou transakcí funkce `erase_account`, která si tabulky najde sama. Firma, ve které je ještě někdo
 * další, zůstává i se soubory; zmizí z ní řádky s ID člena, jeho členství nebo diktátu a z členství zbyde kostra bez údajů.
 * Poslední e-mail odejde až po výmazu ({@see ErasureFollowUps}).
 *
 * Zůstane záznam o výmazu (`account_erasures`), jen ID a časy: podle něj se domažou soubory a výmaz se zopakuje po
 * obnově ze zálohy. Selhání u jednoho účtu ostatní nezastaví, ohlásí se provozu a příští běh ho zkusí znovu.
 *
 * TODO(#1627): u přihlášení přes Apple zrušit i token u Applu.
 * TODO(#582): dalším člověkem je i pozvaný, který pozvání ještě nepřijal; firma pak zůstane bez aktivního člena.
 * TODO(#582): ve firmě, která běží dál, smazat i texty odešlého člena ve vstupech příkazů, návrzích a tazích.
 * TODO(#582): termíny odešlého člena ukázat kolegovi v kalendáři a dovolit mu je přesunout; dnes je drží jen databáze.
 * TODO(#322): se skutečnou platební bránou zrušit napřed předplatné u ní; dnes je jen zkušební.
 * TODO(#1639): uvolnit číslo Báry přidělené firmě; dnes je v konfiguraci a odebírá ho obsluha.
 */
final readonly class AccountErasure
{
    /** Export nebo PDF, které se při výmazu právě skládaly, dopíšou soubor až po něm: složky se do té doby mažou znovu. */
    private const int FILES_SETTLE_HOURS = 1;

    private const int ALERT_SECONDS = 3600;

    /** Kolik času má po obnově databáze uživatel, jehož zrušenou žádost záloha vrátila, aby účet obnovil znovu. */
    private const int RESTORED_GRACE_DAYS = 7;

    public function __construct(private CompanyFolder $files, private ArchiveStore $exports, private ErasureFollowUps $followUps) {}

    /** @return array{erased: int, failed: int} */
    public function run(): array
    {
        $due = self::db()->table('account_deletions')->where('erase_at', '<=', CarbonImmutable::now())->orderBy('erase_at')->pluck('user_id')->all();
        $erased = $failed = 0;
        foreach ($due as $userId) {
            assert(is_string($userId));
            try {
                $erased += self::erase($userId, repeating: false) ? 1 : 0;
            } catch (Throwable $error) {
                self::failed($error, 'Účet po ochranné lhůtě nejde smazat, zkouší se dál.', $userId);
                $failed++;
            }
        }

        return ['erased' => $erased, 'failed' => $failed + $this->eraseFiles() + $this->followUps->run()];
    }

    /**
     * Po obnově databáze nebo disku souborů, dokud stojí plánovač. Žádost v záloze mohl uživatel mezitím zrušit a databáze
     * o tom neví, proto se žádný účet nesmaže dřív než za {@see self::RESTORED_GRACE_DAYS} dní. Starší disk mohl vrátit
     * soubory už vymazaných firem, proto se jejich složky smažou znovu. Co záloha vrátila z kroků po výmazu, je staré.
     */
    public function afterRestore(): void
    {
        $earliest = CarbonImmutable::now()->addDays(self::RESTORED_GRACE_DAYS);
        self::db()->table('account_deletions')->where('erase_at', '<', $earliest)->update(['erase_at' => $earliest]);
        self::db()->table('account_erasures')->update(['files_erased_at' => null]);
        $this->followUps->forget();
    }

    /**
     * Zopakuje výmaz účtu, který vrátila obnova ze zálohy; na lhůtu ani žádost se neptá, výmaz už jednou proběhl.
     *
     * @param  list<string>  $erasedCompanies  firmy, které výmazy účtů už smazaly; jiná firma zůstane, i když v ní po
     *                                         obnově nikdo další není (záloha může být starší než její další člen)
     */
    public function repeat(string $userId, array $erasedCompanies): bool
    {
        return self::erase($userId, repeating: true, erasedCompanies: $erasedCompanies);
    }

    /**
     * ID všech vymazaných účtů, časy výmazu a ID firem, které zmizely s nimi (pole JSON).
     *
     * @return list<object{account_id: string, erased_at: string, company_ids: string}>
     */
    public static function all(): array
    {
        /** @var list<object{account_id: string, erased_at: string, company_ids: string}> $rows */
        $rows = self::db()->select('select account_id, erased_at, to_json(company_ids) as company_ids from account_erasures order by erased_at, account_id');

        return $rows;
    }

    /**
     * Které z účtů `$userIds` v databázi (zase) jsou.
     *
     * @param  list<string>  $userIds
     * @return list<string>
     */
    public static function present(array $userIds): array
    {
        /** @var list<string> $present */
        $present = self::db()->table('users')->whereIn('id', $userIds)->orderBy('id')->pluck('id')->all();

        return $present;
    }

    /** @param  list<string>  $erasedCompanies */
    private static function erase(string $userId, bool $repeating, array $erasedCompanies = []): bool
    {
        return self::db()->scalar('select public.erase_account(?, ?, ?::boolean, ?::uuid[])', [
            $userId, CarbonImmutable::now(), $repeating, '{'.implode(',', $erasedCompanies).'}',
        ]) === true;
    }

    /** Smaže složky vymazaných firem na disku. Vrátí, u kolika to nešlo; ty zkusí příští běh. */
    private function eraseFiles(): int
    {
        /** @var list<object{account_id: string, company_id: string}> $pending */
        $pending = self::db()->select('select account_id, company_id from account_erasures cross join unnest(company_ids) as company_id where files_erased_at is null');
        $failed = [];
        foreach ($pending as $row) {
            try {
                $this->files->erase($row->company_id);
                $this->exports->eraseCompany($row->company_id);
            } catch (Throwable $error) {
                self::failed($error, 'Soubory firmy vymazaného účtu nejde smazat, zkouší se dál.', $row->account_id);
                $failed[] = $row->account_id;
            }
        }
        $now = CarbonImmutable::now();
        self::db()->table('account_erasures')->whereNull('files_erased_at')->whereNotIn('account_id', $failed)
            ->where('erased_at', '<=', $now->subHours(self::FILES_SETTLE_HOURS))->update(['files_erased_at' => $now]);

        return count($failed);
    }

    private static function failed(Throwable $error, string $message, string $userId): void
    {
        if (ThrottledAlert::critical("account-erasure-alert:{$userId}", self::ALERT_SECONDS, $message, ['user_id' => $userId])) {
            report($error);
        }
    }

    /** Účty napříč uživateli vidí a výmaz smí spustit jen retenční role. */
    private static function db(): Connection
    {
        return DB::connection(Connections::RETENTION);
    }
}
