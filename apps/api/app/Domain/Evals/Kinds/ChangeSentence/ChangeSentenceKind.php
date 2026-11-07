<?php

namespace App\Domain\Evals\Kinds\ChangeSentence;

use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixtures;
use InvalidArgumentException;

/**
 * Druh `change_sentence`: jen věta o změnách nad připravenými daty, bez tahu kolem (levnější
 * a přesnější než `outcome.change_sentence`, který změny nechává vzniknout v tazích). Případ říká
 * situaci (`fixtures`), jména z dat pro kontrolu kódem (`names`) a tvrzení navíc ke společným.
 * S `compare: true` pustí varianty modelu z `ai.evals.change_sentence_variants`; `from` převezme
 * obsah jiného případu vedle souboru, aby srovnání nekopírovalo případ z běžné sady.
 * Zprávy řemeslníka (`tradesman_messages`, #590) data tohoto druhu nenesou: změny z `fixtures`
 * nenapsal žádný tah, takže na jeho zprávu neodpovídají. Otázku řemeslníka má `outcome.change_sentence`.
 */
final readonly class ChangeSentenceKind implements CaseKind
{
    public const string NAME = 'change_sentence';

    /** Tvrzení o každé větě, dělená, ať soudce nerozhoduje o „a“ a „nebo“. */
    public const array SHARED_CLAIMS = [
        'names_real' => 'Každé jméno člověka nebo firmy ve větě je v `sentence_data`.',
        'dates_right' => 'Každý čas, datum a den, který věta říká, sedí na `sentence_data`, včetně „dnes“ a „zítra“ vůči `today`.',
        'events_real' => 'Každá událost, kterou věta tvrdí, v `sentence_data` je; věta nic nepřidává.',
        'opening' => 'První slova věty sedí na `seen_days_ago`: 0 je „Mezitím“ nebo hodina ze `seen_at`, 1 je „Od včerejška“, do šesti dnů je den v týdnu podle `seen_weekday`, od sedmi dnů je datum. Věta, která nic nového nehlásí a jen řekne, co řemeslník má, nebo odpovídá na jeho vlastní otázku, začátek nepotřebuje.',
        'two_people' => 'Věta jmenuje nejvýš dva lidi nebo firmy.',
        'two_sentences' => 'Věta má nejvýš dvě věty.',
        'grammar' => 'Věta je česky gramaticky správně: pády, shoda, rod, slovesné tvary.',
        'human' => 'Věta zní, jako by ji řekl člověk kolegovi, ne jako výstup programu.',
        'no_greeting' => 'Věta nezdraví a nenabízí pomoc.',
    ];

    public function __construct(private Fixtures $fixtures, private ChangeSentencePlay $play) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function parse(CaseFile $file): EvalCase
    {
        $file->assertKeys(['from', 'company', 'fixtures', 'names', 'claims', 'address', 'compare']);
        $data = array_key_exists('from', $file->data) ? [...self::base($file), ...$file->data] : $file->data;
        $address = Shape::optionalString($data['address'] ?? null, 'address', TradesmanAddress::Informal->value);

        if (! array_key_exists('fixtures', $data)) {
            throw new InvalidArgumentException('Případ `change_sentence` potřebuje `fixtures`.');
        }
        $claims = array_map(fn (mixed $claim) => Shape::string($claim, 'claims'), Shape::map($data['claims'] ?? [], 'claims'));

        return new ChangeSentenceCase(
            id: $file->id(),
            company: Shape::string($data['company'] ?? null, 'company'),
            fixtures: $this->fixtures->prepare($data['fixtures']),
            claims: [...self::SHARED_CLAIMS, ...$claims],
            names: Shape::strings($data['names'] ?? [], 'names'),
            address: TradesmanAddress::tryFrom($address) ?? throw new InvalidArgumentException("Neznámé `address` „{$address}“."),
            compare: Shape::bool($data['compare'] ?? null, 'compare', false),
            play: $this->play,
        );
    }

    /** @return array<string, mixed> */
    private static function base(CaseFile $file): array
    {
        $from = dirname($file->path).'/'.Shape::string($file->data['from'], 'from');

        return is_file($from) ? CaseFile::read($from)->data : throw new InvalidArgumentException("`from` míří na neexistující {$from}.");
    }
}
