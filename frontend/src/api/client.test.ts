import { afterEach, describe, expect, it, vi } from 'vitest';
import { z } from 'zod';
import { ApiError, apiJson } from './client';
import { onUnauthorized, tokenStore } from './tokenStore';

function mockFetch(status: number, body: unknown, headers: Record<string, string> = {}) {
  return vi.spyOn(globalThis, 'fetch').mockResolvedValue(
    new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', ...headers } }),
  );
}

afterEach(() => tokenStore.clear());

describe('apiJson', () => {
  it('sends the Bearer token and validates the response', async () => {
    tokenStore.set('test-token', 300);
    const fetchSpy = mockFetch(200, { data: { ok: true } });

    const result = await apiJson('/api/me', z.object({ data: z.object({ ok: z.boolean() }) }));

    expect(result.data.ok).toBe(true);
    const init = fetchSpy.mock.calls[0]?.[1];
    expect((init?.headers as Record<string, string>).Authorization).toBe('Bearer test-token');
  });

  it('sends Content-Type and a JSON object body on POST', async () => {
    const fetchSpy = mockFetch(200, { ok: true });
    await apiJson('/api/login', z.object({ ok: z.boolean() }), { method: 'POST', auth: false });
    const init = fetchSpy.mock.calls[0]?.[1];
    expect((init?.headers as Record<string, string>)['Content-Type']).toBe('application/json');
    expect(init?.body).toBe('{}');
  });

  it('turns the API error shape into an ApiError with the field', async () => {
    tokenStore.set('test-token', 300);
    mockFetch(422, { error: { code: 'validation_failed', message: 'dob must be a date.', details: { field: 'dob' } } });

    await expect(apiJson('/api/patients', z.unknown(), { method: 'POST' })).rejects.toMatchObject({
      status: 422,
      code: 'validation_failed',
      field: 'dob',
    });
  });

  it('clears the token and notifies on 401', async () => {
    tokenStore.set('test-token', 300);
    const listener = vi.fn();
    const unsubscribe = onUnauthorized(listener);
    mockFetch(401, { error: { code: 'invalid_token', message: 'The token is invalid or has expired.' } });

    await expect(apiJson('/api/me', z.unknown())).rejects.toBeInstanceOf(ApiError);
    expect(tokenStore.get()).toBeNull();
    expect(listener).toHaveBeenCalledOnce();
    unsubscribe();
  });

  it('reads Retry-After on 503', async () => {
    tokenStore.set('test-token', 300);
    mockFetch(503, { error: { code: 'service_unavailable', message: 'Busy.' } }, { 'Retry-After': '30' });
    await expect(apiJson('/api/patients', z.unknown())).rejects.toMatchObject({ status: 503, retryAfterSeconds: 30 });
  });

  it('does not call fetch without a token', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch');
    await expect(apiJson('/api/me', z.unknown())).rejects.toMatchObject({ code: 'unauthorized' });
    expect(fetchSpy).not.toHaveBeenCalled();
  });
});
