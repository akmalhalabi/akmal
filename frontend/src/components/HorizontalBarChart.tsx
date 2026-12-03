import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

export interface BarItem {
  label: string;
  value: number;
}

interface HorizontalBarChartProps {
  data: BarItem[];
  valueName: string;
  formatValue: (value: number) => string;
  formatAxis?: (value: number) => string;
}

/** Ranked horizontal bars (largest first). Colour: --chart-bar in dashboard.css. */
export function HorizontalBarChart({ data, valueName, formatValue, formatAxis = formatValue }: HorizontalBarChartProps) {
  const height = Math.max(220, data.length * 44 + 40);
  return (
    <div className="chart" style={{ height }} role="img" aria-label={`${valueName} ranking`}>
      <ResponsiveContainer width="100%" height="100%">
        <BarChart data={data} layout="vertical" margin={{ top: 0, right: 16, bottom: 0, left: 8 }} barCategoryGap={10}>
          <CartesianGrid horizontal={false} />
          <XAxis type="number" tickLine={false} axisLine={false} tickFormatter={(v: number) => formatAxis(v)} />
          <YAxis type="category" dataKey="label" tickLine={false} axisLine={false} width={130} />
          <Tooltip formatter={(value) => [formatValue(Number(value)), valueName]} />
          <Bar dataKey="value" name={valueName} className="bar-main" radius={[0, 4, 4, 0]} maxBarSize={22} />
        </BarChart>
      </ResponsiveContainer>
    </div>
  );
}
