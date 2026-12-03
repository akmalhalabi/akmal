import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';
import type { RevenueReport } from '../api/schemas';
import { formatMoney, formatMoneyCompact } from '../lib/format';

/** Billed vs collected per doctor. Colours come from --chart-1 / --chart-2 in dashboard.css. */
export function RevenueChart({ doctors }: { doctors: RevenueReport['doctors'] }) {
  return (
    <>
      <div className="chart-legend" aria-hidden="true">
        <span className="chart-legend__item">
          <span className="chart-legend__swatch chart-legend__swatch--1" /> Billed
        </span>
        <span className="chart-legend__item">
          <span className="chart-legend__swatch chart-legend__swatch--2" /> Collected
        </span>
      </div>
      <div className="chart" role="img" aria-label="Revenue billed and collected per doctor">
        <ResponsiveContainer width="100%" height="100%">
          <BarChart data={doctors} margin={{ top: 16, right: 8, bottom: 0, left: 8 }} barGap={4}>
            <CartesianGrid vertical={false} />
            <XAxis dataKey="doctor" tickLine={false} />
            <YAxis tickLine={false} axisLine={false} width={64} tickFormatter={(v: number) => formatMoneyCompact(v)} />
            <Tooltip formatter={(value) => formatMoney(Number(value))} />
            <Bar dataKey="billed" name="Billed" className="bar-billed" radius={[4, 4, 0, 0]} maxBarSize={36} />
            <Bar dataKey="collected" name="Collected" className="bar-collected" radius={[4, 4, 0, 0]} maxBarSize={36} />
          </BarChart>
        </ResponsiveContainer>
      </div>
    </>
  );
}
