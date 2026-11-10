<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\RecordFilterGuide;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\NothingToExclude;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/*
 * Co čtecí nástroje šuplíku (#843) řeknou Báře předem, popisem a schématem: kde se dá číst, čím
 * jde co zúžit a co které pole u kterého druhu znamená. Skládá se z registru druhů, proto se
 * průvodce filtry zkouší nad testovacími druhy a skutečné nástroje jen v tom, co si z něj berou.
 */

/**
 * Druh jen se jménem, přihrádkou a filtry: nic nečte, slouží ke složení průvodce.
 *
 * @implements RecordKind<Person>
 */
final class GuideProbeKind implements NothingToExclude, RecordKind
{
    public function __construct(private string $name, private string $section, private FilterSchema $filters) {}

    public function name(): string
    {
        return $this->name;
    }

    public function section(): string
    {
        return $this->section;
    }

    public function filters(): FilterSchema
    {
        return $this->filters;
    }

    public function source(Actor $actor): Builder
    {
        return Person::query();
    }

    public function search(Builder $records, TextQuery $text, RecordQuery $query): RecordPage
    {
        return new RecordPage([], 0);
    }

    public function list(Builder $records, RecordQuery $query): RecordPage
    {
        return new RecordPage([], 0);
    }

    public function read(Builder $records, RecordAddress $address, Actor $actor): ?array
    {
        return null;
    }

    public function rowOf(Model $record): RecordRow
    {
        throw new LogicException('Testovací druh nic nečte.');
    }

    public function measures(): array
    {
        return [];
    }

    public function excluded(Builder $query, Actor $actor): Builder
    {
        return $query;
    }

    public function nothingToExcludeBecause(): string
    {
        return 'Testovací druh nic nečte.';
    }
}

/** Průvodce nad třemi druhy: dva sdílejí pole (jedno ve stejném tvaru, jedno v jiném), třetí filtry nemá. */
function recordGuide(): RecordFilterGuide
{
    return RecordFilterGuide::of(new RecordKinds([
        new GuideProbeKind('alpha', 'people', new FilterSchema([
            'person_id' => FilterSchema::reference('Čí je alfa.'),
            'state' => FilterSchema::oneOf(['open', 'closed'], 'Stav alfy.'),
            ...FilterSchema::period('Vznik alfy'),
        ])),
        new GuideProbeKind('beta', 'days', new FilterSchema([
            'person_id' => FilterSchema::reference('Čí je beta.'),
            'state' => FilterSchema::oneOf(['draft'], 'Stav bety.'),
            'flag' => ['type' => 'boolean'],
        ])),
        new GuideProbeKind('gamma', 'jobs', new FilterSchema),
    ]));
}

it('průvodce vyjmenuje druhy s přihrádkou a filtry; nástroji, který bere jen některá pole, jen ta', function () {
    expect(recordGuide()->places())->toBe('alpha (přihrádka people): person_id, state, from, to; beta (přihrádka days): person_id, state, flag; gamma (přihrádka jobs): bez filtrů')
        ->and(recordGuide()->places(['from', 'person_id']))->toBe('alpha (přihrádka people): person_id, from; beta (přihrádka days): person_id; gamma (přihrádka jobs): bez filtrů')
        ->and(array_keys(recordGuide()->properties()))->toBe(['person_id', 'state', 'from', 'to', 'flag'])
        ->and(array_keys(recordGuide()->properties(['from', 'person_id'])))->toBe(['person_id', 'from']);
});

it('pole sdílené druhy nese tvar a význam u každého druhu; když se tvar liší, schéma ho neříká a ověří ho až druh', function () {
    $properties = recordGuide()->properties();

    expect($properties['person_id'])->toBe(['type' => 'string', 'format' => 'uuid', 'description' => 'alpha: Čí je alfa. beta: Čí je beta.'])
        ->and($properties['state'])->toBe(['description' => 'alpha: Stav alfy. beta: Stav bety.'])
        ->and($properties['from'])->toBe(['type' => 'string', 'format' => 'date', 'description' => 'alpha: Vznik alfy: od tohoto dne včetně.'])
        // Pole bez popisu řekne aspoň, kterému druhu patří.
        ->and($properties['flag'])->toBe(['type' => 'boolean', 'description' => 'beta']);
});

it('hledání Báře nabídne jen filtry, které bere; výpis všechny filtry druhu', function () {
    $search = app(TurnTools::class)->get(SearchRecordsTool::NAME)->definition()->description;
    $list = app(TurnTools::class)->get(ListRecordsTool::NAME)->definition()->description;

    // Role člověka a stav zakázky hledání nebere: lidé jsou pro něj bez filtrů.
    expect($search)->toContain('people (přihrádka people): bez filtrů', 'jobs (přihrádka jobs): person_id, from, to', 'visits (přihrádka days): person_id, job_id, from, to')
        ->and($list)->toContain('people (přihrádka people): role', 'jobs (přihrádka jobs): person_id, status, state, from, to', 'visits (přihrádka days): person_id, job_id, from, to');
});

it('schémata drží, co brána vynutí dřív, než nástroj cokoli čte: povinná pole, meze limitu a jen známé filtry', function () {
    $schema = fn (string $tool): array => json_decode(app(TurnTools::class)->get($tool)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);
    $search = $schema(SearchRecordsTool::NAME);
    $list = $schema(ListRecordsTool::NAME);

    expect($search['required'])->toBe(['query'])
        ->and($search['properties']['limit'])->toMatchArray(['minimum' => 1, 'maximum' => SearchRecordsTool::LIMIT])
        ->and($search['properties'])->toHaveKeys(['person_id', 'job_id', 'from', 'to'])->not->toHaveKeys(['role', 'status'])
        ->and($list['required'])->toBe(['kind'])
        ->and($list['properties']['limit'])->toMatchArray(['minimum' => 1, 'maximum' => RecordQuery::MAX_LIMIT])
        ->and($list['properties']['filters']['additionalProperties'])->toBeFalse()
        ->and($list['properties']['filters']['properties'])->toHaveKeys(['role', 'status', 'person_id', 'job_id', 'from', 'to'])
        ->and($schema(GetRecordTool::NAME)['required'])->toBe(['address']);
});
