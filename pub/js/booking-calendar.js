// Booking date picker: a month grid that disables every date the guest cannot book.
// Mirrors the server rules in AvailabilityService (blocked ranges, maintenance buffer,
// stay length, lead time and advance window). The server remains the final check.

// Parse 'YYYY-MM-DD' as a local date (avoids UTC shifts).
function bcParseYmd(ymd) {
  const [y, m, d] = ymd.split('-').map(Number);
  return new Date(y, m - 1, d);
}

function bcFormatYmd(date) {
  const y = date.getFullYear();
  const m = String(date.getMonth() + 1).padStart(2, '0');
  const d = String(date.getDate()).padStart(2, '0');
  return `${y}-${m}-${d}`;
}

function bcAddDays(ymd, days) {
  const date = bcParseYmd(ymd);
  date.setDate(date.getDate() + days);
  return bcFormatYmd(date);
}

function bcDaysBetween(from, to) {
  return Math.round((bcParseYmd(to) - bcParseYmd(from)) / 86400000);
}

class BookingCalendar {
  /**
   * @param {object} opts
   * @param {HTMLElement} opts.container       element the calendar renders into
   * @param {HTMLInputElement} opts.checkInInput   hidden input that receives check-in
   * @param {HTMLInputElement} opts.checkOutInput  hidden input that receives check-out
   * @param {HTMLElement} opts.hintEl          element that shows the selection hint
   * @param {Array<{start_date:string,end_date:string,type:string}>} opts.blockedRanges
   *        end_date is exclusive (the first free day), as returned by the availability API
   * @param {string} opts.firstDate  earliest bookable check-in (YYYY-MM-DD)
   * @param {string} opts.lastDate   latest bookable check-in (YYYY-MM-DD)
   * @param {number} opts.minStayDays
   * @param {number} opts.maxStayDays
   * @param {number} opts.maintenanceDays
   */
  constructor(opts) {
    this.container = opts.container;
    this.checkInInput = opts.checkInInput;
    this.checkOutInput = opts.checkOutInput;
    this.hintEl = opts.hintEl;
    this.blockedRanges = opts.blockedRanges || [];
    this.firstDate = opts.firstDate;
    this.lastDate = opts.lastDate;
    this.minStayDays = Math.max(1, Number(opts.minStayDays) || 1);
    this.maxStayDays = Math.max(this.minStayDays, Number(opts.maxStayDays) || this.minStayDays);
    this.maintenanceDays = Math.max(0, Number(opts.maintenanceDays) || 0);

    this.checkIn = null;
    this.checkOut = null;

    const first = bcParseYmd(this.firstDate);
    this.viewYear = first.getFullYear();
    this.viewMonth = first.getMonth();

    this.container.addEventListener('click', (e) => this.handleClick(e));
    this.render();
  }

  // A night (or a check-in day) is blocked when it falls inside any blocked range.
  isNightBlocked(ymd) {
    return this.blockedRanges.some((r) => ymd >= r.start_date && ymd < r.end_date);
  }

  inWindow(ymd) {
    return ymd >= this.firstDate && ymd <= this.lastDate;
  }

  canCheckIn(ymd) {
    return this.inWindow(ymd) && !this.isNightBlocked(ymd);
  }

  // Check-out is valid when the stay length fits, every night before it is free,
  // and no booking or blackout starts inside the maintenance buffer after it.
  canCheckOut(ymd) {
    if (!this.checkIn || !this.inWindow(ymd)) return false;
    const nights = bcDaysBetween(this.checkIn, ymd);
    if (nights < this.minStayDays || nights > this.maxStayDays) return false;

    for (let d = this.checkIn; d < ymd; d = bcAddDays(d, 1)) {
      if (this.isNightBlocked(d)) return false;
    }

    if (this.maintenanceDays > 0) {
      const bufferEnd = bcAddDays(ymd, this.maintenanceDays);
      const clash = this.blockedRanges.some((r) =>
        r.type !== 'maintenance' && r.start_date > this.checkIn && r.start_date < bufferEnd
      );
      if (clash) return false;
    }

    return true;
  }

  isSelectable(ymd) {
    if (!this.checkIn || this.checkOut) return this.canCheckIn(ymd);
    if (ymd <= this.checkIn) return this.canCheckIn(ymd);
    return this.canCheckOut(ymd);
  }

  handleClick(e) {
    const btn = e.target.closest('button');
    if (!btn || btn.disabled) return;

    if (btn.dataset.nav === 'prev' || btn.dataset.nav === 'next') {
      this.shiftMonth(btn.dataset.nav === 'prev' ? -1 : 1);
      return;
    }

    const ymd = btn.dataset.date;
    if (!ymd || !this.isSelectable(ymd)) return;

    if (!this.checkIn || this.checkOut || ymd <= this.checkIn) {
      this.checkIn = ymd;
      this.checkOut = null;
    } else {
      this.checkOut = ymd;
    }

    this.writeInputs();
    this.render();
  }

  writeInputs() {
    this.checkInInput.value = this.checkIn || '';
    this.checkOutInput.value = this.checkOut || '';
    this.checkInInput.dispatchEvent(new Event('change', { bubbles: true }));
    this.checkOutInput.dispatchEvent(new Event('change', { bubbles: true }));
  }

  shiftMonth(delta) {
    const date = new Date(this.viewYear, this.viewMonth + delta, 1);
    this.viewYear = date.getFullYear();
    this.viewMonth = date.getMonth();
    this.render();
  }

  renderHint() {
    if (!this.hintEl) return;
    if (!this.checkIn) {
      this.hintEl.textContent = 'Select your check-in date.';
    } else if (!this.checkOut) {
      this.hintEl.textContent = `Check-in ${this.checkIn}. Now select a check-out date.`;
    } else {
      const nights = bcDaysBetween(this.checkIn, this.checkOut);
      this.hintEl.textContent = `${this.checkIn} to ${this.checkOut} (${nights} night${nights === 1 ? '' : 's'})`;
    }
  }

  render() {
    const first = new Date(this.viewYear, this.viewMonth, 1);
    const daysInMonth = new Date(this.viewYear, this.viewMonth + 1, 0).getDate();
    const monthTitle = first.toLocaleDateString('en-IN', { month: 'long', year: 'numeric' });

    const firstMonthStart = bcParseYmd(this.firstDate);
    const lastMonthStart = bcParseYmd(this.lastDate);
    const atFirstMonth = this.viewYear === firstMonthStart.getFullYear()
      && this.viewMonth === firstMonthStart.getMonth();
    const atLastMonth = this.viewYear === lastMonthStart.getFullYear()
      && this.viewMonth === lastMonthStart.getMonth();

    const weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat']
      .map((w) => `<div class="booking-calendar__weekday" aria-hidden="true">${w}</div>`)
      .join('');

    const cells = [];
    for (let i = 0; i < first.getDay(); i++) {
      cells.push('<div class="booking-calendar__blank" aria-hidden="true"></div>');
    }

    for (let day = 1; day <= daysInMonth; day++) {
      const ymd = bcFormatYmd(new Date(this.viewYear, this.viewMonth, day));
      const selectable = this.isSelectable(ymd);
      const inWindow = this.inWindow(ymd);
      const classes = ['booking-calendar__day'];
      if (!inWindow) classes.push('booking-calendar__day--outside');
      else if (!this.canCheckIn(ymd) && !selectable) classes.push('booking-calendar__day--unavailable');
      if (ymd === this.checkIn || ymd === this.checkOut) classes.push('booking-calendar__day--selected');
      if (this.checkIn && this.checkOut && ymd > this.checkIn && ymd < this.checkOut) {
        classes.push('booking-calendar__day--in-range');
      }

      const label = bcParseYmd(ymd).toLocaleDateString('en-IN', { weekday: 'long', day: 'numeric', month: 'long' });
      cells.push(
        `<button type="button" class="${classes.join(' ')}" data-date="${ymd}" `
        + `aria-label="${label}${selectable ? '' : ' (not available)'}" ${selectable ? '' : 'disabled'}>${day}</button>`
      );
    }

    this.container.innerHTML = `
      <div class="booking-calendar__header">
        <button type="button" class="booking-calendar__nav" data-nav="prev" aria-label="Previous month" ${atFirstMonth ? 'disabled' : ''}>&lsaquo;</button>
        <div class="booking-calendar__title">${monthTitle}</div>
        <button type="button" class="booking-calendar__nav" data-nav="next" aria-label="Next month" ${atLastMonth ? 'disabled' : ''}>&rsaquo;</button>
      </div>
      <div class="booking-calendar__grid">${weekdays}${cells.join('')}</div>
      <div class="booking-calendar__legend">
        <span class="booking-calendar__swatch booking-calendar__swatch--available"></span> Available
        <span class="booking-calendar__swatch booking-calendar__swatch--unavailable"></span> Not available
      </div>
    `;

    this.renderHint();
  }
}
