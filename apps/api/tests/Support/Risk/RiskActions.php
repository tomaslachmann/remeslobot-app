<?php

namespace Tests\Support\Risk;

/**
 * Co testovací akce tříd rizika opravdu provedly (přehraný výsledek `Actions::run` je neprovede).
 */
final class RiskActions
{
    /** @var list<class-string> */
    public static array $executed = [];
}
