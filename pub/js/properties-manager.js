// Public Properties Browser - lists published properties with District and Type filters
class PropertiesManager {
  constructor() {
    this.config = null;
    this.properties = [];
  }

  getQueryParams() {
    return new URLSearchParams(window.location.search);
  }

  buildQuerySuffix(extraParams = {}) {
    const current = this.getQueryParams();
    const out = new URLSearchParams();
    if (current.get('showBooking') === '1') {
      out.set('showBooking', '1');
    }
    if (current.get('theme')) {
      out.set('theme', current.get('theme'));
    }
    Object.entries(extraParams).forEach(([k, v]) => {
      if (v !== undefined && v !== null && v !== '') {
        out.set(k, String(v));
      }
    });
    const qs = out.toString();
    return qs ? `?${qs}` : '';
  }

  async init() {
    const container = document.getElementById('bookingPageRoot');
    if (!container) return;

    const params = this.getQueryParams();
    if (params.get('showBooking') !== '1') {
      this.renderUnavailable(container);
      return;
    }

    try {
      const cfgRes = await fetch('/admin/api/public/booking-config');
      if (!cfgRes.ok) {
        this.renderUnavailable(container);
        return;
      }
      this.config = await cfgRes.json();
      if (!this.config || this.config.module_enabled !== true) {
        this.renderUnavailable(container);
        return;
      }
    } catch (err) {
      this.renderUnavailable(container);
      return;
    }

    document.getElementById('bookingUnavailable').hidden = true;
    document.getElementById('bookingMain').hidden = false;

    const statusLink = document.getElementById('checkStatusLink');
    if (statusLink) {
      statusLink.href = `/booking-status.html${this.buildQuerySuffix()}`;
    }

    document.getElementById('districtFilter').addEventListener('change', () => this.loadProperties());
    document.getElementById('typeFilter').addEventListener('change', () => this.loadProperties());

    await this.loadProperties(true);
  }

  renderUnavailable(container) {
    const unavail = document.getElementById('bookingUnavailable');
    const main = document.getElementById('bookingMain');
    if (main) main.hidden = true;
    if (unavail) unavail.hidden = false;
  }

  async loadProperties(populateFilters = false) {
    const grid = document.getElementById('propertiesGrid');
    grid.innerHTML = '<div class="booking-alert">Loading properties...</div>';

    const district = document.getElementById('districtFilter').value;
    const type = document.getElementById('typeFilter').value;

    const query = new URLSearchParams();
    if (district) query.set('district', district);
    if (type) query.set('type', type);

    try {
      const res = await fetch(`/admin/api/public/properties?${query.toString()}`);
      if (!res.ok) {
        this.renderUnavailable();
        return;
      }
      const data = await res.json();
      this.properties = data.properties || [];

      if (populateFilters && Array.isArray(data.districts)) {
        const districtSel = document.getElementById('districtFilter');
        districtSel.innerHTML = '<option value="">District: All</option>' +
          data.districts.map(d => `<option value="${this.escapeHtml(d)}">${this.escapeHtml(d)}</option>`).join('');
      }

      this.renderGrid();
    } catch (err) {
      grid.innerHTML = '<div class="booking-alert booking-alert--error">Could not load properties. Please try again.</div>';
    }
  }

  renderGrid() {
    const grid = document.getElementById('propertiesGrid');
    if (!this.properties.length) {
      grid.innerHTML = '<div class="booking-alert">No properties match the selected filters.</div>';
      return;
    }

    grid.innerHTML = this.properties.map(p => {
      const imgUrl = p.images && p.images.length ? p.images[0].url : '';
      const media = imgUrl
        ? `<img src="${this.escapeHtml(imgUrl)}" alt="${this.escapeHtml(p.title)}" loading="lazy">`
        : '<span><i class="fas fa-building fa-3x"></i></span>';
      const detailUrl = `/property.html${this.buildQuerySuffix({ slug: p.slug })}`;
      const priceText = `Rs ${Number(p.pricePerDay).toLocaleString('en-IN')} / day`;
      const availNote = p.isAvailable
        ? ''
        : `<div class="booking-alert booking-alert--error" style="margin:6px 0 0;padding:6px 10px;font-size:0.82rem;">Currently unavailable</div>`;

      return `
        <article class="booking-card">
          <div class="booking-card__media">${media}</div>
          <div class="booking-card__body">
            <h2 class="booking-card__title">${this.escapeHtml(p.title)}</h2>
            <div class="booking-card__meta">${this.escapeHtml(p.district)} - ${this.escapeHtml(p.typeLabel)}</div>
            <div class="booking-card__meta">Capacity: ${Number(p.capacity)} guests</div>
            ${availNote}
            <div class="booking-card__price">${this.escapeHtml(priceText)}</div>
            <a class="booking-btn booking-card__cta" href="${this.escapeHtml(detailUrl)}">
              View and book
            </a>
          </div>
        </article>
      `;
    }).join('');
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
  const manager = new PropertiesManager();
  manager.init();
});
