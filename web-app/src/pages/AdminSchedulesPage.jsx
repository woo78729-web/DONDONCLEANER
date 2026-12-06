import { lazy, startTransition, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Link, useNavigate } from 'react-router-dom';
import { PageErrorBoundary } from '../components/PageErrorBoundary';
import { Layout } from '../components/Layout';
import { CalendarMiniMonth } from '../components/CalendarMiniMonth';
import { CalendarSettingsPanel } from '../components/CalendarSettingsPanel';
import { ScheduleEmployeeAvailabilityPanel } from '../components/ScheduleEmployeeAvailabilityPanel';
import { ScheduleAreaFilter } from '../components/ScheduleAreaFilter';
import { PageAlert } from '../components/PageAlert';
import { readLastRole, readStoredToken } from '../utils/authSession';
import { ScheduleFormModal } from '../components/ScheduleFormModal';
import { ScheduleSnapshotModal } from '../components/ScheduleSnapshotModal';
import { ScheduleSuccessModal } from '../components/ScheduleSuccessModal';
import { EmployeeAvatar } from '../components/EmployeeAvatar';
import { useIsMobile } from '../hooks/useIsMobile';
import { api } from '../api/client';
import { useAuth } from '../context/AuthContext';
import { canAccess, canManageSchedulePricing } from '../utils/permissions';
import { loadCalendarSettings, saveCalendarSettings } from '../utils/calendarSettings';
import { loadAvailabilityDays } from '../utils/taitungAreas';
import { loadWithRetry } from '../utils/pageLoad';
import { commitScheduleCache, mergeSchedulesForRange, readScheduleCache, scheduleCacheHasBoard } from '../utils/scheduleDataCache';
import {
  buildSchedulePayload,
  buildSchedulePayloads,
  buildScheduleSuccessSummary,
  scheduleHasMailTrackingItem,
  buildScheduleTimePatch,
  calendarInteractionToScheduleUpdate,
  canDragScheduleEvent,
  isProjectCalendarSchedule,
  canEditSchedule,
  canDeleteSchedule,
  canMutateScheduleWorkDate,
  CUSTOMER_SOURCE_OPTIONS,
  emptyScheduleForm,
  formatDateOnly,
  formatTimeValue,
  getCalendarScheduleFetchRange,
  getVisibleScheduleRange,
  hasScheduleReport,
  isSlotInPast,
  scheduleToForm,
  slotToForm,
  applyPriceCalculation,
} from '../utils/scheduleCalendar';

const ScheduleCalendar = lazy(() => import('../components/ScheduleCalendar').then((module) => ({
  default: module.ScheduleCalendar,
})));

const PREVIEW_WEEKDAYS = ['日', '一', '二', '三', '四', '五', '六'];
const ADMIN_HOME_ROLES = new Set(['admin', 'customer_service']);

function ScheduleBoardPreview({ schedules, anchor, displayDays, settled }) {
  const start = anchor instanceof Date && !Number.isNaN(anchor.getTime()) ? new Date(anchor) : new Date();
  start.setHours(12, 0, 0, 0);
  const dayCount = Math.min(7, Math.max(1, Number(displayDays) || 1));
  const days = Array.from({ length: dayCount }, (_, index) => {
    const day = new Date(start);
    day.setDate(start.getDate() + index);
    return day;
  });

  return (
    <div className="schedule-preview" aria-label="班表">
      {days.map((day) => {
        const key = formatDateOnly(day);
        const jobs = (schedules || [])
          .filter((schedule) => formatDateOnly(schedule.work_date) === key)
          .sort((left, right) => String(left.start_time || '').localeCompare(String(right.start_time || '')));

        return (
          <section className="schedule-preview__day" key={key}>
            <h3 className="schedule-preview__date">{day.getMonth() + 1}/{day.getDate()} 週{PREVIEW_WEEKDAYS[day.getDay()]}</h3>
            {jobs.map((job) => (
              <article className="schedule-preview__job" key={job.id}>
                <strong>{formatTimeValue(job.start_time)}–{formatTimeValue(job.end_time)}</strong>
                <span>{job.user?.name || job.user?.account || ''}</span>
                <span>{job.customer_name || ''}</span>
                <span>{job.customer_address || ''}</span>
              </article>
            ))}
            {settled && jobs.length === 0 && <p className="hint">這天沒有派工</p>}
          </section>
        );
      })}
    </div>
  );
}

function getInitialDisplayDays(settings) {
  if (typeof window !== 'undefined' && window.matchMedia('(max-width: 768px)').matches) {
    return 1;
  }

  return Math.min(7, Math.max(1, settings.displayDays || 7));
}

let visibleBoardPrime = null;

function rangesMatch(left, right) {
  return left?.date_from === right?.date_from && left?.date_to === right?.date_to;
}

async function fetchBoardRange(range, employeeId) {
  const [scheduleResult, leaveResult] = await loadWithRetry(() => Promise.all([
    api.getCalendarSchedules({
      date_from: range.date_from,
      date_to: range.date_to,
      user_id: employeeId || undefined,
    }),
    api.getPlanningLeaves(range),
  ]));

  return {
    schedules: scheduleResult.data?.schedules || [],
    leaves: leaveResult.data?.leaves || [],
  };
}

function primeVisibleBoard(anchor = new Date(), displayDays = 7) {
  const range = getVisibleScheduleRange(anchor, displayDays);
  const key = `${range.date_from}|${range.date_to}`;

  if (visibleBoardPrime?.key === key && Date.now() - visibleBoardPrime.at < 15000) {
    return visibleBoardPrime;
  }

  const at = Date.now();
  const promise = fetchBoardRange(range).catch((error) => {
    if (visibleBoardPrime?.key === key && visibleBoardPrime.at === at) {
      visibleBoardPrime = null;
    }

    throw error;
  });
  visibleBoardPrime = { key, at, range, promise };

  return visibleBoardPrime;
}

if (typeof window !== 'undefined' && readStoredToken() && (
  ADMIN_HOME_ROLES.has(readLastRole()) || window.location.pathname.includes('/admin/schedules')
)) {
  primeVisibleBoard(new Date(), getInitialDisplayDays(loadCalendarSettings()));
}

export default function AdminSchedulesPage() {
  const navigate = useNavigate();
  const { user } = useAuth();
  const userRole = user?.role || 'admin';
  const isMobile = useIsMobile();
  const isDesktop = !useIsMobile(980);
  const [sidebarOpen, setSidebarOpen] = useState(false);
  const [employees, setEmployees] = useState(() => readScheduleCache().employees);
  const [allSchedules, setAllSchedules] = useState(() => readScheduleCache().schedules);
  const [currentDate, setCurrentDate] = useState(new Date());
  const [selectedEmployeeId, setSelectedEmployeeId] = useState('');
  const [form, setForm] = useState(emptyScheduleForm);
  const [editId, setEditId] = useState(null);
  const [editingSchedule, setEditingSchedule] = useState(null);
  const [modalOpen, setModalOpen] = useState(false);
  const [message, setMessage] = useState('');
  const [error, setError] = useState('');
  const [calendarSettings, setCalendarSettings] = useState(() => loadCalendarSettings());
  const [displayDays, setDisplayDays] = useState(() => {
    const settings = loadCalendarSettings();
    return getInitialDisplayDays(settings);
  });
  const [selectedAreas, setSelectedAreas] = useState([]);
  const [lookaheadDays, setLookaheadDays] = useState(() => loadAvailabilityDays(14));
  const [leaves, setLeaves] = useState(() => readScheduleCache().leaves);
  const [snapshotSchedule, setSnapshotSchedule] = useState(null);
  const [successSummary, setSuccessSummary] = useState(null);
  const [pendingMailRedirect, setPendingMailRedirect] = useState(false);
  const [mobileFilterOpen, setMobileFilterOpen] = useState(false);
  const [boardSettled, setBoardSettled] = useState(() => readScheduleCache().schedules.length > 0);
  const [calendarView, setCalendarView] = useState(() => (
    typeof window !== 'undefined' && window.matchMedia('(max-width: 768px)').matches
      ? 'month'
      : 'week'
  ));
  const loadRequestRef = useRef(0);

  const schedules = useMemo(() => {
    if (!selectedAreas.length) {
      return allSchedules;
    }
    return allSchedules.filter((schedule) => selectedAreas.includes(schedule.service_area));
  }, [allSchedules, selectedAreas]);

  const loadEmployees = useCallback(async () => {
    const startedAt = Date.now();
    const result = await api.getEmployees();
    const nextEmployees = result.data.filter((item) => item.role === 'employee' && item.is_active);
    setEmployees(nextEmployees);
    commitScheduleCache(startedAt, { employees: nextEmployees });
  }, []);

  const loadSchedules = useCallback(async (
    anchor = currentDate,
    employeeId = selectedEmployeeId,
    visibleDayCount = displayDays,
    view = calendarView,
  ) => {
    const requestId = loadRequestRef.current + 1;
    const startedAt = Date.now();
    loadRequestRef.current = requestId;
    const visibleRange = getVisibleScheduleRange(anchor, visibleDayCount);
    const wideRange = getCalendarScheduleFetchRange(view, anchor, visibleDayCount);
    setError('');

    const applyRange = (range, payload, { narrow, defer }) => {
      if (requestId !== loadRequestRef.current) {
        return;
      }

      const write = () => {
        const replaceLeaves = !narrow || readScheduleCache().leaves.length === 0;
        const merged = mergeSchedulesForRange(
          startedAt,
          range.date_from,
          range.date_to,
          payload.schedules,
          employeeId || null,
          replaceLeaves ? { leaves: payload.leaves } : {},
        );
        setAllSchedules(employeeId ? payload.schedules : merged.schedules);
        if (replaceLeaves) {
          setLeaves(payload.leaves);
        }
        setBoardSettled(true);
      };

      if (defer) {
        startTransition(write);
      } else {
        write();
      }
    };

    try {
      const primed = !employeeId && rangesMatch(visibleBoardPrime?.range, visibleRange)
        ? visibleBoardPrime
        : null;
      const visiblePayload = primed
        ? await primed.promise
        : await fetchBoardRange(visibleRange, employeeId);

      applyRange(visibleRange, visiblePayload, { narrow: true, defer: false });
    } catch (err) {
      if (requestId !== loadRequestRef.current) {
        return;
      }

      if (!scheduleCacheHasBoard()) {
        setError(err.message);
      }
      return;
    }

    if (requestId !== loadRequestRef.current || rangesMatch(visibleRange, wideRange)) {
      return;
    }

    try {
      const widePayload = await fetchBoardRange(wideRange, employeeId);
      applyRange(wideRange, widePayload, { narrow: false, defer: true });
    } catch (err) {
      if (requestId === loadRequestRef.current && !scheduleCacheHasBoard()) {
        setError(err.message);
      }
    }
  }, [calendarView, currentDate, selectedEmployeeId, displayDays]);

  useEffect(() => {
    import('./AdminScheduleDayPage');
  }, []);

  useEffect(() => {
    loadEmployees().catch((err) => setError(err.message));
  }, [loadEmployees]);

  useEffect(() => {
    loadSchedules(currentDate, selectedEmployeeId, displayDays, calendarView).catch((err) => setError(err.message));
  }, [currentDate, selectedEmployeeId, displayDays, calendarView, loadSchedules]);

  useEffect(() => {
    function handleVisibilityChange() {
      if (document.visibilityState !== 'visible') {
        return;
      }

      loadSchedules(currentDate, selectedEmployeeId, displayDays, calendarView).catch((err) => setError(err.message));
    }

    document.addEventListener('visibilitychange', handleVisibilityChange);

    return () => {
      document.removeEventListener('visibilitychange', handleVisibilityChange);
    };
  }, [calendarView, currentDate, displayDays, loadSchedules, selectedEmployeeId]);

  useEffect(() => {
    if (!isMobile) {
      return undefined;
    }

    const sheetOpen = mobileFilterOpen;
    document.body.classList.toggle('schedule-mobile-sheet-open', sheetOpen);

    return () => {
      document.body.classList.remove('schedule-mobile-sheet-open');
    };
  }, [isMobile, mobileFilterOpen]);

  function openCreate(slot) {
    if (isSlotInPast(slot, { userRole })) {
      setError('不可預約過去的日期或時間，請選擇現在之後的時段');
      return;
    }
    try {
      setEditId(null);
      setEditingSchedule(null);
      setForm({
        ...slotToForm(slot, { schedules: allSchedules, userId: selectedEmployeeId, userRole }),
        user_id: selectedEmployeeId || '',
      });
      setModalOpen(true);
      setMessage('');
      setError('');
    } catch (err) {
      setError(err?.message || '無法開啟派班表單');
    }
  }

  function openSnapshot(schedule) {
    if (schedule?.type === 'leave') {
      return;
    }
    setSnapshotSchedule(schedule);
    setMessage('');
    setError('');
  }

  function closeSnapshot() {
    setSnapshotSchedule(null);
  }

  function openEditFromSnapshot(schedule) {
    closeSnapshot();
    openEdit(schedule);
  }

  function openEdit(schedule) {
    if (!canEditSchedule(schedule, userRole)) {
      setError(hasScheduleReport(schedule) ? '此班表已有回報紀錄，無法編輯' : '無法編輯此班表');
      return;
    }
    const monthError = canMutateScheduleWorkDate(formatDateOnly(schedule.work_date), { userRole });
    if (monthError) {
      setError(monthError);
      return;
    }
    setEditId(schedule.id);
    setEditingSchedule(schedule);
    setForm(scheduleToForm(schedule));
    setModalOpen(true);
    setMessage('');
    setError('');
  }

  function closeModal() {
    setModalOpen(false);
    setEditId(null);
    setEditingSchedule(null);
    setForm(emptyScheduleForm);
  }

  function getFormEmployees() {
    if (!editingSchedule?.user) {
      return employees;
    }
    const assignedId = String(editingSchedule.user.id);
    if (employees.some((employee) => String(employee.id) === assignedId)) {
      return employees;
    }
    return [editingSchedule.user, ...employees];
  }

  function patchScheduleTimes(scheduleId, fields) {
    setAllSchedules((previous) => previous.map((item) => (
      item.id === scheduleId ? { ...item, ...fields } : item
    )));
  }

  function persistScheduleTimeChange(schedule, start, end, calendarEvent = null) {
    const previous = {
      work_date: formatDateOnly(schedule.work_date),
      start_time: formatTimeValue(schedule.start_time),
      end_time: formatTimeValue(schedule.end_time),
    };
    let payload;
    try {
      const fields = calendarInteractionToScheduleUpdate(schedule, start, end, {
        eventStart: calendarEvent?.start,
        eventEnd: calendarEvent?.end,
      });
      payload = buildScheduleTimePatch(
        { ...scheduleToForm(schedule), ...fields },
        { original: schedule, userRole },
      );
    } catch (err) {
      setError(err.message);
      return false;
    }
    flushSync(() => {
      patchScheduleTimes(schedule.id, payload);
    });
    setMessage('');
    api.updateSchedule(schedule.id, payload)
      .then((response) => {
        const data = response.data;
        patchScheduleTimes(schedule.id, {
          work_date: formatDateOnly(data.work_date),
          start_time: formatTimeValue(data.start_time),
          end_time: formatTimeValue(data.end_time),
        });
        setMessage('行程時間已更新');
      })
      .catch((err) => {
        patchScheduleTimes(schedule.id, previous);
        setError(err.message);
      });
    return true;
  }

  function handleEventDrop({ event, start, end }) {
    return persistScheduleTimeChange(event.resource, start, end, event);
  }

  function handleEventResize({ event, start, end }) {
    return persistScheduleTimeChange(event.resource, start, end, event);
  }

  async function handleSubmit(event) {
    event.preventDefault();
    setError('');
    setMessage('');
    let payloads;
    try {
      payloads = editId
        ? [buildSchedulePayload(form, {
          original: editingSchedule,
          userRole,
        })]
        : buildSchedulePayloads(form, { userRole });
    } catch (err) {
      setError(err.message);
      window.alert(err.message);
      return;
    }
    try {
      const summaryPayload = buildScheduleSuccessSummary(form, getFormEmployees(), {
        mode: editId ? 'update' : 'create',
      });
      if (editId) {
        await api.updateSchedule(editId, payloads[0]);
        closeModal();
        setPendingMailRedirect(false);
      } else {
        for (const item of payloads) {
          await api.createSchedule(item);
        }
        closeModal();
        setPendingMailRedirect(payloads.some((item) => scheduleHasMailTrackingItem(item)));
      }
      setSuccessSummary(summaryPayload);
      loadSchedules(currentDate, selectedEmployeeId).catch((err) => setError(err.message));
    } catch (err) {
      setError(err.message);
      window.alert(err.message);
    }
  }

  async function handleDelete() {
    setError('');
    setMessage('');
    try {
      await api.deleteSchedule(editId);
      setMessage('行程刪除成功');
      closeModal();
      await loadSchedules(currentDate, selectedEmployeeId);
    } catch (err) {
      setError(err.message);
    }
  }

  async function handleDeleteFromSnapshot(schedule) {
    if (!canDeleteSchedule(schedule, userRole)) {
      setError('此班表已有回報紀錄，無法刪除');
      return;
    }

    const confirmMessage = hasScheduleReport(schedule)
      ? '確定刪除此工單？相關回報、郵資、匯款紀錄將一併刪除。'
      : '確定刪除此行程？';

    if (!window.confirm(confirmMessage)) {
      return;
    }
    setError('');
    setMessage('');
    try {
      await api.deleteSchedule(schedule.id);
      setMessage('行程刪除成功');
      closeSnapshot();
      await loadSchedules(currentDate, selectedEmployeeId);
    } catch (err) {
      setError(err.message);
    }
  }

  function handleNavigate(date) {
    setCurrentDate(date);
  }

  function handleMiniRangeChange({ rangeStart, displayDays: nextDays }) {
    setCurrentDate(rangeStart);
    if (nextDays) {
      const safeDays = Math.min(7, Math.max(1, nextDays));
      setDisplayDays(safeDays);
      const nextSettings = { ...calendarSettings, displayDays: safeDays };
      setCalendarSettings(nextSettings);
      saveCalendarSettings(nextSettings);
    }
  }

  function handleCalendarSettingsChange(nextSettings) {
    setCalendarSettings(nextSettings);
    saveCalendarSettings(nextSettings);
    if (nextSettings.displayDays) {
      setDisplayDays(Math.min(7, Math.max(1, nextSettings.displayDays)));
    }
  }

  function handleCalendarViewChange(view) {
    setCalendarView(view);

    const nextDisplayDays = view === 'day'
      ? 1
      : view === 'week'
        ? 7
        : displayDays;

    if (view === 'day' || view === 'week') {
      setDisplayDays(nextDisplayDays);
    }

    const nextSettings = {
      ...calendarSettings,
      defaultView: view,
      displayDays: nextDisplayDays,
    };
    setCalendarSettings(nextSettings);
    saveCalendarSettings(nextSettings);
  }

  function goToday() {
    setCurrentDate(new Date());
  }

  function openSelectedDayList() {
    navigate(`/admin/schedules/day/${formatDateOnly(currentDate)}`);
  }

  function handleSuccessConfirm() {
    const summary = successSummary;
    const shouldRedirectToMail = pendingMailRedirect;
    setSuccessSummary(null);
    setPendingMailRedirect(false);

    if (shouldRedirectToMail) {
      navigate('/admin/mail-tracking');
      return;
    }

    if (summary?.work_date) {
      const workDate = new Date(`${formatDateOnly(summary.work_date)}T12:00:00`);
      if (!Number.isNaN(workDate.getTime())) {
        setCurrentDate(workDate);
      }
    }
  }

  function handleAvailabilityPickOpenSlot({ date, employeeId, slot, areas }) {
    const nextDate = new Date(`${date}T12:00:00`);
    setCurrentDate(nextDate);
    if (isMobile) {
      setMobileFilterOpen(false);
    }
    if (areas?.length) {
      setSelectedAreas(areas);
    }
    const start = new Date(`${date}T${slot.from || '09:00'}:00`);
    let end = new Date(`${date}T${slot.to || '12:00'}:00`);
    if (end.getTime() <= start.getTime()) {
      end = new Date(start.getTime() + 3 * 60 * 60 * 1000);
    }
    if (isSlotInPast({ start, end }, { userRole })) {
      return;
    }
    setEditId(null);
    setEditingSchedule(null);
    setForm({
      ...applyPriceCalculation({
        ...slotToForm({ start, end }, { userRole }),
        user_id: String(employeeId),
        service_area: areas?.[0] || '',
      }),
    });
    setModalOpen(true);
    setMessage('');
    setError('');
  }

  const leaveRange = useMemo(
    () => getCalendarScheduleFetchRange(calendarView, currentDate, displayDays),
    [calendarView, currentDate, displayDays],
  );

  const calendarLeaves = useMemo(() => {
    if (!selectedEmployeeId) {
      return leaves;
    }

    return leaves.filter((leave) => String(leave.user_id) === String(selectedEmployeeId));
  }, [leaves, selectedEmployeeId]);

  function renderEmployeeStrip() {
    return (
      <div className="employee-strip employee-strip--compact">
        <button
          type="button"
          className={`employee-chip${selectedEmployeeId === '' ? ' is-active' : ''}`}
          onClick={() => setSelectedEmployeeId('')}
        >
          全部師傅
        </button>
        {employees.map((employee) => (
          <button
            key={employee.id}
            type="button"
            className={`employee-chip${String(selectedEmployeeId) === String(employee.id) ? ' is-active' : ''}`}
            onClick={() => setSelectedEmployeeId(String(employee.id))}
          >
            <EmployeeAvatar user={employee} size="sm" />
            {employee.name}
          </button>
        ))}
      </div>
    );
  }

  function renderScheduleFilterPanel() {
    return (
      <>
        <CalendarMiniMonth
          rangeStart={currentDate}
          displayDays={displayDays}
          onRangeChange={handleMiniRangeChange}
          schedules={schedules}
          leaves={leaves}
          weekStartsOn={calendarSettings.weekStartsOn}
        />

        <div className="schedule-sidebar__actions">
          <button type="button" className="btn btn-secondary btn-sm" onClick={goToday}>
            今天
          </button>
          <button type="button" className="btn btn-secondary btn-sm" onClick={openSelectedDayList}>
            當日列表
          </button>
        </div>

        <div className="schedule-sidebar__legend">
          {CUSTOMER_SOURCE_OPTIONS.map((option) => (
            <span key={option.value} className="schedule-sidebar__legend-item">
              <span className="source-badge__dot" style={{ backgroundColor: option.color }} />
              {option.label}
            </span>
          ))}
          <span className="schedule-sidebar__legend-item">
            <span className="source-badge__dot" style={{ backgroundColor: '#FBC02D' }} />
            休假
          </span>
        </div>

        {!isMobile && renderEmployeeStrip()}

        <ScheduleAreaFilter selectedAreas={selectedAreas} onChange={setSelectedAreas} />

        <CalendarSettingsPanel
          settings={calendarSettings}
          onChange={handleCalendarSettingsChange}
          showColorMode
        />
      </>
    );
  }

  return (
    <PageErrorBoundary title="派班行事曆載入失敗">
      <Layout title="派班行事曆">
        <section className={`card schedule-page-card${isMobile ? ' schedule-page-card--mobile-full' : ''}`}>
          {!isMobile && (
            <div className="card-header">
              <div>
                <h2 className="card-title">派班行事曆</h2>
                <p className="hint">上方勾選區域可查師傅空檔。左側月曆跳日期，點行程看詳情，空白時段可新增派工。</p>
              </div>
              <div className="schedule-page-header-actions">
                {canAccess(user, 'schedules.manage') && (
                  <Link to="/admin/projects" className="btn btn-secondary btn-sm">
                    專案區
                  </Link>
                )}
                {canAccess(user, 'phone.lookup') && (
                  <Link to="/admin/phone-lookup" className="btn btn-secondary btn-sm">
                    電話查詢
                  </Link>
                )}
                <button type="button" className="btn btn-primary btn-sm" onClick={() => openCreate({ start: new Date(), useDefaultShift: true })}>
                  新增行程
                </button>
              </div>
            </div>
          )}

          {!isMobile && (
            <ScheduleEmployeeAvailabilityPanel
              selectedAreas={selectedAreas}
              onSelectedAreasChange={setSelectedAreas}
              lookaheadDays={lookaheadDays}
              onLookaheadDaysChange={setLookaheadDays}
              selectedEmployeeId={selectedEmployeeId}
              onPickOpenSlot={handleAvailabilityPickOpenSlot}
              employees={employees}
              allSchedules={allSchedules}
              leaves={leaves}
            />
          )}

          {isMobile && (
            <div className="schedule-mobile-header">
              <div className="schedule-mobile-toolbar" aria-label="派班快捷功能">
                <div className="schedule-mobile-toolbar__actions">
                  <button
                    type="button"
                    className="schedule-mobile-toolbar__btn"
                    onClick={() => setMobileFilterOpen(true)}
                  >
                    篩選
                  </button>
                  {canAccess(user, 'schedules.manage') && (
                    <Link to="/admin/regional-scheduling" className="schedule-mobile-toolbar__btn schedule-mobile-toolbar__link">
                      區域
                    </Link>
                  )}
                  {canAccess(user, 'schedules.manage') && (
                    <Link to="/admin/projects" className="schedule-mobile-toolbar__btn schedule-mobile-toolbar__link">
                      專案
                    </Link>
                  )}
                  {canAccess(user, 'phone.lookup') && (
                    <Link to="/admin/phone-lookup" className="schedule-mobile-toolbar__btn schedule-mobile-toolbar__link">
                      電話
                    </Link>
                  )}
                  <button
                    type="button"
                    className="schedule-mobile-toolbar__btn"
                    onClick={goToday}
                  >
                    今天
                  </button>
                </div>
                <button
                  type="button"
                  className="schedule-mobile-toolbar__fab"
                  aria-label="新增行程"
                  onClick={() => openCreate({ start: new Date(), useDefaultShift: true })}
                >
                  +
                </button>
              </div>
              <div className="schedule-mobile-employee-bar" aria-label="師傅篩選">
                {renderEmployeeStrip()}
              </div>
            </div>
          )}

          <div className={`schedule-layout${isDesktop ? ' schedule-layout--calendar-large' : ''}`}>
            {!isMobile && (
              <>
                <button
                  type="button"
                  className="btn btn-secondary schedule-sidebar-toggle"
                  onClick={() => setSidebarOpen((open) => !open)}
                  aria-expanded={sidebarOpen}
                >
                  {sidebarOpen ? '收合篩選與月曆' : '展開篩選與月曆'}
                </button>

                <aside className={`schedule-sidebar schedule-sidebar--collapsible${sidebarOpen ? ' is-open' : ''}`}>
                  {renderScheduleFilterPanel()}
                </aside>
              </>
            )}

            <div className="schedule-main">
              {!isMobile && renderEmployeeStrip()}

              <div className="schedule-calendar-host">
                <Suspense fallback={(
                  <ScheduleBoardPreview
                    schedules={schedules}
                    anchor={currentDate}
                    displayDays={displayDays}
                    settled={boardSettled}
                  />
                )}>
                <ScheduleCalendar
                  schedules={schedules}
                  leaves={calendarLeaves}
                  leaveRange={leaveRange}
                  currentDate={currentDate}
                  displayDays={displayDays}
                  onNavigate={handleNavigate}
                  onSelectEvent={(event) => {
                    const schedule = event?.resource;
                    if (isProjectCalendarSchedule(schedule)) {
                      navigate(`/admin/projects?open=${schedule.cleaning_project_id}`);
                      return;
                    }
                    openSnapshot(schedule);
                  }}
                  onSelectSlot={openCreate}
                  onDrillDown={(date) => navigate(`/admin/schedules/day/${formatDateOnly(date)}`)}
                  onEventDrop={handleEventDrop}
                  onEventResize={handleEventResize}
                  canDragEvent={(schedule) => canDragScheduleEvent(schedule, userRole)}
                  selectable
                  colorMode={calendarSettings.colorMode}
                  settings={calendarSettings}
                  onViewChange={handleCalendarViewChange}
                  initialView={isMobile ? 'month' : null}
                  hidePrice={!canManageSchedulePricing(userRole)}
                />
                </Suspense>
              </div>
            </div>
          </div>

          {isMobile && mobileFilterOpen && (
            <>
              <button
                type="button"
                className="schedule-mobile-sheet-backdrop"
                aria-label="關閉篩選"
                onClick={() => setMobileFilterOpen(false)}
              />
              <aside className="schedule-mobile-sheet schedule-mobile-sheet--filter is-open" aria-label="篩選與設定">
                <div className="schedule-mobile-sheet__header">
                  <h3 className="schedule-mobile-sheet__title">篩選與設定</h3>
                  <button
                    type="button"
                    className="schedule-mobile-sheet__close"
                    aria-label="關閉"
                    onClick={() => setMobileFilterOpen(false)}
                  >
                    ×
                  </button>
                </div>
                <div className="schedule-mobile-sheet__body schedule-sidebar">
                  {renderScheduleFilterPanel()}
                </div>
              </aside>
            </>
          )}
        </section>

        <PageAlert type="success" message={message} />
        <PageAlert type="error" message={error} />

        <ScheduleSuccessModal
          open={Boolean(successSummary)}
          summary={successSummary}
          onConfirm={handleSuccessConfirm}
        />

        <ScheduleSnapshotModal
          open={Boolean(snapshotSchedule)}
          schedule={snapshotSchedule}
          onClose={closeSnapshot}
          onEdit={openEditFromSnapshot}
          onDelete={handleDeleteFromSnapshot}
          userRole={userRole}
        />

        <ScheduleFormModal
          open={modalOpen}
          title={editId ? `編輯行程 #${editId}（可調整師傅）` : '新增派班行程'}
          form={form}
          employees={getFormEmployees()}
          editId={editId}
          canDelete={Boolean(editId) && canDeleteSchedule(editingSchedule, userRole)}
          userRole={userRole}
          originalSchedule={editId ? editingSchedule : null}
          allSchedules={allSchedules}
          leaves={leaves}
          error={error}
          onChange={setForm}
          onClose={closeModal}
          onSubmit={handleSubmit}
          onDelete={handleDelete}
          onLeaveCreated={() => loadSchedules(currentDate, selectedEmployeeId, displayDays, calendarView)}
        />
      </Layout>
    </PageErrorBoundary>
  );
}
