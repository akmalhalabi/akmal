import { useMemo, useState } from 'react';
import { Link } from 'react-router';
import { useIsFetching, useQueryClient } from '@tanstack/react-query';
import { CalendarCheck, CalendarDays, CircleDollarSign, RefreshCw, TriangleAlert, Users, X } from 'lucide-react';
import type { Trend } from '../components/KpiCard';
import { Person } from '../components/Avatar';
import { HorizontalBarChart } from '../components/HorizontalBarChart';
import { KpiCard } from '../components/KpiCard';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { TrendAreaChart } from '../components/TrendAreaChart';
import { useAppointments, useInvoices, usePatients, useRevenue } from '../hooks/queries';
import {
  clinicDaysAgo,
  clinicMonthStart,
  clinicNow,
  clinicPreviousMonth,
  clinicToday,
  formatClinicDateTime,
  formatDate,
  formatMoney,
  formatMoneyCompact,
  formatNumber,
  formatShortDate,
  labelize,
  percentChange,
} from '../lib/format';

const RANGES = [
  { key: '7d', label: '7d', days: 7 },
  { key: '15d', label: '15d', days: 15 },
  { key: '1m', label: '1m', days: 30 },
  { key: '3m', label: '3m', days: 90 },
] as const;
type RangeKey = (typeof RANGES)[number]['key'];

export function DashboardPage() {
  const queryClient = useQueryClient();
  const isFetching = useIsFetching() > 0;
  const today = clinicToday();
  const monthRange = useMemo(() => ({ from: clinicMonthStart(), to: today }), [today]);
  const previousMonth = useMemo(() => clinicPreviousMonth(), [today]);
  const [rangeKey, setRangeKey] = useState<RangeKey>('15d');
  const [alertDismissed, setAlertDismissed] = useState(false);

  const patients = usePatients({});
  const appointments = useAppointments();
  const invoices = useInvoices();
  const revenue = useRevenue(monthRange);
  const revenuePrevious = useRevenue(previousMonth);

  /* Appointments: today vs yesterday, and the next scheduled ones ------------------------------ */
  const appointmentStats = useMemo(() => {
    const all = appointments.data?.data ?? [];
    const yesterday = clinicDaysAgo(1);
    const now = clinicNow();
    const todayCount = all.filter((a) => a.appointment_date.startsWith(today)).length;
    const yesterdayCount = all.filter((a) => a.appointment_date.startsWith(yesterday)).length;
    const upcoming = all
      .filter((a) => a.status === 'scheduled' && a.appointment_date >= now)
      .sort((a, b) => a.appointment_date.localeCompare(b.appointment_date))
      .slice(0, 8);
    const diff = todayCount - yesterdayCount;
    const trend: Trend = {
      direction: diff > 0 ? 'up' : diff < 0 ? 'down' : 'neutral',
      value: String(Math.abs(diff)),
      label: 'Since yesterday',
    };
    return { todayCount, upcoming, trend };
  }, [appointments.data, today]);

  /* Invoices: open balance and the billed-per-day series --------------------------------------- */
  const days = RANGES.find((r) => r.key === rangeKey)?.days ?? 15;
  const invoiceStats = useMemo(() => {
    const all = invoices.data?.data ?? [];
    const open = all.filter((i) => i.status === 'unpaid' || i.status === 'partial');
    const outstanding = open.reduce((sum, i) => sum + i.balance, 0);
    const topOpen = [...open].sort((a, b) => b.balance - a.balance).slice(0, 6);

    const byDay = new Map<string, number>();
    for (let n = days - 1; n >= 0; n -= 1) byDay.set(clinicDaysAgo(n), 0);
    for (const invoice of all) {
      if (invoice.status !== 'void' && byDay.has(invoice.issued_date)) {
        byDay.set(invoice.issued_date, (byDay.get(invoice.issued_date) ?? 0) + invoice.total_due);
      }
    }
    const series = [...byDay].map(([date, value]) => ({ label: formatShortDate(date), value: Math.round(value * 100) / 100 }));
    const billedInRange = series.reduce((sum, p) => sum + p.value, 0);
    return { open, outstanding, topOpen, series, billedInRange };
  }, [invoices.data, days]);

  /* Revenue: this month vs last month ---------------------------------------------------------- */
  const collected = revenue.data?.data.total_collected ?? 0;
  const billed = revenue.data?.data.total_billed ?? 0;
  const change = percentChange(collected, revenuePrevious.data?.data.total_collected ?? 0);
  const collectedTrend: Trend | undefined =
    change === null ? undefined : { direction: change >= 0 ? 'up' : 'down', value: `${Math.abs(change).toFixed(2)}%`, label: 'Since last month' };
  const doctorBars = (revenue.data?.data.doctors ?? []).map((d) => ({ label: d.doctor, value: d.billed }));

  const refreshAll = () => void queryClient.invalidateQueries();

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Clinic overview</h2>
          <p className="page__subtitle">All figures are live from the clinic system.</p>
        </div>
        <div className="page__actions">
          <div className="date-chip">
            <span className="date-chip__value">{formatDate(today)}</span>
            <span className="date-chip__icon" aria-hidden="true"><CalendarDays size={16} /></span>
          </div>
          <button type="button" className="btn btn--primary btn--icon" onClick={refreshAll} aria-label="Refresh data" disabled={isFetching}>
            <RefreshCw size={16} className={isFetching ? 'spin' : undefined} />
          </button>
        </div>
      </div>

      <div className="analytics-grid">
        <div className="kpi-stack">
          <KpiCard
            label="Total patients"
            value={formatNumber(patients.data?.meta.count ?? 0)}
            hint={patients.data ? `${patients.data.meta.active} active · ${patients.data.meta.pending} pending` : undefined}
            icon={Users}
            loading={patients.isLoading}
          />
          <KpiCard
            label="Appointments today"
            value={formatNumber(appointmentStats.todayCount)}
            trend={appointmentStats.trend}
            icon={CalendarCheck}
            loading={appointments.isLoading}
          />
          <KpiCard
            label="Collected this month"
            value={formatMoney(collected)}
            trend={collectedTrend}
            hint={`of ${formatMoney(billed)} billed`}
            progress={billed > 0 ? (collected / billed) * 100 : 0}
            icon={CircleDollarSign}
            loading={revenue.isLoading}
          />
        </div>

        <section className="panel">
          <div className="panel__body">
            {!alertDismissed && invoiceStats.open.length > 0 && (
              <div className="alert alert--warning" role="status" style={{ marginBottom: 24 }}>
                <TriangleAlert size={16} aria-hidden="true" />
                <span className="alert__text">
                  {invoiceStats.open.length} invoice{invoiceStats.open.length === 1 ? ' is' : 's are'} still open with{' '}
                  <strong>{formatMoney(invoiceStats.outstanding)}</strong> outstanding. <Link to="/invoices">Review billing →</Link>
                </span>
                <button type="button" className="alert__close" onClick={() => setAlertDismissed(true)} aria-label="Dismiss">
                  <X size={18} />
                </button>
              </div>
            )}
            <div className="panel__header" style={{ padding: 0, marginBottom: 16 }}>
              <h3 className="panel__title">Billing overview</h3>
              <div className="segmented" role="tablist" aria-label="Date range">
                {RANGES.map((r) => (
                  <button
                    key={r.key}
                    type="button"
                    role="tab"
                    aria-selected={rangeKey === r.key}
                    className={rangeKey === r.key ? 'segmented__btn segmented__btn--active' : 'segmented__btn'}
                    onClick={() => setRangeKey(r.key)}
                  >
                    {r.label}
                  </button>
                ))}
              </div>
            </div>
            {invoices.isLoading && <LoadingState />}
            {invoices.isError && <ErrorState error={invoices.error} onRetry={() => void invoices.refetch()} />}
            {invoices.data && (
              <>
                <div className="chart-summary">
                  <div>
                    <p className="chart-summary__label">Billed ({days} days)</p>
                    <p className="chart-summary__value">{formatMoney(invoiceStats.billedInRange)}</p>
                  </div>
                  <div>
                    <p className="chart-summary__label">Outstanding</p>
                    <p className="chart-summary__value text-danger">{formatMoney(invoiceStats.outstanding)}</p>
                  </div>
                </div>
                <TrendAreaChart data={invoiceStats.series} valueName="Billed" formatValue={formatMoney} formatAxis={formatMoneyCompact} />
              </>
            )}
          </div>
        </section>
      </div>

      <div className="dashboard-grid">
        <section className="panel panel--span-2">
          <header className="panel__header">
            <div>
              <h3 className="panel__title">Revenue by doctor</h3>
              <p className="panel__subtitle">Billed this month · {formatDate(monthRange.from)} – {formatDate(monthRange.to)}</p>
            </div>
            <Link to="/reports" className="btn btn--ghost btn--sm">Full report</Link>
          </header>
          <div className="panel__body">
            {revenue.isLoading && <LoadingState />}
            {revenue.isError && <ErrorState error={revenue.error} onRetry={() => void revenue.refetch()} />}
            {revenue.data && (doctorBars.length === 0
              ? <EmptyState message="No invoices this month yet." />
              : <HorizontalBarChart data={doctorBars} valueName="Billed" formatValue={formatMoney} formatAxis={formatMoneyCompact} />)}
          </div>
        </section>

        <section className="panel">
          <header className="panel__header">
            <h3 className="panel__title">Largest open invoices</h3>
            <Link to="/invoices" className="btn btn--ghost btn--sm">View all</Link>
          </header>
          <div className="panel__body panel__body--flush">
            {invoices.isLoading && <LoadingState />}
            {invoices.isError && <ErrorState error={invoices.error} onRetry={() => void invoices.refetch()} />}
            {invoices.data && (invoiceStats.topOpen.length === 0 ? <EmptyState message="No open invoices." /> : (
              <ul className="list">
                {invoiceStats.topOpen.map((invoice) => (
                  <li key={invoice.id} className="list__item">
                    <Person name={invoice.patient.full_name} detail={invoice.invoice_no} />
                    <div className="text-right">
                      <p className="list__primary">{formatMoney(invoice.balance)}</p>
                      <StatusBadge status={invoice.status} />
                    </div>
                  </li>
                ))}
              </ul>
            ))}
          </div>
        </section>
      </div>

      <section className="panel">
        <header className="panel__header">
          <h3 className="panel__title">Upcoming appointments</h3>
          <Link to="/appointments" className="btn btn--ghost btn--sm">View all</Link>
        </header>
        <div className="panel__body panel__body--flush">
          {appointments.isLoading && <LoadingState />}
          {appointments.isError && <ErrorState error={appointments.error} onRetry={() => void appointments.refetch()} />}
          {appointments.data && (appointmentStats.upcoming.length === 0 ? <EmptyState message="No upcoming appointments." /> : (
            <div className="table-wrap">
              <table className="table">
                <thead>
                  <tr><th>Patient</th><th>Date &amp; time</th><th>Doctor</th><th>Visit</th><th className="table__num">Fee</th><th>Status</th></tr>
                </thead>
                <tbody>
                  {appointmentStats.upcoming.map((a) => (
                    <tr key={a.id}>
                      <td><Person name={a.patient.full_name} detail={a.patient.mrn} /></td>
                      <td className="nowrap">{formatClinicDateTime(a.appointment_date)}</td>
                      <td>{a.doctor.full_name}</td>
                      <td className="nowrap" style={{ textTransform: 'capitalize' }}>{labelize(a.visit_type)}</td>
                      <td className="table__num">{formatMoney(a.consultation_fee)}</td>
                      <td><StatusBadge status={a.status} /></td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          ))}
        </div>
      </section>
    </>
  );
}
