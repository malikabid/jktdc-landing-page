// Property Detail, Availability Check, OTP Verification, and Booking Submission
class BookingManager {
  constructor() {
    this.config = null;
    this.property = null;
    this.availability = null;
  }

  getQueryParams() {
    return new URLSearchParams(window.location.search);
  }

  buildQuerySuffix(extraParams = {}) {
    const current = this.getQueryParams();
    const out = new URLSearchParams();
    if (current.get('theme')) out.set('theme', current.get('theme'));
    Object.entries(extraParams).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') out.set(k, String(v));
    });
    const qs = out.toString();
    return qs ? `?${qs}` : '';
  }

  async init() {
    const params = this.getQueryParams();

    try {
      const cfgRes = await fetch('/admin/api/public/booking-config');
      if (!cfgRes.ok) {
        this.showUnavailable();
        return;
      }
      this.config = await cfgRes.json();
      if (!this.config || this.config.module_enabled !== true) {
        this.showUnavailable();
        return;
      }
    } catch (err) {
      this.showUnavailable();
      return;
    }

    const backLink = document.getElementById('backToListLink');
    if (backLink) backLink.href = `/properties.html${this.buildQuerySuffix()}`;

    const slug = params.get('slug');
    if (!slug) {
      this.showPropertyError('No property selected. Return to the property listing to choose one.');
      return;
    }

    try {
      const propRes = await fetch(`/admin/api/public/properties/${encodeURIComponent(slug)}`);
      if (!propRes.ok) {
        this.showPropertyError('Property not found or no longer available.');
        return;
      }
      const propData = await propRes.json();
      this.property = propData.property;
      this.paymentAccount = propData.payment_account || null;

      const availRes = await fetch(`/admin/api/public/properties/${this.property.id}/availability`);
      if (availRes.ok) {
        this.availability = await availRes.json();
      }
    } catch (err) {
      this.showPropertyError('Could not load property details. Please try again.');
      return;
    }

    document.getElementById('bookingUnavailable').hidden = true;
    document.getElementById('bookingMain').hidden = false;

    this.renderProperty();
    this.bindForm();
  }

  showUnavailable() {
    document.getElementById('bookingMain').hidden = true;
    document.getElementById('bookingUnavailable').hidden = false;
  }

  showPropertyError(message) {
    document.getElementById('bookingUnavailable').hidden = true;
    document.getElementById('bookingMain').hidden = false;
    const detail = document.getElementById('propertyDetailLayout');
    detail.innerHTML = `<div class="booking-alert booking-alert--error">${this.escapeHtml(message)}</div>`;
  }

  renderProperty() {
    const p = this.property;
    document.title = `${p.title} - Directorate of Tourism Kashmir`;

    const mainImg = document.getElementById('galleryMain');
    const thumbs = document.getElementById('galleryThumbs');
    const images = Array.isArray(p.images) ? p.images : [];

    if (images.length > 0) {
      mainImg.innerHTML = `<img id="activeGalleryImage" src="${this.escapeHtml(images[0].url)}" alt="${this.escapeHtml(p.title)}">`;
      thumbs.innerHTML = images.slice(0, 6).map((img, idx) => `
        <button type="button" class="booking-gallery__thumb ${idx === 0 ? 'booking-gallery__thumb--active' : ''}"
                data-url="${this.escapeHtml(img.url)}" aria-label="View photo ${idx + 1}">
          <img src="${this.escapeHtml(img.url)}" alt="${this.escapeHtml(p.title)} photo ${idx + 1}">
        </button>
      `).join('');

      thumbs.querySelectorAll('.booking-gallery__thumb').forEach(btn => {
        btn.addEventListener('click', () => {
          const active = document.getElementById('activeGalleryImage');
          if (active) active.src = btn.dataset.url;
          thumbs.querySelectorAll('.booking-gallery__thumb').forEach(b => b.classList.remove('booking-gallery__thumb--active'));
          btn.classList.add('booking-gallery__thumb--active');
        });
      });
    } else {
      mainImg.innerHTML = '<span><i class="fas fa-building fa-4x"></i></span>';
      thumbs.innerHTML = '';
    }

    document.getElementById('propertyTitle').textContent = `${p.title} - ${p.typeLabel}`;
    document.getElementById('propertyMeta').textContent =
      `${p.district} | Capacity ${p.capacity} guests`;
    document.getElementById('propertyAddress').textContent = p.address || '';

    document.getElementById('propertyRates').innerHTML = this.renderRatesList(p);
    document.getElementById('propertyAccount').innerHTML = this.renderAccountDetails(this.paymentAccount);
    // Descriptions are HTML from the admin Trix editor. Sanitise before rendering;
    // fall back to plain text if DOMPurify failed to load.
    const descriptionEl = document.getElementById('propertyDescription');
    if (window.DOMPurify) {
      descriptionEl.innerHTML = window.DOMPurify.sanitize(p.description || '');
    } else {
      descriptionEl.textContent = p.description || '';
    }
    // Hide the grey block when there is no visible text (Trix can save empty markup such as <div><br></div>).
    descriptionEl.hidden = descriptionEl.textContent.trim() === '';

    const mapLink = document.getElementById('propertyMapLink');
    if (p.mapUrl) {
      mapLink.href = p.mapUrl;
      mapLink.hidden = false;
    } else {
      mapLink.hidden = true;
    }

    const amenitiesEl = document.getElementById('propertyAmenities');
    amenitiesEl.innerHTML = (p.amenities || []).map(a =>
      `<li class="booking-amenities__tag">${this.escapeHtml(a)}</li>`
    ).join('');

    document.getElementById('stayRules').textContent =
      `Stay: ${p.minStayDays}–${p.maxStayDays} day(s) | Advance window: up to ${p.advanceBookingDays} days | Maintenance buffer: ${p.maintenanceDays} day(s)`;

    const blockedEl = document.getElementById('blockedDatesInfo');
    const ranges = this.availability?.blocked_ranges || [];
    if (!p.isAvailable) {
      blockedEl.innerHTML = `<div class="booking-alert booking-alert--error">This property is currently unavailable${p.unavailableReason ? ': ' + this.escapeHtml(p.unavailableReason) : '.'}</div>`;
      document.getElementById('bookingForm').querySelectorAll('input, button').forEach(el => { el.disabled = true; });
    } else if (this.config?.show_unavailable_dates === true && ranges.length > 0) {
      // Shown in Dev Mode, or when the admin 'Show unavailable dates to guests' setting is on. Otherwise guests see only the calendar.
      blockedEl.innerHTML = `
        <strong>Unavailable Dates:</strong>
        <ul class="booking-blocked-list">
          ${ranges.slice(0, 12).map(r => `<li>${this.escapeHtml(r.start_date)} to ${this.escapeHtml(r.end_date)} (${this.escapeHtml(r.type)})</li>`).join('')}
        </ul>
      `;
    } else {
      blockedEl.innerHTML = '';
    }

    const leadDays = this.config?.guest_min_lead_days ?? 3;
    const today = new Date();
    const pad = (n) => String(n).padStart(2, '0');
    const toYmd = (d) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    const firstDate = new Date(today.getFullYear(), today.getMonth(), today.getDate() + leadDays);
    const lastDate = new Date(today.getFullYear(), today.getMonth(), today.getDate() + (p.advanceBookingDays || 90));

    if (p.isAvailable) {
      this.calendar = new BookingCalendar({
        container: document.getElementById('bookingCalendar'),
        checkInInput: document.getElementById('checkIn'),
        checkOutInput: document.getElementById('checkOut'),
        hintEl: document.getElementById('dateHint'),
        blockedRanges: ranges,
        firstDate: toYmd(firstDate),
        lastDate: toYmd(lastDate),
        minStayDays: p.minStayDays,
        maxStayDays: p.maxStayDays,
        maintenanceDays: p.maintenanceDays,
      });
    }
  }

  // One total per rate (rate x nights). The submitted booking still uses the standard rate until the backend rule is confirmed.
  renderRateTotals(nights) {
    const rates = Array.isArray(this.property?.rates) && this.property.rates.length > 0
      ? this.property.rates
      : [{ label: 'Standard rate', amount: this.property?.pricePerDay }];
    const items = rates.map(r =>
      `<li><span>${this.escapeHtml(r.label)}</span>: <strong>Rs ${(nights * Number(r.amount)).toLocaleString('en-IN')}</strong></li>`
    ).join('');
    return `<ul class="property-rates">${items}</ul>`;
  }

  // Advance paid now, balance paid after admin confirmation. Uses the standard rate, as the booking does.
  renderPaymentSummary(nights) {
    const advance = this.property?.advanceAmount;
    if (advance === null || advance === undefined) {
      return '<p class="booking-alert booking-alert--error" style="margin-top:10px;">Online booking is not available for this property yet.</p>';
    }
    const total = nights * Number(this.property.pricePerDay);
    const payNow = Math.min(Number(advance), total);
    const balance = total - payNow;
    const hours = this.config?.balance_due_hours ?? 48;
    const fmt = (n) => Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    return `<div class="property-description property-rates-box">
      <p class="property-rates-title">Payment:</p>
      <ul class="property-rates">
        <li><span>Advance to pay now</span>: <strong>Rs ${fmt(payNow)}</strong></li>
        <li><span>Balance due later</span>: <strong>Rs ${fmt(balance)}</strong> (within ${hours} hours of booking confirmation)</li>
      </ul>
    </div>`;
  }

  renderAccountDetails(acc) {
    if (!acc) {
      return '';
    }
    const rows = [
      ['Account name', acc.account_name],
      ['Account number', acc.account_number],
      ['Bank and Branch', acc.bank_branch],
      ['IFSC Code', acc.ifsc],
      ['UPI ID', acc.upi_id],
      ['UPI Number', acc.upi_number],
    ].filter(([, value]) => value);
    const items = rows.map(([label, value]) =>
      `<li><span>${this.escapeHtml(label)}</span>: <strong>${this.escapeHtml(value)}</strong></li>`
    ).join('');
    const qr = acc.upi_qr_url
      ? `<img src="${this.escapeHtml(acc.upi_qr_url)}" alt="UPI QR code" style="max-width:180px;margin-top:8px;">`
      : '';
    return `<div class="property-description property-rates-box">
      <p class="property-rates-title">Account Details:</p>
      <ul class="property-rates">${items}</ul>
      ${qr}
    </div>`;
  }

  renderRatesList(p) {
    // Every rate is shown as a bullet. Falls back to the booking rate when none are set.
    const rates = Array.isArray(p.rates) && p.rates.length > 0
      ? p.rates
      : [{ label: 'Standard rate per day', amount: p.pricePerDay }];
    const items = rates.map(r =>
      `<li><span>${this.escapeHtml(r.label)}</span>: <strong>Rs ${Number(r.amount).toLocaleString('en-IN')}</strong></li>`
    ).join('');
    return `<div class="property-description property-rates-box">
      <p class="property-rates-title">Ratelist:</p>
      <ul class="property-rates">${items}</ul>
    </div>`;
  }

  bindForm() {
    const checkInEl = document.getElementById('checkIn');
    const checkOutEl = document.getElementById('checkOut');

    const updateTotal = () => {
      const start = checkInEl.value;
      const end = checkOutEl.value;
      const totalEl = document.getElementById('totalEstimate');
      if (!start || !end) {
        totalEl.textContent = 'Select check-in and check-out dates to see total.';
        return;
      }
      const d1 = new Date(`${start}T00:00:00`);
      const d2 = new Date(`${end}T00:00:00`);
      const nights = Math.round((d2 - d1) / (1000 * 60 * 60 * 24));
      if (nights <= 0) {
        totalEl.textContent = 'Check-out date must be after check-in date.';
        return;
      }
      totalEl.innerHTML = `<strong>Total (${nights} day${nights === 1 ? '' : 's'}):</strong>${this.renderRateTotals(nights)}${this.renderPaymentSummary(nights)}`;
    };

    checkInEl.addEventListener('change', updateTotal);
    checkOutEl.addEventListener('change', updateTotal);

    document.getElementById('sendOtpBtn').addEventListener('click', () => this.sendOtp());
    this.setBookEnabled(false);
    const otpInputEl = document.getElementById('otpCode');
    const emailInputEl = document.getElementById('guestEmail');
    if (otpInputEl) {
      otpInputEl.addEventListener('input', () => this.onOtpInput());
    }
    emailInputEl.addEventListener('input', () => this.setBookEnabled(false));
    document.getElementById('bookingForm').addEventListener('submit', (e) => {
      e.preventDefault();
      this.submitBooking();
    });
  }

  // "Book now" stays disabled until the code is verified with the server.
  setBookEnabled(enabled) {
    this.otpVerified = enabled;
    const btn = document.getElementById('bookNowBtn');
    if (btn) {
      btn.disabled = !enabled;
    }
  }

  async onOtpInput() {
    const otpInput = document.getElementById('otpCode');
    const code = otpInput.value.trim();
    const email = document.getElementById('guestEmail').value.trim();
    this.setBookEnabled(false);
    if (!/^\d{6}$/.test(code) || !email) {
      return;
    }

    const requestId = (this.otpRequestId || 0) + 1;
    this.otpRequestId = requestId;
    try {
      const res = await fetch('/admin/api/public/bookings/otp/verify', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email, otp_code: code })
      });
      const data = await res.json();
      // Ignore a reply for a code the guest has since changed.
      if (requestId !== this.otpRequestId) {
        return;
      }
      if (res.ok && data.success) {
        this.setBookEnabled(true);
        this.showFormMessage('Code verified. You can now click Book now.');
      } else {
        this.showFormMessage(data.error || 'Incorrect verification code.', true);
      }
    } catch (err) {
      this.showFormMessage('Network error while checking the verification code.', true);
    }
  }

  showFormMessage(message, isError = false) {
    const box = document.getElementById('formFeedback');
    box.className = `booking-alert ${isError ? 'booking-alert--error' : 'booking-alert--success'}`;
    box.textContent = message;
    box.hidden = false;
  }

  async sendOtp() {
    const email = document.getElementById('guestEmail').value.trim();
    if (!email) {
      this.showFormMessage('Enter your email address before requesting a code.', true);
      return;
    }

    const btn = document.getElementById('sendOtpBtn');
    btn.disabled = true;
    btn.textContent = 'Sending code...';

    try {
      const res = await fetch('/admin/api/public/bookings/otp', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ email })
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        this.showFormMessage(data.error || 'Could not send verification code.', true);
      } else {
        document.getElementById('otpRow').hidden = false;
        if (data.dev_mode) {
          this.showFormMessage('Dev Mode is on: no email was sent. Enter the Dev Mode verification code. Bookings are not valid.');
        } else {
          this.showFormMessage(`Verification code sent to ${email}. Valid for ${data.expires_in_minutes || 10} minutes. The email may take 2 to 5 minutes to arrive in your inbox. Please check your spam folder too.`);
        }
      }
    } catch (err) {
      this.showFormMessage('Network error while sending verification code.', true);
    } finally {
      btn.disabled = false;
      btn.textContent = 'Send email code';
    }
  }

  async submitBooking() {
    const otpInput = document.getElementById('otpCode');
    const otpCode = otpInput ? otpInput.value.trim() : '';
    if (!otpCode) {
      document.getElementById('otpRow').hidden = false;
      this.showFormMessage('Please click "Send email code" and enter the 6-digit verification code.', true);
      return;
    }

    const idFile = document.getElementById('idProof').files[0];
    if (!idFile) {
      this.showFormMessage('Please upload your ID proof (PDF, JPG, or PNG).', true);
      return;
    }

    if (!document.getElementById('checkIn').value || !document.getElementById('checkOut').value) {
      this.showFormMessage('Please select your check-in and check-out dates on the calendar.', true);
      return;
    }

    const btn = document.getElementById('bookNowBtn');
    btn.disabled = true;
    btn.textContent = 'Submitting...';

    const formData = new FormData();
    formData.append('property_id', String(this.property.id));
    formData.append('check_in', document.getElementById('checkIn').value);
    formData.append('check_out', document.getElementById('checkOut').value);
    formData.append('guest_name', document.getElementById('guestName').value.trim());
    formData.append('phone', document.getElementById('guestPhone').value.trim());
    formData.append('email', document.getElementById('guestEmail').value.trim());
    formData.append('purpose', document.getElementById('bookingPurpose').value.trim());
    formData.append('otp_code', otpCode);
    formData.append('id_proof', idFile);

    try {
      const res = await fetch('/admin/api/public/bookings', {
        method: 'POST',
        body: formData
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        this.showFormMessage(data.error || 'Could not complete booking.', true);
        return;
      }

      this.renderConfirmation(data);
    } catch (err) {
      this.showFormMessage('Network error while submitting booking.', true);
    } finally {
      btn.disabled = !this.otpVerified;
      btn.textContent = 'Book now';
    }
  }

  renderConfirmation(data) {
    const b = data.booking;
    const pay = data.payment_instructions;
    const hasAdvance = b.advanceAmount !== null && b.advanceAmount !== undefined;
    const fmt = (n) => Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 });
    const statusUrl = `/booking-status.html${this.buildQuerySuffix({ ref: b.reference })}`;

    const proofHtml = pay && b.status === 'pending_payment' ? `
      <form id="confirmProofForm" class="booking-proof-form" style="margin-top:12px;">
        <p style="margin-bottom:10px;font-weight:600;">Already paid? Upload your payment proof:</p>
        <div class="booking-form__row">
          <label for="confirmUtr">UTR / Payment Reference *</label>
          <input type="text" class="booking-input" id="confirmUtr" required maxlength="100" placeholder="Enter transaction UTR or reference">
        </div>
        <div class="booking-form__row">
          <label for="confirmProofFile">Payment Screenshot / Receipt (Optional, PDF/JPG/PNG)</label>
          <input type="file" class="booking-input" id="confirmProofFile" accept=".pdf,.jpg,.jpeg,.png">
        </div>
        <div id="confirmProofFeedback" class="booking-alert" hidden></div>
        <button type="submit" class="booking-btn" id="confirmProofBtn" style="width:100%;">Send payment proof</button>
      </form>
    ` : '';

    const paymentHtml = pay ? `
      <div class="booking-payment-box">
        <strong>Offline Payment Instructions</strong>
        <p style="margin:6px 0;">${hasAdvance ? `Pay the advance of <strong>Rs ${fmt(b.advanceAmount)}</strong>` : 'Make the payment'} before hold expiry, then send your UTR and screenshot below.</p>
        <div><strong>Account Name:</strong> ${this.escapeHtml(pay.bank_account_name)}</div>
        <div><strong>Bank:</strong> ${this.escapeHtml(pay.bank_name)}</div>
        <div><strong>Account Number:</strong> ${this.escapeHtml(pay.bank_account_number)}</div>
        <div><strong>IFSC:</strong> ${this.escapeHtml(pay.bank_ifsc)}</div>
        <div><strong>UPI ID:</strong> ${this.escapeHtml(pay.upi_id)}</div>
        ${pay.upi_number ? `<div><strong>UPI Number:</strong> ${this.escapeHtml(pay.upi_number)}</div>` : ''}
        ${pay.upi_qr_url ? `<div style="margin-top:8px;"><img src="${this.escapeHtml(pay.upi_qr_url)}" alt="UPI QR code" style="max-width:180px;"></div>` : ''}
      </div>
      ${proofHtml}
    ` : '';

    document.getElementById('bookingForm').hidden = true;
    const box = document.getElementById('bookingConfirmation');
    box.hidden = false;
    box.innerHTML = `
      <div class="booking-alert booking-alert--success">
        <strong>Booking Created!</strong> Reference: <strong>${this.escapeHtml(b.reference)}</strong>
      </div>
      <div><strong>Status:</strong> ${this.escapeHtml(b.statusLabel)}</div>
      <div><strong>Dates:</strong> ${this.escapeHtml(b.checkIn)} to ${this.escapeHtml(b.checkOut)} (${b.nights} days)</div>
      <div><strong>Total (${b.nights} day${b.nights === 1 ? '' : 's'}):</strong>${this.renderRateTotals(b.nights)}</div>
      ${hasAdvance ? `<div><strong>Advance paid now:</strong> Rs ${fmt(b.advanceAmount)}</div>
      <div><strong>Balance due later:</strong> Rs ${fmt(b.balanceAmount)} (within ${this.config?.balance_due_hours ?? 48} hours of booking confirmation)</div>` : ''}
      ${paymentHtml}
      <a class="booking-btn" style="width:100%;margin-top:10px;" href="${this.escapeHtml(statusUrl)}">
        Check Booking Status
      </a>
    `;

    const proofForm = document.getElementById('confirmProofForm');
    if (proofForm) {
      proofForm.addEventListener('submit', (e) => {
        e.preventDefault();
        this.submitConfirmationProof(b.reference);
      });
    }
  }

  async submitConfirmationProof(reference) {
    const feedback = document.getElementById('confirmProofFeedback');
    const btn = document.getElementById('confirmProofBtn');
    const utr = document.getElementById('confirmUtr').value.trim();
    const file = document.getElementById('confirmProofFile').files[0];
    const email = document.getElementById('guestEmail').value.trim();

    if (!utr) {
      feedback.className = 'booking-alert booking-alert--error';
      feedback.textContent = 'Please enter your UTR or payment reference.';
      feedback.hidden = false;
      return;
    }

    btn.disabled = true;
    btn.textContent = 'Sending...';

    const result = await submitBookingPaymentProof({ reference, email, utr, file });

    if (!result.ok) {
      feedback.className = 'booking-alert booking-alert--error';
      feedback.textContent = result.error;
      feedback.hidden = false;
      btn.disabled = false;
      btn.textContent = 'Send payment proof';
      return;
    }

    document.getElementById('confirmProofForm').outerHTML = `
      <div class="booking-alert booking-alert--success">
        Payment proof received. We will verify it and confirm your booking by email.
      </div>
    `;
  }

  escapeHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }
}

document.addEventListener('DOMContentLoaded', () => {
  const manager = new BookingManager();
  manager.init();
});
