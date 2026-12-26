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
  const [manualFix, setManualFix] = useState(null);
  const [savingManual, setSavingManual] = useState(false);

  const data = result || preview;

  async function loadPreview(nextYearMonth = yearMonth) {
    setPreviewing(true);
    setError('');
    setMessage('');
    setResult(null);

    try {
      const response = await api.previewMonthDataRepair(nextYearMonth);
      setPreview(response.data);
      const autoCount = response.data.needs_repair_count || 0;
      const manualCount = response.data.needs_manual_count || 0;

      if (autoCount === 0 && manualCount === 0) {
        setMessage('預覽完成，這個月的專案台數、回報與結算目前是一致的。');
      } else {
        setMessage(`預覽完成，可自動重跑 ${autoCount} 筆，需手動修改 ${manualCount} 筆。`);
      }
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

    if (!window.confirm(`確定重跑 ${yearMonth} 的資料？\n系統會依各師傅目前分台，同步結算班表、回報、專案總台數與匯款。\n回報合計正確、但收款改掛到其中一位師傅的單，會留給你手動修改。`)) {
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
        : `重跑完成，已修正 ${response.data.repaired_count} 筆專案。需手動修改的單沒有被自動改掉。`);
    } catch (err) {
      setError(err.message);
    } finally {
      setRunning(false);
    }
  }

  function openManualFix(project) {
    setManualFix({
      projectId: project.project_id,
      projectCode: project.project_code || '',
      title: project.title || project.customer_name || '',
      members: (project.assignments || []).map((assignment) => ({
        user_id: assignment.user_id,
        name: assignment.name,
        assigned_units: String(assignment.report_units ?? assignment.assigned_units ?? ''),
      })),
    });
  }

  async function saveManualFix(event) {
    event.preventDefault();

    if (!manualFix?.projectId || !manualFix.members.length) {
      return;
    }

    setSavingManual(true);
    setError('');

    try {
      await api.updateProjectAssignments(manualFix.projectId, {
        assignments: manualFix.members.map((member) => ({
          user_id: Number(member.user_id),
          assigned_units: Number(member.assigned_units),
        })),
      });
      setManualFix(null);
      setMessage('已依你填的台數修正整筆專案。');
      await loadPreview(yearMonth);
    } catch (err) {
      setError(err.message);
    } finally {
      setSavingManual(false);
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
            若兩人實際都有洗，但收款統一算給其中一人，例如 12 / 0，這筆會留給你手動修改。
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
            <span className="stat-badge">可自動重跑 {data.needs_repair_count} 筆</span>
            <span className="stat-badge">需手動修改 {data.needs_manual_count || 0} 筆</span>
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
                      <th>分台 / 回報</th>
                      <th>目前總台數</th>
                      <th>重跑後總台數</th>
                      <th>狀況</th>
                      <th>處理</th>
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
                              {assignment.name} 分台 {assignment.assigned_units} 台
                              {assignment.report_units !== undefined ? ` · 回報 ${assignment.report_units} 台` : ''}
                            </div>
                          ))}
                        </td>
                        <td>{formatUnits(project.before?.total_ac_units)}</td>
                        <td>{project.needs_manual ? '手動修改後重算' : formatUnits(project.after?.total_ac_units)}</td>
                        <td>
                          {project.error ? (
                            <span>{project.error}</span>
                          ) : project.needs_manual ? (
                            <>
                              <div>需手動修改</div>
                              {(project.issues || []).map((issue) => <div key={issue}>{issue}</div>)}
                            </>
                          ) : project.issues?.length ? (
                            project.issues.map((issue) => <div key={issue}>{issue}</div>)
                          ) : (
                            <span>一致</span>
                          )}
                          {!data.dry_run && project.remaining_issues?.length > 0 && (
                            project.remaining_issues.map((issue) => <div key={issue}>{issue}</div>)
                          )}
                        </td>
                        <td>
                          {project.needs_manual ? (
                            <button type="button" className="btn btn-secondary btn-sm" onClick={() => openManualFix(project)}>
                              修改
                            </button>
                          ) : (
                            <span className="hint">{project.needs_repair ? '可自動重跑' : '不用處理'}</span>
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

      {manualFix && (
        <div className="modal-overlay" role="presentation" onClick={() => setManualFix(null)}>
          <div className="modal-panel" role="dialog" aria-modal="true" onClick={(event) => event.stopPropagation()}>
            <div className="modal-header">
              <h2 className="modal-title">手動修改分台</h2>
              <button type="button" className="modal-close" onClick={() => setManualFix(null)} aria-label="關閉">×</button>
            </div>
            <p className="hint">
              {manualFix.title}
              {manualFix.projectCode ? ` · ${manualFix.projectCode}` : ''}
            </p>
            <p className="hint">例如兩人各洗 6 台，但收款統一給其中一人，可改成 12 與 0。儲存後會同步回報、總台數與結算。</p>
            <form className="form-grid" onSubmit={saveManualFix}>
              {manualFix.members.map((member) => (
                <label key={member.user_id} className="field">
                  <span className="field-label">{member.name} 台數</span>
                  <input
                    className="field-control"
                    type="number"
                    min="0"
                    max="9999"
                    value={member.assigned_units}
                    onChange={(event) => setManualFix({
                      ...manualFix,
                      members: manualFix.members.map((item) => (
                        item.user_id === member.user_id
                          ? { ...item, assigned_units: event.target.value }
                          : item
                      )),
                    })}
                    required
                  />
                </label>
              ))}
              <p className="hint">
                合計 {manualFix.members.reduce((total, member) => total + Number(member.assigned_units || 0), 0)} 台
              </p>
              <div className="form-actions">
                <button type="submit" className="btn btn-primary" disabled={savingManual}>
                  {savingManual ? '儲存中…' : '儲存手動修改'}
                </button>
              </div>
            </form>
          </div>
        </div>
      )}
    </Layout>
  );
}
