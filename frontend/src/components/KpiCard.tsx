import type { LucideIcon } from 'lucide-react';
import { ArrowDown, ArrowUp, Minus } from 'lucide-react';

export interface Trend {
  direction: 'up' | 'down' | 'neutral';
  /** Short value such as "5.27%" or "3". */
  value: string;
  /** Text after the value, such as "Since last month". */
  label: string;
}

interface KpiCardProps {
  label: string;
  value: string;
  icon: LucideIcon;
  tone?: 'blue' | 'green' | 'amber' | 'rose' | 'plain';
  trend?: Trend;
  hint?: string;
  /** 0-100: shows a progress bar under the value. */
  progress?: number;
  loading?: boolean;
}

const TREND_ICONS = { up: ArrowUp, down: ArrowDown, neutral: Minus } as const;

export function KpiCard({ label, value, icon: Icon, tone = 'plain', trend, hint, progress, loading = false }: KpiCardProps) {
  const TrendIcon = trend ? TREND_ICONS[trend.direction] : null;
  return (
    <article className="kpi-card">
      <div className={`kpi-card__icon kpi-card__icon--${tone}`} aria-hidden="true">
        <Icon size={26} strokeWidth={1.6} />
      </div>
      <div className="kpi-card__body">
        <p className="kpi-card__label">{label}</p>
        {loading ? (
          <span className="skeleton" style={{ width: 120, height: 34, margin: '12px 0 8px' }} />
        ) : (
          <p className="kpi-card__value">{value}</p>
        )}
        {!loading && (trend || hint) && (
          <p className="kpi-card__footer">
            {trend && TrendIcon && (
              <span className={`trend trend--${trend.direction}`}>
                <TrendIcon size={14} strokeWidth={2.5} aria-hidden="true" /> {trend.value}
              </span>
            )}
            <span className="kpi-card__hint">{trend ? trend.label : hint}</span>
          </p>
        )}
        {!loading && progress !== undefined && (
          <div className="progress" role="progressbar" aria-valuenow={Math.round(progress)} aria-valuemin={0} aria-valuemax={100}>
            <div className="progress__bar" style={{ width: `${Math.max(0, Math.min(100, progress))}%` }} />
          </div>
        )}
      </div>
    </article>
  );
}
