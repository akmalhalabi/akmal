import { Link } from 'react-router';
import { Stethoscope } from 'lucide-react';

export function NotFoundPage() {
  return (
    <div className="login-page">
      <div className="login-card">
        <div className="login-card__header">
          <span className="sidebar__logo" aria-hidden="true"><Stethoscope size={20} /></span>
          MedCare
        </div>
        <div className="login-card__body">
          <h1 className="login-card__title">Page not found</h1>
          <p className="login-card__subtitle">The page you are looking for does not exist.</p>
          <Link to="/" className="btn btn--primary btn--block">Go to dashboard</Link>
        </div>
      </div>
    </div>
  );
}
