import { isRejection } from '@/api/rejection';

/** `throwOnError` dotazů: chybu v kódu (ne odmítnutí z API) dotaz vyhodí při renderu, ať ji chytí error boundary. */
export const throwUnlessRejection = (error: unknown) => !isRejection(error);
