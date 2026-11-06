import { networkFailure, rejectionOf } from './rejection';

/** Data odpovědi, nebo vyhozené odmítnutí; výpadek sítě uprostřed požadavku je `networkFailure`. */
export async function answer<Data>(request: Promise<{ data?: Data; error?: unknown }>): Promise<Data> {
  let response: { data?: Data; error?: unknown };
  try {
    response = await request;
  } catch {
    throw networkFailure;
  }
  if (response.data === undefined) throw rejectionOf(response.error);

  return response.data;
}
