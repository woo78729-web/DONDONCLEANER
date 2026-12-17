import { useEffect, useState } from 'react';
import { Link, useLocation } from 'react-router-dom';
import { api } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { canAccess } from '../utils/permissions';

function todayKey() {
  const now = new Date();
  const month = String(now.getMonth() + 1).padStart(2, '0');
  const day = String(now.getDate()).padStart(2, '0');

  return `${now.getFullYear()}-${month}-${day}`;
}

const SNOOZE_KEY = 'customer-wash-reminder-hide';

export function CustomerWashReminderBanner() {
  const { user } = useAuth();
  const location = useLocation();
  const allowed = Boolean(user && canAccess(user, 'schedules.manage'));
  const [dueCount, setDueCount] = useState(0);
  const [snoozedOn, setSnoozedOn] = useState(() => localStorage.getItem(SNOOZE_KEY) || '');

  useEffect(() => {
    if (!allowed) {
      setDueCount(0);
      return undefined;
    }

    let cancelled = false;

    function load() {
      api.getCustomerWashReminders()
        .then((result) => {
          if (!cancelled) {
            setDueCount(Number(result.data?.due_count) || 0);
          }
        })
        .catch(() => {
          if (!cancelled) {
            setDueCount(0);
          }
        });
    }

    load();
    window.addEventListener('ac:customer-wash-reminders-refresh', load);

    return () => {
      cancelled = true;
      window.removeEventListener('ac:customer-wash-reminders-refresh', load);
    };
  }, [allowed]);

  if (!allowed || dueCount < 1 || snoozedOn === todayKey()) {
    return null;
  }

  if (location.pathname.startsWith('/admin/customer-wash-reminders')) {
    return null;
  }

  return (
    <div className="card wash-reminder-banner">
      <p>有 {dueCount} 位大量客戶該回訪了。5 台以上或有統編，距上次清洗已滿一年。</p>
      <div className="wash-reminder-banner__actions">
        <Link to="/admin/customer-wash-reminders" className="btn btn-primary btn-sm">去看名單</Link>
        <button
          type="button"
          className="btn btn-secondary btn-sm"
          onClick={() => {
            const key = todayKey();
            localStorage.setItem(SNOOZE_KEY, key);
            setSnoozedOn(key);
          }}
        >
          今天先不要
        </button>
      </div>
    </div>
  );
}
