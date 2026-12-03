import { Link, useParams } from 'react-router';
import { ApiError } from '../api/client';
import { EmptyState, ErrorState, LoadingState } from '../components/States';
import { StatusBadge } from '../components/StatusBadge';
import { usePatient } from '../hooks/queries';
import { formatClinicDateTime, formatDate } from '../lib/format';

const GENDER_LABELS: Record<string, string> = { M: 'Male', F: 'Female', O: 'Other' };

export function PatientDetailPage() {
  const id = Number(useParams().id);
  const patient = usePatient(id);

  if (!Number.isInteger(id) || id <= 0) return <EmptyState message="Patient not found." />;
  if (patient.isLoading) return <LoadingState />;
  if (patient.isError) {
    return patient.error instanceof ApiError && patient.error.status === 404
      ? <EmptyState message="Patient not found." />
      : <ErrorState error={patient.error} onRetry={() => void patient.refetch()} />;
  }
  const p = patient.data?.data;
  if (!p) return null;

  return (
    <>
      <div className="page__header">
        <div>
          <h2 className="page__title">{p.full_name}</h2>
          <p className="page__subtitle">MRN {p.mrn}</p>
        </div>
        <div className="page__actions">
          <Link to="/patients" className="btn btn--secondary">Back to patients</Link>
        </div>
      </div>
      <section className="panel">
        <header className="panel__header">
          <h3 className="panel__title">Patient details</h3>
          <StatusBadge status={p.status} />
        </header>
        <div className="panel__body">
          {/* national_id and the policy number are never returned by the API, so they are not shown. */}
          <dl className="detail-grid">
            <div><dt>Date of birth</dt><dd>{formatDate(p.dob)}</dd></div>
            <div><dt>Gender</dt><dd>{p.gender ? (GENDER_LABELS[p.gender] ?? p.gender) : '—'}</dd></div>
            <div><dt>Phone</dt><dd>{p.phone ?? '—'}</dd></div>
            <div><dt>Email</dt><dd>{p.email ?? '—'}</dd></div>
            <div><dt>Insurance</dt><dd>{p.insurance_provider ?? '—'}</dd></div>
            <div><dt>Address</dt><dd>{p.address ?? '—'}</dd></div>
            <div><dt>Created</dt><dd>{formatClinicDateTime(p.created_at)}</dd></div>
            <div><dt>Last updated</dt><dd>{formatClinicDateTime(p.updated_at)}</dd></div>
          </dl>
        </div>
      </section>
    </>
  );
}
