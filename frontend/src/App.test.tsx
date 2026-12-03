import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { describe, expect, it, vi } from 'vitest';
import { AuthProvider } from './auth/AuthContext';
import { RequireAuth } from './auth/RequireAuth';
import { AppLayout } from './components/AppLayout';
import { DashboardPage } from './pages/DashboardPage';
import { LoginPage } from './pages/LoginPage';

const json = (body: unknown, status = 200) =>
  new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

const fakeApi: Record<string, unknown> = {
  '/api/login': {
    token_type: 'Bearer', access_token: 'test-token', expires_in: 300, expires_at: '2026-12-03T08:05:00Z',
    user: { id: 7, tenant_id: 3, username: 'demo.user', full_name: 'Demo User', role: 'receptionist' },
  },
  '/api/patients': { data: [], meta: { count: 12, active: 10, pending: 2 } },
  '/api/appointments': { data: [], meta: { count: 0 } },
  '/api/invoices': {
    data: [{
      id: 301, invoice_no: 'INV-TEST-0001', appointment_id: null, subtotal: 200, discount_percent: 10,
      insurance_coverage: 50, tax_amount: 16.2, total_due: 146.2, amount_paid: 0, balance: 146.2,
      payment_method: null, status: 'unpaid', issued_date: '2026-12-02', paid_at: null,
      patient: { id: 102, mrn: 'MRN-TEST-0002', full_name: 'Sam Lee' },
    }],
    meta: { count: 1 },
  },
  '/api/reports/revenue': { data: { from: null, to: null, total_billed: 0, total_collected: 0, outstanding: 0, doctors: [] } },
};

describe('login → dashboard', () => {
  it('logs in and shows the KPI cards', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      const path = new URL(String(input)).pathname;
      return json(fakeApi[path] ?? { error: { code: 'not_found', message: 'nope' } }, fakeApi[path] ? 200 : 404);
    });

    const router = createMemoryRouter(
      [
        { path: '/login', element: <LoginPage /> },
        { element: <RequireAuth><AppLayout /></RequireAuth>, children: [{ index: true, element: <DashboardPage /> }] },
      ],
      { initialEntries: ['/'] },
    );
    render(
      <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
        <AuthProvider>
          <RouterProvider router={router} />
        </AuthProvider>
      </QueryClientProvider>,
    );

    await userEvent.type(await screen.findByLabelText('Username'), 'demo.user');
    await userEvent.type(screen.getByLabelText('Password'), 'example-password');
    await userEvent.click(screen.getByRole('button', { name: 'Sign in' }));

    expect(await screen.findByText('Clinic overview')).toBeInTheDocument();
    expect(await screen.findByText('12')).toBeInTheDocument();
    expect(screen.getByText('10 active · 2 pending')).toBeInTheDocument();
    expect(await screen.findByText('Sam Lee')).toBeInTheDocument();
    expect(screen.getByText('Demo User')).toBeInTheDocument();
  });
});
