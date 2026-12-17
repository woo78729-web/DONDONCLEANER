import { useCallback, useEffect, useRef, useState } from 'react';
import { NavLink, useLocation } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { assetUrl } from '../utils/assetUrl';
import { getMobileTabItems, getNavStructure } from '../utils/navItems';
import { canAccess, getRoleLabel } from '../utils/permissions';
import { CustomerWashReminderBanner } from './CustomerWashReminderBanner';
import { UnitChangeAlertModal } from './UnitChangeAlertModal';
import { DailyAnnouncementModal } from './DailyAnnouncementModal';
import { api } from '../api/client';
import {
  getTodoBoardLastSeenFingerprint,
  hasTodoBoardAlert,
  markTodoBoardSeen,
} from '../utils/todoBoard';

function NavItemLink({ item, onNavigate, className = 'nav-link' }) {
  return (
    <NavLink
      to={item.to}
      end={item.end}
      className={({ isActive }) => `${className}${isActive ? ' active' : ''}`}
      onClick={onNavigate}
    >
      {item.label}
    </NavLink>
  );
}

function isNavItemActive(item, pathname) {
  if (item.end) {
    return pathname === item.to;
  }

  return pathname === item.to || pathname.startsWith(`${item.to}/`);
}

function NavGroupMenu({ group, isOpen, onToggle, onClose }) {
  const location = useLocation();
  const groupRef = useRef(null);
  const isActive = group.items.some((item) => isNavItemActive(item, location.pathname));

  useEffect(() => {
    if (!isOpen) {
      return undefined;
    }

    function handlePointerDown(event) {
      if (!groupRef.current?.contains(event.target)) {
        onClose();
      }
    }

    function handleKeyDown(event) {
      if (event.key === 'Escape') {
        onClose();
      }
    }

    document.addEventListener('pointerdown', handlePointerDown);
    document.addEventListener('keydown', handleKeyDown);

    return () => {
      document.removeEventListener('pointerdown', handlePointerDown);
      document.removeEventListener('keydown', handleKeyDown);
    };
  }, [isOpen, onClose]);

  return (
    <div
      ref={groupRef}
      className={`nav-group${isOpen ? ' is-open' : ''}${isActive ? ' is-active' : ''}`}
    >
      <button
        type="button"
        className={`nav-group__trigger${isActive ? ' active' : ''}`}
        aria-haspopup="true"
        aria-expanded={isOpen}
        onClick={() => onToggle(group.key)}
      >
        {group.label}
        <span className="nav-group__caret" aria-hidden="true">▾</span>
      </button>
      <div className="nav-group__menu" role="menu">
        {group.items.map((item) => (
          <NavLink
            key={item.to}
            to={item.to}
            end={item.end}
            className={({ isActive: itemActive }) => `nav-group__link${itemActive ? ' active' : ''}`}
            role="menuitem"
            onClick={onClose}
          >
            {item.label}
          </NavLink>
        ))}
      </div>
    </div>
  );
}

function MobileNavSection({ entry, onNavigate }) {
  if (entry.type === 'link') {
    return (
      <NavItemLink
        item={entry.item}
        className="mobile-nav-drawer__link"
        onNavigate={onNavigate}
      />
    );
  }

  return (
    <div className="mobile-nav-drawer__section">
      <p className="mobile-nav-drawer__section-title">{entry.label}</p>
      {entry.items.map((item) => (
        <NavItemLink
          key={item.to}
          item={item}
          className="mobile-nav-drawer__link mobile-nav-drawer__link--nested"
          onNavigate={onNavigate}
        />
      ))}
    </div>
  );
}

export function Layout({ title, children }) {
  const { user, logout } = useAuth();
  const location = useLocation();
  const [menuOpen, setMenuOpen] = useState(false);
  const [openNavGroup, setOpenNavGroup] = useState(null);
  const [unitChangeAlerts, setUnitChangeAlerts] = useState([]);
  const [unitChangeAlertOpen, setUnitChangeAlertOpen] = useState(false);
  const [dismissingUnitAlerts, setDismissingUnitAlerts] = useState(false);
  const [announcementOpen, setAnnouncementOpen] = useState(false);
  const [announcementLoading, setAnnouncementLoading] = useState(false);
  const [announcementError, setAnnouncementError] = useState('');
  const [announcementData, setAnnouncementData] = useState(null);
  const [announcementMonth, setAnnouncementMonth] = useState(() => {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
  });
  const [todoBoardLastSeenFingerprint, setTodoBoardLastSeenFingerprint] = useState(
    () => getTodoBoardLastSeenFingerprint(),
  );

  const navStructure = user ? getNavStructure(user) : [];
  const mobileTabItems = user ? getMobileTabItems(user) : [];
  const isAdmin = user?.role === 'admin';
  const canViewAnnouncement = user?.role === 'admin' || user?.role === 'customer_service';
  const showTodoBoardAlert = canViewAnnouncement
    && hasTodoBoardAlert(announcementData, todoBoardLastSeenFingerprint);

  useEffect(() => {
    if (!user || !isAdmin) {
      setUnitChangeAlerts([]);
      setUnitChangeAlertOpen(false);
      return undefined;
    }

    let cancelled = false;
    let idleId = null;
    let timeoutId = null;

    function loadUnitChangeAlerts() {
      api.getUnitChangeAlerts()
        .then((result) => {
          if (cancelled) {
            return;
          }

          const items = result.data?.items || [];
          setUnitChangeAlerts(items);
          setUnitChangeAlertOpen(items.length > 0);
        })
        .catch(() => {
          if (cancelled) {
            return;
          }

          setUnitChangeAlerts([]);
          setUnitChangeAlertOpen(false);
        });
    }

    if (typeof window !== 'undefined' && typeof window.requestIdleCallback === 'function') {
      idleId = window.requestIdleCallback(loadUnitChangeAlerts, { timeout: 2500 });
    } else {
      timeoutId = window.setTimeout(loadUnitChangeAlerts, 800);
    }

    return () => {
      cancelled = true;
      if (idleId != null && typeof window.cancelIdleCallback === 'function') {
        window.cancelIdleCallback(idleId);
      }
      if (timeoutId != null) {
        window.clearTimeout(timeoutId);
      }
    };
  }, [user, isAdmin]);

  async function closeUnitChangeAlerts() {
    if (!unitChangeAlerts.length) {
      setUnitChangeAlertOpen(false);
      return;
    }

    setDismissingUnitAlerts(true);

    try {
      await api.dismissUnitChangeAlerts(unitChangeAlerts.map((item) => item.id));
      setUnitChangeAlerts([]);
      setUnitChangeAlertOpen(false);
    } catch {
      setUnitChangeAlertOpen(false);
    } finally {
      setDismissingUnitAlerts(false);
    }
  }

  const loadAnnouncement = useCallback(async (month = announcementMonth) => {
    if (!canViewAnnouncement) {
      return null;
    }

    setAnnouncementLoading(true);
    setAnnouncementError('');

    try {
      const result = await api.getDailyAnnouncement({
        year_month: month,
      });
      const nextData = result.data || null;
      setAnnouncementData(nextData);
      if (nextData?.monthly?.year_month) {
        setAnnouncementMonth(nextData.monthly.year_month);
      }
      return nextData;
    } catch (err) {
      setAnnouncementError(err?.message || '代辦事項載入失敗');
      return null;
    } finally {
      setAnnouncementLoading(false);
    }
  }, [canViewAnnouncement, announcementMonth]);

  useEffect(() => {
    if (!canViewAnnouncement) {
      setAnnouncementData(null);
      return undefined;
    }

    let cancelled = false;

    api.getDailyAnnouncement({ year_month: announcementMonth })
      .then((result) => {
        if (!cancelled) {
          setAnnouncementData(result.data || null);
        }
      })
      .catch(() => {
        if (!cancelled) {
          setAnnouncementData(null);
        }
      });

    return () => {
      cancelled = true;
    };
  }, [canViewAnnouncement, location.pathname, announcementMonth]);

  async function openAnnouncement() {
    setAnnouncementOpen(true);
    const nextData = await loadAnnouncement(announcementMonth);
    if (nextData) {
      setTodoBoardLastSeenFingerprint(markTodoBoardSeen(nextData));
    }
  }

  function handleAnnouncementMonthChange(nextMonth) {
    setAnnouncementMonth(nextMonth);
  }

  useEffect(() => {
    setMenuOpen(false);
    setOpenNavGroup(null);
    setAnnouncementOpen(false);
  }, [location.pathname]);

  useEffect(() => {
    document.body.classList.toggle('mobile-nav-open', menuOpen);

    return () => {
      document.body.classList.remove('mobile-nav-open');
    };
  }, [menuOpen]);

  return (
    <div className="app-shell">
      <div className="app-shell__backdrop" aria-hidden="true">
        <div className="app-shell__glow app-shell__glow--left" />
        <div className="app-shell__glow app-shell__glow--right" />
      </div>

      <div className="app-shell__content">
        <header className="topbar glass-panel">
          <div className="topbar-brand">
            {user && (
              <button
                type="button"
                className="mobile-menu-btn"
                aria-label={menuOpen ? '關閉選單' : '開啟選單'}
                aria-expanded={menuOpen}
                onClick={() => setMenuOpen((open) => !open)}
              >
                <span className="mobile-menu-btn__bar" />
                <span className="mobile-menu-btn__bar" />
                <span className="mobile-menu-btn__bar" />
              </button>
            )}
            <img className="brand-mark brand-mark--logo" src={assetUrl('/images/logo.png')} alt="東東冷氣" />
            <div className="topbar-brand__text">
              <p className="brand-title">東東冷氣專業清洗</p>
              <p className="brand-subtitle">{title}</p>
            </div>
          </div>
          {user && (
            <div className="topbar-actions">
              {canViewAnnouncement && (
                <button
                  type="button"
                  className={`btn btn-glass btn-sm topbar-announcement-btn${showTodoBoardAlert ? ' has-alert' : ''}`}
                  onClick={openAnnouncement}
                  aria-label={showTodoBoardAlert ? '代辦事項（有新紀錄）' : '代辦事項'}
                >
                  {showTodoBoardAlert && (
                    <span className="topbar-announcement-btn__dot" aria-hidden="true" />
                  )}
                  代辦事項
                </button>
              )}
              <span className="user-chip hide-mobile">{user.name}</span>
              <span className="role-chip">{getRoleLabel(user.role)}</span>
              <button type="button" className="btn btn-glass btn-sm" onClick={logout}>登出</button>
            </div>
          )}
        </header>

        {user && (
          <nav className="main-nav glass-panel" aria-label="主要導覽">
            {navStructure.map((entry) => (
              entry.type === 'link' ? (
                <NavItemLink key={entry.item.to} item={entry.item} />
              ) : (
                <NavGroupMenu
                  key={entry.key}
                  group={entry}
                  isOpen={openNavGroup === entry.key}
                  onToggle={(key) => setOpenNavGroup((current) => (current === key ? null : key))}
                  onClose={() => setOpenNavGroup(null)}
                />
              )
            ))}
          </nav>
        )}

        <main className="page-content">
          <CustomerWashReminderBanner />
          {children}
        </main>

        <UnitChangeAlertModal
          open={unitChangeAlertOpen}
          items={unitChangeAlerts}
          onClose={closeUnitChangeAlerts}
          dismissing={dismissingUnitAlerts}
        />

        <DailyAnnouncementModal
          open={announcementOpen}
          loading={announcementLoading}
          error={announcementError}
          data={announcementData}
          yearMonth={announcementMonth}
          onYearMonthChange={handleAnnouncementMonthChange}
          onClose={() => setAnnouncementOpen(false)}
          onRefresh={() => loadAnnouncement(announcementMonth)}
        />

        {user && (
          <nav className="mobile-bottom-nav glass-panel" aria-label="手機快捷導覽">
            {mobileTabItems.map((item) => (
              <NavLink
                key={item.to}
                to={item.to}
                end={item.end}
                className={({ isActive }) => `mobile-bottom-nav__item${isActive ? ' is-active' : ''}`}
              >
                <span className="mobile-bottom-nav__label">{item.shortLabel}</span>
              </NavLink>
            ))}
            <button
              type="button"
              className={`mobile-bottom-nav__item mobile-bottom-nav__item--menu${menuOpen ? ' is-active' : ''}`}
              aria-label="開啟完整選單"
              onClick={() => setMenuOpen(true)}
            >
              <span className="mobile-bottom-nav__label">選單</span>
            </button>
          </nav>
        )}

        {user && (
          <>
            <button
              type="button"
              className="mobile-nav-backdrop"
              aria-label="關閉選單"
              onClick={() => setMenuOpen(false)}
            />
            <aside className={`mobile-nav-drawer glass-panel${menuOpen ? ' is-open' : ''}`} aria-hidden={!menuOpen}>
              <div className="mobile-nav-drawer__header">
                <div>
                  <p className="mobile-nav-drawer__title">{user.name}</p>
                  <p className="mobile-nav-drawer__subtitle">{getRoleLabel(user.role)}</p>
                </div>
                <button
                  type="button"
                  className="mobile-nav-drawer__close"
                  aria-label="關閉選單"
                  onClick={() => setMenuOpen(false)}
                >
                  ×
                </button>
              </div>
              <nav className="mobile-nav-drawer__links">
                {navStructure.map((entry) => (
                  entry.type === 'link' ? (
                    <MobileNavSection
                      key={entry.item.to}
                      entry={entry}
                      onNavigate={() => setMenuOpen(false)}
                    />
                  ) : (
                    <MobileNavSection
                      key={entry.key}
                      entry={entry}
                      onNavigate={() => setMenuOpen(false)}
                    />
                  )
                ))}
              </nav>
              <div className="mobile-nav-drawer__footer">
                <button type="button" className="btn btn-glass" onClick={logout}>登出</button>
              </div>
            </aside>
          </>
        )}
      </div>
    </div>
  );
}
