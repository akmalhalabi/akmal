import { useState, type FormEvent } from 'react';
import { CircleDollarSign, Download, Receipt, Wallet } from 'lucide-react';
import { errorMessage } from '../api/client';
import { api, type DateRange } from '../api/endpoints';
import { KpiCard } from '../components/KpiCard';
import { RevenueChart } from '../components/RevenueChart';
import { EmptyState, ErrorState, FormAlert, LoadingState } from '../components/States';
import { useRevenue } from '../hooks/queries';
import { clinicMonthStart, clinicToday, formatDate, formatMoney } from '../lib/format';

export function ReportsPage() {
  const [from, setFrom] = useState(clinicMonthStart());
  const [to, setTo] = useState(clinicToday());
  const [range, setRange] = useState<DateRange>({ from, to });
  const [formError, setFormError] = useState<string | null>(null);
  const [downloading, setDownloading] = useState(false);
  const report = useRevenue(range);

  const apply = (event: FormEvent) => {
    event.preventDefault();
    if ((from === '') !== (to === '')) return setFormError('Choose both dates, or clear both for all time.');
    if (from !== '' && from > to) return setFormError('"From" must not be after "To".');
    setFormError(null);
    setRange(from === '' ? {} : { from, to });
  };

  const downloadCsv = async () => {
    setDownloading(true);
    setFormError(null);
    try {
      // A plain <a href> cannot send the Bearer token, so fetch the file and save the blob.
      const blob = await api.revenueCsv(range);
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = 'clinic_report.csv';
      link.click();
      URL.revokeObjectURL(url);
    } catch (error) {
      setFormError(errorMessage(error));
    } finally {
      setDownloading(false);
    }
  };

  const data = report.data?.data;

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">Revenue report</h2>
          <p className="page__subtitle">Void invoices are excluded.</p>
        </div>
        <div className="page__actions">
          <button type="button" className="btn btn--secondary" onClick={() => void downloadCsv()} disabled={downloading}>
            <Download size={16} aria-hidden="true" /> {downloading ? 'Preparing…' : 'Export CSV'}
          </button>
        </div>
      </div>

      <form className="toolbar" onSubmit={apply}>
        <label className="row">From <input type="date" className="input" value={from} onChange={(e) => setFrom(e.target.value)} /></label>
        <label className="row">To <input type="date" className="input" value={to} onChange={(e) => setTo(e.target.value)} /></label>
        <button type="submit" className="btn btn--primary">Apply</button>
      </form>
      <div style={{ marginBottom: 16 }}><FormAlert message={formError} /></div>

      <section className="kpi-grid" aria-label="Report totals">
        <KpiCard label="Billed" value={formatMoney(data?.total_billed ?? 0)} icon={Receipt} tone="blue" loading={report.isLoading} />
        <KpiCard label="Collected" value={formatMoney(data?.total_collected ?? 0)} icon={CircleDollarSign} tone="green" loading={report.isLoading} />
        <KpiCard label="Outstanding" value={formatMoney(data?.outstanding ?? 0)} icon={Wallet} tone="rose" loading={report.isLoading} />
      </section>

      <section className="panel">
        <header className="panel__header">
          <h3 className="panel__title">By doctor</h3>
          <span className="panel__subtitle">{data?.from && data.to ? `${formatDate(data.from)} – ${formatDate(data.to)}` : 'All time'}</span>
        </header>
        <div className="panel__body">
          {report.isLoading && <LoadingState />}
          {report.isError && <ErrorState error={report.error} onRetry={() => void report.refetch()} />}
          {data && (data.doctors.length === 0 ? <EmptyState message="No invoices in this period." /> : (
            <div className="stack">
              <RevenueChart doctors={data.doctors} />
              <div className="table-wrap">
                <table className="table">
                  <thead>
                    <tr><th>Doctor</th><th className="table__num">Billed</th><th className="table__num">Collected</th><th className="table__num">Invoices</th></tr>
                  </thead>
                  <tbody>
                    {data.doctors.map((d) => (
                      <tr key={d.doctor}>
                        <td className="table__strong">{d.doctor}</td>
                        <td className="table__num">{formatMoney(d.billed)}</td>
                        <td className="table__num">{formatMoney(d.collected)}</td>
                        <td className="table__num">{d.invoices.length}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          ))}
        </div>
      </section>
    </>
  );
}
