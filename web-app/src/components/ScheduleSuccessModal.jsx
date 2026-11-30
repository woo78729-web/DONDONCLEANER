import { useEffect, useMemo, useRef, useState } from 'react';
import {
  canSharePreparedFile,
  downloadPreparedFile,
  prepareSuccessCardFile,
  presentPreparedFile,
  shouldAutoDownloadSuccessCard,
} from '../utils/captureElement';
import {
  buildScheduleSuccessScreenshotName,
  buildScheduleSuccessScreenshotRows,
} from '../utils/scheduleCalendar';
import './schedule-calendar.css';

export function ScheduleSuccessModal({ open, summary, onConfirm }) {
  const preparedRef = useRef(null);
  const [prepared, setPrepared] = useState(null);
  const [screenshotHint, setScreenshotHint] = useState('');
  const [preparing, setPreparing] = useState(false);
  const title = '預約完成';

  const rows = useMemo(
    () => (summary ? buildScheduleSuccessScreenshotRows(summary) : []),
    [summary],
  );

  useEffect(() => {
    if (!open || !summary) {
      if (preparedRef.current?.url) {
        URL.revokeObjectURL(preparedRef.current.url);
      }
      preparedRef.current = null;
      setPrepared(null);
      setScreenshotHint('');
      setPreparing(false);
      return undefined;
    }

    let cancelled = false;
    setPreparing(true);
    setScreenshotHint('正在準備圖檔...');

    prepareSuccessCardFile({
      filename: buildScheduleSuccessScreenshotName(summary),
      rows,
      title,
    }).then((file) => {
      if (cancelled) {
        if (file?.url) {
          URL.revokeObjectURL(file.url);
        }
        return;
      }

      if (!file) {
        setPreparing(false);
        setScreenshotHint('無法產生圖檔，請關閉後再試一次');
        return;
      }

      if (preparedRef.current?.url) {
        URL.revokeObjectURL(preparedRef.current.url);
      }
      preparedRef.current = file;
      setPrepared(file);
      setPreparing(false);

      if (shouldAutoDownloadSuccessCard()) {
        downloadPreparedFile(file);
        setScreenshotHint('已開始下載圖檔，可直接傳給客戶');
        return;
      }

      setScreenshotHint('請點「再次下載截圖」，手機會跳出儲存或分享');
    }).catch(() => {
      if (!cancelled) {
        setPreparing(false);
        setScreenshotHint('無法產生圖檔，請關閉後再試一次');
      }
    });

    return () => {
      cancelled = true;
    };
  }, [open, rows, summary, title]);

  function handleDownloadClick(event) {
    const file = preparedRef.current;

    if (!file) {
      event.preventDefault();
      return;
    }

    // 圖檔已備好，點下去立刻叫出系統分享／儲存，避免畫完才下載被手機擋掉
    if (canSharePreparedFile(file)) {
      event.preventDefault();
      presentPreparedFile(file).then((success) => {
        setScreenshotHint(success
          ? '已跳出分享，可儲存圖片或傳給客戶'
          : '無法跳出下載，請再按一次「再次下載截圖」');
      });
      return;
    }

    setScreenshotHint('已開始下載圖檔，可直接傳給客戶');
  }

  if (!open || !summary) {
    return null;
  }

  return (
    <div
      className="modal-overlay schedule-success-overlay"
      role="presentation"
      onClick={onConfirm}
    >
      <div
        className="schedule-success-modal"
        role="dialog"
        aria-modal="true"
        aria-labelledby="schedule-success-title"
        onClick={(event) => event.stopPropagation()}
      >
        <div className="schedule-success-modal__icon" aria-hidden="true">✓</div>
        <h3 id="schedule-success-title" className="schedule-success-modal__title">
          {title}
        </h3>

        <dl className="schedule-success-modal__list">
          {rows.map((row) => (
            <div
              key={row.label}
              className={`schedule-success-modal__row${row.emphasis ? ' schedule-success-modal__row--emphasis' : ''}`}
            >
              <dt>{row.label}</dt>
              <dd>{row.value}</dd>
            </div>
          ))}
        </dl>

        {screenshotHint ? (
          <p className="schedule-success-modal__hint">{screenshotHint}</p>
        ) : null}

        <div className="schedule-success-modal__actions">
          <a
            className="btn btn-secondary btn-pill schedule-success-modal__download"
            href={prepared?.url || undefined}
            download={prepared?.filename || '預約完成.jpg'}
            aria-disabled={preparing || !prepared}
            onClick={handleDownloadClick}
          >
            {preparing || !prepared ? '截圖準備中...' : '再次下載截圖'}
          </a>
          <button
            type="button"
            className="btn btn-primary btn-pill schedule-success-modal__action"
            onClick={onConfirm}
          >
            確認
          </button>
        </div>
      </div>
    </div>
  );
}
