<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Memories;
use Tests\Support\PriceList;

/*
 * Částka z paměti Báry v odpovědi řemeslníkovi (#2378; zakladatel 25. 12. 2026: „Ne jako fakt (Doporučeno)“). Testy hlídají, že
 * kontrola poběží, i když je částka jen ve vzpomínce (stálé nebo vybavené u výsledku), a že každou vzpomínku dostane s větou, odkud ji Bára ví. Jak
 * kontrola rozhodne, je na modelu; tady ho skriptuje test.
 *
 * | Situace | Co kontrola dostane |
 * |---|---|
 * | „Novákovi jsme počítali 450 Kč/m“ od řemeslníka, v ceníku dnes 520 | vzpomínku s „řekl ti to…“ v `recalled` u záznamu Nováka, ceník v `results` |
 * | dohoda o ceně, která už skončila | vzpomínku i s tím, že skončila |
 * | vzpomínka, kterou řemeslník později opravil | jen nové znění |
 * | částka, kterou si Bára zapsala sama | vzpomínku s „tvůj vlastní postřeh…“; jako fakt se vrátí, jako domněnka odejde |
 * | dvě vzpomínky s různou cenou téže služby | obě, každou s tím, o kom je |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    $this->travelTo(Appointments::at('2026-11-10 08:00'));
    $this->scene = Appointments::scene();
    $this->remember = fn (string $text, string $origin = 'said', ?string $person = null, ?string $supersedes = null): string => Memories::id(Memories::remember(
        $this->scene->company, $text, $person === null ? 'none' : 'person', $person, origin: $origin, supersedes: $supersedes, actor: $this->scene->tradesman(), aboutMoney: true,
    ));
});

const ORIGIN_SAID = 'řekl ti to přímo ten, s kým teď mluvíš, 10. 11. 2026';

const ORIGIN_OBSERVED = 'tvůj vlastní postřeh, nikdo ti to neřekl, neověřeno, řekni to jako domněnku';

/**
 * Podklady `$call`. kontroly odpovědi a vzpomínky v nich: text => řádek.
 *
 * @return array{array<string, mixed>, array<string, array<string, mixed>>}
 */
function originEvidence(FakeModel $model, int $call = 0): array
{
    $message = ReplyTurns::firstMessage(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[$call]);
    $evidence = json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);

    return [$evidence, originLines($evidence['standing_memory'])];
}

/** @return array<string, array<string, mixed>> vzpomínky v bloku paměti: text => řádek */
function originLines(string $block): array
{
    $lines = array_filter(explode("\n", $block), fn (string $row): bool => str_starts_with($row, '{'));

    return array_column(array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines), null, 'text');
}

/** Bára si přečte člověka `$personId`; u výsledku se jí vybaví, co o něm ví. */
function originReads(string $personId, string $id): Reply
{
    BlindFake::knows($personId, 'člověk z přípravy testu: Bára ho má z hledání, test hlídá, co ze vzpomínek dostane kontrola');

    return Reply::withToolCall(GetRecordTool::NAME, ['address' => "people/{$personId}"], id: $id);
}

/** Poslední odpověď Báry v rozhovoru. */
function originAnswer(Appointments $scene): string
{
    return array_last(array_filter(TradesmanTurns::entries($scene), fn (array $entry): bool => $entry[0] === TextAssistantKind::NAME))[1]['text'];
}

it('cena, kterou řekl řemeslník, jde ke kontrole u výsledku s původem a dnešní ceník zvlášť mezi výsledky', function () {
    $novak = RecordTools::customer($this->scene, 'Adam Novák', '+420777000001', 'Vinyl Dejvice')->customerId;
    ($this->remember)('Novákovi jsme počítali 450 Kč za metr.', person: $novak);
    PriceList::confirmedItem($this->scene->company, 'Pokládka vinylu', 52000);

    $model = TradesmanTurns::ask($this->scene, 'Kolik jsme dávali Novákovi?', [
        originReads($novak, 'call_novak'),
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => PriceListRecordKind::NAME], id: 'call_prices'),
        Reply::withText('Minule jsme mu dávali 450 Kč za metr.'),
        ReplyTurns::checkPasses(),
    ]);
    [$evidence, $standing] = originEvidence($model);
    [$person, $prices] = $evidence['results'];

    expect($standing)->toBe([])
        ->and(originLines($person['recalled'])['Novákovi jsme počítali 450 Kč za metr.'])->toMatchArray(['about' => 'Adam Novák', 'from' => ORIGIN_SAID])
        ->and($person['result'])->not->toContain('450 Kč')
        ->and($prices)->not->toHaveKey('recalled')
        ->and($prices['result'])->toContain('Pokládka vinylu')->toContain('520')->not->toContain('450 Kč')
        ->and(originAnswer($this->scene))->toBe('Minule jsme mu dávali 450 Kč za metr.');
});

it('dohoda o ceně, která skončila: kontrola poběží jen kvůli vzpomínce a dostane i to, že skončila', function () {
    ($this->remember)('Dohoda s Novákem o 450 Kč za metr platila do konce října, teď už ne.');

    $model = TradesmanTurns::ask($this->scene, 'Za kolik je metr u Nováka?', [
        Reply::withText('Metr u Nováka je za 450 Kč.'), ReplyTurns::checkFinds('450 Kč'), Reply::withText('Do konce října to bylo 450 Kč.'), ReplyTurns::checkPasses(),
    ]);
    [$evidence, $memories] = originEvidence($model);

    expect($evidence['results'])->toBe([])
        ->and($memories['Dohoda s Novákem o 450 Kč za metr platila do konce října, teď už ne.']['from'])->toBe(ORIGIN_SAID)
        ->and($model->remaining())->toBe(0)
        ->and(originAnswer($this->scene))->toBe('Do konce října to bylo 450 Kč.');
});

it('opravená vzpomínka: kontrola dostane jen nové znění', function () {
    $old = ($this->remember)('Metr počítáme za 450 Kč.');
    ($this->remember)('Metr počítáme za 480 Kč.', supersedes: $old);

    $model = TradesmanTurns::ask($this->scene, 'Za kolik je metr?', [Reply::withText('Metr je za 480 Kč.'), ReplyTurns::checkPasses()]);
    [$evidence, $memories] = originEvidence($model);

    expect(array_keys($memories))->toBe(['Metr počítáme za 480 Kč.'])
        ->and($evidence['standing_memory'])->not->toContain('450 Kč');
});

it('částka z vlastního postřehu: kontrola ho dostane jako postřeh, jako fakt se odpověď vrátí a jako domněnka odejde', function () {
    ($this->remember)('Metr vychází na 450 Kč.', 'observed');

    $model = TradesmanTurns::ask($this->scene, 'Za kolik je metr?', [
        Reply::withText('Metr je za 450 Kč.'), ReplyTurns::checkFinds('450 Kč'), Reply::withText('Mám dojem, že metr vychází na 450 Kč.'), ReplyTurns::checkPasses(),
    ]);
    [, $memories] = originEvidence($model);

    expect($memories['Metr vychází na 450 Kč.']['from'])->toStartWith(ORIGIN_OBSERVED)
        ->and(ReplyTurns::checkInstructions(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0]))->toContain('Částka z vlastního postřehu parťáka')
        ->and($model->remaining())->toBe(0)
        ->and(originAnswer($this->scene))->toBe('Mám dojem, že metr vychází na 450 Kč.');
});

it('dvě vzpomínky s různou cenou téže služby: kontrola poběží jen kvůli nim a má u každé, o kom je', function () {
    $novak = RecordTools::customer($this->scene, 'Adam Novák', '+420777000001', 'Vinyl Dejvice')->customerId;
    $dvorak = RecordTools::customer($this->scene, 'Jan Dvořák', '+420777000004', 'Vinyl Vinohrady')->customerId;
    ($this->remember)('Vinyl jsme počítali 450 Kč za metr.', person: $novak);
    ($this->remember)('Vinyl jsme počítali 520 Kč za metr.', person: $dvorak);

    $model = TradesmanTurns::ask($this->scene, 'Za kolik měl vinyl Dvořák?', [
        originReads($novak, 'call_novak'), originReads($dvorak, 'call_dvorak'), Reply::withText('Dvořák měl vinyl za 520 Kč.'), ReplyTurns::checkPasses(),
    ]);
    [$evidence] = originEvidence($model);
    $memories = array_merge(...array_map(originLines(...), array_column($evidence['results'], 'recalled')));

    expect(array_map(fn (array $line): string => $line['about'], $memories))->toEqualCanonicalizing([
        'Vinyl jsme počítali 450 Kč za metr.' => 'Adam Novák',
        'Vinyl jsme počítali 520 Kč za metr.' => 'Jan Dvořák',
    ]);
});

it('vzpomínka, která o penězích není, kontrolu nespustí', function () {
    Memories::remember($this->scene->company, 'Zvonit dvakrát.', actor: $this->scene->tradesman());

    $model = TradesmanTurns::ask($this->scene, 'Co mám vědět?', [Reply::withText('Zvoň dvakrát.')]);

    expect(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME))->toBe([]);
});
