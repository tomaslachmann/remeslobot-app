<?php

use App\Domain\Actions\Action;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\RecordQuoteRenderFailure;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Pdf\RenderQuotePdf;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Quotes;

/*
 * Nabídky po výmazu zákazníka (#1569) přes `ErasePerson` (šev 1). Rozhodnutí zakladatele 23. 12. 2026: „Smazat, přijatou
 * nabídku nechat“ a „Doplnit výmaz, text nechat“. PDF nabídek má `ErasePersonQuotePdfTest`, karty nad nimi
 * `ErasePersonProposalReferencesTest`.
 *
 * | Nabídka | Po výmazu |
 * |---|---|
 * | koncept, čekající, odmítnutá (i s důvodem), stažená a prošlá, i s rozpracovanou úpravou | zmizí celá |
 * | nabídka člověka, který se do vymazaného sloučil | zmizí celá |
 * | přijatá, i se starší odeslanou verzí | beze změny |
 * | odeslaná a jakkoli uzavřená u zakázky s vystaveným dokladem (zakladatel 24. 12.: „Nechat nabídku, když je k zakázce faktura“) | zůstane, čekající je odmítnutá, důvod odmítnutí zmizí |
 * | koncept u zakázky s vystaveným dokladem a odeslaná u zakázky, kde je doklad jen koncept | zmizí celá |
 * | jiného zákazníka a jiné firmy | beze změny |
 * | koncept psaný pro vymazaného u zakázky, která přešla na jiného | zmizí |
 * | tentýž koncept, který řemeslník po přepsání upravil nebo odeslal novému zákazníkovi | zůstane |
 * | koncept psaný pro předchozího zákazníka u zakázky, která přešla k vymazanému | zůstane, upravený pro vymazaného zmizí |
 * | úprava konceptu, který u zakázky vymazaného zůstal | `person_erased`, text se nezapíše |
 * | nabídka předchozího zákazníka odeslaná až vymazanému | zmizí |
 * | odeslaná verze čekající nebo přijaté nabídky mimo výmaz | smazat nejde, drží ji databáze |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Queue::fake([ScanFileObject::class, RenderQuotePdf::class]);
    $this->company = Companies::create('Hájek podlahy');
    $this->ok = function (Action $action): array {
        $result = Quotes::run($this->company, $action);
        expect($result->ok())->toBeTrue($action::class.': '.($result->reason ?? ''));

        return $result->data;
    };
    $this->quote = fn (string $job, string $line): string => ($this->ok)(new CreateQuote($job, Quotes::content($line)))['quote_id'];
    $this->send = fn (string $quote) => ($this->ok)(SendQuote::direct($quote, Quotes::load($this->company, $quote)->version));
    $this->edit = fn (string $quote, string $line) => ($this->ok)(new EditQuote($quote, Quotes::load($this->company, $quote)->version, Quotes::content($line)));
    $this->move = fn (string $job, string $customer) => ($this->ok)(new ChangeJobCustomer($job, $customer, Jobs::load($this->company, $job)->version));
    $this->jana = People::create($this->company, 'Jana Horáková', '+420777000111');
    $this->petr = People::create($this->company, 'Petr Malý', '+420777000333');
});

/** @return list<string> názvy položek všech verzí všech nabídek firmy */
function quoteLineNames(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('quote_lines')->orderBy('id')->pluck('name')->all());
}

it('nepřijatá nabídka zmizí celá, přijatá, cizího zákazníka a jiné firmy zůstanou beze změny', function () {
    $merged = People::create($this->company, 'Jana H.', '+420777000222');
    $job = Jobs::create($this->company, $this->jana);
    ($this->quote)($job, 'Koncept Horákové');
    ($this->quote)(Jobs::create($this->company, $merged), 'Koncept sloučené');
    foreach ([Quote::SENT, Quote::DECLINED, Quote::WITHDRAWN, Quote::EXPIRED] as $state) {
        $quote = ($this->quote)($job, "Nabídka {$state}");
        ($this->send)($quote);
        ($this->edit)($quote, "Úprava {$state}");
        Quotes::setState($this->company, $quote, $state);
    }
    CompanyActions::run($this->company, new RunStatement("update quotes set decline_reason = 'Horáková na to nemá.' where state = 'declined'"));
    $accepted = ($this->quote)($job, 'První verze');
    ($this->send)($accepted);
    ($this->edit)($accepted, 'Přijatá verze');
    ($this->send)($accepted);
    Quotes::setState($this->company, $accepted, Quote::ACCEPTED);
    $neighbour = ($this->quote)(Jobs::create($this->company, $this->petr), 'Nabídka Malého');
    ($this->send)($neighbour);
    $foreign = Companies::create('Novák instalace');
    $theirs = Quotes::create($foreign, '+420777000111');
    People::merge($this->company, $merged, $this->jana);
    $kept = fn (): array => array_map(fn (string $id): array => Quotes::load($this->company, $id)->getAttributes(), [$accepted, $neighbour]);
    $before = $kept();

    ($this->ok)(new ErasePerson($this->jana));

    expect($kept())->toBe($before)
        ->and(CompanyActions::count($this->company, 'quotes'))->toBe(2)
        ->and(CompanyActions::count($this->company, 'quote_revisions'))->toBe(3)
        ->and(quoteLineNames($this))->toBe(['První verze', 'Přijatá verze', 'Nabídka Malého'])
        ->and(Quotes::load($foreign, $theirs)->state)->toBe(Quote::DRAFT);
});

it('nabídka, která odešla, zůstane u zakázky s vystaveným dokladem, koncept ne a koncept dokladu nestačí', function (string $state, string $after) {
    $invoiced = Jobs::create($this->company, $this->jana);
    $quote = ($this->quote)($invoiced, 'První verze');
    ($this->send)($quote);
    ($this->edit)($quote, 'Vyfakturovaná verze');
    ($this->send)($quote);
    Quotes::setState($this->company, $quote, $state);
    CompanyActions::run($this->company, new RunStatement("update quotes set decline_reason = 'Horáková na to nemá.' where state = 'declined'"));
    ($this->quote)($invoiced, 'Koncept víceprací');
    DocumentDrafts::issue($this->company, DocumentDrafts::create($this->company, job: $invoiced));
    $other = Jobs::create($this->company, $this->jana);
    ($this->send)(($this->quote)($other, 'Bez vystavené faktury'));
    DocumentDrafts::create($this->company, job: $other);

    ($this->ok)(new ErasePerson($this->jana));

    expect(quoteLineNames($this))->toBe(['První verze', 'Vyfakturovaná verze'])
        ->and(CompanyActions::count($this->company, 'quotes'))->toBe(1)
        ->and(Quotes::load($this->company, $quote)->only(['state', 'decline_reason']))->toBe(['state' => $after, 'decline_reason' => null]);
})->with([
    'čekající' => [Quote::SENT, Quote::DECLINED],
    'odmítnutá s důvodem' => [Quote::DECLINED, Quote::DECLINED],
    'stažená' => [Quote::WITHDRAWN, Quote::WITHDRAWN],
    'prošlá' => [Quote::EXPIRED, Quote::EXPIRED],
]);

it('koncept zakázky přepsané na jiného zmizí, jen dokud je psaný pro vymazaného', function () {
    $quotes = [];
    foreach (['nedotčený', 'upravený', 'odeslaný'] as $what) {
        $job = Jobs::create($this->company, $this->jana);
        $quotes[$what] = ($this->quote)($job, "Pro Horákovou {$what}");
        ($this->move)($job, $this->petr);
    }
    ($this->edit)($quotes['upravený'], 'Pro Malého');
    ($this->send)($quotes['odeslaný']);

    ($this->ok)(new ErasePerson($this->jana));

    expect(quoteLineNames($this))->toBe(['Pro Horákovou odeslaný', 'Pro Malého'])
        ->and(Quotes::load($this->company, $quotes['odeslaný'])->state)->toBe(Quote::SENT);
});

it('u zakázky, která k vymazanému přešla, zůstane jen koncept psaný pro předchozího zákazníka', function () {
    $quotes = [];
    foreach (['nedotčený', 'upravený', 'odeslaný'] as $what) {
        $job = Jobs::create($this->company, $this->petr);
        $quotes[$what] = $quote = ($this->quote)($job, "Pro Malého {$what}");
        ($this->move)($job, $this->jana);
        match ($what) {
            'upravený' => ($this->edit)($quote, 'Pro Horákovou'),
            'odeslaný' => ($this->send)($quote),
            default => null,
        };
    }

    ($this->ok)(new ErasePerson($this->jana));

    expect(quoteLineNames($this))->toBe(['Pro Malého nedotčený']);

    // Nový text k zakázce vymazaného se nezapíše ani úpravou konceptu, který u ní zůstal.
    $edited = Quotes::run($this->company, new EditQuote($quotes['nedotčený'], 1, Quotes::content('Pro Horákovou po výmazu')));
    expect($edited->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(quoteLineNames($this))->toBe(['Pro Malého nedotčený']);
});

it('selhání PDF smazané nabídky se nezapíše a neskončí chybou', function () {
    $quote = ($this->quote)(Jobs::create($this->company, $this->jana), 'Pokládka');
    ($this->send)($quote);
    $revision = Quotes::revision($this->company, $quote)->id;
    ($this->ok)(new ErasePerson($this->jana));

    expect(($this->ok)(new RecordQuoteRenderFailure($revision, 3, 'render_failed'))['job_id'])->toBeNull()
        ->and(CompanyActions::events($this->company, 'quote.pdf'))->toBe([]);
});

it('odeslanou verzi čekající ani přijaté nabídky databáze smazat nedá', function (string $state, string $sql) {
    $quote = ($this->quote)(Jobs::create($this->company, $this->jana), 'Pokládka');
    ($this->send)($quote);
    Quotes::setState($this->company, $quote, $state);

    expect(fn () => CompanyActions::run($this->company, new RunStatement($sql, [Quotes::revision($this->company, $quote)->id])))
        ->toThrow(QueryException::class, 'immutable');
})->with([Quote::SENT, Quote::ACCEPTED])->with(['delete from quote_lines where revision_id = ?', 'delete from quote_revisions where id = ?']);

it('odeslanou verzi odmítnuté nabídky databáze změnit nedá', function (string $sql) {
    $quote = ($this->quote)(Jobs::create($this->company, $this->jana), 'Pokládka');
    ($this->send)($quote);
    Quotes::setState($this->company, $quote, Quote::DECLINED);

    expect(fn () => CompanyActions::run($this->company, new RunStatement($sql, [Quotes::revision($this->company, $quote)->id])))
        ->toThrow(QueryException::class, 'immutable');
})->with(["update quote_lines set name = 'Přepsáno' where revision_id = ?", 'update quote_revisions set sent_at = null where id = ?']);
