<?php

namespace App\Domain\Proposals\Internal;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\DeferFollowUp;
use App\Domain\Proposals\Actions\FollowUpProposal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Provede navazující kroky návrhů, na které přišla řada, napříč firmami (plánovač každou
 * minutu). Místa najde úzká funkce `proposal_follow_ups_due`, každý návrh se mění v akci
 * jeho firmy. Selhání jednoho návrhu zapíše a další pokus odloží ({@see DeferFollowUp}); nahlásí
 * jen první selhání v řadě, jako konzumenti logu, a pokračuje dalším návrhem.
 */
final class FollowUpCommand extends Command
{
    protected $signature = 'proposals:follow-up {--limit=500 : Kolik návrhů nejvýš zpracovat}';

    protected $description = 'Připomene otázky a nabídne zrušení schválení, na které nikdo neodpověděl';

    public function handle(Actions $actions): int
    {
        /** @var list<object{company_id: string, id: string, follow_up: string}> $due */
        $due = DB::select('select company_id, id, follow_up from proposal_follow_ups_due(?, ?)', [now(), (int) $this->option('limit')]);
        $applied = 0;

        foreach ($due as $row) {
            [$companyId, $proposalId, $followUp] = [(string) $row->company_id, (string) $row->id, (string) $row->follow_up];

            try {
                $result = $actions->run(Actor::system($companyId), new FollowUpProposal($proposalId), "proposal:{$proposalId}:follow_up:{$followUp}");
                $applied += $result->ok() && $result->data['applied'] !== null ? 1 : 0;
            } catch (Throwable $e) {
                $this->failed($actions, $companyId, $proposalId, $e);
            }
        }

        $this->info("Navazující kroky: {$applied} z ".count($due).'.');

        return self::SUCCESS;
    }

    private function failed(Actions $actions, string $companyId, string $proposalId, Throwable $e): void
    {
        try {
            // 0 = návrh mezitím někdo rozhodl a nic se neodložilo: výjimka se nahlásí vždy.
            $first = in_array($actions->run(Actor::system($companyId), new DeferFollowUp($proposalId))->data['failures'] ?? 0, [0, 1], true);
        } catch (Throwable $notRecorded) {
            report($notRecorded);
            $first = true;
        }

        if ($first) {
            report($e);
        }
    }
}
