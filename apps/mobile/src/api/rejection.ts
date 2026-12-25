import type { components } from '@remeslobot/contracts';

/** Tělo odmítnutí podle kontraktu (409, 422, 429): `code`, `message`, u 429 `retry_after`. */
type ServerRejection = components['schemas']['Rejection'];

/**
 * Kód odmítnutí, podle kterého aplikace jedná, z výčtu kontraktu (#1979). S `code` se porovnává
 * jen přes {@link isCode} a mapy podle kódu mají tenhle klíč, takže překlep nebo přejmenování
 * na serveru shodí kontrolu typů. Server může poslat i jiný kód: `code` zůstává řetězec.
 */
export type RejectionCode = components['schemas']['RejectionCode'];

/** Je kód odmítnutí ten očekávaný? Neznámý kód od novějšího serveru je prostě `false`. */
export function isCode<Code extends RejectionCode>(code: string | null | undefined, expected: Code): code is Code {
  return code === expected;
}

/** Hodnota z mapy podle kódu odmítnutí; kód, který mapa nezná (i neznámý ze serveru), dá `undefined`. */
export function byCode<Value>(values: Readonly<Partial<Record<RejectionCode, Value>>>, code: string | null | undefined): Value | undefined {
  const byAnyCode: Readonly<Partial<Record<string, Value>>> = values;

  return code == null ? undefined : byAnyCode[code];
}

/** Odmítnutí z API: stálý strojový `code` a text pro člověka od serveru. */
export type Rejection = {
  code: ServerRejection['code'] | null;
  message: ServerRejection['message'];
  retryAfter: NonNullable<ServerRejection['retry_after']> | null;
  /** Stav HTTP, když odpověď dorazila. Text se u různých chyb serveru liší, stav ne. */
  status?: number;
  /** Otázka, která nahradila tu zodpovězenou; jen u `already_decided` z odpovědi na návrh. */
  successorId?: string;
  /** Uložená volba otázky při souběhu odpovědí. */
  decidedOption?: string;
};

/**
 * Server odmítl bez vysvětlení (prázdná 502, 500 bez `message`, HTML z proxy). Stejný text posílá
 * server u 500 (`GenericErrorMessages::MESSAGES` v `apps/api`): kdo mění jeden, mění oba.
 */
export const SERVER_FAILURE_MESSAGE = 'Něco se pokazilo na naší straně. Zkus to znovu.';

export function isRejection(value: unknown): value is Rejection {
  return typeof value === 'object' && value !== null && 'message' in value && 'code' in value;
}

/**
 * Přečte odmítnutí z chybové odpovědi generovaného klienta (`components['schemas']['Rejection']`).
 * Jediné místo, kde se chyba serveru mění na text pro člověka. Mimo kontrakt může přijít cokoli
 * (prázdná 502, HTML z proxy, 500 bez `message`), proto se pole ověřují: když tělo není objekt
 * nebo v něm chybí `message`, dostane obecnou hlášku, takže žádná obrazovka neskončí potichu.
 */
export function rejectionOf(error: unknown): Rejection {
  if (typeof error !== 'object' || error === null) return { code: null, message: SERVER_FAILURE_MESSAGE, retryAfter: null };
  const body: { [Field in keyof ServerRejection]?: unknown } & { successor_id?: unknown; decided_option?: unknown } = error;
  const code = typeof body.code === 'string' ? body.code : null;
  const message = typeof body.message === 'string' && body.message !== '' ? body.message : SERVER_FAILURE_MESSAGE;
  const retryAfter = typeof body.retry_after === 'number' ? body.retry_after : null;

  return {
    code,
    message,
    retryAfter,
    ...(typeof body.successor_id === 'string' ? { successorId: body.successor_id } : {}),
    ...(typeof body.decided_option === 'string' ? { decidedOption: body.decided_option } : {}),
  };
}

/** Odmítnutí z chyby, kterou zachytil `catch`: hotové nechá být, z čehokoli jiného ho přečte ({@link rejectionOf}). */
export function asRejection(error: unknown): Rejection {
  return isRejection(error) ? error : rejectionOf(error);
}

/** Výpadek sítě uprostřed požadavku: odpověď nedorazila, akci jde zopakovat se stejným klíčem. */
export const networkFailure: Rejection = {
  code: 'network',
  message: 'Nepodařilo se spojit se serverem. Zkus to znovu.',
  retryAfter: null,
};

export function isNetworkFailure(error: unknown): boolean {
  return isRejection(error) && error.code === networkFailure.code;
}

/** Akce neprošla; obrazovka ukáže `rejection.message`. */
export type Rejected = { status: 'rejected'; rejection: Rejection };

export function rejected(rejection: Rejection): Rejected {
  return { status: 'rejected', rejection };
}

/** Selhání, které může samo přejít: výpadek sítě nebo chyba serveru včetně údržby. Odmítnutí (401, 403, 422) se opakováním nezmění. */
export function isTemporaryFailure(error: unknown): boolean {
  return isNetworkFailure(error) || (isRejection(error) && (error.status ?? 0) >= 500);
}
