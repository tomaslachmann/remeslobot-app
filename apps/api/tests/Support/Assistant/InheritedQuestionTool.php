<?php

namespace Tests\Support\Assistant;

/**
 * Nástroj, který značku otázky řemeslníkovi jen dědí od předka (review #436 kolo 2 L1): v souboru
 * záměrně není klíčové slovo rozhraní. Architektonický test „nástroj aktéra nestaví“ ho musí najít
 * podle typu; předfiltr textem (review #430 L4) by ho vyřadil.
 */
final class InheritedQuestionTool extends QuestionToolBase {}
