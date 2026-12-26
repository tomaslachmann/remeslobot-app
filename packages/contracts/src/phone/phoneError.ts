export const UNPROCESSABLE_CODES = ['invalid_request', 'invalid_utf8', 'unknown_number'] as const;

/** Chybová odpověď `/internal/phone/*` (`phone/error.json`): 401, 404 a 422. */
export type PhoneError = { code: 'invalid_signature' | 'unknown_call' | (typeof UNPROCESSABLE_CODES)[number]; message: string };
