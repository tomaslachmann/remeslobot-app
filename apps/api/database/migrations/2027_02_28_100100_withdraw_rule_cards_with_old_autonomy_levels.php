<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\WithdrawProposal;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Karty s návrhem dohody o samostatnosti na úrovni, kterou kód po převodu nezná (`do_and_tell`, `alone`; #2537), které
 * při převodu čekají na řemeslníka. Obsah karty je podepsaný otiskem, převést nejde, a po schválení by skončila
 * „Schváleno, ale nešlo to“. Zakladatel 27. 12. 2026: „Stáhnout při převodu (Recommended)“; Bára dohodu navrhne znovu,
 * až o ní příště padne řeč.
 *
 * Stahuje je táž akce jako každou kartu, která pozbyla smyslu ({@see WithdrawProposal}, důvod „stáhl systém“), ať má
 * Bára fakt o stažení v rozhovoru a karta zmizí všude stejně. Akce běží ve vlastní transakci na spojení aplikace,
 * proto migrace transakci nedrží; opakované spuštění už čekající kartu nenajde.
 *
 * Migrace, ne příkaz při nasazení (review #2562, kolo 1): nasazení žádný krok pro jednorázové příkazy nemá a příkaz, který
 * se nespustí, by karty nechal čekat. Na databázi bez takové karty migrace nedělá nic, takže na pozdější podobě
 * `WithdrawProposal` závisí jen tam, kde karta opravdu čeká, a změnu, kvůli které by ji akce odmítla, ohlásí pádem.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** Důvod, kterým akce odmítne kartu, která už nečeká (`Decisions::withdraw()`). */
    private const string DECIDED_MEANWHILE = 'already_decided';

    public function up(): void
    {
        foreach ($this->waiting() as $card) {
            $result = app(Actions::class)->run(Actor::assistant($card->company_id), new WithdrawProposal($card->id), "two_autonomy_levels:withdraw:{$card->id}");
            // Kartu, kterou mezi čtením a stažením někdo rozhodl, není proč stahovat. Jiné odmítnutí převod zastaví: karta by
            // čekala dál a migrace by se zapsala jako hotová (review #2562 L5). Další běh stáhne, co ještě čeká.
            if (! $result->ok() && $result->rejectionCode('') !== self::DECIDED_MEANWHILE) {
                throw new RuntimeException("Kartu {$card->id} s návrhem dohody na staré úrovni se nepodařilo stáhnout: {$result->reason}");
            }
        }
    }

    /**
     * Čekající karty napříč firmami. Vynucené RLS by vlastníkovi tabulky bez firmy v kontextu neukázalo žádný řádek,
     * proto se na dobu jednoho čtení vypne.
     *
     * @return list<object{id: string, company_id: string}>
     */
    private function waiting(): array
    {
        /** @var list<object{id: string, company_id: string}> */
        return DB::transaction(function (): array {
            DB::statement('alter table proposals no force row level security');
            /** @var list<object{id: string, company_id: string}> $cards */
            $cards = DB::select(<<<'SQL'
                select id, company_id from proposals
                where status = 'pending' and payload->'command'->>'type' = 'agree_rule'
                    and payload->'command'->'input'->>'kind' = 'autonomy'
                    and payload->'command'->'input'->'params'->>'level' in ('do_and_tell', 'alone')
                order by created_at
                SQL);
            DB::statement('alter table proposals force row level security');

            return $cards;
        });
    }
};
