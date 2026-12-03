/**
 * Tiny per-browser UI preferences (theme, collapsed sidebar). NEVER store tokens or patient data here.
 * Storage can be blocked (private mode), so every access is wrapped in try/catch.
 */
export function readPreference(key: string): string | null {
  try {
    return window.localStorage.getItem(`medcare.${key}`);
  } catch {
    return null;
  }
}

export function writePreference(key: string, value: string | null): void {
  try {
    if (value === null) window.localStorage.removeItem(`medcare.${key}`);
    else window.localStorage.setItem(`medcare.${key}`, value);
  } catch {
    // ignore: preferences are optional
  }
}
