<?php

use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Queue\QueuePipeline;

uses(CleanDatabase::class);

/*
 * Prodleva front ve výloze (#357): příchozí zpráva → začátek tahu a tah → odeslaná odpověď.
 * Cíl výlohy je celá zpráva do 3 s i s kontrolním voláním (#214), fronty proto mají bez zátěže
 * zabrat stovky milisekund, ne sekundy. Měří se z hodin databáze s fake modelem; víc vzorků:
 * `QUEUE_LATENCY_SAMPLES=30 vendor/bin/pest tests/Integration/Queue/QueueLatencyTest.php`.
 * TODO(#329): změřit totéž na pilotním serveru.
 *
 * Limity platí pro stroj bez zátěže. V CI běží test souběžně s dalšími částmi sady na sdíleném
 * runneru se dvěma jádry (2. 12. 2026 tam vyšlo 2,03 s a medián 1,49 s), proto je tam násobí
 * `QUEUE_LATENCY_FACTOR` z `ci.yml`. První test rozdíl mezi probuzením a pollingem pozná i tak
 * (pojistka je 30 s); druhý pak hlídá jen hrubé zhoršení a přesné měření zůstává lokální a #329.
 */

/** Limit prodlevy v sekundách: lokálně přesně `$seconds`, v CI vynásobený koeficientem zátěže runneru. */
function queueLatencyLimit(float $seconds): float
{
    return $seconds * max(1.0, (float) (getenv('QUEUE_LATENCY_FACTOR') ?: 1));
}

it('konzumenti i workery čekají na probuzení, ne na polling', function () {
    // Pojistka 30 s je delší než limit čekání na odpověď: bez probuzení odpověď včas neodejde.
    $pipeline = new QueuePipeline(Companies::create('Hájek instalatérství'), sleep: 30);
    try {
        // První zpráva procesy zahřeje, druhá přijde, až čekají na prázdných frontách.
        $pipeline->sample();
        $legs = $pipeline->sample();
    } finally {
        $pipeline->stop();
    }

    expect($legs['before_turn'])->toBeLessThan(queueLatencyLimit(2.0))
        ->and($legs['after_turn'])->toBeLessThan(queueLatencyLimit(2.0));
});

it('bez zátěže je medián prodlevy front pod sekundu, ne v sekundách pollingu', function () {
    // Výchozí pojistky příkazů jako v docker-compose (events:work 1 s, workers:run 3 s).
    $pipeline = new QueuePipeline(Companies::create('Hájek instalatérství'));
    $count = max(1, (int) (getenv('QUEUE_LATENCY_SAMPLES') ?: 9));
    try {
        $pipeline->sample();
        $samples = array_map(fn () => $pipeline->sample(), range(1, $count));
    } finally {
        $pipeline->stop();
    }
    $summary = QueuePipeline::summary($samples);

    $labels = ['before_turn' => 'zpráva → tah', 'turn' => 'tah → odpověď zařazená', 'after_turn' => 'odpověď zařazená → odeslaná'];
    fwrite(STDERR, "\nProdleva front ({$count} vzorků, sekundy):\n");
    foreach ($summary as $leg => $stats) {
        fwrite(STDERR, sprintf("  %s medián %.3f  min %.3f  max %.3f\n", mb_str_pad($labels[$leg], 28), $stats['median'], $stats['min'], $stats['max']));
    }

    // Lokálně medián 0,06 s, v CI 0,23 s; polling dává 1,5–3 s. Limit 1 s je rezerva pro pomalý
    // runner a probouzení od pollingu pořád rozliší.
    expect($summary['before_turn']['median'])->toBeLessThan(queueLatencyLimit(1.0))
        ->and($summary['after_turn']['median'])->toBeLessThan(queueLatencyLimit(1.0));
});
