<?php

namespace App\Domain\Proposals\Commands;

/**
 * Karta, která po souhlasu pošle zákazníkovi zprávu, a znění té zprávy (#1978): jedna definice pro to, co Bára o čekající
 * kartě ví jako data (složka, `message_if_approved`), i když věta nad kartou znění neopakuje. Schopnost má příkaz, který zprávu nese
 * ve vstupu (krok zprávy řemeslníka, náhled karty dokladu), řetěz, který ji vezme z prvního takového kroku, i druh
 * návrhu schválení, který ji předá ze svého příkazu. Kdo ji nemá, znění zprávy nenese. Kód text nečte, jen vybírá pole.
 */
interface CarriesMessageText
{
    /**
     * Znění zprávy zákazníkovi ve vstupu příkazu (u druhu návrhu v obsahu karty); `null`, když ho nenese.
     *
     * @param  array<string, mixed>  $input  uložený vstup příkazu nebo obsah karty
     */
    public function messageText(array $input): ?string;
}
