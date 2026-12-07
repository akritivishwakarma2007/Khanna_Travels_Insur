/**
 * Khanna Travels — Issued Policies View
 * Allows agents and admins to search, review, filter, paginate, export, and print issued policies.
 * Phase D2 (Filters, Sorting, Pagination) & Phase F1 (A4 Print / Save as PDF).
 */
import { getIssuedPolicies, getPolicyDetails, getExportPoliciesUrl } from '../api.js';

export class IssuedPoliciesView {
  constructor(app) {
    this.app = app;
    this.policies = [];
    this.loading = false;
    this.error = null;

    // Filters & Pagination State (D2)
    this.searchQuery = '';
    this.insurerFilter = '';
    this.fromDate = '';
    this.toDate = '';

    this.page = 1;
    this.limit = 20;
    this.total = 0;

    // Sorting State (D2)
    this.sort = 'issued_at';
    this.order = 'DESC';

    this.activePolicyModal = null;
  }

  async render() {
    const isAdmin = Boolean(this.app?.isAdmin || localStorage.getItem('kt_admin_token'));

    return `
      <div class="issued-policies-page container">
        <div class="policies-header">
          <div class="ph-left">
            <h1 class="page-title">Issued Policy Records</h1>
            <p class="page-subtitle">Search, filter, inspect, and export official policies issued through Khanna Travels.</p>
          </div>
          <div class="ph-right" style="display:flex; gap:10px; align-items:center;">
            ${isAdmin ? `
              <button type="button" class="btn-export-csv" id="btnExportPoliciesCsv" title="Export filtered policies to Excel-ready CSV">
                <span>📥</span>
                <span>Export CSV</span>
              </button>
            ` : ''}
            <button type="button" class="btn-secondary btn-sm" id="btnRefreshPolicies">
              🔄 Refresh
            </button>
          </div>
        </div>

        <!-- Filter & Search Toolbar (D2) -->
        <div class="policies-filters-card" role="search" aria-label="Policy filters">
          <div class="filter-group" style="flex: 1; min-width: 240px;">
            <label class="filter-label" for="inputPolicySearch">Search:</label>
            <div class="search-input-wrap" style="width: 100%;">
              <span class="search-icon">🔍</span>
              <input
                type="text"
                id="inputPolicySearch"
                class="search-input"
                placeholder="Policy #, name, passport, phone..."
                value="${this._esc(this.searchQuery)}"
              />
              ${this.searchQuery ? `
                <button type="button" class="btn-clear-search" id="btnClearPolicySearch" title="Clear search">✕</button>
              ` : ''}
            </div>
          </div>

          <div class="filter-group">
            <label class="filter-label" for="selectFilterInsurer">Insurer:</label>
            <select id="selectFilterInsurer" class="filter-select">
              <option value="">All Insurers</option>
              <option value="Care" ${this.insurerFilter === 'Care' ? 'selected' : ''}>Care Health</option>
              <option value="HDFC" ${this.insurerFilter === 'HDFC' ? 'selected' : ''}>HDFC ERGO</option>
              <option value="Star" ${this.insurerFilter === 'Star' ? 'selected' : ''}>Star Health</option>
              <option value="TATA" ${this.insurerFilter === 'TATA' ? 'selected' : ''}>TATA AIG</option>
              <option value="Niva" ${this.insurerFilter === 'Niva' ? 'selected' : ''}>Niva Bupa</option>
              <option value="Reliance" ${this.insurerFilter === 'Reliance' ? 'selected' : ''}>Reliance General</option>
              <option value="Asego" ${this.insurerFilter === 'Asego' ? 'selected' : ''}>Asego Travel</option>
            </select>
          </div>

          <div class="filter-group">
            <label class="filter-label" for="inputFilterFrom">From:</label>
            <input type="date" id="inputFilterFrom" class="filter-input" value="${this._esc(this.fromDate)}" />
          </div>

          <div class="filter-group">
            <label class="filter-label" for="inputFilterTo">To:</label>
            <input type="date" id="inputFilterTo" class="filter-input" value="${this._esc(this.toDate)}" />
          </div>

          <div class="filter-group" style="margin-left: auto; gap: 8px;">
            <button type="button" class="btn-filter-apply" id="btnFilterApply">
              <span>Filter</span>
            </button>
            <button type="button" class="btn-filter-reset" id="btnFilterReset" title="Reset all filters">
              Reset
            </button>
          </div>
        </div>

        <!-- Policies Content List -->
        <div class="policies-content-area" id="policiesContentArea">
          ${this._renderContent()}
        </div>

        <!-- Details Modal (Includes F1 Print Button) -->
        <div class="policy-modal-overlay ${this.activePolicyModal ? 'active' : ''}" id="policyDetailsModal">
          ${this.activePolicyModal ? this._renderPolicyModal(this.activePolicyModal) : ''}
        </div>
      </div>
    `;
  }

  _renderContent() {
    if (this.loading) {
      return `
        <div class="policies-loading-state">
          <div class="spinner"></div>
          <p>Loading issued policies...</p>
        </div>
      `;
    }

    if (this.error) {
      return `
        <div class="policies-error-state">
          <p>⚠️ ${this._esc(this.error)}</p>
          <button type="button" class="btn-primary btn-sm" id="btnRetryLoadPolicies">Try again</button>
        </div>
      `;
    }

    if (!this.policies || this.policies.length === 0) {
      const hasActiveFilters = Boolean(this.searchQuery || this.insurerFilter || this.fromDate || this.toDate);
      return `
        <div class="policies-empty-card">
          <div class="empty-icon">📋</div>
          <h3>No issued policies found</h3>
          <p>${hasActiveFilters ? 'No policies matched your search and filter criteria.' : 'Policies issued by your agency will appear here for long-term record keeping.'}</p>
          ${hasActiveFilters ? `
            <button type="button" class="btn-secondary btn-sm" id="btnResetPolicySearch">Reset filters</button>
          ` : `
            <a href="#issue-policy" class="btn-primary btn-sm" style="display:inline-block; margin-top:12px;">Issue a policy now</a>
          `}
        </div>
      `;
    }

    const sortIndicator = (col) => {
      if (this.sort !== col) return '<span class="sort-icon">↕</span>';
      return `<span class="sort-icon sort-active">${this.order === 'ASC' ? '▲' : '▼'}</span>`;
    };

    return `
      <div class="policies-table-card">
        <table class="policies-table">
          <thead>
            <tr>
              <th class="sortable ${this.sort === 'policy_number' ? 'sort-active' : ''}" data-sort="policy_number">
                Policy Number ${sortIndicator('policy_number')}
              </th>
              <th class="sortable ${this.sort === 'primary_name' ? 'sort-active' : ''}" data-sort="primary_name">
                Customer / Traveller ${sortIndicator('primary_name')}
              </th>
              <th>Passport No.</th>
              <th>Plan &amp; Insurer</th>
              <th>Destination &amp; Dates</th>
              <th class="sortable ${this.sort === 'premium' ? 'sort-active' : ''}" data-sort="premium">
                Premium ${sortIndicator('premium')}
              </th>
              <th class="sortable ${this.sort === 'issued_at' ? 'sort-active' : ''}" data-sort="issued_at">
                Issued At ${sortIndicator('issued_at')}
              </th>
              <th style="text-align:right;">Actions</th>
            </tr>
          </thead>
          <tbody>
            ${this.policies.map(p => this._renderPolicyRow(p)).join('')}
          </tbody>
        </table>

        <!-- Pagination Bar (D2) -->
        ${this._renderPaginationBar()}
      </div>
    `;
  }

  _renderPolicyRow(p) {
    const qd = p.quoteDetails || {};
    const ts = p.travellerSummary || {};
    const primaryName = ts.primaryName || p.customerName || 'Traveller';
    const passNo = ts.passportNumber || p.passportNumber || '—';
    const dates = `${qd.travelStart || '—'} to ${qd.travelEnd || '—'}`;
    const issuedFormatted = p.issuedAt ? new Date(p.issuedAt).toLocaleDateString('en-IN', {
      day: '2-digit',
      month: 'short',
      year: 'numeric'
    }) : '—';

    return `
      <tr class="policy-table-row" data-policy-number="${this._esc(p.policyNumber)}">
        <td>
          <span class="policy-number-badge font-mono">${this._esc(p.policyNumber)}</span>
          ${qd.isGroup ? `<span class="policy-group-badge">Group (${ts.count || 1})</span>` : ''}
        </td>
        <td>
          <div class="cell-primary-name">${this._esc(primaryName)}</div>
          ${p.contact?.mobile ? `<div class="cell-sub-text">📞 ${this._esc(p.contact.mobile)}</div>` : ''}
        </td>
        <td>
          <span class="font-mono">${this._esc(passNo)}</span>
        </td>
        <td>
          <div class="cell-plan-name">${this._esc(qd.plan || 'Standard')}</div>
          <div class="cell-sub-text">${this._esc(qd.insurer || 'Insurer')}</div>
        </td>
        <td>
          <div>${this._esc(qd.destination || 'Worldwide')}</div>
          <div class="cell-sub-text font-mono">${this._esc(dates)}</div>
        </td>
        <td>
          <span class="policy-premium-text">₹${Number(qd.premium || 0).toLocaleString('en-IN')}</span>
        </td>
        <td>
          <span class="cell-sub-text">${this._esc(issuedFormatted)}</span>
        </td>
        <td style="text-align:right;">
          <div class="policy-actions-wrap">
            <button type="button" class="btn-view-policy-details" data-policy-number="${this._esc(p.policyNumber)}">
              View
            </button>
            ${p.documentUrl ? `
              <a href="${this._esc(p.documentUrl)}" target="_blank" rel="noopener" class="btn-open-doc" title="Open policy PDF document">
                PDF ↗
              </a>
            ` : ''}
          </div>
        </td>
      </tr>
    `;
  }

  _renderPaginationBar() {
    const totalPages = Math.max(1, Math.ceil(this.total / this.limit));
    const startItem = this.total === 0 ? 0 : (this.page - 1) * this.limit + 1;
    const endItem = Math.min(this.page * this.limit, this.total);

    return `
      <div class="policies-pagination-bar" role="navigation" aria-label="Pagination">
        <div class="pagination-info">
          Showing <strong>${startItem}–${endItem}</strong> of <strong>${this.total}</strong> policies
        </div>

        <div class="pagination-controls">
          <label style="font-size:12px; margin-right:4px;" for="selectPageLimit">Per page:</label>
          <select id="selectPageLimit" class="filter-select" style="padding:2px 6px; font-size:12px; margin-right:12px;">
            <option value="10" ${this.limit === 10 ? 'selected' : ''}>10</option>
            <option value="20" ${this.limit === 20 ? 'selected' : ''}>20</option>
            <option value="50" ${this.limit === 50 ? 'selected' : ''}>50</option>
            <option value="100" ${this.limit === 100 ? 'selected' : ''}>100</option>
          </select>

          <button type="button" class="btn-page" id="btnPagePrev" ${this.page <= 1 ? 'disabled' : ''} aria-label="Previous page">
            ← Prev
          </button>
          <span style="font-weight:600; padding: 0 4px;">Page ${this.page} of ${totalPages}</span>
          <button type="button" class="btn-page" id="btnPageNext" ${this.page >= totalPages ? 'disabled' : ''} aria-label="Next page">
            Next →
          </button>
        </div>
      </div>
    `;
  }

  _renderPolicyModal(p) {
    const qd = p.quoteDetails || {};
    const travs = p.travellers || [];
    const contact = p.contact || {};
    const addr = p.address || {};
    const prop = p.proposer || {};
    const nom = p.nominee || {};

    const fullAddr = [addr.addressLine, addr.city, addr.state, addr.pinCode, addr.country]
      .filter(Boolean)
      .join(', ');

    return `
      <div class="policy-modal-card" role="dialog" aria-labelledby="modalPolicyTitle" aria-modal="true">
        <div class="pm-header">
          <div>
            <h2 id="modalPolicyTitle" class="pm-title">Policy Certificate: ${this._esc(p.policyNumber)}</h2>
            <div class="pm-sub">
              Issued on ${new Date(p.issuedAt).toLocaleString('en-IN')} · Agent ID: <span class="font-mono">${this._esc(p.agentId)}</span>
            </div>
          </div>
          <div style="display:flex; gap:10px; align-items:center;">
            <button type="button" class="btn-print-policy" id="btnPrintPolicyDoc" title="Print this policy document or save as PDF">
              <span>🖨️</span>
              <span>Print / Save as PDF</span>
            </button>
            <button type="button" class="btn-close-modal" id="btnClosePolicyModal" aria-label="Close modal">✕</button>
          </div>
        </div>

        <div class="pm-body">
          <!-- 1. Plan & Premium Summary -->
          <div class="pm-section">
            <h3 class="pm-sec-title">🛡️ Plan &amp; Coverage</h3>
            <div class="pm-grid-3col">
              <div class="pm-field"><span class="pm-label">Plan</span><span class="pm-val font-medium">${this._esc(qd.plan)}</span></div>
              <div class="pm-field"><span class="pm-label">Insurer</span><span class="pm-val">${this._esc(qd.insurer)}</span></div>
              <div class="pm-field"><span class="pm-label">Sum Insured</span><span class="pm-val font-medium">$${Number(qd.coverage || 50000).toLocaleString()}</span></div>
              <div class="pm-field"><span class="pm-label">Total Premium</span><span class="pm-val highlight-val">₹${Number(qd.premium || 0).toLocaleString('en-IN')}</span></div>
              <div class="pm-field"><span class="pm-label">Destination</span><span class="pm-val">${this._esc(qd.destination)}</span></div>
              <div class="pm-field"><span class="pm-label">Travel Period</span><span class="pm-val font-mono">${this._esc(qd.travelStart)} to ${this._esc(qd.travelEnd)}</span></div>
            </div>
          </div>

          <!-- 2. Verified Traveller Details -->
          <div class="pm-section">
            <h3 class="pm-sec-title">👤 Verified Insured Traveller(s)</h3>
            <div class="travellers-list-wrap">
              ${travs.map((t, idx) => `
                <div class="traveller-card-item">
                  <div class="t-item-head">
                    <span class="t-badge">Traveller #${idx + 1}</span>
                    <strong>${this._esc(t.fullName || `${t.givenNames || ''} ${t.surname || ''}`.trim())}</strong>
                  </div>
                  <div class="pm-grid-3col" style="margin-top:6px;">
                    <div class="pm-field"><span class="pm-label">Passport No</span><span class="pm-val font-mono">${this._esc(t.passportNumber)}</span></div>
                    <div class="pm-field"><span class="pm-label">DOB</span><span class="pm-val">${this._esc(t.dob)}</span></div>
                    <div class="pm-field"><span class="pm-label">Gender / Nationality</span><span class="pm-val">${this._esc(t.sex || '—')} · ${this._esc(t.nationality || 'IND')}</span></div>
                    <div class="pm-field"><span class="pm-label">Expiry Date</span><span class="pm-val font-mono">${this._esc(t.expiryDate || '—')}</span></div>
                    <div class="pm-field"><span class="pm-label">Place of Birth</span><span class="pm-val">${this._esc(t.placeOfBirth || '—')}</span></div>
                    <div class="pm-field"><span class="pm-label">Place of Issue</span><span class="pm-val">${this._esc(t.placeOfIssue || '—')}</span></div>
                  </div>
                </div>
              `).join('')}
            </div>
          </div>

          <!-- 3. Contact & Address -->
          <div class="pm-section">
            <h3 class="pm-sec-title">📍 Contact &amp; Residential Address</h3>
            <div class="pm-grid-2col">
              <div class="pm-field"><span class="pm-label">Email</span><span class="pm-val">${this._esc(contact.email || '—')}</span></div>
              <div class="pm-field"><span class="pm-label">Mobile</span><span class="pm-val font-mono">${this._esc(contact.mobile || '—')}</span></div>
              <div class="pm-field form-group-full"><span class="pm-label">Address</span><span class="pm-val">${this._esc(fullAddr || '—')}</span></div>
            </div>
          </div>

          <!-- 4. Proposer & Nominee -->
          <div class="pm-section">
            <h3 class="pm-sec-title">🤝 Proposer &amp; Nominee</h3>
            <div class="pm-grid-2col">
              ${prop && prop.name ? `
                <div class="pm-field"><span class="pm-label">Proposer (Parent/Guardian)</span><span class="pm-val">${this._esc(prop.name)} (${this._esc(prop.relationship || 'Guardian')}) · Passport: ${this._esc(prop.passportNumber || '—')}</span></div>
              ` : `
                <div class="pm-field"><span class="pm-label">Proposer</span><span class="pm-val">Traveller is self-proposer (Adult)</span></div>
              `}
              <div class="pm-field"><span class="pm-label">Nominee</span><span class="pm-val">${this._esc(nom.name || '—')} (${this._esc(nom.relationship || '—')})</span></div>
            </div>
          </div>

          ${p.overrides && p.overrides.length > 0 ? `
            <div class="pm-section">
              <h3 class="pm-sec-title">⚠️ Recorded Verification Overrides</h3>
              <ul class="overrides-audit-list">
                ${p.overrides.map(o => `
                  <li>
                    <strong>${this._esc(o.field)}</strong>: Quote Value: <em>${this._esc(o.quoteValue)}</em> → Passport Value: <em>${this._esc(o.passportValue)}</em> (Confirmed by ${this._esc(o.confirmedBy || 'Agent')})
                  </li>
                `).join('')}
              </ul>
            </div>
          ` : ''}
        </div>

        <div class="pm-footer">
          <button type="button" class="btn-print-policy" id="btnPrintPolicyDocBottom">
            <span>🖨️ Print / Save as PDF</span>
          </button>
          <button type="button" class="btn-secondary" id="btnClosePolicyModalBottom">Close</button>
          ${p.documentUrl ? `
            <a href="${this._esc(p.documentUrl)}" target="_blank" rel="noopener" class="btn-primary" style="display:inline-flex; align-items:center; gap:6px;">
              <span>📄 Open Official Policy PDF</span>
              <span>↗</span>
            </a>
          ` : ''}
        </div>
      </div>
    `;
  }

  async afterRender() {
    this._attachEventListeners();
    await this.loadPolicies();
  }

  async loadPolicies() {
    this.loading = true;
    this.error = null;
    this._updateContentArea();

    try {
      const res = await getIssuedPolicies({
        page: this.page,
        limit: this.limit,
        sort: this.sort,
        order: this.order,
        search: this.searchQuery,
        insurer: this.insurerFilter,
        from: this.fromDate,
        to: this.toDate
      });

      if (Array.isArray(res)) {
        this.policies = res;
        this.total = res.length;
      } else if (res && Array.isArray(res.items)) {
        this.policies = res.items;
        this.total = Number(res.total) || 0;
        this.page = Number(res.page) || 1;
        this.limit = Number(res.limit) || 20;
      } else if (res && res.policies) {
        this.policies = res.policies;
        this.total = res.policies.length;
      } else {
        this.policies = [];
        this.total = 0;
      }
    } catch (err) {
      this.error = err.message || 'Failed to fetch issued policies';
    } finally {
      this.loading = false;
      this._updateContentArea();
    }
  }

  _updateContentArea() {
    const area = document.getElementById('policiesContentArea');
    if (area) {
      area.innerHTML = this._renderContent();
    }
  }

  _attachEventListeners() {
    const searchInput = document.getElementById('inputPolicySearch');
    if (searchInput) {
      let debounceTimer = null;
      searchInput.addEventListener('input', (e) => {
        clearTimeout(debounceTimer);
        this.searchQuery = e.target.value;
        debounceTimer = setTimeout(() => {
          this.page = 1;
          this.loadPolicies();
        }, 350);
      });
    }

    const btnClear = document.getElementById('btnClearPolicySearch');
    if (btnClear) {
      btnClear.addEventListener('click', () => {
        this.searchQuery = '';
        const inp = document.getElementById('inputPolicySearch');
        if (inp) inp.value = '';
        this.page = 1;
        this.loadPolicies();
      });
    }

    const btnApply = document.getElementById('btnFilterApply');
    if (btnApply) {
      btnApply.addEventListener('click', () => {
        const inpFrom = document.getElementById('inputFilterFrom');
        const inpTo = document.getElementById('inputFilterTo');
        const selIns = document.getElementById('selectFilterInsurer');
        this.fromDate = inpFrom?.value || '';
        this.toDate = inpTo?.value || '';
        this.insurerFilter = selIns?.value || '';
        this.page = 1;
        this.loadPolicies();
      });
    }

    const btnReset = document.getElementById('btnFilterReset');
    if (btnReset) {
      btnReset.addEventListener('click', () => {
        this.searchQuery = '';
        this.insurerFilter = '';
        this.fromDate = '';
        this.toDate = '';
        this.page = 1;
        const inpSearch = document.getElementById('inputPolicySearch');
        const inpFrom = document.getElementById('inputFilterFrom');
        const inpTo = document.getElementById('inputFilterTo');
        const selIns = document.getElementById('selectFilterInsurer');
        if (inpSearch) inpSearch.value = '';
        if (inpFrom) inpFrom.value = '';
        if (inpTo) inpTo.value = '';
        if (selIns) selIns.value = '';
        this.loadPolicies();
      });
    }

    const btnExport = document.getElementById('btnExportPoliciesCsv');
    if (btnExport) {
      btnExport.addEventListener('click', () => {
        const url = getExportPoliciesUrl({
          search: this.searchQuery,
          insurer: this.insurerFilter,
          from: this.fromDate,
          to: this.toDate
        });
        window.open(url, '_blank');
      });
    }

    const btnRefresh = document.getElementById('btnRefreshPolicies');
    if (btnRefresh) {
      btnRefresh.addEventListener('click', () => {
        this.loadPolicies();
      });
    }

    const container = document.querySelector('.issued-policies-page');
    if (container) {
      container.addEventListener('click', async (e) => {
        // Sort header clicked (D2)
        const sortHeader = e.target.closest('th.sortable');
        if (sortHeader) {
          const col = sortHeader.dataset.sort;
          if (col) {
            if (this.sort === col) {
              this.order = this.order === 'ASC' ? 'DESC' : 'ASC';
            } else {
              this.sort = col;
              this.order = 'DESC';
            }
            this.page = 1;
            await this.loadPolicies();
            return;
          }
        }

        // Pagination buttons (D2)
        if (e.target.closest('#btnPagePrev')) {
          if (this.page > 1) {
            this.page--;
            await this.loadPolicies();
          }
          return;
        }

        if (e.target.closest('#btnPageNext')) {
          const totalPages = Math.ceil(this.total / this.limit);
          if (this.page < totalPages) {
            this.page++;
            await this.loadPolicies();
          }
          return;
        }

        // View policy details
        const btnView = e.target.closest('[data-policy-number]');
        if (btnView && (btnView.classList.contains('btn-view-policy-details') || btnView.classList.contains('policy-table-row'))) {
          const polNum = btnView.dataset.policyNumber;
          await this._openPolicyModal(polNum);
          return;
        }

        // Print policy document (F1)
        if (e.target.closest('#btnPrintPolicyDoc') || e.target.closest('#btnPrintPolicyDocBottom')) {
          window.print();
          return;
        }

        // Modal close
        if (e.target.closest('#btnClosePolicyModal') || e.target.closest('#btnClosePolicyModalBottom') || e.target.id === 'policyDetailsModal') {
          this._closePolicyModal();
        }

        if (e.target.closest('#btnRetryLoadPolicies') || e.target.closest('#btnResetPolicySearch')) {
          this.searchQuery = '';
          this.insurerFilter = '';
          this.fromDate = '';
          this.toDate = '';
          this.page = 1;
          await this.loadPolicies();
        }
      });

      container.addEventListener('change', async (e) => {
        if (e.target.id === 'selectPageLimit') {
          this.limit = parseInt(e.target.value, 10) || 20;
          this.page = 1;
          await this.loadPolicies();
        }
      });
    }
  }

  async _openPolicyModal(policyNumber) {
    try {
      this.app?.showToast?.('Loading policy details...', 'info');
      const res = await getPolicyDetails(policyNumber);
      if (res && res.success) {
        this.activePolicyModal = res.policy;
        const modal = document.getElementById('policyDetailsModal');
        if (modal) {
          modal.innerHTML = this._renderPolicyModal(this.activePolicyModal);
          modal.classList.add('active');
        }
      }
    } catch (err) {
      this.app?.showToast?.('Could not load policy details: ' + err.message, 'error');
    }
  }

  _closePolicyModal() {
    this.activePolicyModal = null;
    const modal = document.getElementById('policyDetailsModal');
    if (modal) {
      modal.classList.remove('active');
      modal.innerHTML = '';
    }
  }

  _esc(str) {
    if (str === null || str === undefined) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }
}
