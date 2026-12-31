document.addEventListener('DOMContentLoaded', () => {
  const title = document.querySelector('#stats-month-title');
  const grid = document.querySelector('#stats-calendar-grid');
  const root = document.querySelector('.work-stats-page');
  const monthStatus = title.parentElement.querySelector('.text-muted');
  const monthButtons = [...document.querySelectorAll('[data-month-prev], [data-month-next]')];
  let loading = false;
  let renderedMonth = null;
  monthStatus.setAttribute('role', 'status');
  const selected = new Date();
  let currentYear = selected.getFullYear();
  let currentMonth = selected.getMonth() + 1;

  const workLabels = {
    full_day: '\u6574',
    half_day: '\u534a',
    night: '\u591c',
  };

  function dateValue(year, month, day) {
    return `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
  }

  function escapeHtml(value) {
    return String(value)
      .replaceAll('&', '&amp;')
      .replaceAll('<', '&lt;')
      .replaceAll('>', '&gt;')
      .replaceAll('"', '&quot;')
      .replaceAll("'", '&#039;');
  }

  function renderSummary(stats) {
    document.querySelector('#stats-total').textContent = Number(stats.summary.total_value).toFixed(1);
    document.querySelector('#stats-record-count').textContent = `${stats.summary.record_count} \u7b46`;
    document.querySelector('#stats-full').textContent = stats.summary.full_day;
    document.querySelector('#stats-half').textContent = stats.summary.half_day;
    document.querySelector('#stats-night').textContent = stats.summary.night;
  }

  function renderCalendar(stats, calendar) {
    const logs = new Map(stats.logs.map((log) => [log.work_date, log]));
    const calendarDays = new Map(calendar.days.map((day) => [day.calendar_date, day]));
    const firstDay = new Date(currentYear, currentMonth - 1, 1);
    const daysInMonth = new Date(currentYear, currentMonth, 0).getDate();
    const offset = firstDay.getDay();
    const today = DateUtil.today();

    title.textContent = `${currentYear}-${String(currentMonth).padStart(2, '0')}`;
    grid.innerHTML = '';

    for (let index = 0; index < offset; index++) {
      const empty = document.createElement('span');
      empty.className = 'stats-calendar-empty';
      grid.appendChild(empty);
    }

    for (let day = 1; day <= daysInMonth; day++) {
      const value = dateValue(currentYear, currentMonth, day);
      const log = logs.get(value);
      const calendarDay = calendarDays.get(value);
      const flags = DateUtil.calendarFlags(new Date(currentYear, currentMonth - 1, day), calendarDay);
      const cell = document.createElement('div');
      cell.className = 'stats-calendar-day';
      cell.classList.toggle('is-today', value === today);
      cell.classList.toggle('has-record', Boolean(log));
      cell.classList.toggle('is-holiday', flags.holiday);
      cell.classList.toggle('is-makeup', flags.makeup);
      cell.setAttribute('aria-label', [value, calendarDay?.title, flags.makeup ? '補班日' : flags.holiday ? '休假日' : ''].filter(Boolean).join('，'));

      const badges = [];
      if (log) {
        const kind = Object.hasOwn(workLabels, log.work_type) ? log.work_type : "";
        badges.push(`<span class="calendar-chip calendar-chip-work ${kind}">${workLabels[kind] || ''}</span>`);
      } else {
        if (flags.holiday) {
          badges.push('<span class="calendar-chip calendar-chip-holiday">\u4f11</span>');
        }
        if (flags.makeup) {
          badges.push('<span class="calendar-chip calendar-chip-makeup">\u88dc</span>');
        }
      }

      cell.innerHTML = `
        <strong>${day}</strong>
        <div class="calendar-chip-row">${badges.join('')}</div>
        ${calendarDay?.title ? `<small>${escapeHtml(calendarDay.title)}</small>` : ''}
      `;
      grid.appendChild(cell);
    }
  }

  async function loadStats(direction = '') {
    loading = true;
    root.setAttribute('aria-busy', 'true');
    monthButtons.forEach(button => button.disabled = true);
    monthStatus.textContent = `載入 ${currentYear}-${String(currentMonth).padStart(2, '0')}`;
    if (!renderedMonth) {
      title.textContent = '尚未載入';
      for (const id of ['stats-total','stats-record-count','stats-full','stats-half','stats-night'])
        document.getElementById(id).textContent = '—';
    }

    try {
      const [stats, calendar] = await Promise.all([
        Api.get(`/api/work-stats.php?year=${currentYear}&month=${currentMonth}`),
        Api.get(`/api/calendar.php?year=${currentYear}&month=${currentMonth}`),
      ]);

      renderSummary(stats);
      renderCalendar(stats, calendar);
      renderedMonth = { year: currentYear, month: currentMonth };
      monthStatus.textContent = '統計月份';
      if (direction) {
        UI.motion(grid, direction);
        UI.motion(document.querySelector('#stats-total'), 'number');
      }
    } catch (error) {
      if (renderedMonth) {
        currentYear = renderedMonth.year;
        currentMonth = renderedMonth.month;
      }
      monthStatus.textContent = '載入失敗，請重試';
      UI.toast(error.message || '\u8f09\u5165\u5931\u6557', 'danger');
    } finally {
      loading = false;
      root.removeAttribute('aria-busy');
      monthButtons.forEach(button => button.disabled = false);
    }
  }

  document.querySelector('[data-month-prev]')?.addEventListener('click', () => {
    if (loading) return;
    currentMonth--;
    if (currentMonth < 1) {
      currentMonth = 12;
      currentYear--;
    }
    loadStats('month-back');
  });

  document.querySelector('[data-month-next]')?.addEventListener('click', () => {
    if (loading) return;
    currentMonth++;
    if (currentMonth > 12) {
      currentMonth = 1;
      currentYear++;
    }
    loadStats('month-next');
  });

  loadStats();
});
