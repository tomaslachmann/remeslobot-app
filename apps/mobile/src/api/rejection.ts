/** Odmítnutí z API: stálý strojový `code` a text pro člověka od serveru. */
export type Rejection = { code: string | null; message: string; retryAfter: number | null };

/** Přečte odmítnutí z chybové odpovědi generovaného klienta (`{message, code, retry_after}`). */
export function rejectionOf(error: object | undefined): Rejection {
  if (error === undefined) return { code: null, message: '', retryAfter: null };
  // TODO(#207): kontrakt u 422 popisuje jen chybu validace, i když server vrací i odmítnutí
  // s `code` (např. `consents_required`); proto se `code` čte podle přítomnosti pole. Až #207
  // doplní tvar odmítnutí do kontraktu, ať ho typ chyby z generovaného klienta nese sám.
  const code = 'code' in error && typeof error.code === 'string' ? error.code : null;
  const message = 'message' in error && typeof error.message === 'string' ? error.message : '';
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
