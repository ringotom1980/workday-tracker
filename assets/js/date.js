window.DateUtil = (() => {
  function pad(value) {
    return String(value).padStart(2, '0');
  }

  function today() {
    const now = new Date();
    return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
  }

  function monthDays(year, month) {
    return new Date(year, month, 0).getDate();
  }

  function formatDate(date) {
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
  }

  function calendarFlags(date, record) {
    const makeup = Number(record?.is_makeup_workday) === 1;
    const weekend = date.getDay() === 0 || date.getDay() === 6;
    return { makeup, holiday: !makeup && (weekend || Number(record?.is_holiday) === 1) };
  }

  return { today, monthDays, formatDate, calendarFlags };
})();
