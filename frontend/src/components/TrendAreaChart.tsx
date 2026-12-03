import { Area, AreaChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

export interface TrendPoint {
  label: string; // x-axis text, e.g. "2 Dec"
  value: number;
}

interface TrendAreaChartProps {
  data: TrendPoint[];
  valueName: string;
  formatValue: (value: number) => string;
  formatAxis?: (value: number) => string;
}

/** Smooth green area chart. Colours: --chart-area in dashboard.css. */
export function TrendAreaChart({ data, valueName, formatValue, formatAxis = formatValue }: TrendAreaChartProps) {
  return (
    <div className="chart chart--tall" role="img" aria-label={`${valueName} over time`}>
      <ResponsiveContainer width="100%" height="100%">
        <AreaChart data={data} margin={{ top: 12, right: 12, bottom: 0, left: 0 }}>
          <defs>
            <linearGradient id="medcare-area-gradient" x1="0" y1="0" x2="0" y2="1">
              <stop offset="0%" className="area-gradient-top" />
              <stop offset="100%" className="area-gradient-bottom" />
            </linearGradient>
          </defs>
          <CartesianGrid vertical={false} />
          <XAxis dataKey="label" tickLine={false} axisLine={false} minTickGap={16} tickMargin={10} />
          <YAxis tickLine={false} axisLine={false} width={64} tickFormatter={(v: number) => formatAxis(v)} />
          <Tooltip formatter={(value) => [formatValue(Number(value)), valueName]} />
          <Area type="monotone" dataKey="value" name={valueName} className="area-main" activeDot={{ r: 5, strokeWidth: 2 }} />
        </AreaChart>
      </ResponsiveContainer>
    </div>
  );
}
