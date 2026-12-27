<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReadPriceList\ReadPriceListTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Illuminate\Support\Facades\File;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Případ ceníku z fotky (#63) z `evals/cases` přes `evals:run` s fake modelem: seed s fotkou, čtení a kontroly databáze jsou
 * splnitelné a případ pozná špatné čtení. Kvalitu čtení měří živý běh (#746).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    $this->play = function (array $montage): array {
        $line = fn (string $name, string $unit, ?int $price): array => ['name' => $name, 'name_is_generic' => true, 'unit' => $unit, 'unit_not_listed' => false, 'unit_price' => $price, 'vat_percent' => null];
        $lines = [$line('Pokládka vinylu', 'square_metre', 350), [...$line('Montáž lišt', 'metre', 45), ...$montage], $line('Penetrace podkladu', 'square_metre', null), $line('Doprava', 'kilometre', 12)];
        ScriptedModel::swap([
            'turn' => [
                function (Prompt $prompt): Reply {
                    preg_match('/"file_id":\s*"([^"]+)"/', json_encode($prompt->messages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) |> stripslashes(...), $file);

                    return Reply::withToolCall(ReadPriceListTool::NAME, ['file_id' => $file[1] ?? 'chybí']);
                },
                Reply::withText('Položky máš na kartě k potvrzení. Kolik si bereš za penetraci podkladu? Na fotce to nejde přečíst.'),
            ],
            'price_photo' => [Reply::withText(json_encode(['is_document' => true, 'currency' => 'CZK', 'price_basis' => 'no_vat', 'issued_on' => '2026-05-04', 'lines' => $lines], JSON_THROW_ON_ERROR))],
        ]);
        $this->artisan('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['tradesman-price-list-from-photo']])->run();

        return EvalRuns::report($this->reports)['cases'][0]['results'][0];
    };
});

afterEach(fn () => File::deleteDirectory($this->reports));

it('správně přečtená faktura projde: tři položky, jedna karta, penetrace jen jako otázka', function () {
    $result = ($this->play)([]);

    expect($result['failures'])->toBe([])
        ->and($result['details']['tools_called'])->toBe([ReadPriceListTool::NAME])
        ->and(EvalRuns::judgments($this->reports)['items'])->toHaveCount(3);
});

it('případ neprojde, když model opíše celkovou cenu místo ceny za jednotku', function () {
    expect(($this->play)(['unit_price' => 1440])['failures'])->toHaveCount(1);
});
