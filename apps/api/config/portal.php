<?php

return [
    // Klíč tokenů odkazů do portálu ve zprávách (#277, dodatek ADR 0047), odděleně od APP_KEY; viz `PORTAL_LINK_KEY`
    // v `.env.example`. Prázdný = odvozený z APP_KEY s pevným kontextem (`PortalLinks`).
    'link_key' => env('PORTAL_LINK_KEY'),
];
