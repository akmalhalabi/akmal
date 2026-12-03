import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { api } from '../api/endpoints';
import type { User } from '../api/schemas';
import { onUnauthorized, tokenStore } from '../api/tokenStore';

const SESSION_EXPIRED = 'Your session has expired. Please log in again.';

interface AuthContextValue {
  user: User | null;
  /** Message to show on the login page (e.g. "session expired"), or null. */
  notice: string | null;
  login: (username: string, password: string) => Promise<User>;
  logout: (notice?: string) => void;
}

const AuthContext = createContext<AuthContextValue | null>(null);

export function AuthProvider({ children }: { children: ReactNode }) {
  const queryClient = useQueryClient();
  const [user, setUser] = useState<User | null>(null);
  const [notice, setNotice] = useState<string | null>(null);

  const logout = useCallback(
    (message?: string) => {
      tokenStore.clear();
      queryClient.clear(); // drop all cached patient data from memory
      setUser(null);
      setNotice(message ?? null);
    },
    [queryClient],
  );

  // Any 401 from the API logs the user out.
  useEffect(() => onUnauthorized(() => logout(SESSION_EXPIRED)), [logout]);

  // Log out exactly when the token expires (there is no refresh token).
  useEffect(() => {
    if (user === null) return;
    const remaining = Math.max(0, tokenStore.expiresAt() - Date.now());
    const id = window.setTimeout(() => logout(SESSION_EXPIRED), remaining);
    return () => window.clearTimeout(id);
  }, [user, logout]);

  const login = useCallback(async (username: string, password: string) => {
    const result = await api.login(username, password);
    tokenStore.set(result.access_token, result.expires_in);
    setNotice(null);
    setUser(result.user);
    return result.user;
  }, []);

  const value = useMemo(() => ({ user, notice, login, logout }), [user, notice, login, logout]);
  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}

export function useAuth(): AuthContextValue {
  const context = useContext(AuthContext);
  if (context === null) {
    throw new Error('useAuth must be used inside <AuthProvider>.');
  }
  return context;
}
