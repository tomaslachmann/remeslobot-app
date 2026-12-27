<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Models;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reading\SchemaReading;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Společné volání „fotka → schéma“ (#63) účtenky, jejích položek a ceníku z fotky: buď ověřené čtení, nebo `null` a záznam
 * v logu, ke které firmě a účelu selhání patří.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy')->id;
    $this->read = fn (Reply|Closure $reply, ?Closure $parse = null): object|array|null => CompanyContext::actingFor($this->company, function () use ($reply, $parse) {
        FakeModel::swap([$reply]);

        return SchemaReading::read(app(Models::class)->configured('ai.price_photos', 'AI_PRICE_PHOTOS'), new Prompt('Opiš.', [Message::user('fotka')], 'photo_test'), $parse ?? fn (array $fields): array => $fields);
    });
    Log::spy();
});

it('vrátí, co z odpovědi ověřil čtenář, a nic neloguje', function () {
    expect(($this->read)(Reply::withText('{"lines":[]}'), fn (array $fields): array => ['read' => $fields]))->toBe(['read' => ['lines' => []]]);
    Log::shouldNotHaveReceived('warning');
});

it('selhání čtení je null a v logu je firma a účel, ne obsah odpovědi', function (Reply|Closure $reply, ?Closure $parse, string $detail) {
    expect(($this->read)($reply, $parse))->toBeNull();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context['company_id'] === $this->company
        && $context['purpose'] === 'photo_test' && array_keys($context) === ['company_id', 'purpose', $detail] && ! str_contains($message, 'Novák'));
})->with([
    'výpadek modelu' => [fn () => fn (Prompt $prompt) => throw ModelFailed::because('Výpadek.'), null, 'exception'],
    'není JSON' => [fn () => Reply::withText('Novák'), null, 'exception'],
    'čtenář hodnotu odmítl výjimkou' => [fn () => Reply::withText('{"day":"Novák"}'), fn (array $fields) => throw new InvalidArgumentException('Den.'), 'exception'],
    'čtenář odpověď nepoužil' => [fn () => Reply::withText('{"name":"Novák"}'), fn (array $fields) => null, 'stop_reason'],
    'odmítnutí' => [fn () => new Reply([new Text('{"name":"Novák"}')], StopReason::Refused), null, 'stop_reason'],
    'uříznutá odpověď, i když je platný JSON' => [fn () => new Reply([new Text('{"name":"Novák"}')], StopReason::MaxTokens), null, 'stop_reason'],
]);

it('bez firmy se model nevolá', function () {
    $model = FakeModel::swap([Reply::withText('{}')]);

    expect(fn () => SchemaReading::read(app(Models::class)->configured('ai.price_photos', 'AI_PRICE_PHOTOS'), new Prompt('Opiš.', [Message::user('fotka')], 'photo_test'), fn (array $fields): array => $fields))
        ->toThrow(LogicException::class)
        ->and($model->prompts())->toBeEmpty();
});
