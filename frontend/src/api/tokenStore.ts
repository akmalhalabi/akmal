/**
 * Holds the JWT in memory only (never localStorage, never logged).
 * A page reload means logging in again - this is intentional (see API guide 3.6).
 */
let accessToken: string | null = null;
let expiresAtMs = 0;

export const tokenStore = {
  /** Current token, or null when missing or expired. */
  get(): string | null {
    if (accessToken !== null && Date.now() >= expiresAtMs) {
      accessToken = null;
      expiresAtMs = 0;
    }
    return accessToken;
  },

  /** Save a token. expiresInSeconds comes from the login response (expires_in). */
  set(token: string, expiresInSeconds: number): void {
    accessToken = token;
    expiresAtMs = Date.now() + expiresInSeconds * 1000;
  },

  clear(): void {
    accessToken = null;
    expiresAtMs = 0;
  },

  /** Expiry as a millisecond timestamp (0 when logged out). */
  expiresAt(): number {
    return expiresAtMs;
  },
};

type Listener = () => void;
let unauthorizedListener: Listener | null = null;

/** The AuthProvider registers here to be told when the API answers 401. Returns an unsubscribe. */
export function onUnauthorized(listener: Listener): () => void {
  unauthorizedListener = listener;
  return () => {
    if (unauthorizedListener === listener) {
      unauthorizedListener = null;
    }
  };
}

export function notifyUnauthorized(): void {
  unauthorizedListener?.();
}
