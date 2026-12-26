import { useState } from 'react';
import { Layout } from '../components/Layout';
import { PageAlert } from '../components/PageAlert';
import { api } from '../api/client';

function currentYearMonth() {
  const now = new Date();
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`;
}

function formatUnits(value) {
  return `${Number(value || 0)} 台`;
}

export default function AdminMonthDataRepairPage() {
  const [yearMonth, setYearMonth] = useState(currentYearMonth());
  const [preview, setPreview] = useState(null);
  const [result, setResult] = useState(null);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [previewing, setPreviewing] = useState(false);
  const [running, setRunning] = useState(false);

  const data = result || preview;

  async function loadPreview(nextYearMonth = yearMonth) {
    setPreviewing(true);
    setError('');
    setMessage('');
    setResult(null);

    try {
      const response = await api.previewMonthDataRepair(nextYearMonth);
      setPreview(response.data);
      setMessage(response.data.issue_count > 0
        ? `預覽完成，找到 ${response.data.issue_count} 筆需要重跑的資料。`
        : '預覽完成，這個月的專案台數、回報與結算目前是一致的。');
    } catch (err) {
      setPreview(null);
      setError(err.message);
    } finally {
      setPreviewing(false);
    }
  }

  async function runRepair() {
    if (!preview || preview.year_month !== yearMonth) {
      setError('請先預覽這個月份，確認後再重跑。');
      return;
    }

    if (!window.confirm(`確定重跑 ${yearMonth} 的資料？\n系統會依各師傅目前分台，同步結算班表、回報、專案總台數與匯款。`)) {
      return;
    }

    setRunning(true);
    setError('');
    setMessage('');

    try {
      const response = await api.runMonthDataRepair(yearMonth);
      setResult(response.data);
      setPreview(response.data);
      setMessage(response.data.error_count > 0
        ? `重跑完成，但有 ${response.data.error_count} 筆專案沒有成功，請看下方說明。`
        : `重跑完成，已修正 ${response.data.repaired_count} 筆專案。`);
    } catch (err) {
      setError(err.message);
    } finally {
      setRunning(false);
    }
  }

  return (
    <Layout title="本月資料重跑">
      <section className="card">
        <div className="card-header">
          <h2 className="card-title">依分台重跑本月資料</h2>
          <p className="hint">
            以每位師傅目前的分台為準，重新對齊結算班表、回報台數、專案總台數與公司匯款。
            也會清除幽靈回報、補上缺漏的自動回報。請先預覽，確認後再寫入。
            若分台本身已被存成錯誤數字，請先到回報區按「修正整筆」。
          </p>
        </div>
        <div className="filter-toolbar">
          <label className="field field-compact">
            <span className="field-label">月份</span>
            <input
              className="field-control"
              type="month"
              value={yearMonth}
              onChange={(e) => {
                setYearMonth(e.target.value);
                setPreview(null);
                setResult(null);
                setMessage('');
              }}
            />
          </label>
          <div className="toolbar-actions">
            <button type="button" className="btn btn-primary btn-sm" onClick={() => loadPreview(yearMonth)} disabled={previewing || running}>
              {previewing ? '預覽中...' : '預覽本月'}
            </button>
            <button
              type="button"
              className="btn btn-secondary btn-sm"
              onClick={runRepair}
              disabled={!preview || preview.year_month !== yearMonth || previewing || running}
            >
              {running ? '重跑中...' : '確認重跑本月資料'}
            </button>
          </div>
        </div>
      </section>

      <PageAlert type="success" message={message} />
      <PageAlert type="error" message={error} />

      {data && (
        <>
          <section className="summary-row">
            <span className="stat-badge">專案 {data.project_count} 筆</span>
            <span className="stat-badge">需處理 {data.needs_repair_count} 筆</span>
            <span className="stat-badge">問題 {data.issue_count} 項</span>
            <span className="stat-badge">幽靈回報 {data.cleanup?.ghost_reports || 0}</span>
            <span className="stat-badge">缺漏回報 {data.backfill?.matched || 0}</span>
            {!data.dry_run && (
              <span className="stat-badge stat-badge--highlight">已修正 {data.repaired_count} 筆</span>
            )}
          </section>

          <section className="card">
            <div className="card-header">
              <h2 className="card-title">{data.dry_run ? '預覽結果' : '重跑結果'}</h2>
            </div>
            {data.projects.length === 0 ? (
              <p className="hint">這個月份沒有專案資料。</p>
            ) : (
              <div className="table-wrap">
                <table className="data-table">
                  <thead>
                    <tr>
                      <th>專案</th>
                      <th>分台</th>
                      <th>目前總台數</th>
                      <th>重跑後總台數</th>
                      <th>狀況</th>
                    </tr>
                  </thead>
                  <tbody>
                    {data.projects.map((project) => (
                      <tr key={project.project_id}>
                        <td>
                          <strong>{project.project_code || `#${project.project_id}`}</strong>
                          <div className="hint">{project.title || project.customer_name || '未命名專案'}</div>
                        </td>
                        <td>
                          {(project.assignments || []).map((assignment) => (
                            <div key={assignment.user_id}>
                              {assignment.name} {assignment.assigned_units} 台
                            </div>
                          ))}
                        </td>
                        <td>{formatUnits(project.before?.total_ac_units)}</td>
                        <td>{formatUnits(project.after?.total_ac_units)}</td>
                        <td>
                          {project.error ? (
                            <span>{project.error}</span>
                          ) : project.issues?.length ? (
                            project.issues.map((issue) => <div key={issue}>{issue}</div>)
                          ) : (
                            <span>一致</span>
                          )}
                          {!data.dry_run && project.remaining_issues?.length > 0 && (
                            project.remaining_issues.map((issue) => <div key={issue}>{issue}</div>)
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </>
      )}
    </Layout>
  );
}
