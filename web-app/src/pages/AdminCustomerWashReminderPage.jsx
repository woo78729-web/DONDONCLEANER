import { useEffect, useMemo, useState } from 'react';
import { Layout } from '../components/Layout';
import { PageAlert } from '../components/PageAlert';
import { Pagination } from '../components/Pagination';
import { api } from '../api/client';
import { getServiceAreaLabel } from '../utils/taitungAreas';

const PAGE_SIZE = 10;

const PERIOD_OPTIONS = [
  { value: '3', label: '前3個月' },
  { value: '6', label: '近半年' },
  { value: '12', label: '滿12個月' },
];

function monthsAgo(months) {
  const date = new Date();
  date.setMonth(date.getMonth() - months);
  const month = String(date.getMonth() + 1).padStart(2, '0');
  const day = String(date.getDate()).padStart(2, '0');

  return `${date.getFullYear()}-${month}-${day}`;
}

const SOURCE_OPTIONS = [
  { value: 'line', label: 'LINE', color: '#43A047' },
  { value: 'fb', label: 'FB', color: '#1E88E5' },
  { value: 'phone', label: '電聯', color: '#E53935' },
];

function sourceOption(source) {
  if (source === 'line') {
    return SOURCE_OPTIONS[0];
  }
  if (source === 'fb' || source === 'fb_ad') {
    return SOURCE_OPTIONS[1];
  }

  return SOURCE_OPTIONS[2];
}

function areaLabel(value) {
  if (!value) {
    return '—';
  }

  const label = getServiceAreaLabel(value);

  return label === '未設定' ? value : label;
}

function matchesQuery(item, query) {
  if (!query) {
    return true;
  }

  const haystack = [
    item.customer_name,
    item.customer_phone,
    item.customer_address,
    item.invoice_tax_id,
    item.invoice_title,
    areaLabel(item.service_area),
    sourceOption(item.customer_source).label,
  ].join(' ').toLowerCase();

  return haystack.includes(query);
}

function categoryTags(item) {
  const reasons = item.reasons || [];
  const tags = [];

  if (reasons.some((reason) => reason.includes('台以上')) || Number(item.peak_units) >= 5) {
    tags.push({ key: 'large', label: '大量客戶' });
  }
  if (reasons.includes('有統編') || item.invoice_tax_id) {
    tags.push({ key: 'tax', label: '統編客戶' });
  }

  return tags;
}

function CustomerTable({ items, busyKey, onToggle }) {
  if (!items.length) {
    return <p className="hint">沒有符合的客戶。</p>;
  }

  return (
    <div className="table-wrap">
      <table className="data-table">
        <thead>
          <tr>
            <th>來源</th>
            <th>地區</th>
            <th>地址</th>
            <th>電話</th>
            <th>上次清洗時間</th>
            <th className="num">台數</th>
            <th>分類</th>
            <th>已連繫</th>
          </tr>
        </thead>
        <tbody>
          {items.map((item) => {
            const source = sourceOption(item.customer_source);

            return (
            <tr key={item.customer_key}>
              <td>
                <span className="wash-reminder-source">
                  <span className="wash-reminder-source__dot" style={{ backgroundColor: source.color }} />
                  {source.label}
                </span>
              </td>
              <td>{areaLabel(item.service_area)}</td>
              <td>
                <div>{item.customer_address || '—'}</div>
                {item.customer_name ? <div className="hint">{item.customer_name}</div> : null}
              </td>
              <td>
                {item.customer_phone ? (
                  <a href={`tel:${item.customer_phone}`}>{item.customer_phone}</a>
                ) : '—'}
              </td>
              <td>{item.last_work_date}</td>
              <td className="num">{item.last_units}</td>
              <td>
                <div className="wash-reminder-tags">
                  {categoryTags(item).map((tag) => (
                    <span key={tag.key} className={`wash-reminder-tag${tag.key === 'tax' ? ' is-tax' : ''}`}>
                      {tag.label}
                    </span>
                  ))}
                </div>
              </td>
              <td>
                <label className="wash-reminder-check">
                  <input
                    type="checkbox"
                    checked={Boolean(item.contacted_on)}
                    disabled={busyKey === item.customer_key}
                    onChange={(event) => onToggle(item, event.target.checked)}
                  />
                  已連繫
                </label>
              </td>
            </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

export default function AdminCustomerWashReminderPage() {
  const [items, setItems] = useState([]);
  const [minUnits, setMinUnits] = useState(5);
  const [loading, setLoading] = useState(true);
  const [busyKey, setBusyKey] = useState('');
  const [query, setQuery] = useState('');
  const [sourceFilter, setSourceFilter] = useState('');
  const [period, setPeriod] = useState('6');
  const [page, setPage] = useState(1);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');

  useEffect(() => {
    let cancelled = false;

    api.getCustomerWashReminders()
      .then((result) => {
        if (cancelled) {
          return;
        }

        setItems(result.data?.items || []);
        setMinUnits(result.data?.min_units || 5);
      })
      .catch((err) => {
        if (!cancelled) {
          setError(err?.message || '回訪提醒載入失敗');
        }
      })
      .finally(() => {
        if (!cancelled) {
          setLoading(false);
        }
      });

    return () => {
      cancelled = true;
    };
  }, []);

  const filtered = useMemo(() => {
    const needle = query.trim().toLowerCase();

    return items.filter((item) => {
      if (period === '12') {
        if (!item.due) {
          return false;
        }
      } else if (item.last_work_date < monthsAgo(Number(period))) {
        return false;
      }

      if (sourceFilter && sourceOption(item.customer_source).value !== sourceFilter) {
        return false;
      }

      return matchesQuery(item, needle);
    });
  }, [items, query, sourceFilter, period]);
  const periodLabel = PERIOD_OPTIONS.find((option) => option.value === period)?.label || '';
  const pageCount = Math.max(1, Math.ceil(filtered.length / PAGE_SIZE));
  const currentPage = Math.min(page, pageCount);
  const pageItems = filtered.slice((currentPage - 1) * PAGE_SIZE, currentPage * PAGE_SIZE);

  useEffect(() => {
    setPage(1);
  }, [query, sourceFilter, period]);

  function applyPayload(result, nextMessage) {
    setItems(result.data?.items || []);
    setMinUnits(result.data?.min_units || 5);
    setMessage(nextMessage || result.message || '');
    setError('');
    window.dispatchEvent(new Event('ac:customer-wash-reminders-refresh'));
  }

  async function handleToggle(item, checked) {
    setBusyKey(item.customer_key);
    setError('');

    try {
      const result = checked
        ? await api.contactCustomerWashReminder(item.customer_key)
        : await api.clearCustomerWashReminder(item.customer_key);
      applyPayload(result, checked ? '已記下連繫' : '已取消連繫');
    } catch (err) {
      setError(err?.message || '無法更新連繫狀態');
    } finally {
      setBusyKey('');
    }
  }

  return (
    <Layout title="回訪提醒">
      <PageAlert type="error" message={error} />
      <PageAlert message={message} />
      <section className="card" style={{ marginBottom: 16 }}>
        <div className="card-header">
          <div>
            <h2 className="card-title">大量客戶回訪</h2>
            <p className="hint">
              回訪通知是洗完滿 12 個月。還沒有人滿一年時，可先用近半年或前 3 個月預覽。{minUnits} 台以上或有統編才會出現，前面的顏色分辨 LINE、FB、電聯。
            </p>
          </div>
        </div>
        <div style={{ padding: '0 16px 16px' }}>
          <div className="wash-reminder-filters">
            {PERIOD_OPTIONS.map((option) => (
              <button
                key={option.value}
                type="button"
                className={`btn btn-sm ${period === option.value ? 'btn-primary' : 'btn-secondary'}`}
                onClick={() => setPeriod(option.value)}
              >
                {option.label}
              </button>
            ))}
          </div>
          <div className="wash-reminder-filters">
            <button
              type="button"
              className={`btn btn-sm ${sourceFilter === '' ? 'btn-primary' : 'btn-secondary'}`}
              onClick={() => setSourceFilter('')}
            >
              全部
            </button>
            {SOURCE_OPTIONS.map((option) => (
              <button
                key={option.value}
                type="button"
                className={`btn btn-sm wash-reminder-filter ${sourceFilter === option.value ? 'is-active' : ''}`}
                onClick={() => setSourceFilter(option.value)}
              >
                <span className="wash-reminder-source__dot" style={{ backgroundColor: option.color }} />
                {option.label}
              </button>
            ))}
          </div>
          <label className="field">
            <span className="field-label">搜尋地區、地址、電話</span>
            <input value={query} onChange={(event) => setQuery(event.target.value)} />
          </label>
        </div>
      </section>

      <section className="card table-card wash-reminder-list">
        <div className="card-header">
          <h2 className="card-title">
            {period === '12' ? '回訪通知' : '預覽'}：{periodLabel}（{loading ? '…' : filtered.length}）
          </h2>
        </div>
        {loading ? <p className="hint">載入中…</p> : (
          <CustomerTable
            items={pageItems}
            busyKey={busyKey}
            onToggle={handleToggle}
          />
        )}
        {!loading && filtered.length > PAGE_SIZE ? (
          <Pagination
            pagination={{
              current_page: currentPage,
              last_page: pageCount,
              total: filtered.length,
            }}
            onPageChange={setPage}
          />
        ) : null}
      </section>
    </Layout>
  );
}
