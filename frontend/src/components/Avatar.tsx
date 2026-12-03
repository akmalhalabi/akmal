import { initials } from '../lib/format';

/** Initials in a circle, next to a name and an optional second line. */
export function Person({ name, detail }: { name: string; detail?: string }) {
  return (
    <span className="person">
      <span className="person__avatar" aria-hidden="true">{initials(name)}</span>
      <span>
        <span className="table__strong">{name}</span>
        {detail && <span className="table__muted table__mono" style={{ display: 'block' }}>{detail}</span>}
      </span>
    </span>
  );
}
