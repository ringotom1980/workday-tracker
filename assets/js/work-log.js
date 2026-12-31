document.addEventListener('DOMContentLoaded', () => {
  const root = document.querySelector('.work-log-page');
  const selectedDateLabel = document.querySelector('#selected-date-label');
  const selectedDateButton = document.querySelector('#selected-date-button');
  const panel = document.querySelector('#date-picker-panel');
  const calendarTitle = document.querySelector('#calendar-title');
  const calendarGrid = document.querySelector('#date-picker-grid');
  const monthLabel = document.querySelector('#month-label');
  const status = document.querySelector('#current-status');
  const statusHint = document.querySelector('#status-hint');
  const buttons = [...document.querySelectorAll('.work-type-button')];
  const token = root?.dataset.csrfToken || '';
  let selectedDate = DateUtil.today();
  let calendarDate = parseDate(selectedDate);
  let currentLog = null;
  let monthLogs = new Map();
  let hasLoaded = false;
  let loadedDate = null;
  let busy = false;
  let calendarDirection = '';
  const governmentMonths = new Map();
  const governmentRequests = new Map();

  function monthKey(date) {
    return date.getFullYear() + '-' + (date.getMonth() + 1);
  }

  async function refreshCalendarHolidays() {
    const view = new Date(calendarDate);
    const key = monthKey(view);
    if (governmentMonths.has(key)) return;
    if (!governmentRequests.has(key)) {
      governmentRequests.set(key, Api.get(`/api/calendar.php?year=${view.getFullYear()}&month=${view.getMonth() + 1}`)
        .then(data => governmentMonths.set(key, new Map(data.days.map(row => [row.calendar_date, row]))))
        .finally(() => governmentRequests.delete(key)));
    }
    try {
      await governmentRequests.get(key);
      if (monthKey(calendarDate) === key && !panel.classList.contains('hidden')) renderCalendar();
    } catch (error) {
      // Leave the date picker usable if calendar metadata is temporarily unavailable.
      console.warn('Calendar metadata unavailable', error);
    }
  }

  function animateChange(element) {
    UI.motion(element, 'number');
  }

  const labels = {
    full_day: '\u6574\u65e5\u73ed',
    half_day: '\u534a\u65e5\u73ed',
    night: '\u591c\u73ed',
  };

  const shortLabels = {
    full_day: '\u6574',
    half_day: '\u534a',
    night: '\u591c',
  };

  function parseDate(value) {
    const [year, month, day] = value.split('-').map(Number);
    return new Date(year, month - 1, day);
  }

  function formatDate(date) {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
  }

  function setBusy(isBusy) {
    busy = isBusy;
    buttons.forEach((button) => {
      button.disabled = isBusy;
    });
    selectedDateButton.disabled = isBusy;
    panel.querySelectorAll('button').forEach(button => { button.disabled = isBusy; });
  }

  function selectedParts() {
    const date = parseDate(selectedDate);
    return {
      year: date.getFullYear(),
      month: date.getMonth() + 1,
    };
  }

  function toggleCalendar(show = panel.classList.contains('hidden')) {
    panel.classList.toggle('hidden', !show);
    selectedDateButton.setAttribute('aria-expanded', String(show));
    if (show) { renderCalendar(); refreshCalendarHolidays(); }
  }

  function updateSelectedDateLabel() {
    selectedDateLabel.textContent = "出勤狀態";
    selectedDateButton.textContent = selectedDate;
  }

  function renderCalendar() {
    const year = calendarDate.getFullYear();
    const month = calendarDate.getMonth();
    const firstDay = new Date(year, month, 1);
    const daysInMonth = new Date(year, month + 1, 0).getDate();
    const offset = firstDay.getDay();
    const today = DateUtil.today();

    calendarTitle.textContent = `${year}-${String(month + 1).padStart(2, '0')}`;
    calendarGrid.innerHTML = '';
    calendarGrid.classList.remove('month-back', 'month-next');

    for (let index = 0; index < offset; index++) {
      const empty = document.createElement('span');
      empty.className = 'date-picker-empty';
      calendarGrid.appendChild(empty);
    }

    for (let day = 1; day <= daysInMonth; day++) {
      const date = new Date(year, month, day);
      const dateValue = formatDate(date);
      const governmentDay = governmentMonths.get(monthKey(calendarDate))?.get(dateValue);
      const flags = DateUtil.calendarFlags(date, governmentDay);
      const button = document.createElement('button');
      const recordedLog = monthLogs.get(dateValue);
      button.type = 'button';
      button.disabled = busy;
      button.className = 'date-picker-day';
      button.dataset.date = dateValue;
      button.classList.toggle('is-selected', dateValue === selectedDate);
      button.setAttribute('aria-pressed', String(dateValue === selectedDate));
      button.classList.toggle('is-today', dateValue === today);
      button.classList.toggle('has-record', Boolean(recordedLog));
      button.classList.toggle('is-holiday', flags.holiday);
      button.classList.toggle('is-makeup', flags.makeup);
      button.setAttribute('aria-label', [dateValue, governmentDay?.title, flags.makeup ? '補班日' : flags.holiday ? '休假日' : ''].filter(Boolean).join('，'));
      button.innerHTML = recordedLog
        ? `<span>${day}</span><small>${shortLabels[recordedLog.work_type] || ''}</small>`
        : `<span>${day}</span>`;
      button.addEventListener('click', async () => {
        selectedDate = dateValue;
        calendarDate = parseDate(selectedDate);
        updateSelectedDateLabel();
        toggleCalendar(false);
        await loadSelectedDate();
      });
      calendarGrid.appendChild(button);
    }
    if (calendarDirection) {
      UI.motion(calendarGrid, calendarDirection);
      calendarDirection = '';
    }
  }

  function updateSelectedLog(log) {
    const changed = hasLoaded && currentLog?.work_type !== log?.work_type;
    currentLog = log;

    buttons.forEach((button) => {
      const isActive = log?.work_type === button.dataset.workType;
      button.classList.toggle('btn-primary', isActive);
      button.classList.toggle('btn-secondary', !isActive);
      button.classList.toggle('is-active', isActive);
      button.setAttribute('aria-pressed', String(isActive));
    });

    if (changed) animateChange(status);
    if (!log) {
      status.textContent = '\u5c1a\u672a\u7d00\u9304';
      statusHint.textContent = '\u9ede\u9078\u73ed\u5225\u5373\u53ef\u7d00\u9304\u9078\u5b9a\u65e5\u671f\uff0c\u518d\u9ede\u4e00\u6b21\u76f8\u540c\u73ed\u5225\u53ef\u53d6\u6d88\u3002';
      return;
    }

    status.textContent = labels[log.work_type] || '\u5df2\u7d00\u9304';
    statusHint.textContent = `\u9078\u5b9a\u65e5\u671f\u63db\u7b97 ${Number(log.work_value).toFixed(1)} \u5929\u3002`;
  }

  function updateSummary(data) {
    monthLogs = new Map(data.logs.map((log) => [log.work_date, log]));
    const total = document.querySelector('#month-total');
    const value = Number(data.summary.total_value).toFixed(1);
    if (hasLoaded && total.textContent !== value) animateChange(total);
    total.textContent = value;
    document.querySelector('#month-records').textContent = data.summary.record_count;
    document.querySelector('#month-full').textContent = data.summary.full_day;
    document.querySelector('#month-half').textContent = data.summary.half_day;
    document.querySelector('#month-night').textContent = data.summary.night;
  }

  async function loadData() {
    const { year, month } = selectedParts();
    updateSelectedDateLabel();
    // The month response already contains the selected day's record.
    const monthData = await Api.get(`/api/work-logs.php?year=${year}&month=${month}`);
    updateSelectedLog(monthData.logs.find(log => log.work_date === selectedDate) || null);
    updateSummary(monthData);
    monthLabel.textContent = `${year}-${String(month).padStart(2, '0')}`;
    loadedDate = selectedDate;
    hasLoaded = true;
    if (!panel.classList.contains('hidden')) {
      renderCalendar();
      refreshCalendarHolidays();
    }
  }

  async function loadSelectedDate() {
    setBusy(true);
    if (loadedDate !== selectedDate) {
      status.textContent = '讀取中';
      statusHint.textContent = '正在確認選定日期的出勤紀錄。';
      buttons.forEach(button => {
        button.classList.remove('is-active', 'btn-primary');
        button.classList.add('btn-secondary');
        button.setAttribute('aria-pressed', 'false');
      });
    }
    try {
      await loadData();
    } catch (error) {
      loadedDate = null;
      updateSelectedLog(null);
      status.textContent = '尚未載入';
      statusHint.textContent = '讀取失敗，請再次點選班別重試。';
      UI.toast(error.message || '載入失敗', 'danger');
    } finally {
      setBusy(false);
    }
  }

  async function saveWorkType(workType) {
    if (busy) return;
    if (loadedDate !== selectedDate) { await loadSelectedDate(); return; }
    const pressed = buttons.find(button => button.dataset.workType === workType);
    pressed?.classList.add('is-saving');
    setBusy(true);
    root?.setAttribute('aria-busy', 'true');

    try {
      if (currentLog?.work_type === workType) {
        await Api.delete(`/api/work-logs.php?date=${selectedDate}&csrf_token=${encodeURIComponent(token)}`);
        UI.toast('\u5df2\u53d6\u6d88\u7d00\u9304', 'info');
      } else {
        await Api.put('/api/work-logs.php', {
          date: selectedDate,
          work_type: workType,
          csrf_token: token,
        });
        UI.toast('\u5df2\u5132\u5b58\u7d00\u9304', 'success');
      }

      loadedDate = null;
      await loadData();
    } catch (error) {
      loadedDate = null;
      statusHint.textContent = '更新狀態尚未確認，請重新讀取後再操作。';
      UI.toast(error.message || '\u66f4\u65b0\u5931\u6557', 'danger');
    } finally {
      pressed?.classList.remove('is-saving');
      setBusy(false);
      root?.removeAttribute('aria-busy');
    }
  }

  selectedDateButton.addEventListener('click', () => {
    toggleCalendar();
  });

  document.querySelector('[data-calendar-prev]')?.addEventListener('click', () => {
    calendarDirection = 'month-back';
    calendarDate = new Date(calendarDate.getFullYear(), calendarDate.getMonth() - 1, 1);
    renderCalendar();
    refreshCalendarHolidays();
  });

  document.querySelector('[data-calendar-next]')?.addEventListener('click', () => {
    calendarDirection = 'month-next';
    calendarDate = new Date(calendarDate.getFullYear(), calendarDate.getMonth() + 1, 1);
    renderCalendar();
    refreshCalendarHolidays();
  });

  buttons.forEach((button) => {
    button.addEventListener('click', () => saveWorkType(button.dataset.workType));
  });

  loadSelectedDate();
});
