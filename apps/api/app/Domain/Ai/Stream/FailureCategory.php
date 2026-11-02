<?php

namespace App\Domain\Ai\Stream;

/**
 * Proč volání selhalo, jak to vidí příjemce událostí. Detail chyby (tělo odpovědi poskytovatele,
 * stav HTTP) jde jen do záznamu volání (`model_calls.error`), ne do streamu.
 */
enum FailureCategory: string
{
    /** Poskytovatel, síť nebo stream. */
    case Provider = 'provider';

    /** Odpověď přišla, ale v tahu se ji nepodařilo zaznamenat, takže se nepoužije. */
    case NotRecorded = 'not_recorded';

    /**
     * Obecná zpráva pro příjemce (aplikaci), bez detailu od poskytovatele.
     */
    public function message(): string
    {
        return match ($this) {
            self::Provider => 'Model teď neodpověděl.',
            self::NotRecorded => 'Odpověď modelu se nepodařilo uložit.',
        };
    }
}
