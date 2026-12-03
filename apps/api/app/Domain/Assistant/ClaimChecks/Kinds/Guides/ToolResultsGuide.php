<?php

namespace App\Domain\Assistant\ClaimChecks\Kinds\Guides;

use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\SearchAnswer\SearchAnswerCheck;

/**
 * Věty instrukcí o výsledcích nástrojů z tohoto tahu (`results`, {@see CheckFacts::results()}), které sdílí kontrola
 * odpovědi v rozhovoru ({@see ConversationAnswerCheck}, #1717) a kontrola věty hledání ({@see SearchAnswerCheck}, #1734):
 * co je opora z výsledku a že dřívější tahy a odpovědi oporou nejsou se mění na jednom místě. Co kontrola hledá, říká
 * každý druh sám.
 */
final class ToolResultsGuide
{
    /** Popis podkladu `results` v seznamu podkladů. */
    public const string RESULTS = 'results: co parťákovi v tomhle tahu vrátily nástroje (tool, input a result)';

    /** Kdy částka z výsledku nástroje oporu má, i když ji spočítal sám nástroj. */
    public const string SUPPORTED = 'Oporu má částka, která v některém result doslova stojí a slova u ní sedí na to, co ten result říká (jiný doklad, jiné období, jiný druh, jiní lidé oporu nedávají). To platí i pro částku, kterou spočítal sám nástroj (rozdíl, součet, zbývající doplatek), a pro částku v textu karty ve výsledku: co v result stojí, oporu má.';

    /** Dřívější tahy a dřívější odpovědi parťáka oporou nejsou. */
    public const string EARLIER = 'Co parťák věděl z dřívějších tahů nebo řekl ve svých dřívějších odpovědích a v podkladech výše není, oporu nemá.';
}
