<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Script\ScriptContent;

/**
 * Společný základ tvrzení o tom, co řekl řemeslník a tenhle tah to má předat (#731, #830). Co v jeho slovech
 * je, posoudí kontrolní volání proti faktu {@see ClaimCheck::TRADESMAN_WORDS}; tah, který ten podklad nedostal (žádná
 * odpovězená karta subjektu, #1989), oporu nemá (hlídá `CheckedText`). Modul říká jen jméno, popis pro model a třídu rizika, kterou nese.
 */
abstract readonly class RelayedWordsClaim implements ClaimKind
{
    /**
     * Odkud slova řemeslníka jsou, společné popisům obou druhů (#1989): podklad dostane kontrola z každé odpovězené karty
     * subjektu, nejen v navazujícím tahu. Zakladatel 13. 12. 2026: cenu, kterou řemeslník pro toho zákazníka sám řekl
     * v odpovědi na kartu, Bára „zopakuje sama (Doporučeno)“; platí jeho pozdější slovo, když ji změnil.
     */
    protected const string WHENCE = 'z odpovědi ve vstupu from tradesman_answer, nebo z jeho dřívější odpovědi na tvou kartu, kterou znáš (třeba z tvé dřívější zprávy zákazníkovi). Když to později změnil, platí pozdější.';

    /** Kdy Bára tvrzení dá; dostane to model v popisu druhu. */
    abstract protected function description(): string;

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [$this->name()], 'description' => $this->description()],
        ]);
    }

    public function support(array $claim, ScriptContent $script): array
    {
        return ['rests_on' => ClaimCheck::TRADESMAN_WORDS];
    }

    /** Fráze nemá: částku ani čas tu nezná kód, řekl je řemeslník a Bára je předá slovy. */
    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }

    public function riskType(): string
    {
        return static::class;
    }

    /**
     * Pole, které kód zapíše k podkladu jeho slov, když Bára tohle tvrzení přiložila (`CheckedText`): co kód ví, kontrola
     * nehledá a posuzuje jen, jestli to řemeslník řekl (#1819, zakladatel 24. 12. 2026 k omylu kontroly, která přiložené
     * tvrzení nenašla: „Ano, obě v tomto PR (Doporučeno)“). `null` = tvrzení nic nehlídá a jeho slova to dokládají sama.
     *
     * TODO(#1819): `relayed_terms` pole nemá, kontrola ho neposuzuje a třída je volná, takže nehlídá nic; odebrat ho zvlášť.
     */
    public function marker(): ?string
    {
        return null;
    }

    /** Bez slov řemeslníka v podkladech je to omyl modelu: dostane další pokus a odpoví bez tvrzení. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }
}
