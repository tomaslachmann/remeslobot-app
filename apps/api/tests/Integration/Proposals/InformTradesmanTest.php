<?php

use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Assistant\Subjects\Conversation\WaitingProposals;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Events\EventConsumers;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\AlwaysAlert;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Push\SendPush;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Proposals;
use Tests\Support\Push\TradesmanPhone;
use Tests\Support\Rules;

/*
 * Jak se řemeslník o oznámení dozví (#2539, ADR 0051): rozhodne se při založení podle dohod o tom, o čem oznámení je
 * ({@see About}), a telefon, aplikace i Bára čtou jen uložený výsledek.
 *
 * | Rozhodnutí | Telefon | Aplikace a kontext Báry | Deník |
 * |---|---|---|---|
 * | dej vědět | zabzučí | je tam | krok |
 * | potichu | nic | je tam | krok |
 * | jen deník | nic | není | krok |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-07 10:00:00');
    Queue::fake([SendPush::class]);
    RecordingStream::install();
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Proposals::tradesman($this->company);
    $this->room = Proposals::room($this->company);
    $this->customer = CompanyContext::run($this->company->id, fn () => DB::table('persons')->value('id'));
    $this->phone = TradesmanPhone::of($this->company->id, $this->owner);
    $this->agree = fn (string $mode, ?string $topic = null, string $scope = 'company', ?string $scopeId = null) => Rules::written($this->company, 'notify', $scope, $scopeId ?? $this->company->id, ['mode' => $mode, ...($topic === null ? [] : ['topic' => $topic])]);
    $this->tell = fn (?About $about, string $subjectType = 'room', ?string $subject = null): string => Proposals::id(Proposals::send($this->company, new RaiseProposal('notice', $subjectType, $subject ?? $this->room, ['text' => 'Něco se stalo.'], (string) Str::uuid7(), about: $about)));
    $this->inform = fn (string $id): string => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('id', $id)->value('inform'));
});

dataset('o čem', [
    'termíny' => ['appointments', fn () => About::areaOf(HoldAppointment::class)],
    'podklady pro účetní' => ['accountant_pack', fn () => About::areaOf(SharePack::class)],
    'dokumenty' => ['papers', fn () => About::areaOf(ReleasePaper::class)],
    'bez oblasti' => [null, fn () => About::noArea()],
]);

it('dohoda o téže věci rozhodne, kde oznámení je; v deníku je vždy', function (?string $topic, Closure $about, ?string $mode, string $expected) {
    $mode === null || ($this->agree)($mode, $topic);
    RecordingStream::$published = [];

    $id = ($this->tell)($about());

    $visible = $expected !== 'log';
    $seen = fn (callable $read) => UserContext::run($this->owner, fn () => CompanyContext::run($this->company->id, $read));
    expect(($this->inform)($id))->toBe($expected)
        ->and($this->phone->buzzed())->toHaveCount($expected === 'alert' ? 1 : 0)
        ->and($seen(fn () => count(app(DomainProposals::class)->waiting(listing: Listing::Everything))))->toBe($visible ? 1 : 0)
        ->and($seen(fn () => count(app(WaitingProposals::class)->of($this->owner, 'Europe/Prague')['recent_notices'] ?? [])))->toBe($visible ? 1 : 0)
        ->and(RecordingStream::$published)->toHaveCount($visible ? 1 : 0)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('assistant_steps')->where('proposal_id', $id)->count()))->toBe(1);
})->with('o čem')->with([
    'bez dohody' => [null, 'alert'],
    'dávej vědět' => ['alert', 'alert'],
    'neruš' => ['quiet', 'quiet'],
    'nedávej vědět' => ['log', 'log'],
]);

it('oznámení v rozhovoru řemeslníka, které je jen v deníku, v rozhovoru není', function (string $mode, int $entries) {
    ($this->agree)($mode);

    ($this->tell)(About::noArea(), 'conversation', $this->owner);
    app(EventConsumers::class)->run();

    expect(UserContext::run($this->owner, fn () => CompanyContext::run($this->company->id, fn () => DB::table('conversation_entries')->where('kind', 'proposal_ref')->count())))->toBe($entries);
})->with(['neruš' => ['quiet', 1], 'nedávej vědět' => ['log', 0]]);

it('důvod, který dává kód, zní nahlas i při „o ničem mi nedávej vědět“', function (AlwaysAlert $reason) {
    ($this->agree)('log');
    ($this->agree)('log', 'appointments');

    ($this->tell)(About::always($reason)->and(About::areaOf(HoldAppointment::class)));

    expect($this->phone->buzzed())->toHaveCount(1);
})->with(AlwaysAlert::cases());

it('co čeká na řemeslníka, zůstane v aplikaci: „nedávej vědět“ je u toho potichu', function (Closure $about, string $type, string $expected) {
    ($this->agree)('log');
    $payload = $type === 'notice' ? ['text' => 'Zkontroluj poptávku.'] : ['kind' => 'text', 'text' => 'Kdy můžeš?', 'options' => ['zítra', 'v pátek']];

    $id = Proposals::id(Proposals::send($this->company, new RaiseProposal($type, 'room', $this->room, $payload, (string) Str::uuid7(), about: $about())));

    expect(($this->inform)($id))->toBe($expected);
})->with([
    'poptávka ke kontrole' => [fn () => About::noArea()->waiting(), 'notice', 'quiet'],
    'změna, kterou má jen vidět (samovypnutá dohoda)' => [fn () => About::inApp(), 'notice', 'quiet'],
    'otázka' => [fn () => About::noArea(), 'question', 'quiet'],
    'otázka, která zatím neříká, o čem je' => [fn () => null, 'question', 'alert'],
    'oznámení, které nečeká' => [fn () => About::noArea(), 'notice', 'log'],
]);

it('dohoda o jiné oblasti výstup neztiší a oblast neztiší výstup bez ní', function () {
    ($this->agree)('log', 'money');

    expect(($this->inform)(($this->tell)(About::areaOf(HoldAppointment::class))))->toBe('alert')
        ->and(($this->inform)(($this->tell)(About::noArea())))->toBe('alert')
        ->and(($this->inform)(($this->tell)(About::areaOf(IssueDocument::class))))->toBe('log');
});

it('jeden výstup o dvou věcech: řemeslník se dozví, když má vědět aspoň o jedné', function (string $first, string $second, string $expected) {
    ($this->agree)($first, 'appointments');
    ($this->agree)($second, 'papers');

    expect(($this->inform)(($this->tell)(About::areaOf(HoldAppointment::class)->and(About::areaOf(ReleasePaper::class)))))->toBe($expected);
})->with([['log', 'alert', 'alert'], ['alert', 'log', 'alert'], ['log', 'quiet', 'quiet'], ['log', 'log', 'log']]);

it('platí dohoda o zákazníkovi, ke kterému oznámení patří; oznámení bez zákazníka řídí dohoda firmy', function () {
    ($this->agree)('log');
    ($this->agree)('alert', null, 'person', $this->customer);

    expect(($this->inform)(($this->tell)(About::noArea())))->toBe('alert')
        ->and(($this->inform)(($this->tell)(About::noArea(), 'conversation', $this->owner)))->toBe('log');
});

it('u zákazníka „mluvím jen já“ se řemeslník dozví vždy', function () {
    ($this->agree)('log');
    CompanyActions::run($this->company, new SetReplyMode($this->customer, ReplyMode::Silent));

    expect(($this->inform)(($this->tell)(About::areaOf(HoldAppointment::class))))->toBe('alert');
});

it('co má řemeslník jen vidět, nezabzučí, ani když žádná dohoda ticho nechce', function () {
    ($this->agree)('alert');

    expect(($this->inform)(($this->tell)(About::inApp())))->toBe('quiet')->and($this->phone->buzzed())->toBe([]);
});

it('oznámení, které neříká, o čem je, nevznikne', function () {
    expect(fn () => ($this->tell)(null))->toThrow(LogicException::class, 'neříká, o čem je');
});
