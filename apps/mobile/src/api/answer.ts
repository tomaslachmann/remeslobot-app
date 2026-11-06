import { networkFailure, rejectionOf } from './rejection';

/** Data odpovědi, nebo vyhozené odmítnutí; výpadek sítě uprostřed požadavku je `networkFailure`. */
export async function answer<Data>(request: Promise<{ data?: Data; error?: unknown; response?: Response }>): Promise<Data> {
  let response: { data?: Data; error?: unknown; response?: Response };
  try {
    response = await request;
  } catch {
    throw networkFailure;
  }
  if (response.data === undefined) {
    const rejection = rejectionOf(response.error);
    throw response.response ? { ...rejection, status: response.response.status } : rejection;
  }

  return response.data;
}
