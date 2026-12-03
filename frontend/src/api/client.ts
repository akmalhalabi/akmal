import { z } from 'zod';
import { API_BASE_URL, REQUEST_TIMEOUT_MS } from '../config';
import { notifyUnauthorized, tokenStore } from './tokenStore';

/** Every failed request becomes an ApiError. Switch on `code`, show `message`, highlight `field`. */
export class ApiError extends Error {
  readonly status: number;
  readonly code: string;
  readonly field: string | undefined;
  readonly retryAfterSeconds: number | undefined;

  constructor(status: number, code: string, message: string, field?: string, retryAfterSeconds?: number) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.field = field;
    this.retryAfterSeconds = retryAfterSeconds;
  }
}

const errorBodySchema = z.object({
  error: z.object({
    code: z.string(),
    message: z.string(),
    details: z.object({ field: z.string().optional() }).optional(),
  }),
});

export type QueryParams = Record<string, string | undefined>;

export interface RequestOptions {
  method?: 'GET' | 'POST';
  /** JSON body for POST. Sent as {} when omitted (the API requires a JSON object). */
  body?: unknown;
  /** Query string values. Empty strings and undefined are skipped. */
  query?: QueryParams;
  /** false only for /api/login and /api/health. */
  auth?: boolean;
  /** TanStack Query passes this so leaving a page cancels the request. */
  signal?: AbortSignal;
}

function buildUrl(path: string, query?: QueryParams): string {
  const url = new URL(`${API_BASE_URL}${path}`, window.location.origin);
  for (const [key, value] of Object.entries(query ?? {})) {
    if (value !== undefined && value !== '') {
      url.searchParams.set(key, value);
    }
  }
  return url.toString();
}

async function toApiError(response: Response, authenticated: boolean): Promise<ApiError> {
  const retryHeader = Number(response.headers.get('Retry-After'));
  const retryAfter = Number.isFinite(retryHeader) && retryHeader > 0 ? retryHeader : undefined;

  let parsed: z.infer<typeof errorBodySchema> | null = null;
  try {
    const result = errorBodySchema.safeParse(await response.json());
    parsed = result.success ? result.data : null;
  } catch {
    parsed = null; // not JSON (e.g. proxy error page)
  }

  if (response.status === 401 && authenticated) {
    tokenStore.clear();
    notifyUnauthorized();
  }

  if (parsed !== null) {
    const { code, message, details } = parsed.error;
    return new ApiError(response.status, code, message, details?.field, retryAfter);
  }
  if (response.status === 503) {
    return new ApiError(503, 'service_unavailable', 'The service is temporarily unavailable. Please retry shortly.', undefined, retryAfter);
  }
  return new ApiError(response.status, `http_${response.status}`, 'Unexpected server response.');
}

async function send(path: string, options: RequestOptions): Promise<Response> {
  const method = options.method ?? 'GET';
  const authenticated = options.auth !== false;
  const headers: Record<string, string> = { Accept: 'application/json' };

  if (authenticated) {
    const token = tokenStore.get();
    if (token === null) {
      notifyUnauthorized();
      throw new ApiError(401, 'unauthorized', 'Please log in.');
    }
    headers.Authorization = `Bearer ${token}`;
  }

  let body: string | undefined;
  if (method === 'POST') {
    headers['Content-Type'] = 'application/json';
    body = JSON.stringify(options.body ?? {});
  }

  const timeout = AbortSignal.timeout(REQUEST_TIMEOUT_MS);
  const signal = options.signal ? AbortSignal.any([options.signal, timeout]) : timeout;

  let response: Response;
  try {
    response = await fetch(buildUrl(path, options.query), {
      method,
      headers,
      body,
      signal,
      credentials: 'omit', // the API never uses cookies
      cache: 'no-store',
    });
  } catch (error) {
    if (options.signal?.aborted) {
      throw error; // cancelled by the caller: let TanStack Query handle it
    }
    if (timeout.aborted) {
      throw new ApiError(0, 'timeout', 'The server took too long to respond.');
    }
    throw new ApiError(0, 'network_error', 'Cannot reach the server. Check your connection.');
  }

  if (!response.ok) {
    throw await toApiError(response, authenticated);
  }
  return response;
}

/** Calls the API and validates the JSON response with a zod schema. */
export async function apiJson<S extends z.ZodType>(path: string, schema: S, options: RequestOptions = {}): Promise<z.output<S>> {
  const response = await send(path, options);
  const json: unknown = await response.json();
  const result = schema.safeParse(json);
  if (!result.success) {
    // Log only WHICH fields were wrong, never the values (they may contain patient data).
    if (import.meta.env.DEV) {
      console.warn('[api] unexpected response shape for', path, result.error.issues.map((i) => i.path.join('.')));
    }
    throw new ApiError(response.status, 'unexpected_response', 'The server sent an unexpected response.');
  }
  return result.data;
}

/** Calls the API and returns the raw body as a Blob (CSV download). */
export async function apiBlob(path: string, options: RequestOptions = {}): Promise<Blob> {
  const response = await send(path, options);
  return response.blob();
}

/** User-facing text for any error thrown by a query or mutation. */
export function errorMessage(error: unknown): string {
  if (error instanceof ApiError) {
    return error.message;
  }
  return 'Something went wrong. Please try again.';
}

/** TanStack Query retry rule: retry only temporary failures, and only for reads. */
export function shouldRetryQuery(failureCount: number, error: unknown): boolean {
  if (!(error instanceof ApiError)) {
    return false;
  }
  const temporary = error.status === 503 || error.code === 'network_error' || error.code === 'timeout';
  return temporary && failureCount < 2;
}

/** Wait the server's Retry-After (capped at 30 s), otherwise back off 1 s, 2 s, 4 s... */
export function retryDelayMs(attempt: number, error: unknown): number {
  if (error instanceof ApiError && error.retryAfterSeconds !== undefined) {
    return Math.min(error.retryAfterSeconds, 30) * 1000;
  }
  return Math.min(1000 * 2 ** attempt, 8000);
}
