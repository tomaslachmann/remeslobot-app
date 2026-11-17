<?php

namespace App\Domain\Push;

/** Jak dopadlo odeslání jedné zprávy na jedno zařízení. */
enum PushResult: string
{
    /** Poskytovatel zprávu přijal. */
    case Sent = 'sent';

    /** Poskytovatel token odmítl jako neplatný nebo zrušený: patří se ho smazat. */
    case InvalidToken = 'invalid_token';

    /** Poskytovatel není nakonfigurovaný (klíče dodá zakladatel, TODO(#20)); nic se nevolalo. */
    case Unconfigured = 'unconfigured';

    /** Poskytovatel neodpověděl nebo odpověděl chybou; token je dál platný. */
    case Failed = 'failed';
}
