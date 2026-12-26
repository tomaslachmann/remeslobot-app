/** Chybová odpověď `/internal/phone/*` (`phone/error.json`): 401, 404 a 422. */
export type PhoneError = { code: 'invalid_signature' | 'unknown_call' | 'invalid_request'; message: string };
