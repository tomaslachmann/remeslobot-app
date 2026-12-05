<?php

return [
    // Klíč tokenů odkazů do portálu ve zprávách (#277, dodatek ADR 0047), odděleně od APP_KEY; viz `PORTAL_LINK_KEY`
    // v `.env.example`. Ve výrobě povinný; jinde prázdný = odvozený z APP_KEY
    // s pevným kontextem (`DerivedLinkTokens`).
    'link_key' => env('PORTAL_LINK_KEY'),
    // Předchozí klíče odkazů oddělené čárkou: odkaz vydaný před výměnou klíče má otisk z předchozího (DerivedLinkTokens).
    'previous_link_keys' => env('PORTAL_LINK_PREVIOUS_KEYS', ''),
];
