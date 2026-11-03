/** Odmítnutí z API: stálý strojový `code` a text pro člověka od serveru. */
export type Rejection = { code: string | null; message: string; retryAfter: number | null };

/** Server odmítl bez vysvětlení (prázdná 502, 500 bez `message`, HTML z proxy). */
export const SERVER_FAILURE_MESSAGE = 'Něco se pokazilo na naší straně. Zkus to znovu.';

/**
 * Přečte odmítnutí z chybové odpovědi generovaného klienta (`{message, code, retry_after}`).
 * Jediné místo, kde se chyba serveru mění na text pro člověka: když tělo není objekt nebo
 * v něm chybí `message`, dostane obecnou hlášku, takže žádná obrazovka neskončí potichu.
 */
export function rejectionOf(error: unknown): Rejection {
  if (typeof error !== 'object' || error === null) return { code: null, message: SERVER_FAILURE_MESSAGE, retryAfter: null };
  // TODO(#207): kontrakt u 422 popisuje jen chybu validace, i když server vrací i odmítnutí
  // s `code` (např. `consents_required`); proto se `code` čte podle přítomnosti pole. Až #207
  // doplní tvar odmítnutí do kontraktu, ať ho typ chyby z generovaného klienta nese sám.
  const code = 'code' in error && typeof error.code === 'string' ? error.code : null;
  const message = 'message' in error && typeof error.message === 'string' && error.message !== '' ? error.message : SERVER_FAILURE_MESSAGE;
  const retryAfter = 'retry_after' in error && typeof error.retry_after === 'number' ? error.retry_after : null;

  return { code, message, retryAfter };
}

/** Výpadek sítě uprostřed požadavku: odpověď nedorazila, akci jde zopakovat se stejným klíčem. */
export const networkFailure: Rejection = {
  code: 'network',
  message: 'Nepodařilo se spojit se serverem. Zkus to znovu.',
  retryAfter: null,
};

/** Akce neprošla; obrazovka ukáže `rejection.message`. */
export type Rejected = { status: 'rejected'; rejection: Rejection };

export function rejected(rejection: Rejection): Rejected {
  return { status: 'rejected', rejection };
}
