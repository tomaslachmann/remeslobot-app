<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Company;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\Memory;
use App\Support\Search\TextMatch;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Paměť: zápis, oprava a zapomenutí (#284, návrh §4.1–4.4). Bára si pamatuje s původem a ke
 * komu to patří; oprava je nová paměť a stará přestane platit; „tohle zapomeň“ je skutečné:
 * text nezůstane v paměti, v hledání ani ve vstupu příkazu a v událostech nebyl nikdy.
 */

/**
 * Paměti firmy, které najde hledání v textu ({@see TextMatch}), jako seznam ID.
 *
 * @return list<string>
 */
function memoriesMatching(Company $company, string $query): array
{
    return CompanyContext::run($company->id, fn () => TextMatch::apply(Memory::query(), ['text'], $query)->pluck('id')->all());
}

it('„klíče jsou pod rohožkou“ u Svobody: paměť patří k jeho zakázce, s původem', function () {
    $a = Companies::create('Hájek podlahy');
    $job = Jobs::create($a, People::create($a, 'Petr Svoboda', '777123456'), 'Koupelna Svoboda');

    $result = Memories::remember($a, '  Klíče jsou pod rohožkou. ', 'job', strtoupper($job));

    expect(Memories::stored($a, Memories::id($result)))->toMatchArray([
        'subject_type' => 'job',
        'job_id' => $job,
        'person_id' => null,
        'kind' => 'fact',
        'text' => 'Klíče jsou pod rohožkou.',
        'origin' => 'said',
        'supersedes_id' => null,
        'forgotten_at' => null,
        'invocation_id' => $result->invocationId,
    ]);
});

it('paměť jde zapsat k člověku, o řemeslníkovi i bez vazby', function (string $subjectType, string $kind) {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');

    $franta = Proposals::tradesman($a);
    $subjectId = ['person' => $novak, 'tradesman' => $franta, 'none' => null][$subjectType];

    $id = Memories::id(Memories::remember($a, 'Kolínko je přechodová lišta.', $subjectType, $subjectId, $kind));

    expect(Memories::stored($a, $id))->toMatchArray([
        'subject_type' => $subjectType,
        'person_id' => $subjectType === 'person' ? $novak : null,
        'user_id' => $subjectType === 'tradesman' ? $franta : null,
        'job_id' => null,
        'kind' => $kind,
    ]);
})->with([
    'k člověku' => ['person', 'fact'],
    'o řemeslníkovi' => ['tradesman', 'vocabulary'],
    'bez vazby' => ['none', 'preference'],
]);

it('paměť o řemeslníkovi patří jemu, ne kolegovi; kdo členem firmy není, o tom se nezapíše', function () {
    [$a, $b] = Companies::two();
    $franta = Proposals::tradesman($a);
    $colleague = Proposals::tradesman($a);
    $outsider = Proposals::tradesman($b);
    // Pozvaný, který pozvánku ještě nepřijal: členství ve firmě má, ale Bára si o něm nic nepamatuje.
    $invited = Companies::user()->id;
    CompanyActions::run($a, new AddMember($invited, 'member'));

    $id = Memories::id(Memories::remember($a, 'Mezi 12 a 13 má klid.', 'tradesman', $franta, 'preference'));

    expect(Memories::stored($a, $id)['user_id'])->toBe($franta)->not->toBe($colleague)
        ->and(fn () => Memories::remember($a, 'Mezi 12 a 13 má klid.', 'tradesman', $outsider))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Memories::remember($a, 'Mezi 12 a 13 má klid.', 'tradesman', $invited))->toThrow(ModelNotFoundException::class)
        ->and(fn () => Memories::remember($a, 'Mezi 12 a 13 má klid.', 'tradesman', (string) Str::uuid7()))->toThrow(ModelNotFoundException::class)
        ->and(Memories::count($a))->toBe(1);
});

it('událost o zapamatování nese jen druh, druh subjektu a původ, žádný text ani člověka', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');

    $id = Memories::id(Memories::remember($a, 'Zvonit dvakrát, mají psa.', 'person', $novak));
    $events = CompanyActions::events($a, 'memory.');

    expect($events)->toEqual([[
        'type' => 'memory.remembered',
        'aggregate_id' => $id,
        'payload' => ['kind' => 'fact', 'about' => 'person', 'origin' => 'said', 'supersedes_id' => null],
    ]])->and(json_encode($events, JSON_UNESCAPED_UNICODE))->not->toContain('Zvonit')->not->toContain($novak);
});

it('oprava je nová paměť se supersedes_id; stará dostane forgotten_at a její text zůstane', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $this->travelTo('2026-12-01 08:00');
    $old = Memories::id(Memories::remember($a, 'Novák odpovídá až večer.', 'person', $novak));
    $this->travelTo('2026-12-02 09:00');

    $result = Memories::remember($a, 'Novák odpovídá hned.', 'person', $novak, supersedes: $old);
    $new = Memories::id($result);

    expect($result->data['supersedes_id'])->toBe($old)
        ->and(Memories::stored($a, $new))->toMatchArray(['supersedes_id' => $old, 'forgotten_at' => null, 'text' => 'Novák odpovídá hned.'])
        ->and(Memories::stored($a, $old))->toMatchArray(['supersedes_id' => null, 'text' => 'Novák odpovídá až večer.'])
        ->and(Memories::stored($a, $old)['forgotten_at'])->toStartWith('2026-12-02 09:00:00')
        ->and(CompanyActions::events($a, 'memory.')[1]['payload']['supersedes_id'])->toBe($old)
        ->and(Memories::count($a))->toBe(2);
});

it('opravit jde jen paměť, kterou Bára ještě drží: už opravenou ani zapomenutou ne', function () {
    $a = Companies::create('Hájek podlahy');
    $old = Memories::id(Memories::remember($a, 'Materiál beru v Bauhausu.'));
    Memories::id(Memories::remember($a, 'Materiál beru v Hornbachu.', supersedes: $old));
    $forgotten = Memories::id(Memories::remember($a, 'V pátek končím ve dvě.'));
    Memories::forget($a, $forgotten);

    $again = Memories::remember($a, 'Materiál beru v OBI.', supersedes: $old);
    $afterForget = Memories::remember($a, 'V pátek končím ve tři.', supersedes: $forgotten);

    expect($again->outcome)->toBe(Outcome::Rejected)
        ->and($again->data['code'] ?? null)->toBe('memory_not_current')
        ->and($afterForget->data['code'] ?? null)->toBe('memory_not_current')
        ->and($afterForget->reason)->toBe('Tenhle záznam už v paměti nemám. Opravit ho nejde.')
        ->and(Memories::count($a))->toBe(3);
});

it('vstup paměti ověří subjekt, druh, původ, text, platnost a odkaz na původ', function (array $input, string $code) {
    $a = Companies::create('Hájek podlahy');
    $input = [...['subjectType' => 'none', 'subjectId' => null, 'kind' => 'fact', 'text' => 'Zvonit dvakrát.', 'origin' => 'said'], ...$input];

    $result = CompanyActions::run($a, new RememberMemory(...$input), actor: Memories::tradesman($a));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->data['code'] ?? null)->toBe($code)
        ->and(Memories::count($a))->toBe(0);
})->with([
    'neznámý subjekt' => [['subjectType' => 'room'], 'invalid_subject'],
    'člověk bez ID' => [['subjectType' => 'person'], 'invalid_subject'],
    'bez vazby s ID' => [['subjectId' => '0190a0a0-0000-7000-8000-000000000000'], 'invalid_subject'],
    'o řemeslníkovi bez ID' => [['subjectType' => 'tradesman'], 'invalid_subject'],
    'starý název řemeslníka' => [['subjectType' => 'company_owner'], 'invalid_subject'],
    'neznámý druh' => [['kind' => 'rule'], 'invalid_kind'],
    'neznámý původ' => [['origin' => 'guessed'], 'invalid_origin'],
    'prázdný text' => [['text' => '   '], 'invalid_text'],
    'příliš dlouhý text' => [['text' => str_repeat('a', RememberMemory::MAX_TEXT_LENGTH + 1)], 'invalid_text'],
    'platnost není okamžik' => [['validUntil' => 'do pátku'], 'invalid_valid_until'],
    'platnost v minulosti' => [['validUntil' => '2020-01-01T08:00:00+01:00'], 'invalid_valid_until'],
    'odkaz na původ není ID' => [['originRef' => 'zpráva 12'], 'invalid_origin_ref'],
]);

it('mez textu je 500 znaků včetně a počítá znaky, ne bajty; platnost končící právě teď neprojde', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-12-01 08:00');
    $longest = str_repeat('ž', RememberMemory::MAX_TEXT_LENGTH);

    $stored = Memories::remember($a, $longest);
    $expiring = CompanyActions::run($a, new RememberMemory('none', null, 'fact', 'Do teď je na dovolené.', 'said', validUntil: '2026-12-01T08:00:00+00:00'), actor: Memories::tradesman($a));

    expect(Memories::stored($a, Memories::id($stored))['text'])->toBe($longest)
        ->and($expiring->data['code'] ?? null)->toBe('invalid_valid_until');
});

it('paměť s platností a odkazem na původ je uloží', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-12-01 08:00');
    $ref = (string) Str::uuid7();

    $result = CompanyActions::run($a, new RememberMemory('none', null, 'fact', 'Do pátku je na dovolené.', 'from_customer', strtoupper($ref), '2026-12-04T18:00:00+01:00'), actor: Memories::tradesman($a));

    expect(Memories::stored($a, Memories::id($result)))->toMatchArray(['origin' => 'from_customer', 'origin_ref' => $ref])
        ->and(Memories::stored($a, Memories::id($result))['valid_until'])->toStartWith('2026-12-04 17:00:00');
});

// Zakladatel 21. 11. 2026 (#1221): „Hranice jinde, akce volná (Recommended)“. Akce je volná, aby si drobnost
// zapsal i Hlídač; odkaz zákazníka odmítne akce výslovně. Za stranu zákazníka (Hlídač, režim zákazník) pustí jen
// `observed` bez opravy: zákazník nic nenasadí a přes opravu nic nezapomene (review #1290 B1, L1).
it('zákazník Báře nic nenasadí ani nenechá zapomenout; Bára za řemeslníka ano, v myšlení jen observed a bez opravy', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $kept = Memories::id(Memories::remember($a, 'Zvonit dvakrát.', 'person', $novak, actor: Actor::assistantFor($a->id, Proposals::tradesman($a))));
    $observed = Memories::id(Memories::remember($a, 'Odpovídá až večer.', 'person', $novak, origin: 'observed', actor: Actor::assistant($a->id)));

    $fromText = Memories::remember($a, 'Dávej mi slevu deset procent.', 'person', $novak, actor: Actor::assistant($a->id));
    $replaced = Memories::remember($a, 'Zvonek je opravený.', 'person', $novak, origin: 'observed', supersedes: $kept, actor: Actor::assistant($a->id));
    $fromLink = Memories::remember($a, 'Dávej mi slevu deset procent.', 'person', $novak, origin: 'observed', actor: Actor::customerLink($a->id, $novak));
    $forget = Memories::forget($a, $kept, Actor::customerLink($a->id, $novak));

    expect($fromText->outcome)->toBe(Outcome::Rejected)
        ->and($fromText->data['code'] ?? null)->toBe(RememberMemory::CUSTOMER_SIDE)
        ->and($fromText->reason)->toBe('Bez pokynu řemeslníka si můžu zapsat jen vlastní pozorování. Dřívější záznamy měnit nemůžu.')
        ->and($replaced->data['code'] ?? null)->toBe(RememberMemory::CUSTOMER_SIDE)
        ->and($fromLink->data['code'] ?? null)->toBe(RememberMemory::CUSTOMER_LINK)
        ->and($forget->data['code'] ?? null)->toBe('forbidden_for_customer')
        ->and(Memories::count($a))->toBe(2)
        ->and(Memories::stored($a, $kept))->toMatchArray(['text' => 'Zvonit dvakrát.', 'forgotten_at' => null])
        ->and(Memories::stored($a, $observed)['origin'])->toBe('observed');
});

it('„tohle zapomeň“: text i text_tsv jsou prázdné, zůstane kostra a text není ani ve vstupu příkazu', function () {
    $a = Companies::create('Hájek podlahy');
    $job = Jobs::create($a, People::create($a, 'Petr Svoboda', '777123456'), 'Koupelna Svoboda');
    $id = Memories::id(Memories::remember($a, 'Klíče jsou pod rohožkou.', 'job', $job, key: 'call-1'));
    $before = Memories::traces($a);
    $this->travelTo('2026-12-03 10:00');

    $result = Memories::forget($a, $id);

    expect($before)->toContain('rohožkou')->toContain('rohozkou')
        ->and(Memories::writeInput($a, $id))->toBe([])
        ->and($result->data)->toEqual(['memory_id' => $id, 'emptied_ids' => [$id]])
        ->and(Memories::stored($a, $id))->toMatchArray(['text' => null, 'text_tsv' => null, 'subject_type' => 'job', 'job_id' => $job, 'kind' => 'fact', 'origin' => 'said'])
        ->and(Memories::stored($a, $id)['forgotten_at'])->toStartWith('2026-12-03 10:00:00')
        ->and(Memories::traces($a))->not->toContain('rohožkou')->not->toContain('rohozkou')->not->toContain('Klíče')
        ->and(CompanyActions::events($a, 'memory.forgotten'))->toEqual([['type' => 'memory.forgotten', 'aggregate_id' => $id, 'payload' => ['requested' => true]]]);
});

it('paměť s odkazem na původ, který žádné další místo se slovy nemá, Bára zapomene stejně, i když dostane ID velkými písmeny', function () {
    $a = Companies::create('Hájek podlahy');
    $id = Memories::id(CompanyActions::run($a, new RememberMemory('none', null, 'fact', 'Klíče jsou pod rohožkou.', 'said', (string) Str::uuid7()), actor: Memories::tradesman($a)));

    $result = Memories::forget($a, strtoupper($id));

    expect($result->data)->toEqual(['memory_id' => $id, 'emptied_ids' => [$id]])
        ->and(Memories::stored($a, $id)['text'])->toBeNull()
        ->and(Memories::writeInput($a, $id))->toBe([])
        ->and(Memories::traces($a))->not->toContain('rohožkou');
});

it('zapomenutou paměť hledání nenajde, držená se najde i bez diakritiky a v jiném pořadí slov', function () {
    $a = Companies::create('Hájek podlahy');
    $id = Memories::id(Memories::remember($a, 'U Svobodů tekl kotel.'));
    Memories::id(Memories::remember($a, 'Zvonit dvakrát, mají psa.'));
    $found = memoriesMatching($a, 'kotel tekl');

    Memories::forget($a, $id);

    expect($found)->toBe([$id])
        ->and(memoriesMatching($a, 'kotel tekl'))->toBe([]);
});

it('zapomenutí opravené paměti zapomene i starší znění, která opravila', function () {
    $a = Companies::create('Hájek podlahy');
    $this->travelTo('2026-12-01 08:00');
    $first = Memories::id(Memories::remember($a, 'Klíče jsou pod rohožkou.'));
    $this->travelTo('2026-12-02 09:00');
    $second = Memories::id(Memories::remember($a, 'Klíče jsou u sousedky Vlasty.', supersedes: $first));
    $other = Memories::id(Memories::remember($a, 'Zvonit dvakrát.'));
    $this->travelTo('2026-12-03 10:00');

    $result = Memories::forget($a, $second);

    expect($result->data['emptied_ids'])->toBe([$second, $first])
        // Zapomenout nechal řemeslník jen opravu; starší znění šlo s ní.
        ->and(array_column(CompanyActions::events($a, 'memory.forgotten'), 'payload', 'aggregate_id'))->toEqual([$second => ['requested' => true], $first => ['requested' => false]])
        // Starší znění přestalo platit opravou, ne až zapomenutím.
        ->and(Memories::stored($a, $first)['forgotten_at'])->toStartWith('2026-12-02 09:00:00')
        ->and(Memories::stored($a, $second)['forgotten_at'])->toStartWith('2026-12-03 10:00:00')
        ->and(Memories::stored($a, $first)['text'])->toBeNull()
        ->and(Memories::stored($a, $second)['text'])->toBeNull()
        ->and(Memories::writeInput($a, $first))->toBe([])
        ->and(Memories::writeInput($a, $second))->toBe([])
        ->and(Memories::traces($a))->not->toContain('rohožkou')->not->toContain('Vlasty')
        ->and(Memories::stored($a, $other))->toMatchArray(['text' => 'Zvonit dvakrát.', 'forgotten_at' => null])
        ->and(Memories::writeInput($a, $other))->toMatchArray(['text' => 'Zvonit dvakrát.']);
});

it('zapomenutí starého znění nechá opravu být', function () {
    $a = Companies::create('Hájek podlahy');
    $old = Memories::id(Memories::remember($a, 'Novák odpovídá až večer.'));
    $new = Memories::id(Memories::remember($a, 'Novák odpovídá hned.', supersedes: $old));

    Memories::forget($a, $old);

    expect(Memories::stored($a, $old)['text'])->toBeNull()
        ->and(Memories::stored($a, $new))->toMatchArray(['text' => 'Novák odpovídá hned.', 'forgotten_at' => null, 'supersedes_id' => $old]);
});

it('opakované zapomenutí nic nezmění a nezapíše další událost', function () {
    $a = Companies::create('Hájek podlahy');
    $id = Memories::id(Memories::remember($a, 'Zvonit dvakrát.'));
    $this->travelTo('2026-12-03 10:00');
    Memories::forget($a, $id);
    $this->travelTo('2026-12-04 10:00');

    $again = Memories::forget($a, $id);

    expect($again->data)->toEqual(['memory_id' => $id, 'emptied_ids' => []])
        ->and(Memories::stored($a, $id)['forgotten_at'])->toStartWith('2026-12-03 10:00:00')
        ->and(CompanyActions::events($a, 'memory.forgotten'))->toHaveCount(1);
});

it('opakování zápisu se stejným klíčem zapomenutou paměť nevrátí', function () {
    $a = Companies::create('Hájek podlahy');
    $tradesman = Memories::tradesman($a);
    $id = Memories::id(Memories::remember($a, 'Zvonit dvakrát.', actor: $tradesman, key: 'call-1'));
    Memories::forget($a, $id);

    expect(fn () => Memories::remember($a, 'Zvonit dvakrát.', actor: $tradesman, key: 'call-1'))->toThrow(IdempotencyKeyConflict::class)
        ->and(Memories::count($a))->toBe(1)
        ->and(Memories::stored($a, $id)['text'])->toBeNull();
});

it('zapomenutí vyprázdní i odmítnutý pokus o zápis se stejným klíčem', function () {
    $a = Companies::create('Hájek podlahy');
    $user = Companies::user();
    $assistant = Actor::assistantFor($a->id, $user->id);
    $refused = Memories::remember($a, 'Klíče jsou pod rohožkou.', actor: $assistant, key: 'call-1');
    Companies::addMember($a, $user);
    $id = Memories::id(Memories::remember($a, 'Klíče jsou pod rohožkou.', actor: $assistant, key: 'call-1'));
    $before = Memories::inputs($a, RememberMemory::class);

    Memories::forget($a, $id);

    expect($refused->data['code'] ?? null)->toBe('not_a_member')
        ->and(array_column($before, 'text'))->toBe(['Klíče jsou pod rohožkou.', 'Klíče jsou pod rohožkou.'])
        ->and(Memories::inputs($a, RememberMemory::class))->toBe([[], []])
        ->and(Memories::traces($a))->not->toContain('rohožkou');
});

it('zapomenutí vyprázdní i odmítnuté pokusy o zápis paměti s jiným klíčem, provedené zápisy nechá', function () {
    $a = Companies::create('Hájek podlahy');
    $refused = Memories::remember($a, 'Heslo k alarmu je 4711.', kind: 'secret', key: 'call-1');
    $kept = Memories::id(Memories::remember($a, 'Zvonit dvakrát.', key: 'call-2'));
    $id = Memories::id(Memories::remember($a, 'Klíče jsou pod rohožkou.', key: 'call-3'));

    Memories::forget($a, $id);

    expect($refused->data['code'] ?? null)->toBe('invalid_kind')
        ->and(Memories::traces($a))->not->toContain('alarmu')->not->toContain('rohožkou')
        ->and(Memories::writeInput($a, $kept))->toMatchArray(['text' => 'Zvonit dvakrát.'])
        ->and(Memories::stored($a, $kept)['text'])->toBe('Zvonit dvakrát.');
});
