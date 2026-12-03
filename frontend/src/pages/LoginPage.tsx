import { useState } from 'react';
import { Navigate, useLocation, useNavigate } from 'react-router';
import { useForm } from 'react-hook-form';
import { zodResolver } from '@hookform/resolvers/zod';
import { z } from 'zod';
import { CircleAlert, Stethoscope } from 'lucide-react';
import { ApiError, errorMessage } from '../api/client';
import { useAuth } from '../auth/AuthContext';
import { Field } from '../components/Field';
import { FormAlert } from '../components/States';

const schema = z.object({
  username: z.string().trim().min(1, 'Username is required').max(64, 'Maximum 64 characters'),
  password: z.string().min(1, 'Password is required').max(1024, 'Password is too long'), // not trimmed
});
type FormValues = z.infer<typeof schema>;

export function LoginPage() {
  const { user, notice, login } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const from = (location.state as { from?: string } | null)?.from ?? '/';
  const [formError, setFormError] = useState<string | null>(null);
  const { register, handleSubmit, resetField, formState: { errors, isSubmitting } } = useForm<FormValues>({
    resolver: zodResolver(schema),
    defaultValues: { username: '', password: '' },
  });

  if (user !== null) {
    return <Navigate to={from} replace />;
  }

  const onSubmit = handleSubmit(async ({ username, password }) => {
    setFormError(null);
    try {
      await login(username, password);
      navigate(from, { replace: true });
    } catch (error) {
      resetField('password');
      setFormError(
        error instanceof ApiError && error.code === 'invalid_credentials' ? 'Invalid username or password.' : errorMessage(error),
      );
    }
  });

  return (
    <div className="login-page">
      <div className="login-card">
        <div className="login-card__header">
          <span className="sidebar__logo" aria-hidden="true"><Stethoscope size={20} /></span>
          MedCare
        </div>
        <div className="login-card__body">
          <h1 className="login-card__title">Sign in</h1>
          <p className="login-card__subtitle">Enter your clinic username and password to access the dashboard.</p>
          <form onSubmit={onSubmit} noValidate>
            {notice && (
              <div className="alert alert--info" role="status">
                <CircleAlert size={16} aria-hidden="true" />
                <span>{notice}</span>
              </div>
            )}
            <FormAlert message={formError} />
            <Field label="Username" htmlFor="username" error={errors.username?.message}>
              <input id="username" className="input" placeholder="Enter your username" autoComplete="username" autoFocus aria-invalid={!!errors.username} {...register('username')} />
            </Field>
            <Field label="Password" htmlFor="password" error={errors.password?.message}>
              <input id="password" type="password" className="input" placeholder="Enter your password" autoComplete="current-password" aria-invalid={!!errors.password} {...register('password')} />
            </Field>
            <button type="submit" className="btn btn--primary btn--block" disabled={isSubmitting}>
              {isSubmitting ? 'Signing in…' : 'Sign in'}
            </button>
          </form>
        </div>
        <p className="login-card__footer">Protected clinic system · sessions expire automatically</p>
      </div>
    </div>
  );
}
