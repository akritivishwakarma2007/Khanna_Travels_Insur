/**
 * js/views/personalView.js
 * Redesigned Admin "Personal" Insurance Renewal Reminders & Documents view.
 * Preserves all existing reminder logic, saved data compatibility, and draft reload protection.
 */

import {
  getInsuranceRecords,
  createInsuranceRecord,
  updateInsuranceRecord,
  deleteInsuranceRecord,
  uploadInsuranceDocuments,
  getInsuranceDocumentDownloadUrl,
  deleteInsuranceDocument,
  sendInsuranceReminderNow,
  renewInsuranceRecord,
  checkInsuranceDuplicate,
  isAdminAuthenticated
} from '../api.js';
import { getAgencyProfile } from '../profileService.js';
import { showConfirmModal } from '../uiHelpers.js';

const PERSONAL_DRAFT_STORAGE_KEY = 'kt_personal_form_draft_v1';

const INSURANCE_META = {
  vehicle: {
    type: 'vehicle',
    icon: '🚗',
    label: 'Vehicle Insurance',
    shortTag: 'Vehicle',
    desc: 'Car, bike or commercial vehicle',
    tagClass: 'type-tag-vehicle'
  },
  health: {
    type: 'health',
    icon: '❤️',
    label: 'Health Insurance',
    shortTag: 'Health',
    desc: 'Individual or family health cover',
    tagClass: 'type-tag-health'
  },
  other: {
    type: 'other',
    icon: '📄',
    label: 'Other',
    shortTag: 'Other',
    desc: 'Travel, life, home or anything else',
    tagClass: 'type-tag-other'
  }
};

export class PersonalView {
  constructor(app) {
    this.app = app;
    this.records = [];
    this.isLoading = false;
    this.activeTypeFilter = 'all'; // 'all' | 'vehicle' | 'health' | 'other'
    this.searchQuery = '';

    // "+" Add Menu state
    this.isAddMenuOpen = false;
    this.addMenuAnchor = 'top'; // 'top' | 'fab'

    // Drawer / Modal state (hidden by default until option is picked)
    this.isModalOpen = false;
    this.modalMode = 'add'; // 'add' | 'edit' | 'renew'
    this.editingRecord = null;
    this.modalType = 'vehicle'; // 'vehicle' | 'health' | 'other'
    this.selectedFiles = [];
    this.duplicateWarning = null;
    this.formDraft = null;
    this.fieldErrors = {};
    this.isUploadingDoc = false;
    this.isSubmitting = false;

    this._docKeyHandler = null;
    this._outsideClickHandler = null;

    this._restoreDraftFromStorage();
  }

  /* ─────────────────────────────────────────────────────────────────────────
   * DRAFT & STATE HELPERS
   * ───────────────────────────────────────────────────────────────────────── */

  _createEmptyDraft(type = 'vehicle') {
    return {
      type,
      fullName: '',
      policyNumber: '',
      issueDate: '',
      expiryDate: '',
      insurer: '',
      // Vehicle fields
      vehicleType: 'Car',
      vehicleNumber: '',
      makeModel: '',
      vehicleYear: '',
      // Health fields
      dob: '',
      membersCovered: [{ name: '', relation: 'Self' }],
      sumInsured: '',
      // Other fields
      otherType: '',
      // Shared fields
      premium: '',
      email: '',
      phone: '',
      notes: '',
      reminders: [30, 14, 7, 3, 1].map(d => ({ daysBefore: d, enabled: true })),
      notifyCustomerCare: true,
      notifyCustomer: false,
      customerConsent: false
    };
  }

  _draftFromRecord(rec) {
    if (!rec) return this._createEmptyDraft(this.modalType || 'vehicle');
    const defaults = [30, 14, 7, 3, 1];
    const existingMap = Array.isArray(rec.reminders)
      ? new Map(rec.reminders.map(r => [Number(r.daysBefore), Boolean(r.enabled)]))
      : null;

    const details = (rec.details && typeof rec.details === 'object') ? rec.details : {};
    const members = Array.isArray(details.membersCovered) && details.membersCovered.length > 0
      ? details.membersCovered.map(m => ({ name: m.name || '', relation: m.relation || 'Family' }))
      : [{ name: '', relation: 'Self' }];

    return {
      type: rec.type || this.modalType || 'vehicle',
      fullName: rec.fullName || '',
      policyNumber: rec.policyNumber || '',
      issueDate: rec.issueDate || '',
      expiryDate: rec.expiryDate || '',
      insurer: rec.insurer || '',
      vehicleType: details.vehicleType || 'Car',
      vehicleNumber: rec.vehicleNumber || '',
      makeModel: details.makeModel || '',
      vehicleYear: details.vehicleYear || '',
      dob: details.dob || '',
      membersCovered: members,
      sumInsured: details.sumInsured || '',
      otherType: details.otherType || '',
      premium: details.premium || '',
      email: rec.email || '',
      phone: rec.phone || '',
      notes: rec.notes || '',
      reminders: defaults.map(d => ({
        daysBefore: d,
        enabled: existingMap ? (existingMap.get(d) !== false) : true
      })),
      notifyCustomerCare: rec.notifyCustomerCare !== false,
      notifyCustomer: Boolean(rec.notifyCustomer),
      customerConsent: Boolean(rec.customerConsent)
    };
  }

  _saveDraftToStorage() {
    if (!this.formDraft || !this.isModalOpen || this.modalMode === 'renew') return;
    try {
      localStorage.setItem(PERSONAL_DRAFT_STORAGE_KEY, JSON.stringify({
        modalMode: this.modalMode,
        modalType: this.modalType,
        editingRecord: this.editingRecord,
        formDraft: this.formDraft,
        savedAt: Date.now()
      }));
    } catch {}
  }

  _restoreDraftFromStorage() {
    try {
      const raw = localStorage.getItem(PERSONAL_DRAFT_STORAGE_KEY);
      if (!raw) return;
      const parsed = JSON.parse(raw);
      if (parsed && parsed.formDraft && typeof parsed.formDraft === 'object') {
        this.modalMode = parsed.modalMode || 'add';
        this.modalType = parsed.modalType || parsed.formDraft.type || 'vehicle';
        this.editingRecord = parsed.editingRecord || null;
        this.formDraft = parsed.formDraft;
        this.isModalOpen = true;
      }
    } catch {}
  }

  _clearDraftStorage() {
    this.formDraft = null;
    try {
      localStorage.removeItem(PERSONAL_DRAFT_STORAGE_KEY);
    } catch {}
  }

  _syncDraftFromDom(container) {
    if (!container) return;
    const form = container.querySelector('#formPersonalInsurance');
    if (!form) return;

    const type = this.modalType || this.formDraft?.type || 'vehicle';
    const reminders = [];
    form.querySelectorAll('input[name="reminderTiming"]').forEach(cb => {
      reminders.push({
        daysBefore: parseInt(cb.value, 10),
        enabled: Boolean(cb.checked)
      });
    });

    const membersCovered = [];
    form.querySelectorAll('[data-member-row]').forEach(row => {
      const name = row.querySelector('[data-member-name]')?.value || '';
      const relation = row.querySelector('[data-member-relation]')?.value || 'Family';
      membersCovered.push({ name, relation });
    });

    this.formDraft = {
      type,
      fullName: form.querySelector('#inputFullName')?.value || '',
      policyNumber: form.querySelector('#inputPolicyNumber')?.value || '',
      issueDate: form.querySelector('#inputIssueDate')?.value || '',
      expiryDate: form.querySelector('#inputExpiryDate')?.value || '',
      insurer: form.querySelector('#inputInsurer')?.value || '',
      vehicleType: form.querySelector('#inputVehicleType')?.value || 'Car',
      vehicleNumber: form.querySelector('#inputVehicleNumber')?.value || '',
      makeModel: form.querySelector('#inputMakeModel')?.value || '',
      vehicleYear: form.querySelector('#inputVehicleYear')?.value || '',
      dob: form.querySelector('#inputHealthDob')?.value || '',
      membersCovered: membersCovered.length > 0 ? membersCovered : (this.formDraft?.membersCovered || [{ name: '', relation: 'Self' }]),
      sumInsured: form.querySelector('#inputSumInsured')?.value || '',
      otherType: form.querySelector('#inputOtherType')?.value || '',
      premium: form.querySelector('#inputPremium')?.value || '',
      email: form.querySelector('#inputEmail')?.value || '',
      phone: form.querySelector('#inputPhone')?.value || '',
      notes: form.querySelector('#inputNotes')?.value || '',
      reminders: reminders.length > 0 ? reminders : this._createEmptyDraft(type).reminders,
      notifyCustomerCare: form.querySelector('#chkNotifyCare')?.checked !== false,
      notifyCustomer: Boolean(form.querySelector('#chkNotifyCustomer')?.checked),
      customerConsent: Boolean(form.querySelector('#chkCustomerConsent')?.checked)
    };

    this._saveDraftToStorage();
  }

  /* ─────────────────────────────────────────────────────────────────────────
   * DATE & CALCULATION HELPERS
   * ───────────────────────────────────────────────────────────────────────── */

  _getTodayIST() {
    const istFormatter = new Intl.DateTimeFormat('en-CA', {
      timeZone: 'Asia/Kolkata',
      year: 'numeric',
      month: '2-digit',
      day: '2-digit'
    });
    return istFormatter.format(new Date());
  }

  _calculateDaysLeft(expiryDateStr) {
    if (!expiryDateStr || !/^\d{4}-\d{2}-\d{2}$/.test(String(expiryDateStr).trim())) return 0;
    const todayStr = this._getTodayIST();
    const [ey, em, ed] = expiryDateStr.trim().split('-').map(Number);
    const [ty, tm, td] = todayStr.split('-').map(Number);
    const expiryUtc = Date.UTC(ey, em - 1, ed);
    const todayUtc = Date.UTC(ty, tm - 1, td);
    return Math.round((expiryUtc - todayUtc) / (24 * 60 * 60 * 1000));
  }

  _formatDate(dateStr) {
    if (!dateStr || !/^\d{4}-\d{2}-\d{2}$/.test(String(dateStr).trim())) return dateStr || '—';
    const [y, m, d] = dateStr.trim().split('-').map(Number);
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return `${String(d).padStart(2, '0')} ${months[m - 1] || ''} ${y}`;
  }

  _escape(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  /* ─────────────────────────────────────────────────────────────────────────
   * DATA FETCHING & PARTIAL RENDERING
   * ───────────────────────────────────────────────────────────────────────── */

  async fetchRecords() {
    this.isLoading = true;
    try {
      this.records = await getInsuranceRecords();
    } catch (err) {
      console.error('[PersonalView] Failed to fetch records:', err);
      this.app?.showToast?.('Failed to load insurance records: ' + (err.message || 'Server error'), 'error');
      this.records = [];
    } finally {
      this.isLoading = false;
      const appEl = document.getElementById('app');
      if (appEl && this.app?.currentView === 'personal') {
        if (this.isModalOpen && appEl.querySelector('#personalCardsContainer')) {
          this._renderCardsOnly(appEl);
          this._updateFilterCounts(appEl);
        } else {
          this.renderView();
        }
      }
    }
  }

  _getFilteredRecords() {
    const typeFilter = this.activeTypeFilter || 'all';
    const q = (this.searchQuery || '').toLowerCase();

    return this.records.filter(r => {
      const rType = r.type || 'vehicle';
      if (typeFilter !== 'all' && rType !== typeFilter) return false;

      if (q) {
        const d = r.details || {};
        const memberText = Array.isArray(d.membersCovered)
          ? d.membersCovered.map(m => m.name).filter(Boolean).join(' ')
          : '';
        const text = [
          r.fullName,
          r.policyNumber,
          r.vehicleNumber,
          r.insurer,
          r.phone,
          r.email,
          r.notes,
          d.otherType,
          d.makeModel,
          d.vehicleType,
          memberText
        ].filter(Boolean).join(' ').toLowerCase();
        if (!text.includes(q)) return false;
      }

      return true;
    });
  }

  _getTypeCounts() {
    const counts = { all: this.records.length, vehicle: 0, health: 0, other: 0 };
    for (const r of this.records) {
      if (r.type === 'vehicle') counts.vehicle++;
      else if (r.type === 'health') counts.health++;
      else counts.other++;
    }
    return counts;
  }

  _updateFilterCounts(container) {
    const counts = this._getTypeCounts();
    container.querySelectorAll('.filter-pill-btn').forEach(btn => {
      const f = btn.dataset.filter;
      const cntEl = btn.querySelector('.filter-pill-count');
      if (cntEl && counts[f] !== undefined) {
        cntEl.textContent = counts[f];
      }
      btn.classList.toggle('active', f === this.activeTypeFilter);
    });
  }

  _renderCardsOnly(container) {
    const host = container?.querySelector('#personalCardsContainer');
    if (!host) return;
    host.innerHTML = this._renderCardsOrEmptyHtml();
    this._attachCardActionEvents(host);
  }

  renderView() {
    const appEl = document.getElementById('app');
    if (appEl) {
      if (this.isModalOpen) {
        this._syncDraftFromDom(appEl);
      }
      appEl.innerHTML = this.render();
      this.attachEvents(appEl);
    }
  }

  /* ─────────────────────────────────────────────────────────────────────────
   * RENDER METHODS
   * ───────────────────────────────────────────────────────────────────────── */

  render() {
    if (!isAdminAuthenticated()) {
      return `
        <div class="personal-view-container" style="text-align:center; padding: 64px 20px;">
          <h2 style="color:var(--navy); margin-bottom:12px;">Administrator Authentication Required</h2>
          <p style="color:var(--muted); margin-bottom:24px;">Please sign in to access Personal Insurance Renewal Reminders.</p>
          <button type="button" class="btn-primary" id="btnPersonalGoLogin">Sign In to Admin</button>
        </div>
      `;
    }

    const counts = this._getTypeCounts();

    return `
      <div class="personal-view-container" id="personalViewApp">
        <!-- Header with Top-Right "+" Button on Desktop -->
        <header class="personal-header">
          <div>
            <h1 class="personal-title">Personal Insurance</h1>
            <p class="personal-subtitle">Track policies, documents, and automatic expiry reminders in one place</p>
          </div>

          <div class="personal-add-anchor">
            <button
              type="button"
              id="btnPersonalAddTop"
              class="personal-add-circle-btn"
              aria-label="Add insurance entry"
              aria-haspopup="menu"
              aria-expanded="${this.isAddMenuOpen && this.addMenuAnchor === 'top' ? 'true' : 'false'}"
              title="Add insurance"
            >
              +
            </button>
            ${this.isAddMenuOpen && this.addMenuAnchor === 'top' ? this._renderAddMenu('pos-top') : ''}
          </div>
        </header>

        <!-- Controls Bar: Filter Tabs & Search Box -->
        <div class="personal-controls-bar">
          <div class="personal-filter-pills" role="tablist" aria-label="Filter by insurance type">
            ${[
              { key: 'all', label: 'All', count: counts.all },
              { key: 'vehicle', label: 'Vehicle', count: counts.vehicle },
              { key: 'health', label: 'Health', count: counts.health },
              { key: 'other', label: 'Other', count: counts.other }
            ].map(tab => `
              <button
                type="button"
                role="tab"
                aria-selected="${this.activeTypeFilter === tab.key ? 'true' : 'false'}"
                class="filter-pill-btn ${this.activeTypeFilter === tab.key ? 'active' : ''}"
                data-filter="${tab.key}"
              >
                <span>${tab.label}</span>
                <span class="filter-pill-count">${tab.count}</span>
              </button>
            `).join('')}
          </div>

          <div class="personal-search-box">
            <span class="personal-search-icon" aria-hidden="true">
              <svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor">
                <path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd" />
              </svg>
            </span>
            <input
              type="text"
              id="inputPersonalSearch"
              class="personal-search-input"
              aria-label="Search insurance entries"
              placeholder="Search name, policy no., reg no., or insurer..."
              value="${this._escape(this.searchQuery)}"
            />
          </div>
        </div>

        <!-- Saved Entries List / Empty State -->
        <div id="personalCardsContainer">
          ${this._renderCardsOrEmptyHtml()}
        </div>

        <!-- Floating Sticky "+" Button (Bottom-Right) -->
        <div class="personal-fab-wrap">
          <button
            type="button"
            id="btnPersonalAddFab"
            class="personal-fab-btn"
            aria-label="Add insurance entry"
            aria-haspopup="menu"
            aria-expanded="${this.isAddMenuOpen && this.addMenuAnchor === 'fab' ? 'true' : 'false'}"
            title="Add insurance"
          >
            +
          </button>
        </div>

        <!-- Outside-click Backdrop + FAB Menu / Bottom Sheet -->
        <div class="personal-add-menu-backdrop ${this.isAddMenuOpen ? 'open' : ''}" id="personalAddMenuBackdrop"></div>
        ${this.isAddMenuOpen && this.addMenuAnchor === 'fab' ? this._renderAddMenu('pos-fab') : ''}

        <!-- Slide-in Panel / Modal (Shown ONLY after an option is picked) -->
        ${this.isModalOpen ? this._renderModal() : ''}
      </div>
    `;
  }

  _renderAddMenu(posClass) {
    return `
      <div class="personal-add-menu ${posClass}" id="personalAddMenu" role="menu" aria-label="Choose insurance type">
        <div class="personal-add-menu-title">Choose Insurance Type</div>
        ${['vehicle', 'health', 'other'].map(key => {
          const meta = INSURANCE_META[key];
          return `
            <button
              type="button"
              role="menuitem"
              class="personal-add-option"
              data-pick-type="${meta.type}"
              aria-label="${meta.label}: ${meta.desc}"
            >
              <span class="personal-add-opt-icon" aria-hidden="true">${meta.icon}</span>
              <span class="personal-add-opt-text">
                <span class="personal-add-opt-label">${meta.label}</span>
                <span class="personal-add-opt-desc">${meta.desc}</span>
              </span>
            </button>
          `;
        }).join('')}
      </div>
    `;
  }

  _renderCardsOrEmptyHtml() {
    if (this.isLoading && this.records.length === 0) {
      return `
        <div class="personal-empty-state" role="status">
          <div class="personal-empty-illustration" aria-hidden="true">
            <span class="personal-spinner personal-spinner-dark" style="width:28px;height:28px;border-width:3px;"></span>
          </div>
          <h2 class="personal-empty-title">Loading saved insurance records...</h2>
        </div>
      `;
    }

    const filtered = this._getFilteredRecords();

    if (this.records.length === 0) {
      return `
        <div class="personal-empty-state" role="status">
          <div class="personal-empty-illustration" aria-hidden="true">🛡️</div>
          <h2 class="personal-empty-title">No insurance added yet. Tap + to add your first one</h2>
          <p class="personal-empty-sub">Store Vehicle, Health, and Other policy documents and get automatic expiry reminders.</p>
          <div class="personal-empty-arrow-hint" aria-hidden="true">
            <span>Tap the <strong>+</strong> button</span>
            <span>↘</span>
          </div>
        </div>
      `;
    }

    if (filtered.length === 0) {
      return `
        <div class="personal-empty-state" role="status">
          <div class="personal-empty-illustration" aria-hidden="true">🔍</div>
          <h2 class="personal-empty-title">No matching policies found</h2>
          <p class="personal-empty-sub">Try clearing your search or switching to the "All" filter tab.</p>
          <div style="margin-top: 16px;">
            <button type="button" class="btn-action-small" id="btnPersonalClearFilter">Show all entries</button>
          </div>
        </div>
      `;
    }

    return `
      <div class="insurance-cards-grid">
        ${filtered.map(r => this._renderInsuranceCard(r)).join('')}
      </div>
    `;
  }

  _renderInsuranceCard(record) {
    const typeKey = INSURANCE_META[record.type] ? record.type : 'other';
    const meta = INSURANCE_META[typeKey];
    const details = (record.details && typeof record.details === 'object') ? record.details : {};
    const daysLeft = this._calculateDaysLeft(record.expiryDate);
    const formattedExpiry = this._formatDate(record.expiryDate);

    // "Expires in X days" badge, red when 30 days or fewer remain
    let badgeClass = daysLeft <= 30 ? 'badge-days-red' : 'badge-days-green';
    let badgeText = `Expires in ${daysLeft} days`;
    if (record.status === 'renewed') {
      badgeClass = 'badge-days-renewed';
      badgeText = 'Renewed';
    } else if (daysLeft < 0 || record.status === 'expired') {
      badgeClass = 'badge-days-red';
      badgeText = daysLeft < 0 ? `Expired ${Math.abs(daysLeft)} days ago` : 'Expired';
    } else if (daysLeft === 0) {
      badgeText = 'Expires today';
    } else if (daysLeft === 1) {
      badgeText = 'Expires in 1 day';
    }

    const tagText = typeKey === 'other' && details.otherType
      ? details.otherType
      : meta.shortTag;

    const docCount = Array.isArray(record.documents) ? record.documents.length : 0;

    // Extra summary metadata line specific to type
    let secondaryLabel = 'Insurer';
    let secondaryValue = record.insurer || '—';
    if (typeKey === 'vehicle') {
      secondaryLabel = record.vehicleNumber ? 'Reg. No.' : 'Vehicle';
      secondaryValue = [record.vehicleNumber, details.makeModel].filter(Boolean).join(' · ') || (details.vehicleType || '—');
    } else if (typeKey === 'health') {
      const mCount = Array.isArray(details.membersCovered)
        ? details.membersCovered.filter(m => (m.name || '').trim()).length
        : 0;
      secondaryLabel = mCount > 0 ? 'Members' : 'Sum Insured';
      secondaryValue = mCount > 0
        ? `${mCount} covered`
        : (details.sumInsured ? `₹${Number(details.sumInsured).toLocaleString('en-IN')}` : '—');
    } else {
      secondaryLabel = 'Insurer';
      secondaryValue = record.insurer || '—';
    }

    return `
      <article class="insurance-entry-card" data-record-id="${this._escape(record._id)}">
        <div class="entry-card-top">
          <span class="type-tag ${meta.tagClass}">
            <span aria-hidden="true">${meta.icon}</span>
            <span>${this._escape(tagText)}</span>
          </span>
          <span class="badge-days ${badgeClass}">${this._escape(badgeText)}</span>
        </div>

        <div class="entry-card-main">
          <h3 class="entry-card-name">${this._escape(record.fullName)}</h3>
          <div class="entry-card-details">
            <div class="entry-detail-item">
              <span class="entry-detail-label">Policy No.</span>
              <span class="entry-detail-val">${this._escape(record.policyNumber || 'Not specified')}</span>
            </div>
            <div class="entry-detail-item">
              <span class="entry-detail-label">Expiry Date</span>
              <span class="entry-detail-val">${this._escape(formattedExpiry)}</span>
            </div>
            <div class="entry-detail-item">
              <span class="entry-detail-label">${this._escape(secondaryLabel)}</span>
              <span class="entry-detail-val">${this._escape(secondaryValue)}</span>
            </div>
            <div class="entry-detail-item">
              <span class="entry-detail-label">Premium</span>
              <span class="entry-detail-val">${details.premium ? `₹${Number(details.premium).toLocaleString('en-IN')}` : '—'}</span>
            </div>
          </div>
        </div>

        <div class="entry-card-footer">
          <div class="entry-footer-left">
            <button
              type="button"
              class="doc-count-badge"
              data-action="edit"
              data-id="${this._escape(record._id)}"
              aria-label="View ${docCount} attached documents for ${this._escape(record.fullName)}"
            >
              <span>📎 ${docCount} ${docCount === 1 ? 'doc' : 'docs'}</span>
            </button>
          </div>
          <div class="entry-card-actions">
            <button
              type="button"
              class="btn-action-small btn-action-remind"
              data-action="remind"
              data-id="${this._escape(record._id)}"
              aria-label="Send reminder for ${this._escape(record.fullName)}"
              title="Send reminder now"
            >
              🔔 Remind
            </button>
            <button
              type="button"
              class="btn-action-small"
              data-action="edit"
              data-id="${this._escape(record._id)}"
              aria-label="Edit ${this._escape(record.fullName)}"
            >
              ✏️ Edit
            </button>
            <button
              type="button"
              class="btn-action-small btn-action-delete"
              data-action="delete"
              data-id="${this._escape(record._id)}"
              aria-label="Delete ${this._escape(record.fullName)}"
            >
              🗑️ Delete
            </button>
          </div>
        </div>
      </article>
    `;
  }

  /* ─────────────────────────────────────────────────────────────────────────
   * SLIDE-IN DRAWER / MODAL FORM
   * ───────────────────────────────────────────────────────────────────────── */

  _renderFieldError(key) {
    const msg = this.fieldErrors[key] || '';
    return `<div class="field-error-text" data-error-for="${this._escape(key)}" role="alert">${this._escape(msg)}</div>`;
  }

  _renderYearOptions(selectedYear) {
    const maxYear = new Date().getFullYear() + 1;
    let html = `<option value="">Select year</option>`;
    for (let y = maxYear; y >= 1985; y--) {
      html += `<option value="${y}" ${String(selectedYear) === String(y) ? 'selected' : ''}>${y}</option>`;
    }
    return html;
  }

  _renderTypeSpecificFields(type, rec) {
    const errCls = (k) => this.fieldErrors[k] ? 'is-invalid' : '';

    if (type === 'vehicle') {
      return `
        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label form-label-required" for="inputFullName">Owner Name</label>
            <input type="text" id="inputFullName" class="form-input ${errCls('fullName')}" placeholder="Full owner name" value="${this._escape(rec.fullName)}" />
            ${this._renderFieldError('fullName')}
          </div>
          <div class="form-group">
            <label class="form-label" for="inputVehicleType">Vehicle Type</label>
            <select id="inputVehicleType" class="form-select">
              ${['Car', 'Bike', 'Commercial Vehicle'].map(opt => `
                <option value="${opt}" ${(rec.vehicleType || 'Car') === opt ? 'selected' : ''}>${opt}</option>
              `).join('')}
            </select>
          </div>
        </div>

        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label" for="inputVehicleNumber">Registration No.</label>
            <input type="text" id="inputVehicleNumber" class="form-input" placeholder="e.g. MH 12 AB 1234" value="${this._escape(rec.vehicleNumber)}" style="text-transform: uppercase;" />
          </div>
          <div class="form-group">
            <label class="form-label" for="inputMakeModel">Make / Model</label>
            <input type="text" id="inputMakeModel" class="form-input" placeholder="e.g. Maruti Swift ZXi" value="${this._escape(rec.makeModel || '')}" />
          </div>
        </div>

        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label" for="inputVehicleYear">Year</label>
            <select id="inputVehicleYear" class="form-select">
              ${this._renderYearOptions(rec.vehicleYear || '')}
            </select>
          </div>
          <div class="form-group">
            <label class="form-label" for="inputPolicyNumber">Policy No.</label>
            <input type="text" id="inputPolicyNumber" class="form-input" placeholder="e.g. POL-89736412" value="${this._escape(rec.policyNumber)}" />
          </div>
        </div>

        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label" for="inputInsurer">Insurer</label>
            <input type="text" id="inputInsurer" class="form-input" placeholder="e.g. Tata AIG, HDFC ERGO" value="${this._escape(rec.insurer)}" />
          </div>
          <div class="form-group">
            <label class="form-label" for="inputPremium">Premium (₹)</label>
            <input type="number" id="inputPremium" class="form-input" min="0" step="1" placeholder="e.g. 12500" value="${this._escape(rec.premium || '')}" />
          </div>
        </div>

        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label form-label-required" for="inputIssueDate">Start Date</label>
            <input type="date" id="inputIssueDate" class="form-input ${errCls('issueDate')}" value="${this._escape(rec.issueDate)}" />
            ${this._renderFieldError('issueDate')}
          </div>
          <div class="form-group">
            <label class="form-label form-label-required" for="inputExpiryDate">Expiry Date</label>
            <input type="date" id="inputExpiryDate" class="form-input ${errCls('expiryDate')}" value="${this._escape(rec.expiryDate)}" />
            ${this._renderFieldError('expiryDate')}
          </div>
        </div>
      `;
    }

    if (type === 'health') {
      const members = Array.isArray(rec.membersCovered) && rec.membersCovered.length > 0
        ? rec.membersCovered
        : [{ name: '', relation: 'Self' }];

      return `
        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label form-label-required" for="inputFullName">Policyholder Name</label>
            <input type="text" id="inputFullName" class="form-input ${errCls('fullName')}" placeholder="Primary policyholder name" value="${this._escape(rec.fullName)}" />
            ${this._renderFieldError('fullName')}
          </div>
          <div class="form-group">
            <label class="form-label" for="inputHealthDob">DOB</label>
            <input type="date" id="inputHealthDob" class="form-input" value="${this._escape(rec.dob || '')}" />
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Members Covered</label>
          <div class="members-box" id="healthMembersBox">
            <div id="healthMembersRows" style="display: flex; flex-direction: column; gap: 8px;">
              ${this._renderMembersRowsHtml(members)}
            </div>
            <button type="button" class="btn-member-add" id="btnAddHealthMember">+ Add Member</button>
          </div>
        </div>

        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label" for="inputSumInsured">Sum Insured (₹)</label>
            <input type="number" id="inputSumInsured" class="form-input" min="0" step="1000" placeholder="e.g. 500000" value="${this._escape(rec.sumInsured || '')}" />
          </div>
          <div class="form-group">
            <label class="form-label" for="inputPolicyNumber">Policy No.</label>
            <input type="text" id="inputPolicyNumber" class="form-input" placeholder="e.g. HLT-441122" value="${this._escape(rec.policyNumber)}" />
          </div>
        </div>

        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label" for="inputInsurer">Insurer</label>
            <input type="text" id="inputInsurer" class="form-input" placeholder="e.g. Star Health, Niva Bupa" value="${this._escape(rec.insurer)}" />
          </div>
          <div class="form-group">
            <label class="form-label" for="inputPremium">Premium (₹)</label>
            <input type="number" id="inputPremium" class="form-input" min="0" step="1" placeholder="e.g. 18500" value="${this._escape(rec.premium || '')}" />
          </div>
        </div>

        <div class="form-grid-2col">
          <div class="form-group">
            <label class="form-label form-label-required" for="inputIssueDate">Start Date</label>
            <input type="date" id="inputIssueDate" class="form-input ${errCls('issueDate')}" value="${this._escape(rec.issueDate)}" />
            ${this._renderFieldError('issueDate')}
          </div>
          <div class="form-group">
            <label class="form-label form-label-required" for="inputExpiryDate">Expiry Date</label>
            <input type="date" id="inputExpiryDate" class="form-input ${errCls('expiryDate')}" value="${this._escape(rec.expiryDate)}" />
            ${this._renderFieldError('expiryDate')}
          </div>
        </div>
      `;
    }

    // OTHER
    return `
      <div class="form-grid-2col">
        <div class="form-group">
          <label class="form-label form-label-required" for="inputOtherType">Insurance Type</label>
          <input type="text" id="inputOtherType" class="form-input ${errCls('otherType')}" placeholder="e.g. Travel, Life, Home" value="${this._escape(rec.otherType || '')}" />
          ${this._renderFieldError('otherType')}
        </div>
        <div class="form-group">
          <label class="form-label form-label-required" for="inputFullName">Name</label>
          <input type="text" id="inputFullName" class="form-input ${errCls('fullName')}" placeholder="Policyholder / customer name" value="${this._escape(rec.fullName)}" />
          ${this._renderFieldError('fullName')}
        </div>
      </div>

      <div class="form-grid-2col">
        <div class="form-group">
          <label class="form-label" for="inputPolicyNumber">Policy No.</label>
          <input type="text" id="inputPolicyNumber" class="form-input" placeholder="Policy number" value="${this._escape(rec.policyNumber)}" />
        </div>
        <div class="form-group">
          <label class="form-label" for="inputInsurer">Insurer</label>
          <input type="text" id="inputInsurer" class="form-input" placeholder="Insurance company" value="${this._escape(rec.insurer)}" />
        </div>
      </div>

      <div class="form-grid-2col">
        <div class="form-group">
          <label class="form-label form-label-required" for="inputIssueDate">Start Date</label>
          <input type="date" id="inputIssueDate" class="form-input ${errCls('issueDate')}" value="${this._escape(rec.issueDate)}" />
          ${this._renderFieldError('issueDate')}
        </div>
        <div class="form-group">
          <label class="form-label form-label-required" for="inputExpiryDate">Expiry Date</label>
          <input type="date" id="inputExpiryDate" class="form-input ${errCls('expiryDate')}" value="${this._escape(rec.expiryDate)}" />
          ${this._renderFieldError('expiryDate')}
        </div>
      </div>

      <div class="form-grid-2col">
        <div class="form-group">
          <label class="form-label" for="inputPremium">Premium (₹)</label>
          <input type="number" id="inputPremium" class="form-input" min="0" step="1" placeholder="e.g. 9500" value="${this._escape(rec.premium || '')}" />
        </div>
      </div>

      <div class="form-group">
        <label class="form-label" for="inputNotes">Notes</label>
        <textarea id="inputNotes" class="form-textarea" placeholder="Coverage notes, remarks...">${this._escape(rec.notes || '')}</textarea>
      </div>
    `;
  }

  _renderMembersRowsHtml(members) {
    const relations = ['Self', 'Spouse', 'Child', 'Parent', 'Other'];
    return members.map((m, idx) => `
      <div class="member-row" data-member-row data-idx="${idx}">
        <input
          type="text"
          class="form-input"
          data-member-name
          aria-label="Member ${idx + 1} name"
          placeholder="Member name"
          value="${this._escape(m.name || '')}"
        />
        <select class="form-select" data-member-relation aria-label="Member ${idx + 1} relationship">
          ${relations.map(rel => `
            <option value="${rel}" ${(m.relation || 'Family') === rel ? 'selected' : ''}>${rel}</option>
          `).join('')}
        </select>
        <button
          type="button"
          class="btn-doc-remove"
          data-remove-member="${idx}"
          aria-label="Remove member ${idx + 1}"
          ${members.length <= 1 ? 'disabled style="opacity:0.35; cursor:default;"' : ''}
        >✕</button>
      </div>
    `).join('');
  }

  _renderModal() {
    const isEdit = this.modalMode === 'edit';
    const isRenew = this.modalMode === 'renew';
    const savedRec = this.editingRecord || {};
    const rec = isRenew ? savedRec : (this.formDraft || this._draftFromRecord(savedRec));
    const type = this.modalType || rec.type || 'vehicle';
    const meta = INSURANCE_META[type] || INSURANCE_META.other;
    const careEmailDisplay = getAgencyProfile().email || 'Configure email in Profile';

    if (isRenew) {
      return `
        <div class="modal-overlay" id="personalModalOverlay" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
          <div class="modal-card personal-modal-card" style="max-width: 480px;">
            <div class="modal-header">
              <h2 id="modalTitle" class="modal-title">🔄 Renew Insurance Policy</h2>
              <button type="button" class="btn-modal-close" id="btnModalClose" aria-label="Close">✕</button>
            </div>
            <form id="formRenewInsurance" novalidate onsubmit="return false;">
              <div class="modal-body">
                <p style="font-size: 14px; margin: 0; color: var(--ink);">
                  Mark policy for <strong>${this._escape(rec.fullName)}</strong> as renewed.
                </p>
                <div class="form-group">
                  <label class="form-label form-label-required" for="renewNewExpiry">New Expiry Date</label>
                  <input type="date" id="renewNewExpiry" class="form-input" required />
                  ${this._renderFieldError('renewNewExpiry')}
                </div>
                <div class="form-group">
                  <label class="form-label" for="renewNewIssue">New Start Date</label>
                  <input type="date" id="renewNewIssue" class="form-input" value="${this._escape(this._getTodayIST())}" />
                </div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn-modal-cancel" id="btnModalCancel">Cancel</button>
                <button type="submit" class="btn-modal-submit" id="btnSubmitRenew">Confirm Renewal</button>
              </div>
            </form>
          </div>
        </div>
      `;
    }

    const existingTimings = rec.reminders ? new Map(rec.reminders.map(r => [Number(r.daysBefore), Boolean(r.enabled)])) : null;
    const savedDocs = savedRec.documents || [];
    const formTitle = isEdit ? `Edit ${meta.label}` : `New ${meta.label}`;

    return `
      <div class="modal-overlay" id="personalModalOverlay" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
        <div class="modal-card personal-modal-card">
          <div class="modal-header">
            <h2 id="modalTitle" class="modal-title">
              <span aria-hidden="true">${meta.icon}</span>
              <span>${formTitle}</span>
            </h2>
            <button type="button" class="btn-modal-close" id="btnModalClose" aria-label="Close form">✕</button>
          </div>

          <form id="formPersonalInsurance" novalidate onsubmit="return false;">
            <div class="modal-body">
              <!-- Duplicate Warning Banner -->
              <div id="duplicateWarningBox" class="duplicate-warning-banner" style="${this.duplicateWarning ? '' : 'display: none;'}">
                <span>⚠️</span>
                <span id="duplicateWarningText">${this._escape(this.duplicateWarning || '')}</span>
              </div>

              <!-- Type-Specific Form Fields -->
              ${this._renderTypeSpecificFields(type, rec)}

              <!-- Document Upload inside the form -->
              <div class="form-group">
                <label class="form-label">Document Upload (PDF, JPG, PNG · max 10 MB each)</label>
                <div class="docs-upload-box" id="docsUploadDropzone">
                  <div style="font-size: 13px; font-weight: 600; color: var(--muted);">
                    Drag &amp; drop files here or click Upload
                  </div>
                  <button type="button" class="btn-upload-docs" id="btnUploadDocPick">
                    <span>📎 Upload Document</span>
                  </button>
                  <input type="file" id="fileInputDocs" multiple accept=".pdf,.jpg,.jpeg,.png" style="display: none;" />
                </div>

                <!-- Saved Documents (Edit Mode) -->
                <div id="savedDocsSection" style="margin-top: 8px; ${isEdit && savedDocs.length > 0 ? '' : 'display: none;'}">
                  <div style="font-size: 12px; font-weight: 700; color: var(--muted); margin-bottom: 4px;">Uploaded Documents:</div>
                  <div class="docs-list-container" id="savedDocsListContainer">
                    ${this._renderSavedDocsListHtml(savedRec, savedDocs)}
                  </div>
                </div>

                <!-- Pending Files (Add Mode) -->
                <div id="pendingFilesContainer" class="docs-list-container" style="${this.selectedFiles.length > 0 ? '' : 'display: none;'}">
                  ${this._renderPendingFilesHtml()}
                </div>
              </div>

              <!-- Contact & Reminder Settings (Preserves existing email reminders) -->
              <details class="reminder-settings-details" ${rec.notifyCustomer || rec.email || rec.phone ? 'open' : ''}>
                <summary class="reminder-settings-summary">Contact &amp; Email Reminder Settings</summary>
                <div class="reminder-settings-body">
                  <div class="form-grid-2col">
                    <div class="form-group">
                      <label class="form-label ${rec.notifyCustomer ? 'form-label-required' : ''}" for="inputEmail" id="labelEmail">Customer Email</label>
                      <input type="email" id="inputEmail" class="form-input ${this.fieldErrors.email ? 'is-invalid' : ''}" placeholder="customer@example.com" value="${this._escape(rec.email || '')}" />
                      ${this._renderFieldError('email')}
                    </div>
                    <div class="form-group">
                      <label class="form-label" for="inputPhone">Phone</label>
                      <input type="tel" id="inputPhone" class="form-input" placeholder="+91 9876543210" value="${this._escape(rec.phone || '')}" />
                    </div>
                  </div>

                  ${type !== 'other' ? `
                    <div class="form-group">
                      <label class="form-label" for="inputNotes">Notes</label>
                      <textarea id="inputNotes" class="form-textarea" placeholder="Remarks, nominee, or renewal notes...">${this._escape(rec.notes || '')}</textarea>
                    </div>
                  ` : ''}

                  <div class="form-group">
                    <label class="form-label">Reminder Timings</label>
                    <div class="timings-checklist">
                      ${[
                        { d: 30, text: '1 month (30d)' },
                        { d: 14, text: '2 weeks (14d)' },
                        { d: 7, text: '1 week (7d)' },
                        { d: 3, text: '3 days' },
                        { d: 1, text: '1 day' }
                      ].map(t => `
                        <label class="timing-checkbox-label">
                          <input type="checkbox" name="reminderTiming" value="${t.d}" ${existingTimings ? (existingTimings.get(t.d) !== false ? 'checked' : '') : 'checked'} />
                          <span>${t.text}</span>
                        </label>
                      `).join('')}
                    </div>
                  </div>

                  <div class="recipients-block">
                    <label class="recipient-checkbox-row">
                      <input type="checkbox" id="chkNotifyCare" ${rec.notifyCustomerCare !== false ? 'checked' : ''} />
                      <span>Customer care email (${this._escape(careEmailDisplay)})</span>
                    </label>
                    <label class="recipient-checkbox-row">
                      <input type="checkbox" id="chkNotifyCustomer" ${rec.notifyCustomer ? 'checked' : ''} />
                      <span>Customer email</span>
                    </label>
                    <label class="consent-subrow" id="rowCustomerConsent" style="${rec.notifyCustomer ? '' : 'display: none;'}">
                      <input type="checkbox" id="chkCustomerConsent" ${rec.customerConsent ? 'checked' : ''} />
                      <span>Customer agreed to receive reminders by email</span>
                    </label>
                    ${this._renderFieldError('customerConsent')}
                  </div>
                </div>
              </details>
            </div>

            <div class="modal-footer">
              <button type="button" class="btn-modal-cancel" id="btnModalCancel">Cancel</button>
              <button type="submit" class="btn-modal-submit" id="btnSubmitForm">
                <span>Save</span>
              </button>
            </div>
          </form>
        </div>
      </div>
    `;
  }

  _renderSavedDocsListHtml(savedRec, docs) {
    if (!docs || docs.length === 0) return '';
    return docs.map(doc => `
      <div class="doc-item-row" data-doc-id="${this._escape(doc._id)}">
        <div class="doc-item-left">
          <span>📄</span>
          <a href="${getInsuranceDocumentDownloadUrl(savedRec._id, doc._id)}" target="_blank" rel="noopener noreferrer" class="doc-item-name" title="${this._escape(doc.originalName)}">
            ${this._escape(doc.originalName)}
          </a>
          <span class="doc-item-size">(${Math.max(1, Math.round((doc.size || 0) / 1024))} KB)</span>
        </div>
        <button type="button" class="btn-doc-remove" data-action="delete-saved-doc" data-rec-id="${this._escape(savedRec._id)}" data-doc-id="${this._escape(doc._id)}" aria-label="Remove document ${this._escape(doc.originalName)}">✕</button>
      </div>
    `).join('');
  }

  _renderPendingFilesHtml() {
    return this.selectedFiles.map((file, idx) => `
      <div class="doc-item-row">
        <div class="doc-item-left">
          <span>📎</span>
          <span class="doc-item-name" title="${this._escape(file.name)}">${this._escape(file.name)}</span>
          <span class="doc-item-size">(${Math.max(1, Math.round(file.size / 1024))} KB)</span>
        </div>
        <button type="button" class="btn-doc-remove" data-action="remove-pending-file" data-idx="${idx}" aria-label="Remove ${this._escape(file.name)}">✕</button>
      </div>
    `).join('');
  }

  /* ─────────────────────────────────────────────────────────────────────────
   * EVENT ATTACHMENT
   * ───────────────────────────────────────────────────────────────────────── */

  _cleanupGlobalListeners() {
    if (this._docKeyHandler) {
      document.removeEventListener('keydown', this._docKeyHandler);
      this._docKeyHandler = null;
    }
    if (this._outsideClickHandler) {
      document.removeEventListener('click', this._outsideClickHandler);
      this._outsideClickHandler = null;
    }
  }

  attachEvents(container) {
    if (!container) return;
    this._cleanupGlobalListeners();

    const btnLogin = container.querySelector('#btnPersonalGoLogin');
    if (btnLogin) {
      btnLogin.addEventListener('click', () => this.app.navigate('login'));
      return;
    }

    // Top-right & FAB "+" buttons
    const toggleMenu = (anchor) => {
      if (this.isAddMenuOpen && this.addMenuAnchor === anchor) {
        this.isAddMenuOpen = false;
      } else {
        this.isAddMenuOpen = true;
        this.addMenuAnchor = anchor;
      }
      this.renderView();
      if (this.isAddMenuOpen) {
        container.querySelector('#personalAddMenu [role="menuitem"]')?.focus();
      }
    };

    container.querySelector('#btnPersonalAddTop')?.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      toggleMenu('top');
    });

    container.querySelector('#btnPersonalAddFab')?.addEventListener('click', (e) => {
      e.preventDefault();
      e.stopPropagation();
      toggleMenu('fab');
    });

    // Backdrop or menu options
    const closeMenu = () => {
      if (!this.isAddMenuOpen) return;
      this.isAddMenuOpen = false;
      this.renderView();
    };

    container.querySelector('#personalAddMenuBackdrop')?.addEventListener('click', closeMenu);

    const addMenu = container.querySelector('#personalAddMenu');
    if (addMenu) {
      const items = Array.from(addMenu.querySelectorAll('[data-pick-type]'));
      items.forEach((optBtn, idx) => {
        optBtn.addEventListener('click', (e) => {
          e.preventDefault();
          e.stopPropagation();
          const picked = optBtn.dataset.pickType;
          this.isAddMenuOpen = false;
          this.openAddModal(picked);
        });
        optBtn.addEventListener('keydown', (e) => {
          if (e.key === 'ArrowDown') {
            e.preventDefault();
            items[(idx + 1) % items.length]?.focus();
          } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            items[(idx - 1 + items.length) % items.length]?.focus();
          }
        });
      });

      this._outsideClickHandler = (e) => {
        if (!document.getElementById('personalViewApp')) {
          this._cleanupGlobalListeners();
          return;
        }
        if (!addMenu.contains(e.target) &&
            !e.target.closest('#btnPersonalAddTop') &&
            !e.target.closest('#btnPersonalAddFab')) {
          closeMenu();
        }
      };
      setTimeout(() => document.addEventListener('click', this._outsideClickHandler), 0);
    }

    // Global Escape handler for Add Menu & Modal
    this._docKeyHandler = (e) => {
      if (!document.getElementById('personalViewApp')) {
        this._cleanupGlobalListeners();
        return;
      }
      if (e.key === 'Escape') {
        if (this.isAddMenuOpen) {
          e.preventDefault();
          closeMenu();
        } else if (this.isModalOpen) {
          e.preventDefault();
          this._closeModal();
        }
      }
    };
    document.addEventListener('keydown', this._docKeyHandler);

    // Search box (partial card re-render only)
    const searchInput = container.querySelector('#inputPersonalSearch');
    if (searchInput) {
      searchInput.addEventListener('input', (e) => {
        this.searchQuery = e.target.value.trim();
        this._renderCardsOnly(container);
      });
    }

    // Filter tabs (All | Vehicle | Health | Other)
    container.querySelectorAll('.filter-pill-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        this.activeTypeFilter = btn.dataset.filter;
        container.querySelectorAll('.filter-pill-btn').forEach(b => {
          const isAct = b.dataset.filter === this.activeTypeFilter;
          b.classList.toggle('active', isAct);
          b.setAttribute('aria-selected', isAct ? 'true' : 'false');
        });
        this._renderCardsOnly(container);
      });
    });

    const cardsHost = container.querySelector('#personalCardsContainer');
    if (cardsHost) {
      this._attachCardActionEvents(cardsHost);
    }

    if (this.isModalOpen) {
      this._attachModalEvents(container);
    }
  }

  _attachCardActionEvents(scopeEl) {
    if (!scopeEl) return;

    scopeEl.querySelector('#btnPersonalClearFilter')?.addEventListener('click', () => {
      this.activeTypeFilter = 'all';
      this.searchQuery = '';
      this.renderView();
    });

    scopeEl.querySelectorAll('[data-action]').forEach(btn => {
      btn.addEventListener('click', (e) => {
        e.preventDefault();
        const action = btn.dataset.action;
        const id = btn.dataset.id;
        const record = this.records.find(r => r._id === id);
        if (!record) return;

        if (action === 'edit') {
          this.openEditModal(record);
        } else if (action === 'delete') {
          this.handleDelete(record);
        } else if (action === 'remind') {
          this.handleSendReminderNow(record, btn);
        } else if (action === 'renew') {
          this.openRenewModal(record);
        }
      });
    });
  }

  _closeModal() {
    this.isModalOpen = false;
    this.editingRecord = null;
    this.selectedFiles = [];
    this.duplicateWarning = null;
    this.fieldErrors = {};
    this.isUploadingDoc = false;
    this.isSubmitting = false;
    this._clearDraftStorage();
    this.renderView();
  }

  _setInlineError(container, key, message) {
    this.fieldErrors[key] = message || '';
    const errEl = container.querySelector(`[data-error-for="${key}"]`);
    if (errEl) errEl.textContent = message || '';
    const inputMap = {
      fullName: '#inputFullName',
      issueDate: '#inputIssueDate',
      expiryDate: '#inputExpiryDate',
      otherType: '#inputOtherType',
      email: '#inputEmail',
      renewNewExpiry: '#renewNewExpiry'
    };
    const fieldEl = inputMap[key] ? container.querySelector(inputMap[key]) : null;
    if (fieldEl) {
      fieldEl.classList.toggle('is-invalid', Boolean(message));
    }
  }

  _clearAllInlineErrors(container) {
    this.fieldErrors = {};
    container.querySelectorAll('[data-error-for]').forEach(el => { el.textContent = ''; });
    container.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
  }

  _refreshPendingFilesDom(container) {
    const pendingEl = container?.querySelector('#pendingFilesContainer');
    if (!pendingEl) return;

    if (this.selectedFiles.length === 0) {
      pendingEl.style.display = 'none';
      pendingEl.innerHTML = '';
      return;
    }

    pendingEl.style.display = '';
    pendingEl.innerHTML = this._renderPendingFilesHtml();
    pendingEl.querySelectorAll('[data-action="remove-pending-file"]').forEach(btn => {
      btn.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        const idx = parseInt(btn.dataset.idx, 10);
        if (!isNaN(idx)) {
          this._syncDraftFromDom(container);
          this.selectedFiles.splice(idx, 1);
          this._refreshPendingFilesDom(container);
        }
      });
    });
  }

  _refreshSavedDocsDom(container) {
    const sectionEl = container?.querySelector('#savedDocsSection');
    const listEl = container?.querySelector('#savedDocsListContainer');
    if (!sectionEl || !listEl || !this.editingRecord) return;
    const docs = this.editingRecord.documents || [];
    sectionEl.style.display = docs.length > 0 ? '' : 'none';
    listEl.innerHTML = this._renderSavedDocsListHtml(this.editingRecord, docs);
    this._attachSavedDocDeleteEvents(container);
  }

  _attachSavedDocDeleteEvents(container) {
    container.querySelectorAll('[data-action="delete-saved-doc"]').forEach(btn => {
      btn.addEventListener('click', async (e) => {
        e.preventDefault();
        e.stopPropagation();
        const recId = btn.dataset.recId;
        const docId = btn.dataset.docId;
        const ok = await showConfirmModal(
          'Delete Document',
          'Are you sure you want to delete this uploaded document?',
          'Delete',
          'Cancel',
          true
        );
        if (!ok) return;

        this._syncDraftFromDom(container);
        try {
          await deleteInsuranceDocument(recId, docId);
          this.app?.showToast?.('Deleted', 'success');
          if (this.editingRecord && this.editingRecord.documents) {
            this.editingRecord.documents = this.editingRecord.documents.filter(d => String(d._id) !== String(docId));
            this._saveDraftToStorage();
          }
          this._refreshSavedDocsDom(container);
          this._renderCardsOnly(container);
        } catch (err) {
          this.app?.showToast?.('Failed to delete document: ' + err.message, 'error');
        }
      });
    });
  }

  _attachHealthMemberEvents(container) {
    const rowsHost = container.querySelector('#healthMembersRows');
    const btnAdd = container.querySelector('#btnAddHealthMember');
    if (!rowsHost) return;

    const bindRowRemoves = () => {
      rowsHost.querySelectorAll('[data-remove-member]').forEach(btn => {
        btn.addEventListener('click', (e) => {
          e.preventDefault();
          const idx = parseInt(btn.dataset.removeMember, 10);
          this._syncDraftFromDom(container);
          const list = this.formDraft?.membersCovered || [];
          if (list.length > 1 && !isNaN(idx)) {
            list.splice(idx, 1);
            this._saveDraftToStorage();
            rowsHost.innerHTML = this._renderMembersRowsHtml(list);
            bindRowRemoves();
          }
        });
      });
    };

    bindRowRemoves();

    if (btnAdd) {
      btnAdd.addEventListener('click', (e) => {
        e.preventDefault();
        this._syncDraftFromDom(container);
        if (!this.formDraft.membersCovered) this.formDraft.membersCovered = [];
        this.formDraft.membersCovered.push({ name: '', relation: 'Family' });
        this._saveDraftToStorage();
        rowsHost.innerHTML = this._renderMembersRowsHtml(this.formDraft.membersCovered);
        bindRowRemoves();
        const inputs = rowsHost.querySelectorAll('[data-member-name]');
        inputs[inputs.length - 1]?.focus();
      });
    }
  }

  _attachModalEvents(container) {
    const overlay = container.querySelector('#personalModalOverlay');
    const btnClose = container.querySelector('#btnModalClose');
    const btnCancel = container.querySelector('#btnModalCancel');

    if (btnClose) btnClose.addEventListener('click', () => this._closeModal());
    if (btnCancel) btnCancel.addEventListener('click', () => this._closeModal());
    if (overlay) {
      overlay.addEventListener('click', (e) => {
        if (e.target === overlay) this._closeModal();
      });
    }

    // Renew modal handling
    const formRenew = container.querySelector('#formRenewInsurance');
    if (formRenew) {
      formRenew.addEventListener('submit', async (e) => {
        e.preventDefault();
        this._clearAllInlineErrors(container);
        const newExpiry = container.querySelector('#renewNewExpiry')?.value;
        const newIssue = container.querySelector('#renewNewIssue')?.value;

        if (!newExpiry) {
          this._setInlineError(container, 'renewNewExpiry', 'Please choose a new expiry date.');
          container.querySelector('#renewNewExpiry')?.focus();
          return;
        }

        const btnSubmit = container.querySelector('#btnSubmitRenew');
        try {
          if (btnSubmit) {
            btnSubmit.disabled = true;
            btnSubmit.innerHTML = '<span class="personal-spinner" aria-hidden="true"></span><span>Renewing...</span>';
          }
          await renewInsuranceRecord(this.editingRecord._id, {
            newExpiryDate: newExpiry,
            newIssueDate: newIssue
          });
          this.app?.showToast?.('Saved', 'success');
          this._closeModal();
          await this.fetchRecords();
        } catch (err) {
          this.app?.showToast?.('Renewal failed: ' + (err.message || 'Error'), 'error');
          if (btnSubmit) {
            btnSubmit.disabled = false;
            btnSubmit.textContent = 'Confirm Renewal';
          }
        }
      });
      return;
    }

    // Health members dynamic list
    if (this.modalType === 'health') {
      this._attachHealthMemberEvents(container);
    }

    // Customer email notification toggle
    const chkNotifyCustomer = container.querySelector('#chkNotifyCustomer');
    const rowConsent = container.querySelector('#rowCustomerConsent');
    const labelEmail = container.querySelector('#labelEmail');
    const inputEmail = container.querySelector('#inputEmail');

    const updateCustomerConsentState = () => {
      if (!chkNotifyCustomer) return;
      const isChecked = chkNotifyCustomer.checked;
      if (rowConsent) rowConsent.style.display = isChecked ? 'flex' : 'none';
      if (labelEmail) labelEmail.classList.toggle('form-label-required', isChecked);
    };

    if (chkNotifyCustomer) {
      chkNotifyCustomer.addEventListener('change', updateCustomerConsentState);
    }

    if (inputEmail && chkNotifyCustomer) {
      inputEmail.addEventListener('input', () => {
        const val = inputEmail.value.trim();
        if (val && !chkNotifyCustomer.checked) {
          chkNotifyCustomer.checked = true;
          updateCustomerConsentState();
        }
      });
    }

    // Duplicate check on name + policy number
    const inputName = container.querySelector('#inputFullName');
    const inputPol = container.querySelector('#inputPolicyNumber');
    const warnBox = container.querySelector('#duplicateWarningBox');
    const warnText = container.querySelector('#duplicateWarningText');

    let debounceTimer = null;
    const triggerDuplicateCheck = () => {
      clearTimeout(debounceTimer);
      debounceTimer = setTimeout(async () => {
        const nameVal = inputName?.value.trim();
        const polVal = inputPol?.value.trim();
        if (nameVal && polVal) {
          try {
            const excludeId = this.editingRecord ? this.editingRecord._id : null;
            const res = await checkInsuranceDuplicate(nameVal, polVal, excludeId);
            if (res.isDuplicate && warnBox && warnText) {
              warnText.textContent = `A record for "${nameVal}" with policy number "${polVal}" already exists.`;
              warnBox.style.display = 'flex';
            } else if (warnBox) {
              warnBox.style.display = 'none';
            }
          } catch {}
        } else if (warnBox) {
          warnBox.style.display = 'none';
        }
      }, 400);
    };

    if (inputName) inputName.addEventListener('input', triggerDuplicateCheck);
    if (inputPol) inputPol.addEventListener('input', triggerDuplicateCheck);

    // Document Upload inside the form (no reload, keeps draft safe)
    const dropzone = container.querySelector('#docsUploadDropzone');
    const btnPickDocs = container.querySelector('#btnUploadDocPick');
    const fileInput = container.querySelector('#fileInputDocs');

    if (dropzone && fileInput) {
      const openFilePicker = (e) => {
        e.preventDefault();
        e.stopPropagation();
        if (this.isUploadingDoc) return;
        fileInput.click();
      };

      if (btnPickDocs) {
        btnPickDocs.addEventListener('click', openFilePicker);
      }

      dropzone.addEventListener('dragover', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropzone.classList.add('drag-over');
      });

      dropzone.addEventListener('dragleave', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropzone.classList.remove('drag-over');
      });

      dropzone.addEventListener('drop', (e) => {
        e.preventDefault();
        e.stopPropagation();
        dropzone.classList.remove('drag-over');
        if (!this.isUploadingDoc && e.dataTransfer.files && e.dataTransfer.files.length > 0) {
          this._handleSelectedFiles(Array.from(e.dataTransfer.files), container);
        }
      });

      fileInput.addEventListener('change', (e) => {
        e.stopPropagation();
        if (!this.isUploadingDoc && fileInput.files && fileInput.files.length > 0) {
          this._handleSelectedFiles(Array.from(fileInput.files), container);
          fileInput.value = '';
        }
      });
    }

    this._refreshPendingFilesDom(container);
    this._attachSavedDocDeleteEvents(container);

    // Form input/change draft sync + clear field error when edited
    const form = container.querySelector('#formPersonalInsurance');
    if (form) {
      const handleDraftSync = (e) => {
        const tgt = e.target;
        if (tgt && tgt.classList?.contains('is-invalid')) {
          tgt.classList.remove('is-invalid');
          const errIdMap = {
            inputFullName: 'fullName',
            inputIssueDate: 'issueDate',
            inputExpiryDate: 'expiryDate',
            inputOtherType: 'otherType',
            inputEmail: 'email'
          };
          const errKey = errIdMap[tgt.id];
          if (errKey) this._setInlineError(container, errKey, '');
        }
        this._syncDraftFromDom(container);
      };

      form.addEventListener('input', handleDraftSync);
      form.addEventListener('change', handleDraftSync);
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        await this._handleFormSubmit(container);
      });

      this._syncDraftFromDom(container);
    }
  }

  _setUploadBtnLoading(container, isLoading) {
    this.isUploadingDoc = isLoading;
    const btn = container?.querySelector('#btnUploadDocPick');
    if (!btn) return;
    btn.disabled = isLoading;
    if (isLoading) {
      btn.innerHTML = '<span class="personal-spinner personal-spinner-dark" aria-hidden="true"></span><span>Uploading...</span>';
    } else {
      btn.innerHTML = '<span>📎 Upload Document</span>';
    }
  }

  async _handleSelectedFiles(files, container = document.getElementById('app')) {
    this._syncDraftFromDom(container);

    const allowedExts = ['.pdf', '.jpg', '.jpeg', '.png'];
    const maxSizeBytes = 10 * 1024 * 1024;
    const validFiles = [];
    const existingCount = (this.editingRecord?.documents?.length || 0) + this.selectedFiles.length;

    for (const f of files) {
      const dotIdx = f.name.lastIndexOf('.');
      const ext = dotIdx >= 0 ? f.name.slice(dotIdx).toLowerCase() : '';
      if (!allowedExts.includes(ext)) {
        this.app?.showToast?.(`"${f.name}" invalid format (PDF, JPG, PNG only).`, 'warning');
        continue;
      }
      if (f.size > maxSizeBytes) {
        this.app?.showToast?.(`"${f.name}" exceeds 10 MB limit.`, 'warning');
        continue;
      }
      if (existingCount + validFiles.length >= 10) {
        this.app?.showToast?.('Maximum 10 documents allowed per record.', 'warning');
        break;
      }
      validFiles.push(f);
    }

    if (validFiles.length === 0) return;

    // In Edit mode: upload immediately to server with spinner while keeping unsaved form inputs safe
    if (this.modalMode === 'edit' && this.editingRecord?._id) {
      this._setUploadBtnLoading(container, true);
      try {
        let lastDocs = this.editingRecord.documents || [];
        for (const file of validFiles) {
          const fd = new FormData();
          fd.append('documents', file);
          const upRes = await uploadInsuranceDocuments(this.editingRecord._id, fd);
          if (Array.isArray(upRes?.documents)) {
            lastDocs = upRes.documents;
          }
        }
        this.editingRecord.documents = lastDocs;
        this._saveDraftToStorage();
        this._refreshSavedDocsDom(container);
        this._renderCardsOnly(container);
        this.app?.showToast?.('Document uploaded', 'success');
      } catch (err) {
        this.app?.showToast?.('Upload failed: ' + (err.message || 'Server error'), 'error');
      } finally {
        this._setUploadBtnLoading(container, false);
      }
      return;
    }

    // In Add mode: attach files immediately with spinner feedback, then upload after record creation
    this._setUploadBtnLoading(container, true);
    try {
      validFiles.forEach(f => this.selectedFiles.push(f));
      this._refreshPendingFilesDom(container);
      this.app?.showToast?.('Document uploaded', 'success');
    } finally {
      this._setUploadBtnLoading(container, false);
    }
  }

  async _handleFormSubmit(container) {
    if (this.isSubmitting) return;
    this._clearAllInlineErrors(container);
    this._syncDraftFromDom(container);

    const d = this.formDraft || {};
    const type = this.modalType || d.type || 'vehicle';
    const fullName = String(d.fullName || '').trim();
    const issueDate = String(d.issueDate || '').trim();
    const expiryDate = String(d.expiryDate || '').trim();
    const otherType = String(d.otherType || '').trim();
    const email = String(d.email || '').trim();
    const notifyCare = d.notifyCustomerCare !== false;
    const notifyCustomer = Boolean(d.notifyCustomer);
    const customerConsent = Boolean(d.customerConsent);

    let firstInvalidSelector = null;
    const failField = (key, msg, selector) => {
      this._setInlineError(container, key, msg);
      if (!firstInvalidSelector) firstInvalidSelector = selector;
    };

    if (type === 'other' && !otherType) {
      failField('otherType', 'Please enter the insurance type (e.g. Travel, Life, Home).', '#inputOtherType');
    }
    if (!fullName) {
      const label = type === 'vehicle' ? 'Owner name' : (type === 'health' ? 'Policyholder name' : 'Name');
      failField('fullName', `${label} is required.`, '#inputFullName');
    }
    if (!issueDate) {
      failField('issueDate', 'Start date is required.', '#inputIssueDate');
    }
    if (!expiryDate) {
      failField('expiryDate', 'Expiry date is required.', '#inputExpiryDate');
    } else if (issueDate && expiryDate <= issueDate) {
      failField('expiryDate', 'Expiry date must be after the start date.', '#inputExpiryDate');
    }

    if (notifyCustomer) {
      const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
      if (!email || !emailRegex.test(email)) {
        failField('email', 'Enter a valid email address to send customer reminders.', '#inputEmail');
      } else if (!customerConsent) {
        failField('customerConsent', 'Please confirm customer agreed to receive reminders.', '#chkCustomerConsent');
      }
    }

    if (firstInvalidSelector) {
      container.querySelector(firstInvalidSelector)?.focus();
      return;
    }

    const details = {
      premium: String(d.premium || '').trim()
    };
    if (type === 'vehicle') {
      details.vehicleType = d.vehicleType || 'Car';
      details.makeModel = String(d.makeModel || '').trim();
      details.vehicleYear = String(d.vehicleYear || '').trim();
    } else if (type === 'health') {
      details.dob = String(d.dob || '').trim();
      details.sumInsured = String(d.sumInsured || '').trim();
      details.membersCovered = (d.membersCovered || [])
        .map(m => ({ name: String(m.name || '').trim(), relation: String(m.relation || 'Family').trim() }))
        .filter(m => m.name !== '');
    } else {
      details.otherType = otherType;
    }

    const payload = {
      type,
      fullName,
      issueDate,
      expiryDate,
      policyNumber: String(d.policyNumber || '').trim(),
      vehicleNumber: type === 'vehicle' ? String(d.vehicleNumber || '').trim() : '',
      insurer: String(d.insurer || '').trim(),
      email,
      phone: String(d.phone || '').trim(),
      notes: String(d.notes || '').trim(),
      details,
      reminders: Array.isArray(d.reminders) ? d.reminders : this._createEmptyDraft(type).reminders,
      notifyCustomerCare: notifyCare,
      notifyCustomer,
      customerConsent
    };

    const btnSubmit = container.querySelector('#btnSubmitForm');
    this.isSubmitting = true;
    try {
      if (btnSubmit) {
        btnSubmit.disabled = true;
        btnSubmit.innerHTML = '<span class="personal-spinner" aria-hidden="true"></span><span>Saving...</span>';
      }

      let savedRecord = null;
      if (this.modalMode === 'edit' && this.editingRecord?._id) {
        const res = await updateInsuranceRecord(this.editingRecord._id, payload);
        savedRecord = res.record;
      } else {
        const res = await createInsuranceRecord(payload);
        savedRecord = res.record;
        if (res.warning) {
          this.app?.showToast?.(res.warning, 'info');
        }
      }

      if (this.selectedFiles.length > 0 && savedRecord && savedRecord._id) {
        for (const file of this.selectedFiles) {
          const formData = new FormData();
          formData.append('documents', file);
          await uploadInsuranceDocuments(savedRecord._id, formData);
        }
      }

      this.app?.showToast?.('Saved', 'success');
      this._closeModal();
      await this.fetchRecords();
    } catch (err) {
      console.error('[PersonalView] Error saving record:', err);
      this.app?.showToast?.('Error saving: ' + (err.message || 'Server error'), 'error');
      this.isSubmitting = false;
      if (btnSubmit) {
        btnSubmit.disabled = false;
        btnSubmit.innerHTML = '<span>Save</span>';
      }
    }
  }

  /* ─────────────────────────────────────────────────────────────────────────
   * ACTION HANDLERS
   * ───────────────────────────────────────────────────────────────────────── */

  openAddModal(type = 'vehicle') {
    this.isAddMenuOpen = false;
    this.isModalOpen = true;
    this.modalMode = 'add';
    this.modalType = INSURANCE_META[type] ? type : 'vehicle';
    this.editingRecord = null;
    this.selectedFiles = [];
    this.duplicateWarning = null;
    this.fieldErrors = {};
    this.formDraft = this._createEmptyDraft(this.modalType);
    this._saveDraftToStorage();
    this.renderView();
  }

  openEditModal(record) {
    this.isAddMenuOpen = false;
    this.isModalOpen = true;
    this.modalMode = 'edit';
    this.modalType = INSURANCE_META[record.type] ? record.type : 'other';
    this.editingRecord = record;
    this.selectedFiles = [];
    this.duplicateWarning = null;
    this.fieldErrors = {};
    this.formDraft = this._draftFromRecord(record);
    this._saveDraftToStorage();
    this.renderView();
  }

  openRenewModal(record) {
    this.isAddMenuOpen = false;
    this.isModalOpen = true;
    this.modalMode = 'renew';
    this.editingRecord = record;
    this.fieldErrors = {};
    this.renderView();
  }

  async handleDelete(record) {
    const confirmed = await showConfirmModal(
      'Delete Insurance Entry',
      `Are you sure you want to delete "${this._escape(record.fullName)}"? This cannot be undone.`,
      'Delete',
      'Cancel',
      true
    );
    if (!confirmed) return;

    try {
      await deleteInsuranceRecord(record._id);
      this.app?.showToast?.('Deleted', 'success');
      await this.fetchRecords();
    } catch (err) {
      this.app?.showToast?.('Failed to delete: ' + err.message, 'error');
    }
  }

  async handleSendReminderNow(record, btnEl) {
    if (btnEl) {
      btnEl.disabled = true;
      btnEl.innerHTML = '<span class="personal-spinner personal-spinner-dark" aria-hidden="true"></span><span>Sending...</span>';
    }

    try {
      const res = await sendInsuranceReminderNow(record._id);
      const msg = res.customerSent
        ? 'Reminder sent to customer care & customer'
        : 'Reminder sent to customer care';
      this.app?.showToast?.(msg, 'success');
      await this.fetchRecords();
    } catch (err) {
      this.app?.showToast?.('Failed to send reminder: ' + err.message, 'error');
    } finally {
      if (btnEl) {
        btnEl.disabled = false;
        btnEl.innerHTML = '🔔 Remind';
      }
    }
  }
}
