<?php

namespace App\Domain\Rules\Book;

use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\Scopes\ScopeTypes;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * Čtecí model oddílu Dohody v Šuplíku (#262): všechny dohody firmy, které teď platí, každá s větou, původem, rozsahem
 * a začátkem platnosti, od nejnovější. Vynucené (kód je drží) a volné (věty, kterými se Bára řídí) rozliší druh.
 * Ukončené a nahrazené verze v něm nejsou. Čte ve firmě z kontextu (RLS).
 *
 * TODO(#295): oddíl Dohody v Šuplíku (API v kontraktu a obrazovka) ho ukáže; vypínač je ukončení verze, které
 * zavře její `valid_during`. „Čeká na tvoje ano“ jsou čekající návrhy dohod (`agree_rule`, #261, z porady #193).
 */
final readonly class RuleBook
{
    public function __construct(private RuleKinds $kinds, private ScopeTypes $scopes) {}

    /** @return list<RuleBookEntry> */
    public function entries(): array
    {
        /** @var list<object{rule_id: string, id: string, kind: string, canonical_sentence: string, origin: string, scope_type: string, scope_id: string, valid_from: string}> $rows */
        $rows = DB::select(<<<'SQL'
            select v.rule_id, v.id, v.kind, v.canonical_sentence, v.origin, v.scope_type, v.scope_id,
                   to_char(lower(v.valid_during) at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US') as valid_from
            from rule_versions v
            join rules r on r.company_id = v.company_id and r.id = v.rule_id
            where r.state = ? and v.valid_during @> ?::timestamptz
            order by lower(v.valid_during) desc, v.id desc
            SQL, [RuleState::Active->value, CarbonImmutable::now()->toIso8601ZuluString('microsecond')]);

        return array_map(fn (object $row) => new RuleBookEntry(
            $row->rule_id,
            $row->id,
            $row->kind,
            $this->kinds->get($row->kind)->enforced(),
            $row->canonical_sentence,
            RuleOrigin::from($row->origin),
            $row->scope_type,
            $row->scope_id,
            $this->scopes->get($row->scope_type)->label($row->scope_id),
            CarbonImmutable::createFromFormat('Y-m-d\\TH:i:s.u', $row->valid_from, 'UTC')
                ?? throw new UnexpectedValueException("Začátek platnosti {$row->valid_from} nemá tvar."),
        ), $rows);
    }
}
