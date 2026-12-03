import { labelize } from '../lib/format';

/** Coloured pill for any status value (patient, appointment or invoice). CSS: .badge--<status> */
export function StatusBadge({ status }: { status: string }) {
  return <span className={`badge badge--${status}`}>{labelize(status)}</span>;
}
