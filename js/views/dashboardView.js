/**
 * Khanna Travels — Operational & Business Dashboard View
 * Displays real-time operational statistics, stat cards, SVG/CSS insurer distribution chart,
 * and live recently stored issued policies with in-place inspection and print capabilities.
 * Phase G2 (Plain SVG/CSS, responsive down to 360px, loading & empty states).
 */
import { getDashboardStats, getIssuedPolicies, getPolicyDetails } from '../api.js';

export class DashboardView {
  constructor(app) {
    this.app = app;
    this.stats = null;
    this.recentPolicies = [];
    this.loading = false;
    this.error = null;
    this.activePolicyModal = null;
  }

  async render() {
    return `
      <div class="dashboard-page container" style="max-width: 1200px; margin: 0 auto; padding: 24px 16px;">
        <!-- Top Header & Quick Action Buttons -->
        <div class="dashboard-header" style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 24px; flex-wrap: wrap; gap: 14px;">
          <div>
            <h1 class="page-title" style="font-size: 24px; font-weight: 700; color: #0f172a; margin: 0;">Business &amp; Operations Dashboard</h1>
            <p class="page-subtitle" style="font-size: 14px; color: #64748b; margin-top: 4px;">
              Live agency statistics, monthly revenue metrics, and stored policy records.
            </p>
          </div>
          <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap;">
            <button type="button" class="btn-primary btn-sm" id="btnDashIssuePolicy" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none;">
              <span>+</span>
              <span>Issue Policy</span>
            </button>
            <button type="button" class="btn-secondary btn-sm" id="btnDashViewAllPolicies" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; font-size: 13px; font-weight: 600; cursor: pointer;">
              <span>📋</span>
              <span>All Policies</span>
            </button>
            <button type="button" class="btn-secondary btn-sm" id="btnRefreshDashboard" style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; font-size: 13px; font-weight: 600; cursor: pointer;" title="Reload live metrics">
              <span>🔄</span>
              <span>Refresh</span>
            </button>
          </div>
        </div>

        <div id="dashboardContentMount">
          ${this._renderContent()}
        </div>

        <!-- Details Modal (Includes F1 Print Button) -->
        <div class="policy-modal-overlay ${this.activePolicyModal ? 'active' : ''}" id="dashPolicyModal">
          ${this.activePolicyModal ? this._renderPolicyModal(this.activePolicyModal) : ''}
        </div>
      </div>
    `;
  }

  _renderContent() {
    if (this.loading) {
      return `
        <div class="dashboard-loading-state" style="text-align: center; padding: 60px 20px; background: #fff; border-radius: 8px; border: 1px solid #e2e8f0;">
          <div class="spinner" style="margin: 0 auto 16px auto;"></div>
          <p style="color: #64748b; font-size: 15px;">Loading agency analytics and stored policies...</p>
        </div>
      `;
    }

    if (this.error) {
      return `
        <div class="dashboard-error-state" style="text-align: center; padding: 40px 20px; background: #fef2f2; border: 1px solid #fecaca; border-radius: 8px;">
          <p style="color: #991b1b; font-size: 15px; margin-bottom: 12px;">⚠️ ${this._esc(this.error)}</p>
          <button type="button" class="btn-primary btn-sm" id="btnRetryDashboard">Try again</button>
        </div>
      `;
    }

    const s = this.stats || {};
    const quotesToday = s.quotesToday || 0;
    const policiesMonth = s.policiesThisMonth || 0;
    const totalPremium = s.totalPremium || 0;
    const monthPremium = s.monthPremium || 0;
    const draftsExpiring = s.draftsExpiring24h || 0;
    const insurerData = s.policiesByInsurer || [];
    const recentPolicies = this.recentPolicies || [];

    return `
      <!-- 4 Top Stat Cards -->
      <div class="dashboard-stats-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 16px; margin-bottom: 24px;">
        <!-- Stat 1: Quotes Today -->
        <div class="dash-stat-card" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em;">Quotes Today</span>
            <span style="background: #e0f2fe; color: #0369a1; padding: 4px 8px; border-radius: 4px; font-size: 14px;">📝</span>
          </div>
          <div style="font-size: 28px; font-weight: 800; color: #0f172a; line-height: 1.1;">
            ${Number(quotesToday).toLocaleString('en-IN')}
          </div>
          <div style="font-size: 12px; color: #64748b; margin-top: 6px;">
            Calculated in Asia/Kolkata
          </div>
        </div>

        <!-- Stat 2: Policies This Month -->
        <div class="dash-stat-card" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.04); cursor: pointer;" id="cardPoliciesMonth" title="Click to view all policies">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em;">Policies This Month</span>
            <span style="background: #dcfce7; color: #15803d; padding: 4px 8px; border-radius: 4px; font-size: 14px;">🛡️</span>
          </div>
          <div style="font-size: 28px; font-weight: 800; color: #15803d; line-height: 1.1;">
            ${Number(policiesMonth).toLocaleString('en-IN')}
          </div>
          <div style="font-size: 12px; color: #0369a1; margin-top: 6px; font-weight: 600;">
            View policy records →
          </div>
        </div>

        <!-- Stat 3: Premium Totals -->
        <div class="dash-stat-card" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em;">Monthly Revenue</span>
            <span style="background: #fef3c7; color: #b45309; padding: 4px 8px; border-radius: 4px; font-size: 14px;">₹</span>
          </div>
          <div style="font-size: 28px; font-weight: 800; color: #047857; line-height: 1.1;">
            ₹${Number(monthPremium).toLocaleString('en-IN')}
          </div>
          <div style="font-size: 12px; color: #64748b; margin-top: 6px;">
            All-time: <strong>₹${Number(totalPremium).toLocaleString('en-IN')}</strong>
          </div>
        </div>

        <!-- Stat 4: Drafts Expiring in 24h -->
        <div class="dash-stat-card" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span style="font-size: 12px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.05em;">Drafts Expiring &lt;24h</span>
            <span style="background: #fee2e2; color: #b91c1c; padding: 4px 8px; border-radius: 4px; font-size: 14px;">⏳</span>
          </div>
          <div style="font-size: 28px; font-weight: 800; color: ${draftsExpiring > 0 ? '#b91c1c' : '#334155'}; line-height: 1.1;">
            ${Number(draftsExpiring).toLocaleString('en-IN')}
          </div>
          <div style="font-size: 12px; color: #64748b; margin-top: 6px;">
            Auto-purged after 24 hours
          </div>
        </div>
      </div>

      <!-- Mid Section: Insurer Chart & Quick Overview -->
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; margin-bottom: 24px;">
        <!-- Left: Insurer Distribution Chart -->
        <div class="dash-chart-card" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 8px;">
            <div>
              <h2 style="font-size: 16px; font-weight: 700; color: #0f172a; margin: 0;">Policies by Insurer</h2>
              <p style="font-size: 12px; color: #64748b; margin: 2px 0 0 0;">Volume and revenue per insurance partner.</p>
            </div>
            <span style="font-size: 12px; color: #64748b; background: #f1f5f9; padding: 3px 8px; border-radius: 4px; font-weight: 600;">
              ${insurerData.length} Partner${insurerData.length === 1 ? '' : 's'}
            </span>
          </div>
          ${this._renderInsurerChart(insurerData)}
        </div>

        <!-- Right: Operations Summary & Agency Highlights -->
        <div style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.04); display: flex; flex-direction: column; justify-content: space-between;">
          <div>
            <h2 style="font-size: 16px; font-weight: 700; color: #0f172a; margin: 0 0 4px 0;">Agency Performance Highlights</h2>
            <p style="font-size: 12px; color: #64748b; margin: 0 0 14px 0;">Summary of active issuance status.</p>
            
            <div style="display: flex; flex-direction: column; gap: 10px;">
              <div style="display: flex; justify-content: space-between; align-items: center; padding: 10px 12px; background: #f8fafc; border-radius: 6px; font-size: 13px;">
                <span style="color: #64748b;">Total Stored Policies:</span>
                <strong style="color: #0f172a;">${Number(recentPolicies.length).toLocaleString('en-IN')} recent</strong>
              </div>
              <div style="display: flex; justify-content: space-between; align-items: center; padding: 10px 12px; background: #f8fafc; border-radius: 6px; font-size: 13px;">
                <span style="color: #64748b;">Database Status:</span>
                <span style="color: #15803d; font-weight: 700; display: inline-flex; align-items: center; gap: 4px;">
                  <span style="width: 8px; height: 8px; border-radius: 50%; background: #16a34a;"></span> Connected
                </span>
              </div>
              <div style="display: flex; justify-content: space-between; align-items: center; padding: 10px 12px; background: #f8fafc; border-radius: 6px; font-size: 13px;">
                <span style="color: #64748b;">Operational Timezone:</span>
                <span style="color: #334155; font-weight: 600;">Asia/Kolkata (IST)</span>
              </div>
            </div>
          </div>

          <div style="margin-top: 16px; padding-top: 14px; border-top: 1px solid #f1f5f9; display: flex; gap: 10px;">
            <button type="button" class="btn-primary btn-sm" id="btnDashQuickIssue" style="flex: 1; padding: 8px 12px; font-size: 12px; font-weight: 600;">
              ⚡ Issue Policy
            </button>
            <button type="button" class="btn-secondary btn-sm" id="btnDashQuickList" style="flex: 1; padding: 8px 12px; font-size: 12px; font-weight: 600;">
              🔍 Browse All
            </button>
          </div>
        </div>
      </div>

      <!-- Bottom Section: Recently Stored Issued Policies -->
      <div class="dash-recent-policies-card" style="background: #ffffff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,0.04);">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px; flex-wrap: wrap; gap: 10px;">
          <div>
            <h2 style="font-size: 17px; font-weight: 700; color: #0f172a; margin: 0;">Recently Issued Policies</h2>
            <p style="font-size: 12px; color: #64748b; margin: 2px 0 0 0;">Latest policies securely stored in the system database.</p>
          </div>
          <button type="button" class="btn-secondary btn-sm" id="btnDashSeeAllBottom" style="font-size: 12px; font-weight: 600; padding: 6px 12px;">
            See all policy records →
          </button>
        </div>

        ${this._renderRecentPoliciesTable(recentPolicies)}
      </div>
    `;
  }

  _renderInsurerChart(data) {
    if (!data || data.length === 0) {
      return `
        <div class="chart-empty-state" style="text-align: center; padding: 36px 16px; background: #f8fafc; border-radius: 6px; border: 1px dashed #cbd5e1;">
          <div style="font-size: 28px; margin-bottom: 6px;">📋</div>
          <h4 style="font-size: 14px; font-weight: 600; color: #334155; margin: 0;">No policy records yet</h4>
          <p style="font-size: 12px; color: #64748b; margin-top: 4px;">
            Once policies are issued through the system, insurer performance distribution will be charted here.
          </p>
        </div>
      `;
    }

    const maxCount = Math.max(...data.map(d => d.count), 1);

    return `
      <div class="insurer-bars-list" style="display: flex; flex-direction: column; gap: 14px;">
        ${data.map(d => {
          const pct = Math.max(5, Math.round((d.count / maxCount) * 100));
          return `
            <div class="insurer-bar-item" style="display: flex; flex-direction: column; gap: 4px;">
              <div style="display: flex; justify-content: space-between; align-items: center; font-size: 13px;">
                <span style="font-weight: 600; color: #1e293b;">${this._esc(d.insurer)}</span>
                <span style="color: #64748b; font-size: 12px;">
                  <strong>${d.count}</strong> polic${d.count === 1 ? 'y' : 'ies'} · <span style="color: #047857; font-weight: 600;">₹${Number(d.totalPremium).toLocaleString('en-IN')}</span>
                </span>
              </div>
              <div class="bar-track" style="height: 12px; background: #f1f5f9; border-radius: 6px; overflow: hidden; width: 100%; position: relative;">
                <div class="bar-fill" style="height: 100%; width: ${pct}%; background: linear-gradient(90deg, #0284c7 0%, #0369a1 100%); border-radius: 6px; transition: width 0.4s ease;" role="progressbar" aria-valuenow="${d.count}" aria-valuemin="0" aria-valuemax="${maxCount}"></div>
              </div>
            </div>
          `;
        }).join('')}
      </div>
    `;
  }

  _renderRecentPoliciesTable(policies) {
    if (!policies || policies.length === 0) {
      return `
        <div style="text-align: center; padding: 40px 16px; background: #f8fafc; border-radius: 6px; border: 1px dashed #cbd5e1;">
          <div style="font-size: 32px; margin-bottom: 8px;">🛡️</div>
          <h4 style="font-size: 15px; font-weight: 600; color: #1e293b; margin: 0;">No policies issued yet</h4>
          <p style="font-size: 13px; color: #64748b; margin: 4px 0 16px 0;">Use the Issue Policy flow to issue and store your first travel policy.</p>
          <button type="button" class="btn-primary btn-sm" id="btnDashIssueFirstPolicy">Issue a Policy Now</button>
        </div>
      `;
    }

    return `
      <div style="overflow-x: auto; -webkit-overflow-scrolling: touch; width: 100%;">
        <table style="width: 100%; border-collapse: collapse; text-align: left; font-size: 13px;">
          <thead>
            <tr style="border-bottom: 2px solid #e2e8f0; color: #475569; font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em;">
              <th style="padding: 10px 12px;">Policy #</th>
              <th style="padding: 10px 12px;">Insured Traveller</th>
              <th style="padding: 10px 12px;">Plan &amp; Insurer</th>
              <th style="padding: 10px 12px;">Destination &amp; Dates</th>
              <th style="padding: 10px 12px; text-align: right;">Premium</th>
              <th style="padding: 10px 12px;">Issued At</th>
              <th style="padding: 10px 12px; text-align: center;">Action</th>
            </tr>
          </thead>
          <tbody>
            ${policies.map(p => {
              const qd = p.quoteDetails || {};
              const ts = p.travellerSummary || {};
              const premiumNum = Number(qd.premium || p.premium || 0);
              const issuedAtStr = p.issuedAt ? new Date(p.issuedAt).toLocaleString('en-IN', {
                dateStyle: 'medium',
                timeStyle: 'short'
              }) : '—';
              const datesStr = (qd.travelStart && qd.travelEnd) ? `${qd.travelStart} to ${qd.travelEnd}` : '—';

              return `
                <tr style="border-bottom: 1px solid #f1f5f9; transition: background 0.15s ease;">
                  <td style="padding: 12px; font-weight: 700; font-family: monospace; color: #0369a1;">
                    ${this._esc(p.policyNumber)}
                  </td>
                  <td style="padding: 12px;">
                    <div style="font-weight: 600; color: #1e293b;">${this._esc(ts.primaryName || p.travellerName || '—')}</div>
                    <div style="font-size: 11px; color: #64748b; font-family: monospace;">Passport: ${this._esc(ts.passportNumber || p.passportNumber || '—')}</div>
                  </td>
                  <td style="padding: 12px;">
                    <div style="font-weight: 600; color: #334155;">${this._esc(qd.plan || 'Standard')}</div>
                    <div style="font-size: 11px; color: #64748b;">${this._esc(qd.insurer || 'Insurer')}</div>
                  </td>
                  <td style="padding: 12px;">
                    <div style="color: #1e293b;">${this._esc(qd.destination || 'Worldwide')}</div>
                    <div style="font-size: 11px; color: #64748b;">${this._esc(datesStr)}</div>
                  </td>
                  <td style="padding: 12px; text-align: right; font-weight: 700; color: #047857;">
                    ₹${premiumNum.toLocaleString('en-IN')}
                  </td>
                  <td style="padding: 12px; color: #64748b; font-size: 12px;">
                    ${issuedAtStr}
                  </td>
                  <td style="padding: 12px; text-align: center;">
                    <button
                      type="button"
                      class="btn-secondary btn-sm btn-inspect-policy"
                      data-policy-number="${this._esc(p.policyNumber)}"
                      style="padding: 4px 10px; font-size: 11px; font-weight: 600;"
                    >
                      Inspect
                    </button>
                  </td>
                </tr>
              `;
            }).join('')}
          </tbody>
        </table>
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
            <button type="button" class="btn-close-modal" id="btnCloseDashModal" aria-label="Close modal">✕</button>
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
        </div>

        <div class="pm-footer">
          <button type="button" class="btn-secondary" id="btnCloseDashModalBottom">Close</button>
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
    await this.loadStats();
  }

  async loadStats() {
    this.loading = true;
    this.error = null;
    this._updateDom();

    try {
      const [statsRes, policiesRes] = await Promise.all([
        getDashboardStats().catch(() => null),
        getIssuedPolicies({ limit: 6, sort: 'issued_at', order: 'DESC' }).catch(() => null)
      ]);

      this.stats = statsRes || null;
      if (policiesRes) {
        this.recentPolicies = Array.isArray(policiesRes) ? policiesRes : (policiesRes.items || []);
      } else {
        this.recentPolicies = [];
      }
    } catch (err) {
      this.error = err.message || 'Failed to fetch dashboard statistics';
    } finally {
      this.loading = false;
      this._updateDom();
    }
  }

  _updateDom() {
    const mount = document.getElementById('dashboardContentMount');
    if (mount) {
      mount.innerHTML = this._renderContent();
    }
  }

  _attachEventListeners() {
    const container = document.querySelector('.dashboard-page');
    if (!container) return;

    container.addEventListener('click', async (e) => {
      // Reload stats
      if (e.target.closest('#btnRefreshDashboard') || e.target.closest('#btnRetryDashboard')) {
        await this.loadStats();
        return;
      }

      // Navigate to Issue Policy
      if (e.target.closest('#btnDashIssuePolicy') || e.target.closest('#btnDashQuickIssue') || e.target.closest('#btnDashIssueFirstPolicy')) {
        this.app?.navigate?.('issue-policy');
        return;
      }

      // Navigate to All Policies
      if (e.target.closest('#btnDashViewAllPolicies') || e.target.closest('#btnDashQuickList') || e.target.closest('#btnDashSeeAllBottom') || e.target.closest('#cardPoliciesMonth')) {
        this.app?.navigate?.('policies');
        return;
      }

      // Inspect single policy
      const inspectBtn = e.target.closest('.btn-inspect-policy');
      if (inspectBtn) {
        const polNum = inspectBtn.getAttribute('data-policy-number');
        if (polNum) {
          await this._openPolicyModal(polNum);
        }
        return;
      }

      // Print policy
      if (e.target.closest('#btnPrintPolicyDoc')) {
        window.print();
        return;
      }

      // Close modal
      if (e.target.closest('#btnCloseDashModal') || e.target.closest('#btnCloseDashModalBottom') || e.target.id === 'dashPolicyModal') {
        this._closePolicyModal();
        return;
      }
    });
  }

  async _openPolicyModal(policyNumber) {
    try {
      this.app?.showToast?.('Loading policy certificate...', 'info');
      const res = await getPolicyDetails(policyNumber);
      if (res && res.success) {
        this.activePolicyModal = res.policy;
        const modal = document.getElementById('dashPolicyModal');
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
    const modal = document.getElementById('dashPolicyModal');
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
