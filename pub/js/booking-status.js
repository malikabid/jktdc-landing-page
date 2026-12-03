// Guest Booking Status Lookup & Offline Payment Proof Submission
class BookingStatusManager {
  constructor() {
    this.config = null;
    this.currentLookup = null;
  }

  getQueryParams() {
    return new URLSearchParams(window.location.search);
  }

  buildQuerySuffix() {
    const current = this.getQueryParams();
    const out = new URLSearchParams();
    if (current.get('showBooking') === '1') out.set('showBooking', '1');
    if (current.get('theme')) out.set('theme', current.get('theme'));
    const qs = out.toString();
    return qs ? `?${qs}` : '';
  }

  async init() {
    const params = this.getQueryParams();
    if (params.get('showBooking') !== '1') {
      document.getElementById('bookingMain').hidden = true;
      document.getElementById('bookingUnavailable').hidden = false;
      return;
    }

    try {
      const cfgRes = await fetch('/admin/api/public/booking-config');
      if (!cfgRes.ok) {
        document.getElementById('bookingMain').hidden = true;
        document.getElementById('bookingUnavailable').hidden = false;
        return;
      }
      this.config = await cfgRes.json();
      if (!this.config || this.config.module_enabled !== true) {
        document.getElementById('bookingMain').hidden = true;
        document.getElementById('bookingUnavailable').hidden = false;
        return;
      }
    } catch (err) {
      document.getElementById('bookingMain').hidden = true;
      document.getElementById('bookingUnavailable').hidden = false;
      return;
    }

    document.getElementById('bookingUnavailable').hidden = true;
    document.getElementById('bookingMain').hidden = false;

    const backLink = document.getElementById('browsePropertiesLink');
    if (backLink) backLink.href = `/properties.html${this.buildQuerySuffix()}`;

    const preRef = params.get('ref');
    if (preRef) {
      document.getElementById('lookupRef').value = preRef;
    }

    document.getElementById('lookupForm').addEventListener('submit', (e) => {
      e.preventDefault();
      this.lookupBooking();
    });
  }

  async lookupBooking() {
    const reference = document.getElementById('lookupRef').value.trim();
    const email = document.getElementById('lookupEmail').value.trim();
    const feedback = document.getElementById('lookupFeedback');
    const resultCard = document.getElementById('bookingStatusCard');

    feedback.hidden = true;
    resultCard.hidden = true;

    try {
      const res = await fetch('/admin/api/public/bookings/lookup', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ reference, email })
      });
      const data = await res.json();
      if (!res.ok || !data.booking) {
        feedback.className = 'booking-alert booking-alert--error';
        feedback.textContent = data.error || 'No booking found matching that reference and email address.';
        feedback.hidden = false;
        return;
      }

      this.currentLookup = { reference: data.booking.reference, email };
      this.renderResult(data);
    } catch (err) {
      feedback.className = 'booking-alert booking-alert--error';
      feedback.textContent = 'Could not reach server. Please try again.';
      feedback.hidden = false;
    }
  }

  renderResult(data) {
    const b = data.booking;
    const p = data.property;
    const resultCard = document.getElementById('bookingStatusCard');

    let paymentHtml = '';
    if (b.status === 'pending_payment') {
      paymentHtml = `
        <div class="booking-payment-box">
          <strong>Payment Pending</strong>
          <p style="margin:6px 0 0;">Please transfer the booking total using the bank or UPI details provided in your booking confirmation and email, then submit your payment reference below.</p>
        </div>
        <form id="proofUploadForm" style="margin-top:16px;">
          <p style="margin-bottom:10px;font-weight:600;">Already paid? Upload your payment proof:</p>
          <div class="booking-form__row">
            <label for="paymentReference">UTR / Payment Reference *</label>
            <input type="text" class="booking-input" id="paymentReference" required maxlength="100" placeholder="Enter transaction UTR or reference">
          </div>
          <div class="booking-form__row">
            <label for="paymentProofFile">Payment Screenshot / Receipt (Optional, PDF/JPG/PNG)</label>
            <input type="file" class="booking-input" id="paymentProofFile" accept=".pdf,.jpg,.jpeg,.png">
          </div>
          <div id="proofFeedback" class="booking-alert" hidden></div>
          <button type="submit" class="booking-btn" id="sendProofBtn">Send</button>
          <p class="booking-card__meta" style="margin-top:8px;">Status changes to Processing after upload.</p>
        </form>
      `;
    }

    const cancelHtml = b.cancelledReason
      ? `<div class="booking-alert booking-alert--error"><strong>Cancelled:</strong> ${this.escapeHtml(b.cancelledReason)}</div>`
      : '';

    const timelineHtml = Array.isArray(data.events) && data.events.length
      ? `
        <div style="margin-top:18px;border-top:1px solid var(--border-color);padding-top:14px;">
          <strong>Booking Timeline</strong>
          <ul class="booking-blocked-list">
            ${data.events.map(ev => `<li>${this.escapeHtml(ev.toStatus)} (${this.escapeHtml(ev.createdAt)})</li>`).join('')}
          </ul>
        </div>
      `
      : '';

    resultCard.innerHTML = `
      <h2 style="margin:0;color:var(--accent-color);">Booking ${this.escapeHtml(b.reference)}</h2>
      <div class="booking-pill booking-pill--${this.escapeHtml(b.status)}">Status: ${this.escapeHtml(b.statusLabel)}</div>
      <div style="margin-bottom:10px;">
        <strong>${this.escapeHtml(p?.title || b.propertyTitle || 'Property')}</strong> |
        ${this.escapeHtml(b.checkIn)} to ${this.escapeHtml(b.checkOut)} (${b.nights} days) |
        Total Rs ${Number(b.totalAmount).toLocaleString('en-IN')}
      </div>
      ${b.paymentReference ? `<div><strong>Payment Reference:</strong> ${this.escapeHtml(b.paymentReference)}</div>` : ''}
      ${cancelHtml}
      ${paymentHtml}
      ${timelineHtml}
    `;
    resultCard.hidden = false;

    const proofForm = document.getElementById('proofUploadForm');
    if (proofForm) {
      proofForm.addEventListener('submit', (e) => {
        e.preventDefault();
        this.submitProof();
      });
    }
  }

  async submitProof() {
    const feedback = document.getElementById('proofFeedback');
    const btn = document.getElementById('sendProofBtn');
    const utr = document.getElementById('paymentReference').value.trim();
    const file = document.getElementById('paymentProofFile').files[0];

    if (!utr) {
      feedback.className = 'booking-alert booking-alert--error';
      feedback.textContent = 'Please enter your UTR or payment reference.';
      feedback.hidden = false;
      return;
    }

    btn.disabled = true;
    btn.textContent = 'Sending...';

    const formData = new FormData();
    formData.append('email', this.currentLookup.email);
    formData.append('payment_reference', utr);
    if (file) {
      formData.append('payment_proof', file);
    }

    try {
      const res = await fetch(`/admin/api/public/bookings/${encodeURIComponent(this.currentLookup.reference)}/proof`, {
        method: 'POST',
        body: formData
      });
      const data = await res.json();
      if (!res.ok || !data.success) {
        feedback.className = 'booking-alert booking-alert--error';
        feedback.textContent = data.error || 'Failed to upload payment proof.';
        feedback.hidden = false;
        btn.disabled = false;
        btn.textContent = 'Send';
        return;
      }

      await this.lookupBooking();
    } catch (err) {
      feedback.className = 'booking-alert booking-alert--error';
      feedback.textContent = 'Network error while uploading payment proof.';
      feedback.hidden = false;
      btn.disabled = false;
      btn.textContent = 'Send';
    }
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
  const manager = new BookingStatusManager();
  manager.init();
});
