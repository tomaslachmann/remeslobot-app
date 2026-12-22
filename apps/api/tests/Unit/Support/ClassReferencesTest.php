<?php

use Tests\Support\Arch\ClassReferences;

/*
 * Překlad jmen tříd z tokenů (#538): architektonické kontroly variant musí vidět i relativní
 * jméno, alias a skupinový import, a rozlišit `::NAME` jako hodnotu od větvení podle druhu.
 */

/**
 * @return list<string> `třída: způsob použití`
 */
function classReferences(string $body): array
{
    $code = "<?php\n\nnamespace App\\Domain\\Rooms;\n\n{$body}\n";

    return array_map(fn (array $reference) => "{$reference['class']}: {$reference['use']}", ClassReferences::in($code));
}

it('přeloží relativní, plné i importované jméno a alias', function () {
    expect(classReferences(<<<'PHP'
        use App\Domain\Ai\Internal\Transport;
        use App\Domain\Rules\Kinds\Tone\ToneKind as Tone;

        return [new Fake\FakeDriver, Transport\Anthropic\AnthropicDriver::class, \App\Domain\People\Person::find(1), namespace\Channels::class, $x instanceof Tone];
        PHP))->toBe([
        'App\Domain\Ai\Internal\Transport: imported',
        'App\Domain\Rules\Kinds\Tone\ToneKind: imported',
        'App\Domain\Rooms\Fake\FakeDriver: used',
        'App\Domain\Ai\Internal\Transport\Anthropic\AnthropicDriver: used',
        'App\Domain\People\Person: used',
        'App\Domain\Rooms\Channels: used',
        'App\Domain\Rules\Kinds\Tone\ToneKind: used',
    ]);
});

it('rozepíše skupinový import a importy funkcí a konstant vynechá', function () {
    expect(classReferences(<<<'PHP'
        use App\Domain\Rules\Kinds\{Tone\ToneKind, Autonomy\AutonomyKind as Autonomy};
        use function App\Support\helper;
        use const App\Support\LIMIT;
        PHP))->toBe([
        'App\Domain\Rules\Kinds\Tone\ToneKind: imported',
        'App\Domain\Rules\Kinds\Autonomy\AutonomyKind: imported',
    ]);
});

it('rozliší jméno varianty jako hodnotu od větvení podle druhu', function (string $code, string $use) {
    expect(classReferences("use App\\Domain\\Rules\\Kinds\\Tone\\ToneKind;\n\n{$code}"))
        ->toContain("App\\Domain\\Rules\\Kinds\\Tone\\ToneKind: {$use}");
})->with([
    'hodnota' => ['return $rules->of(ToneKind::NAME);', ClassReferences::NAME],
    'hodnota v poli' => ["return ['kind' => ToneKind::NAME];", ClassReferences::NAME],
    'porovnání zprava' => ['return $kind === ToneKind::NAME;', ClassReferences::COMPARED],
    'porovnání zleva' => ['return ToneKind::NAME !== $kind;', ClassReferences::COMPARED],
    'rameno match' => ['return match ($kind) { ToneKind::NAME => 1, default => 2 };', ClassReferences::COMPARED],
    'výčet v rameni match' => ['return match ($kind) { ToneKind::NAME, Other::NAME => 1, default => 2 };', ClassReferences::COMPARED],
    'case' => ['switch ($kind) { case ToneKind::NAME: return 1; }', ClassReferences::COMPARED],
    'klíč pole' => ['return [ToneKind::NAME => 1][$kind];', ClassReferences::COMPARED],
    'in_array' => ['return in_array($kind, [ToneKind::NAME], true);', ClassReferences::COMPARED],
    'array_search s druhým prvkem' => ['return \\array_search($kind, [Other::NAME, ToneKind::NAME]);', ClassReferences::COMPARED],
    'volání uvnitř in_array' => ['return in_array($rules->of(ToneKind::NAME), $all, true);', ClassReferences::NAME],
    'typ konstanty třídy' => ['class Sample { public const ToneKind DEFAULT = null; }', ClassReferences::USED],
    'řetězec s plným jménem třídy' => ["return app('App\\Domain\\Rules\\Kinds\\Tone\\ToneKind');", ClassReferences::USED],
    'jiná konstanta' => ['return ToneKind::LABEL;', ClassReferences::USED],
]);

it('pozná implements a extends; komentář, text v řetězci, člen objektu a use uzávěru odkazem nejsou', function () {
    expect(classReferences(<<<'PHP'
        use App\Domain\Actions\Risk\Free\Free;

        /** {@see Missing} */
        final class Sample extends Base implements Free
        {
            use Trait\Shared;

            public function run(): string
            {
                $run = function () use ($x) { return $this->Hidden->Other(); };

                return 'Text o App\Domain\Rooms\Text';
            }
        }
        PHP))->toBe([
        'App\Domain\Actions\Risk\Free\Free: imported',
        'App\Domain\Rooms\Sample: used',
        'App\Domain\Rooms\Base: declared',
        'App\Domain\Actions\Risk\Free\Free: declared',
        'App\Domain\Rooms\Trait\Shared: used',
        'App\Domain\Rooms\string: used',
    ]);
});

it('případ enumu a jméno konstanty nejsou odkaz na stejnojmennou importovanou třídu', function () {
    expect(classReferences(<<<'PHP'
        use App\Domain\People\Identifiers\Phone\Phone;

        enum Channel: string
        {
            case Phone = 'phone';
            public const Phone = 'x';
        }

        enum Way { case Phone; }
        PHP))->not->toContain('App\Domain\People\Identifiers\Phone\Phone: used');
});
