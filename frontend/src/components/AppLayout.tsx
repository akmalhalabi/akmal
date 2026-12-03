import { useEffect, useRef, useState, type FormEvent } from 'react';
import { NavLink, Outlet, useNavigate } from 'react-router';
import clsx from 'clsx';
import {
  CalendarDays,
  ChartColumn,
  ChevronDown,
  Expand,
  LayoutDashboard,
  LogOut,
  Menu,
  Moon,
  Receipt,
  Search,
  Shrink,
  Stethoscope,
  Sun,
  Users,
  type LucideIcon,
} from 'lucide-react';
import { useAuth } from '../auth/AuthContext';
import { useAppointments, useInvoices } from '../hooks/queries';
import { useTheme } from '../hooks/useTheme';
import { clinicNow, clinicToday, initials } from '../lib/format';
import { readPreference, writePreference } from '../lib/preferences';

interface NavItem {
  to: string;
  label: string;
  icon: LucideIcon;
  end?: boolean;
  badge?: { value: number; tone: 'success' | 'danger' | 'info' };
}

const MOBILE_QUERY = '(max-width: 900px)';

/** Live counts for the sidebar badges (shared cache with the pages, so no extra requests). */
function useNavBadges() {
  const appointments = useAppointments();
  const invoices = useInvoices();
  const today = clinicToday();
  const todayCount = (appointments.data?.data ?? []).filter((a) => a.appointment_date.startsWith(today)).length;
  const openCount = (invoices.data?.data ?? []).filter((i) => i.status === 'unpaid' || i.status === 'partial').length;
  return { todayCount, openCount };
}

/** Clinic wall-clock time "HH:MM", updated every 30 s. */
function useClinicClock(): string {
  const [now, setNow] = useState(() => clinicNow().slice(11, 16));
  useEffect(() => {
    const id = window.setInterval(() => setNow(clinicNow().slice(11, 16)), 30_000);
    return () => window.clearInterval(id);
  }, []);
  return now;
}

function UserMenu() {
  const { user, logout } = useAuth();
  const [open, setOpen] = useState(false);
  const ref = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const onClick = (event: MouseEvent) => {
      if (ref.current && !ref.current.contains(event.target as Node)) setOpen(false);
    };
    const onKey = (event: KeyboardEvent) => event.key === 'Escape' && setOpen(false);
    document.addEventListener('mousedown', onClick);
    document.addEventListener('keydown', onKey);
    return () => {
      document.removeEventListener('mousedown', onClick);
      document.removeEventListener('keydown', onKey);
    };
  }, [open]);

  if (!user) return null;
  return (
    <div className="user-menu" ref={ref}>
      <button type="button" className="user-menu__trigger" aria-haspopup="menu" aria-expanded={open} onClick={() => setOpen((o) => !o)}>
        <span className="user-menu__avatar" aria-hidden="true">{initials(user.full_name)}</span>
        <span className="user-menu__text">
          <span className="user-menu__name">{user.full_name}</span>
          <span className="user-menu__role">{user.role}</span>
        </span>
        <ChevronDown size={16} aria-hidden="true" />
      </button>
      {open && (
        <div className="user-menu__dropdown" role="menu">
          <p className="user-menu__header">Welcome!</p>
          <button type="button" role="menuitem" className="user-menu__item" onClick={() => logout()}>
            <LogOut size={16} aria-hidden="true" /> Log out
          </button>
        </div>
      )}
    </div>
  );
}

export function AppLayout() {
  const navigate = useNavigate();
  const { theme, toggleTheme } = useTheme();
  const { todayCount, openCount } = useNavBadges();
  const clock = useClinicClock();
  const [collapsed, setCollapsed] = useState(() => readPreference('sidebar') === 'collapsed');
  const [mobileOpen, setMobileOpen] = useState(false);
  const [search, setSearch] = useState('');
  const [fullscreen, setFullscreen] = useState(false);

  useEffect(() => {
    const onChange = () => setFullscreen(document.fullscreenElement !== null);
    document.addEventListener('fullscreenchange', onChange);
    return () => document.removeEventListener('fullscreenchange', onChange);
  }, []);

  const toggleMenu = () => {
    if (window.matchMedia(MOBILE_QUERY).matches) {
      setMobileOpen(true);
      return;
    }
    setCollapsed((c) => {
      writePreference('sidebar', c ? null : 'collapsed');
      return !c;
    });
  };

  const toggleFullscreen = () => {
    if (document.fullscreenElement) void document.exitFullscreen();
    else void document.documentElement.requestFullscreen?.();
  };

  const onSearch = (event: FormEvent) => {
    event.preventDefault();
    const q = search.trim();
    navigate(q ? `/patients?q=${encodeURIComponent(q)}` : '/patients');
  };

  const sections: { label: string; items: NavItem[] }[] = [
    { label: 'Navigation', items: [{ to: '/', label: 'Dashboard', icon: LayoutDashboard, end: true }] },
    {
      label: 'Clinic',
      items: [
        { to: '/patients', label: 'Patients', icon: Users },
        { to: '/appointments', label: 'Appointments', icon: CalendarDays, badge: { value: todayCount, tone: 'success' } },
        { to: '/invoices', label: 'Billing', icon: Receipt, badge: { value: openCount, tone: 'danger' } },
      ],
    },
    { label: 'Insights', items: [{ to: '/reports', label: 'Reports', icon: ChartColumn }] },
  ];

  return (
    <div className={clsx('app-shell', collapsed && 'app-shell--collapsed')}>
      <aside className={clsx('sidebar', mobileOpen && 'sidebar--open')} aria-label="Main navigation">
        <div className="sidebar__brand">
          <span className="sidebar__logo" aria-hidden="true"><Stethoscope size={20} /></span>
          <span className="sidebar__brand-text">MedCare</span>
        </div>
        {sections.map((section) => (
          <div key={section.label}>
            <p className="sidebar__section-label">{section.label}</p>
            <nav className="sidebar__nav" aria-label={section.label}>
              {section.items.map(({ to, label, icon: Icon, end, badge }) => (
                <NavLink
                  key={to}
                  to={to}
                  end={end}
                  title={label}
                  onClick={() => setMobileOpen(false)}
                  className={({ isActive }) => clsx('sidebar__link', isActive && 'sidebar__link--active')}
                >
                  <Icon size={19} strokeWidth={1.8} aria-hidden="true" />
                  <span className="sidebar__label">{label}</span>
                  {badge && badge.value > 0 && (
                    <span className={`sidebar__badge sidebar__badge--${badge.tone}`}>{badge.value}</span>
                  )}
                </NavLink>
              ))}
            </nav>
          </div>
        ))}
        <div className="sidebar__footer">
          <div className="sidebar__help">
            <strong>Clinic time {clock}</strong>
            Asia/Singapore · lists refresh every minute
          </div>
        </div>
      </aside>
      <div className={clsx('sidebar-backdrop', mobileOpen && 'sidebar-backdrop--visible')} onClick={() => setMobileOpen(false)} aria-hidden="true" />

      <div className="main">
        <header className="topbar">
          <button type="button" className="topbar__icon-btn" onClick={toggleMenu} aria-label="Toggle menu">
            <Menu size={22} />
          </button>
          <form className="topbar__search" role="search" onSubmit={onSearch}>
            <div className="topbar__search-field">
              <Search size={18} aria-hidden="true" />
              <label htmlFor="topbar-search" className="visually-hidden">Search patients</label>
              <input
                id="topbar-search"
                className="topbar__search-input"
                placeholder="Search patients…"
                maxLength={100}
                value={search}
                onChange={(e) => setSearch(e.target.value)}
              />
            </div>
            <button type="submit" className="topbar__search-btn">Search</button>
          </form>
          <div className="topbar__actions">
            <button type="button" className="topbar__icon-btn" onClick={toggleTheme} aria-label={theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'}>
              {theme === 'dark' ? <Sun size={20} /> : <Moon size={20} />}
            </button>
            <button type="button" className="topbar__icon-btn topbar__fullscreen" onClick={toggleFullscreen} aria-label={fullscreen ? 'Exit full screen' : 'Full screen'}>
              {fullscreen ? <Shrink size={20} /> : <Expand size={20} />}
            </button>
            <UserMenu />
          </div>
        </header>
        <main className="page">
          <Outlet />
        </main>
      </div>
    </div>
  );
}
