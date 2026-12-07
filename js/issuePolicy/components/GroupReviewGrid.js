/**
 * Group Review Table & Cards (Editable Data Grid)
 * Component: Clean compact Group review UI with sticky Name/# columns on desktop,
 * responsive cards on <768px, expandable two-column detail grids, inline validation,
 * reusable Card/Chip/DropdownMenu components, and styled Excel export.
 */
import { ISSUE_POLICY_CONFIG } from '../config.js';
import { validateMrzTd3, checkPassportValidity } from '../mrzUtils.js';
import { parseIndianAddressSync, lookupPinCode, cleanCity, cleanState, cleanCountry } from '../addressUtils.js';
import { PassportViewer } from './PassportViewer.js';
import { exportStyledGroupExcel } from '../utils/groupExcelExporter.js';
import { renderCard, renderChip, renderDropdownMenu, attachDropdownManager } from '../../components.js';

export class GroupReviewGrid {
  constructor({
    rows = [],
    tripDates = { tripStart: '', tripEnd: '' },
    quoteId = '',
    excelHeader = null,
    getExcelHeader = null,
    onRowsChanged = null,
    onUploadMore = null,
    onShowToast = null
  } = {}) {
    this.tripDates = tripDates;
    this.quoteId = quoteId;
    this.excelHeader = excelHeader;
    this.getExcelHeader = getExcelHeader;
    this.onRowsChanged = onRowsChanged;
    this.onUploadMore = onUploadMore;
    this.onShowToast = onShowToast;

    this.rows = rows.map((r, i) => this._normalizeRow(r, i));

    // Kept columns map: key -> boolean
    this.keptColumns = {};
    ISSUE_POLICY_CONFIG.COLUMNS.forEach(col => {
      this.keptColumns[col.key] = true;
    });

    // Custom columns created by user
    this.customColumns = [];

    // Filter & Search & Expand state
    this.filterMode = 'all'; // 'all' | 'to_verify' | 'needs_fix'
    this.searchQuery = '';
    this.expandedRowIds = new Set();
    this.selectedRowIds = new Set();

    // Side verification drawer state
    this.activeDrawerField = null;

    this._container = null;
    this.validateAllRows();
  }

  _normalizeRow(raw, index) {
    const id = raw.id || `row-${Date.now()}-${index}-${Math.random().toString(36).substr(2, 4)}`;
    const cleanDate = (d) => {
      if (!d || d === 'null' || d === 'undefined') return '';
      const s = String(d).trim();
      if (s === 'null' || s === 'undefined' || s === 'None' || s === 'N/A') return '';
      return /^\d{4}-\d{2}-\d{2}$/.test(s) ? s : '';
    };
    const cleanStr = (v, fallback = '') => {
      if (v === null || v === undefined || v === 'null' || v === 'undefined') return fallback;
      const s = String(v).trim();
      return (s === 'null' || s === 'undefined') ? fallback : s;
    };

    let addrLine = cleanStr(raw.addressLine);
    let city = cleanStr(raw.city);
    let state = cleanStr(raw.state);
    let pinCode = cleanStr(raw.pinCode || raw.pin || raw.pincode);
    let country = cleanStr(raw.country, 'India');
    const fullAddress = cleanStr(raw.address);

    if ((!addrLine || !city || !state || !pinCode) && fullAddress) {
      try {
        const parsed = parseIndianAddressSync(fullAddress);
        if (!addrLine) addrLine = parsed.addressLine;
        if (!city) city = parsed.city;
        if (!state) state = parsed.state;
        if (!pinCode) pinCode = parsed.pinCode;
        if (!country) country = parsed.country || 'India';
      } catch (e) {}
    }

    if (city) {
      const pinInCity = String(city).match(/\b([1-9]\d{5})\b/);
      if (pinInCity) {
        if (!pinCode) pinCode = pinInCity[1];
        city = cleanCity(city);
      } else {
        city = cleanCity(city);
      }
    }
    state = cleanState(state);
    country = cleanCountry(country);
    if (pinCode && !/^[1-9]\d{5}$/.test(pinCode)) {
      pinCode = '';
    }

    return {
      id,
      givenNames: cleanStr(raw.givenNames),
      surname: cleanStr(raw.surname),
      passportNumber: cleanStr(raw.passportNumber),
      sex: cleanStr(raw.sex, 'M'),
      dob: cleanDate(raw.dob),
      nationality: cleanStr(raw.nationality, 'IND'),
      countryCode: cleanStr(raw.countryCode || raw.issuingCountry, 'IND'),
      placeOfBirth: cleanStr(raw.placeOfBirth),
      placeOfIssue: cleanStr(raw.placeOfIssue),
      issueDate: cleanDate(raw.issueDate),
      expiryDate: cleanDate(raw.expiryDate),
      fatherName: cleanStr(raw.fatherName),
      motherName: cleanStr(raw.motherName),
      spouseName: cleanStr(raw.spouseName),
      address: fullAddress || [addrLine, city, state, pinCode, country].filter(Boolean).join(', '),
      addressLine: addrLine,
      city: city,
      state: state,
      pinCode: pinCode,
      country: country,
      pin: pinCode,
      nomineeName: cleanStr(raw.nomineeName || raw.nominee),
      sourceFile: cleanStr(raw.sourceFile || raw.file?.name, 'Manual entry'),
      previewImage: raw.previewImage || (raw.file ? URL.createObjectURL(raw.file) : null),
      entryMethod: raw.entryMethod || (raw.sourceFile === 'Manual entry' || raw.sourceFile === 'Manual row' ? 'manual' : 'ocr'),
      mrz: raw.mrz || null,
      lowConfidence: Array.isArray(raw.lowConfidence) ? [...raw.lowConfidence] : [],
      checkedByAgent: raw.checkedByAgent ? { ...raw.checkedByAgent } : {},
      verified: Boolean(raw.verified),
      errors: {},
      warnings: {},
      status: Boolean(raw.verified) ? 'verified' : 'to_verify' // 'verified' | 'to_verify' | 'needs_fix'
    };
  }

  _esc(val) {
    if (val === null || val === undefined || val === 'null' || val === 'undefined') return '';
    return String(val)
      .replace(/&/g, '&amp;')
      .replace(/"/g, '&quot;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  getAllColumns() {
    return [...ISSUE_POLICY_CONFIG.COLUMNS, ...this.customColumns];
  }

  getActiveColumns() {
    return this.getAllColumns().filter(col => this.keptColumns[col.key] !== false);
  }

  validateAllRows() {
    const pNumCounts = {};
    this.rows.forEach(row => {
      const pNum = (row.passportNumber || '').trim().toUpperCase();
      if (pNum) pNumCounts[pNum] = (pNumCounts[pNum] || 0) + 1;
    });

    const todayStr = new Date().toISOString().split('T')[0];
    const tripEndStr = this.tripDates?.tripEnd || '';
    const safetyMargin = ISSUE_POLICY_CONFIG.EXPIRY_SAFETY_MARGIN_MONTHS || 3;

    this.rows.forEach(row => {
      const errors = {};
      const warnings = {};
      const activeCols = this.getActiveColumns();

      activeCols.forEach(col => {
        const val = row[col.key];
        const valStr = (val === null || val === undefined || val === 'null' || val === 'undefined') ? '' : String(val).trim();

        if (col.required && !valStr) {
          errors[col.key] = `${col.label} is required`;
          return;
        }

        if (row.lowConfidence && row.lowConfidence.includes(col.key)) {
          warnings[col.key] = 'Low OCR confidence';
        }

        if (col.key === 'passportNumber') {
          const cleanP = valStr.toUpperCase();
          if (cleanP && pNumCounts[cleanP] > 1) {
            errors[col.key] = 'Duplicate passport number in group';
          }
        }

        if (col.key === 'dob' && valStr && valStr > todayStr) {
          errors[col.key] = 'DOB cannot be in the future';
        }

        if (col.key === 'issueDate' && valStr) {
          if (valStr > todayStr) errors[col.key] = 'Issue date cannot be in future';
          if (row.expiryDate && valStr > row.expiryDate) errors[col.key] = 'Issue date is after expiry date';
        }

        if (col.key === 'expiryDate' && valStr) {
          if (row.issueDate && valStr < row.issueDate) {
            errors[col.key] = 'Expiry date is before issue date';
          }
          if (tripEndStr) {
            const check = checkPassportValidity(valStr, tripEndStr, safetyMargin);
            if (!check.validPastTripEnd) {
              errors[col.key] = 'Expires before trip end date';
            } else if (!check.validWithMargin) {
              warnings[col.key] = `Expires within ${safetyMargin} mos of return`;
            }
          }
        }

        if (!col.required && !col.optional && !valStr) {
          if (col.key === 'surname') {
            const mrzL1 = Array.isArray(row.mrz) && row.mrz[0] ? String(row.mrz[0]).trim().toUpperCase() : '';
            if (mrzL1 && mrzL1.length >= 10) {
              const emptySurnameOnMrz = mrzL1.startsWith('P<') && mrzL1.substring(5).startsWith('<<');
              if (!emptySurnameOnMrz) warnings[col.key] = 'Not captured';
            }
          } else {
            warnings[col.key] = 'Not captured';
          }
        }
      });

      if (row.checkedByAgent) {
        Object.keys(row.checkedByAgent).forEach(k => {
          if (row.checkedByAgent[k]) {
            delete warnings[k];
          }
        });
      }

      if (row.entryMethod !== 'manual' && row.mrz && Array.isArray(row.mrz) && row.mrz.length === 2) {
        const mrzRes = validateMrzTd3(row.mrz[0], row.mrz[1]);
        if (!mrzRes.valid) {
          if (!row.verified) {
            warnings.passportNumber = warnings.passportNumber || 'MRZ check digits failed — please verify';
          }
        } else if (!row.verified) {
          const mrzFields = mrzRes.fields;
          const pClean = (row.passportNumber || '').replace(/[^A-Z0-9]/gi, '').toUpperCase();
          const mrzPClean = (mrzFields.passportNumber || '').replace(/[^A-Z0-9]/gi, '').toUpperCase();
          if (pClean && mrzPClean && pClean !== mrzPClean) {
            warnings.passportNumber = `Differs from MRZ (${mrzPClean})`;
          }
          if (row.dob && mrzFields.dob && row.dob !== mrzFields.dob) {
            warnings.dob = `Differs from MRZ (${mrzFields.dob})`;
          }
          if (row.sex && mrzFields.sex && row.sex.toUpperCase() !== mrzFields.sex.toUpperCase()) {
            warnings.sex = `Differs from MRZ (${mrzFields.sex})`;
          }
        }
      }

      if (row.verified && Object.keys(errors).length === 0) {
        row.lowConfidence = [];
        Object.keys(warnings).forEach(k => { delete warnings[k]; });
      }

      row.errors = errors;
      row.warnings = warnings;

      if (Object.keys(errors).length > 0) {
        row.verified = false;
        row.status = 'needs_fix';
      } else if (row.verified) {
        row.status = 'verified';
      } else {
        row.status = 'to_verify';
      }
    });

    if (typeof this.onRowsChanged === 'function') {
      this.onRowsChanged(this.rows, this.getSummaryCounts());
    }
  }

  getSummaryCounts() {
    let verified = 0;
    let toVerify = 0;
    let needsFix = 0;
    let errors = 0;
    let lowConfidence = 0;

    this.rows.forEach(r => {
      const errCount = Object.keys(r.errors).length;
      if (errCount > 0) {
        errors += errCount;
        needsFix++;
      } else if (r.verified) {
        verified++;
      } else {
        toVerify++;
      }

      Object.entries(r.warnings).forEach(([, msg]) => {
        if (msg === 'Low OCR confidence') lowConfidence++;
      });
    });

    return {
      total: this.rows.length,
      verified,
      toVerify,
      needsFix,
      ready: verified,
      needsCheck: toVerify + needsFix,
      errors,
      lowConfidence,
      canProceed: this.rows.length > 0 && errors === 0
    };
  }

  _getDisplayRows() {
    const q = (this.searchQuery || '').trim().toLowerCase();
    return this.rows.filter(r => {
      if (this.filterMode === 'to_verify' && r.status !== 'to_verify') return false;
      if (this.filterMode === 'needs_fix' && r.status !== 'needs_fix') return false;
      if (this.filterMode === 'needs_check' && r.status === 'verified') return false;
      if (q) {
        const hay = [
          r.givenNames,
          r.surname,
          r.passportNumber,
          r.dob,
          r.sex,
          r.nomineeName,
          r.nationality,
          r.sourceFile
        ].filter(Boolean).join(' ').toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }

  addBlankRow() {
    const newRow = this._normalizeRow({
      givenNames: '',
      surname: '',
      passportNumber: '',
      sex: 'M',
      dob: '',
      expiryDate: '',
      nomineeName: '',
      sourceFile: 'Manual row',
      entryMethod: 'manual'
    }, this.rows.length);

    this.rows.push(newRow);
    this.expandedRowIds.add(newRow.id);
    this.validateAllRows();
    this.updateDom();
    if (this.onShowToast) this.onShowToast('Added blank traveller row', 'info');
  }

  duplicateRow(rowId) {
    const src = this.rows.find(r => r.id === rowId);
    if (!src) return;
    const copy = this._normalizeRow({
      ...src,
      id: undefined,
      passportNumber: '',
      sourceFile: 'Duplicated'
    }, this.rows.length);
    this.rows.push(copy);
    this.validateAllRows();
    this.updateDom();
    if (this.onShowToast) this.onShowToast('Traveller duplicated', 'info');
  }

  markRowVerified(rowId) {
    const row = this.rows.find(r => r.id === rowId);
    if (!row) return false;
    this.validateAllRows();
    if (Object.keys(row.errors).length > 0) {
      return false;
    }
    row.verified = true;
    row.lowConfidence = [];
    row.warnings = {};
    this.getActiveColumns().forEach(col => {
      row.checkedByAgent = { ...(row.checkedByAgent || {}), [col.key]: true };
    });
    this.validateAllRows();
    return true;
  }

  removeRow(rowId) {
    this.rows = this.rows.filter(r => r.id !== rowId);
    this.selectedRowIds.delete(rowId);
    this.expandedRowIds.delete(rowId);
    this.validateAllRows();
    this.updateDom();
  }

  addCustomColumn(label) {
    const cleanLabel = (label || '').trim();
    if (!cleanLabel) return;

    const key = 'custom_' + cleanLabel.toLowerCase().replace(/[^a-z0-9]/g, '_') + '_' + Date.now().toString(36);
    this.customColumns.push({
      key,
      label: cleanLabel,
      type: 'text',
      required: false,
      optional: true,
      canRemove: true,
      custom: true,
      placeholder: cleanLabel
    });
    this.keptColumns[key] = true;
    this.rows.forEach(r => { r[key] = ''; });

    this.validateAllRows();
    this.updateDom();
    if (this.onShowToast) this.onShowToast(`Added column "${cleanLabel}"`, 'success');
  }

  removeColumn(colKey) {
    const col = this.getAllColumns().find(c => c.key === colKey);
    if (!col || col.canRemove === false) return;

    if (col.custom) {
      this.customColumns = this.customColumns.filter(c => c.key !== colKey);
      delete this.keptColumns[colKey];
    } else {
      this.keptColumns[colKey] = false;
    }

    this.validateAllRows();
    this.updateDom();
  }

  restoreColumn(colKey) {
    this.keptColumns[colKey] = true;
    this.validateAllRows();
    this.updateDom();
  }

  exportExcel() {
    try {
      const header = typeof this.getExcelHeader === 'function'
        ? this.getExcelHeader()
        : (this.excelHeader || {
          destination: '',
          coverage: 50000,
          startDate: this.tripDates?.tripStart || '',
          endDate: this.tripDates?.tripEnd || ''
        });

      const filename = exportStyledGroupExcel({ rows: this.rows, header });
      if (this.onShowToast) this.onShowToast(`Exported ${filename} successfully`, 'success');
    } catch (err) {
      console.error('[GroupReviewGrid] Excel export failed:', err);
      if (this.onShowToast) this.onShowToast('Excel export failed: ' + (err.message || 'Error'), 'error');
      this.exportCsv();
    }
  }

  exportCsv() {
    const activeCols = this.getActiveColumns();
    const formatDmy = (dateStr) => {
      if (!dateStr) return '';
      const s = String(dateStr).trim();
      const iso = s.match(/^(\d{4})[./-](\d{2})[./-](\d{2})$/);
      if (iso) return `${iso[3]}-${iso[2]}-${iso[1]}`;
      return s;
    };

    const todayFormatted = new Date().toLocaleDateString('en-GB').replace(/\//g, '-');
    const quoteIdClean = (this.quoteId || 'DRAFT').replace(/[^a-zA-Z0-9_-]/g, '');
    const headers = ['#', ...activeCols.map(c => `"${c.label}"`)];
    const lines = [headers.join(',')];

    this.rows.forEach((row, idx) => {
      const rowVals = [
        idx + 1,
        ...activeCols.map(col => {
          let val = row[col.key] || '';
          if (col.type === 'date' || col.key === 'dob' || col.key === 'issueDate' || col.key === 'expiryDate') {
            val = formatDmy(val);
          }
          return `"${String(val).replace(/"/g, '""')}"`;
        })
      ];
      lines.push(rowVals.join(','));
    });

    const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `travellers-${quoteIdClean}-${todayFormatted}.csv`;
    link.click();
    URL.revokeObjectURL(url);
    if (this.onShowToast) this.onShowToast(`Exported travellers-${quoteIdClean}-${todayFormatted}.csv successfully`, 'success');
  }

  /* ─────────────────────────────────────────────────────────────────────────
   * RENDER HELPERS (Summary, Toolbar, Compact Table + Expandable 2-Col, Mobile Cards)
   * ───────────────────────────────────────────────────────────────────────── */

  _buildSummarySentence(summary) {
    if (summary.total === 0) return '0 travellers · 0 to verify · 0 need a fix';
    return `${summary.total} traveller${summary.total === 1 ? '' : 's'} · ${summary.toVerify} to verify · ${summary.needsFix} need a fix`;
  }

  _getRowStatusChip(row) {
    if (row.status === 'needs_fix' || Object.keys(row.errors).length > 0) {
      return renderChip({
        label: 'Needs fix',
        variant: 'danger'
      });
    }
    if (row.status === 'verified' || row.verified) {
      return renderChip({
        label: 'Verified',
        variant: 'success'
      });
    }
    return renderChip({
      label: 'To verify',
      variant: 'warning'
    });
  }

  _renderFieldControl(row, col, placeholderOverride = null) {
    const rawVal = row[col.key];
    const val = (rawVal === null || rawVal === undefined || valOrEmpty(rawVal)) ? '' : String(rawVal);
    function valOrEmpty(x) { return x === 'null' || x === 'undefined'; }

    const err = row.errors[col.key];
    const warn = row.warnings[col.key];
    const isLowConf = Array.isArray(row.lowConfidence) && row.lowConfidence.includes(col.key);

    let cls = '';
    let tooltip = '';
    if (err) {
      cls = 'is-error';
      tooltip = err;
    } else if (isLowConf) {
      cls = 'is-low-confidence';
      tooltip = 'Low OCR confidence — please verify';
    } else if (warn) {
      cls = 'is-warning';
      tooltip = warn;
    }

    const showWarnBadge = Boolean(err || isLowConf);
    const wrapClass = showWarnBadge ? 'kt-field-wrap has-warn-icon' : 'kt-field-wrap';
    const ph = placeholderOverride !== null ? placeholderOverride : (col.placeholder || col.label);

    let controlHtml = '';
    if (col.type === 'select') {
      const opts = (col.options || []).map(opt => {
        const oVal = typeof opt === 'object' ? opt.value : opt;
        const oLbl = typeof opt === 'object' ? opt.label : opt;
        const sel = val.toUpperCase() === String(oVal).toUpperCase() ? 'selected' : '';
        return `<option value="${this._esc(oVal)}" ${sel}>${this._esc(oLbl)}</option>`;
      }).join('');
      controlHtml = `
        <select class="kt-field-input grid-cell-input ${cls}" data-row-id="${row.id}" data-col="${col.key}" aria-label="${this._esc(col.label)}" ${tooltip ? `title="${this._esc(tooltip)}"` : ''}>
          ${opts}
        </select>
      `;
    } else if (col.type === 'date') {
      const cleanDateVal = /^\d{4}-\d{2}-\d{2}$/.test(val.trim()) ? val.trim() : '';
      controlHtml = `
        <input
          type="date"
          class="kt-field-input grid-cell-input ${cls}"
          value="${this._esc(cleanDateVal)}"
          data-row-id="${row.id}"
          data-col="${col.key}"
          aria-label="${this._esc(col.label)}"
          ${tooltip ? `title="${this._esc(tooltip)}"` : ''}
        />
      `;
    } else {
      controlHtml = `
        <input
          type="text"
          class="kt-field-input grid-cell-input ${cls}"
          value="${this._esc(val)}"
          placeholder="${this._esc(ph)}"
          data-row-id="${row.id}"
          data-col="${col.key}"
          aria-label="${this._esc(col.label)}"
          ${tooltip ? `title="${this._esc(tooltip)}"` : ''}
        />
      `;
    }

    const badgeHtml = showWarnBadge
      ? `<span class="kt-field-warn-badge ${err ? 'kt-field-err-badge' : ''}" title="${this._esc(tooltip)}" aria-label="${this._esc(tooltip)}">${err ? '!' : '⚠'}</span>`
      : '';

    return `<div class="${wrapClass}">${controlHtml}${badgeHtml}</div>`;
  }

  _renderSecondaryFieldsGrid(row) {
    const primaryKeys = new Set(['givenNames', 'surname', 'passportNumber']);
    const extraCols = this.getActiveColumns().filter(c => !primaryKeys.has(c.key));
    if (extraCols.length === 0) {
      return `<p style="margin:0; font-size:13px; color:var(--muted);">No additional columns selected. Use Columns to show more fields.</p>`;
    }

    return `
      <div class="grp-expand-grid">
        ${extraCols.map(col => `
          <div class="grp-expand-field">
            <label class="grp-expand-label">${this._esc(col.label)}${col.required ? ' <span style="color:#dc2626;">*</span>' : ''}</label>
            ${this._renderFieldControl(row, col)}
          </div>
        `).join('')}
      </div>
      <div class="grp-expand-footer">
        <button type="button" class="grp-remove-row-btn" data-row-action="delete" data-row-id="${row.id}">
          Remove traveller
        </button>
      </div>
    `;
  }

  _renderRowActionsDropdown(row, idx) {
    return renderDropdownMenu({
      id: `rowMenu_${row.id}`,
      label: '⋯',
      triggerClass: 'grp-icon-btn',
      align: 'right',
      triggerAriaLabel: `More options for traveller ${idx + 1}`,
      ariaLabel: `Actions for traveller ${idx + 1}`,
      itemsHtml: `
        <button type="button" class="kt-dropdown-item" role="menuitem" data-row-action="inspect" data-row-id="${row.id}">
          <span>👁️ View passport &amp; verify</span>
        </button>
        <button type="button" class="kt-dropdown-item" role="menuitem" data-row-action="verify" data-row-id="${row.id}">
          <span>✓ Mark as verified</span>
        </button>
        <button type="button" class="kt-dropdown-item" role="menuitem" data-row-action="duplicate" data-row-id="${row.id}">
          <span>📋 Duplicate traveller</span>
        </button>
        <div class="kt-dropdown-divider"></div>
        <button type="button" class="kt-dropdown-item kt-dropdown-item--danger" role="menuitem" data-row-action="delete" data-row-id="${row.id}">
          <span>🗑️ Remove traveller</span>
        </button>
      `
    });
  }

  _renderTravellersListHtml() {
    const displayRows = this._getDisplayRows();
    const colGiven = this.getAllColumns().find(c => c.key === 'givenNames') || { key: 'givenNames', label: 'Given Name', required: true };
    const colSur = this.getAllColumns().find(c => c.key === 'surname') || { key: 'surname', label: 'Surname' };
    const colPass = this.getAllColumns().find(c => c.key === 'passportNumber') || { key: 'passportNumber', label: 'Passport No.', required: true };

    if (displayRows.length === 0) {
      const msg = (this.searchQuery || this.filterMode !== 'all')
        ? 'No matching travellers found.'
        : 'No travellers yet. Click "+ Add traveller" or "← Back".';
      return renderCard({
        bodyHtml: `<div style="text-align:center; padding:24px; color:var(--muted); font-size:14px;">${msg}</div>`
      });
    }

    const desktopTableHtml = `
      <div class="grp-desktop-table-wrap">
        <table class="grp-review-table" aria-label="Travellers review table">
          <thead>
            <tr>
              <th class="grp-col-sticky-1">#</th>
              <th class="grp-col-sticky-2">Name</th>
              <th style="min-width: 170px;">Passport No.</th>
              <th style="min-width: 130px;">Status</th>
              <th style="min-width: 170px;">Actions</th>
            </tr>
          </thead>
          <tbody>
            ${displayRows.map((row, index) => {
              const isExpanded = this.expandedRowIds.has(row.id);
              return `
                <tr class="grid-row ${row.status} ${isExpanded ? 'grp-row-selected' : ''}" data-row-id="${row.id}">
                  <td class="grp-col-sticky-1">
                    <strong>${index + 1}</strong>
                  </td>
                  <td class="grp-col-sticky-2">
                    <div class="grp-name-pair">
                      ${this._renderFieldControl(row, colGiven, 'Given name')}
                      ${this._renderFieldControl(row, colSur, 'Surname')}
                    </div>
                  </td>
                  <td>
                    ${this._renderFieldControl(row, colPass, 'Passport no.')}
                  </td>
                  <td class="td-status">
                    ${this._getRowStatusChip(row)}
                  </td>
                  <td>
                    <div class="grp-row-actions-cell">
                      <button
                        type="button"
                        class="grp-icon-btn btn-row-inspect"
                        data-row-id="${row.id}"
                        aria-label="Review traveller ${index + 1}"
                      >
                        <span>Review</span>
                      </button>
                      <button
                        type="button"
                        class="grp-icon-btn btn-row-expand"
                        data-row-id="${row.id}"
                        aria-expanded="${isExpanded ? 'true' : 'false'}"
                        aria-label="${isExpanded ? 'Collapse' : 'Expand'} details for traveller ${index + 1}"
                        title="${isExpanded ? 'Hide extra fields' : 'Show all fields'}"
                      >
                        <span>${isExpanded ? '▴' : '▾'}</span>
                      </button>
                    </div>
                  </td>
                </tr>
                ${isExpanded ? `
                  <tr class="grp-expand-row" data-expand-for="${row.id}">
                    <td colspan="5">
                      ${this._renderSecondaryFieldsGrid(row)}
                    </td>
                  </tr>
                ` : ''}
              `;
            }).join('')}
          </tbody>
        </table>
      </div>
    `;

    const mobileCardsHtml = `
      <div class="grp-mobile-cards">
        ${displayRows.map((row, index) => {
          const isExpanded = this.expandedRowIds.has(row.id);
          return renderCard({
            className: 'grp-traveller-card',
            bodyHtml: `
              <div style="display:flex; flex-direction:column; gap:12px;" data-row-id="${row.id}">
                <div class="grp-traveller-card-head">
                  <span class="grp-traveller-card-num">Traveller #${index + 1}</span>
                  <span class="td-status">${this._getRowStatusChip(row)}</span>
                </div>

                <div class="grp-expand-grid">
                  <div class="grp-expand-field">
                    <label class="grp-expand-label">Given Name *</label>
                    ${this._renderFieldControl(row, colGiven, 'Given name')}
                  </div>
                  <div class="grp-expand-field">
                    <label class="grp-expand-label">Surname</label>
                    ${this._renderFieldControl(row, colSur, 'Surname')}
                  </div>
                  <div class="grp-expand-field">
                    <label class="grp-expand-label">Passport No. *</label>
                    ${this._renderFieldControl(row, colPass, 'Passport no.')}
                  </div>
                </div>

                ${isExpanded ? `
                  <div style="padding-top:12px; border-top:1px solid var(--line, #dbe3ee);">
                    ${this._renderSecondaryFieldsGrid(row)}
                  </div>
                ` : ''}

                <div class="grp-traveller-card-actions">
                  <button
                    type="button"
                    class="grp-icon-btn btn-row-inspect"
                    data-row-id="${row.id}"
                    style="flex: 1 1 auto;"
                  >
                    <span>Review</span>
                  </button>
                  <button
                    type="button"
                    class="grp-icon-btn btn-row-expand"
                    data-row-id="${row.id}"
                    aria-expanded="${isExpanded ? 'true' : 'false'}"
                    aria-label="${isExpanded ? 'Collapse' : 'Expand'} details for traveller ${index + 1}"
                  >
                    <span>${isExpanded ? '▴' : '▾'}</span>
                  </button>
                </div>
              </div>
            `
          });
        }).join('')}
      </div>
    `;

    return `${desktopTableHtml}${mobileCardsHtml}`;
  }

  render() {
    const summary = this.getSummaryCounts();
    const allCols = this.getAllColumns();
    const columnsMenuItems = `
      <div class="grp-col-popover-list">
        ${allCols.map(col => {
          const isKept = this.keptColumns[col.key] !== false;
          const isLocked = col.canRemove === false;
          return `
            <div class="grp-col-opt-row">
              <label class="grp-col-opt-label">
                <input
                  type="checkbox"
                  class="chk-col-toggle"
                  data-key="${this._esc(col.key)}"
                  ${isKept ? 'checked' : ''}
                  ${isLocked ? 'disabled' : ''}
                />
                <span>${this._esc(col.label)}${col.required ? ' *' : ''}</span>
              </label>
              ${col.custom ? `
                <button type="button" class="btn-delete-col" data-key="${this._esc(col.key)}" aria-label="Delete ${this._esc(col.label)}" style="min-width:32px; min-height:32px; border:none; background:none; color:#991b1b; font-weight:800; cursor:pointer;">×</button>
              ` : ''}
            </div>
          `;
        }).join('')}
      </div>
      <div class="grp-col-add-box">
        <input type="text" id="inputNewColName" placeholder="Add column..." aria-label="New column name" />
        <button type="button" id="btnAddCustomCol">Add column</button>
      </div>
    `;

    return `
      <div class="grp-step2-stack" id="groupGridContainer">
        <!-- Status line + filter chips [All] [To verify] [Needs fix] -->
        <div class="grp-summary-bar" role="region" aria-label="Review summary">
          <p class="grp-summary-sentence" id="grpSummarySentence">${this._buildSummarySentence(summary)}</p>
          <div class="grp-filter-chips" id="grpFilterChips">
            ${this._renderFilterChipsHtml(summary)}
          </div>
        </div>

        <!-- Clean Toolbar: Search box, Columns dropdown popover, + Add traveller -->
        <div class="grp-toolbar">
          <div class="grp-search-wrap">
            <span class="grp-search-icon" aria-hidden="true">🔍</span>
            <input
              type="text"
              id="inputGridSearch"
              class="grp-search-input"
              placeholder="Search travellers by name or passport no..."
              aria-label="Search travellers"
              value="${this._esc(this.searchQuery)}"
            />
          </div>

          <div class="grp-toolbar-actions">
            ${renderDropdownMenu({
              id: 'gridColumnsDropdown',
              label: 'Columns ▾',
              align: 'right',
              keepOpen: true,
              triggerAriaLabel: 'Show or hide columns',
              ariaLabel: 'Choose columns',
              itemsHtml: columnsMenuItems
            })}
            <button type="button" class="btn-primary kt-btn-touch" id="btnAddTraveller">
              <span>+ Add traveller</span>
            </button>
          </div>
        </div>

        <!-- Responsive Travellers Table (>= 768px) & Cards (< 768px) -->
        <div id="gridTravellersMount" class="kt-min-w-0">
          ${this._renderTravellersListHtml()}
        </div>

        <!-- Backdrop & Verification Side Panel Drawer -->
        <div class="drawer-backdrop" id="drawerBackdrop"></div>
        <div class="verification-drawer" id="verificationDrawer" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="drawerTitle">
          <div class="drawer-header">
            <div class="drawer-title-group">
              <span class="drawer-icon">🛂</span>
              <h3 class="drawer-title" id="drawerTitle">Review Traveller</h3>
            </div>
            <button type="button" class="drawer-close-btn" id="btnDrawerClose" title="Close drawer" aria-label="Close drawer">✕</button>
          </div>
          <div class="drawer-body" style="padding: 16px; overflow-y: auto;">
            <span tabindex="0" class="drawer-focus-trap-top" aria-hidden="true"></span>
            <div id="drawerExpiryWarningMount"></div>
            <div id="drawerPassportViewerMount" class="drawer-pv-mount" style="margin-bottom: 14px;"></div>
            <div class="drawer-mrz-box" id="drawerMrzBox" style="display:none; margin-bottom: 14px;">
              <div class="drawer-mrz-header">MACHINE READABLE ZONE (ICAO 9303 TD3)</div>
              <code class="drawer-mrz-line" id="drawerMrzLine1"></code>
              <code class="drawer-mrz-line" id="drawerMrzLine2"></code>
            </div>
            <div class="drawer-editor-section" id="drawerEditorSection">
              <div id="drawerFieldsForm"></div>
              <div class="drawer-actions">
                <button type="button" class="btn-primary kt-btn-touch btn-drawer-save" id="btnDrawerSave">
                  ✓ Mark verified
                </button>
                <button type="button" class="btn-secondary kt-btn-touch btn-drawer-next" id="btnDrawerNext">
                  Next traveller →
                </button>
              </div>
            </div>
            <span tabindex="0" class="drawer-focus-trap-bottom" aria-hidden="true"></span>
          </div>
        </div>
      </div>
    `;
  }

  _renderFilterChipsHtml(summary) {
    return `
      ${renderChip({
        id: 'chipFilterAll',
        label: 'All',
        count: summary.total,
        hideZero: false,
        interactive: true,
        active: this.filterMode === 'all',
        dataAttrs: { 'filter-mode': 'all' }
      })}
      ${renderChip({
        id: 'chipFilterToVerify',
        label: 'To verify',
        count: summary.toVerify,
        hideZero: true,
        interactive: true,
        active: this.filterMode === 'to_verify',
        dataAttrs: { 'filter-mode': 'to_verify' }
      })}
      ${renderChip({
        id: 'chipFilterNeedsFix',
        label: 'Needs fix',
        count: summary.needsFix,
        hideZero: true,
        interactive: true,
        active: this.filterMode === 'needs_fix',
        dataAttrs: { 'filter-mode': 'needs_fix' }
      })}
    `;
  }

  _refreshTravellersMountOnly() {
    const gridEl = this._container?.querySelector('#groupGridContainer');
    const mount = gridEl?.querySelector('#gridTravellersMount');
    if (!gridEl || !mount) return;
    mount.innerHTML = this._renderTravellersListHtml();
    attachDropdownManager(gridEl);
  }

  attachEvents(container) {
    this._container = container;
    const gridEl = container.querySelector('#groupGridContainer');
    if (!gridEl) return;

    attachDropdownManager(gridEl);

    gridEl.addEventListener('input', (e) => {
      if (e.target.id === 'inputGridSearch') {
        this.searchQuery = e.target.value;
        this._refreshTravellersMountOnly();
        return;
      }

      const drawerInput = e.target.closest('[data-drawer-col]');
      if (drawerInput) {
        this._handleDrawerFieldInput(drawerInput.getAttribute('data-drawer-col'), drawerInput.value);
        return;
      }

      const input = e.target.closest('.grid-cell-input');
      if (!input) return;
      this._handleCellChange(input.dataset.rowId, input.dataset.col, input.value, input);
    });

    gridEl.addEventListener('change', (e) => {
      const drawerInput = e.target.closest('[data-drawer-col]');
      if (drawerInput) {
        this._handleDrawerFieldInput(drawerInput.getAttribute('data-drawer-col'), drawerInput.value);
        return;
      }

      const input = e.target.closest('.grid-cell-input');
      if (input) {
        this._handleCellChange(input.dataset.rowId, input.dataset.col, input.value, input);
        return;
      }

      if (e.target.classList.contains('chk-col-toggle')) {
        const colKey = e.target.dataset.key;
        if (e.target.checked) this.restoreColumn(colKey);
        else this.removeColumn(colKey);
      }
    });

    gridEl.addEventListener('click', (e) => {
      const filterBtn = e.target.closest('[data-filter-mode]');
      if (filterBtn) {
        this.filterMode = filterBtn.dataset.filterMode;
        this.updateDom();
        return;
      }

      if (e.target.closest('#btnAddTraveller')) {
        this.addBlankRow();
        return;
      }

      if (e.target.closest('#btnAddCustomCol')) {
        const input = gridEl.querySelector('#inputNewColName');
        if (input && input.value.trim()) {
          this.addCustomColumn(input.value.trim());
        }
        return;
      }

      const delCustom = e.target.closest('.btn-delete-col');
      if (delCustom) {
        this.removeColumn(delCustom.dataset.key);
        return;
      }

      const expandBtn = e.target.closest('.btn-row-expand');
      if (expandBtn) {
        const rId = expandBtn.dataset.rowId;
        if (this.expandedRowIds.has(rId)) this.expandedRowIds.delete(rId);
        else this.expandedRowIds.add(rId);
        this._refreshTravellersMountOnly();
        return;
      }

      const inspectRowBtn = e.target.closest('.btn-row-inspect');
      if (inspectRowBtn) {
        this.openTravellerDrawer(inspectRowBtn.dataset.rowId);
        return;
      }

      const rowMenuItem = e.target.closest('[data-row-action]');
      if (rowMenuItem) {
        const act = rowMenuItem.dataset.rowAction;
        const rId = rowMenuItem.dataset.rowId;
        if (act === 'inspect') this.openTravellerDrawer(rId);
        else if (act === 'verify') this.markRowVerified(rId);
        else if (act === 'duplicate') this.duplicateRow(rId);
        else if (act === 'delete') this.removeRow(rId);
        return;
      }

      if (e.target.closest('#btnDrawerClose') || e.target.closest('#drawerBackdrop')) {
        this.closeVerificationDrawer();
        return;
      }

      if (e.target.closest('#btnDrawerSave')) {
        this.saveVerificationDrawer();
        return;
      }

      if (e.target.closest('#btnDrawerNext')) {
        this.goToNextTravellerInDrawer();
      }
    });

    if (!this._escBound) {
      this._escBound = true;
      window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
          const drawer = this._container?.querySelector('#verificationDrawer');
          if (drawer && drawer.classList.contains('drawer-open')) {
            this.closeVerificationDrawer();
          }
        }
      });
    }
  }

  _getExpiryWarningHtml(expiryDate, tripEnd) {
    if (!expiryDate || !tripEnd) return '';
    const exp = new Date(expiryDate);
    const ret = new Date(tripEnd);
    if (isNaN(exp.getTime()) || isNaN(ret.getTime())) return '';

    const sixMonthsAfterReturn = new Date(ret);
    sixMonthsAfterReturn.setMonth(sixMonthsAfterReturn.getMonth() + 6);

    if (exp <= ret) {
      return `
        <div class="passport-expiry-strong-warning" role="alert">
          <span aria-hidden="true" style="font-size:1.2rem;">⛔</span>
          <div>
            <strong>Passport Expired for Travel:</strong> Passport expires on ${expiryDate}, on or before return date (${tripEnd}).
          </div>
        </div>
      `;
    } else if (exp < sixMonthsAfterReturn) {
      return `
        <div class="passport-expiry-warning" role="alert">
          <span aria-hidden="true" style="font-size:1.2rem;">⚠️</span>
          <div>
            <strong>Passport Validity Warning:</strong> Expires less than 6 months after return date (${tripEnd}).
          </div>
        </div>
      `;
    }
    return '';
  }

  _setupFocusTrap(drawer) {
    if (this._focusTrapHandler) {
      drawer.removeEventListener('keydown', this._focusTrapHandler);
    }
    this._focusTrapHandler = (e) => {
      if (e.key !== 'Tab') return;
      const focusable = Array.from(drawer.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'));
      if (focusable.length === 0) return;
      const firstFocusable = focusable[0];
      const lastFocusable = focusable[focusable.length - 1];
      if (e.shiftKey && document.activeElement === firstFocusable) {
        e.preventDefault();
        lastFocusable.focus();
      } else if (!e.shiftKey && document.activeElement === lastFocusable) {
        e.preventDefault();
        firstFocusable.focus();
      }
    };
    drawer.addEventListener('keydown', this._focusTrapHandler);
  }

  openTravellerDrawer(rowId, focusColKey = null) {
    const row = this.rows.find(r => r.id === rowId);
    if (!row) return;

    this.activeDrawerField = { rowId, colKey: focusColKey };
    this._lastFocusedElement = document.activeElement;

    const drawer = this._container?.querySelector('#verificationDrawer');
    const backdrop = this._container?.querySelector('#drawerBackdrop');
    if (!drawer) return;

    const titleEl = drawer.querySelector('#drawerTitle');
    if (titleEl) {
      titleEl.textContent = `${row.givenNames || 'Traveller'} · Passport ${row.passportNumber || '—'}`;
    }

    const expiryMount = drawer.querySelector('#drawerExpiryWarningMount');
    if (expiryMount) {
      expiryMount.innerHTML = this._getExpiryWarningHtml(row.expiryDate, this.tripDates?.tripEnd);
    }

    const pvMount = drawer.querySelector('#drawerPassportViewerMount');
    if (pvMount) {
      if (this._drawerViewer) {
        this._drawerViewer.destroy();
        this._drawerViewer = null;
      }
      this._drawerViewer = new PassportViewer({
        container: pvMount,
        imageUrl: row.previewImage || '',
        alt: `${row.givenNames || 'Traveller'} passport scan`
      });
    }

    const mrzBox = drawer.querySelector('#drawerMrzBox');
    const mrz1El = drawer.querySelector('#drawerMrzLine1');
    const mrz2El = drawer.querySelector('#drawerMrzLine2');
    if (row.mrz && Array.isArray(row.mrz) && row.mrz.length >= 2) {
      if (mrzBox) mrzBox.style.display = 'block';
      if (mrz1El) mrz1El.textContent = row.mrz[0];
      if (mrz2El) mrz2El.textContent = row.mrz[1];
    } else if (mrzBox) {
      mrzBox.style.display = 'none';
    }

    const formMount = drawer.querySelector('#drawerFieldsForm');
    if (formMount) {
      this._renderDrawerFieldsForm(row, formMount);
    }

    this._syncDrawerValidationUi(row);

    const btnNext = drawer.querySelector('#btnDrawerNext');
    if (btnNext) {
      btnNext.disabled = this.rows.length <= 1;
    }

    drawer.classList.add('drawer-open');
    drawer.setAttribute('aria-hidden', 'false');
    if (backdrop) backdrop.classList.add('backdrop-open');

    setTimeout(() => {
      const firstInput = focusColKey
        ? drawer.querySelector(`[data-drawer-col="${focusColKey}"]`)
        : drawer.querySelector('input, button, select');
      if (firstInput) firstInput.focus();
    }, 60);

    this._setupFocusTrap(drawer);
  }

  openVerificationDrawer(rowId, colKey) {
    this.openTravellerDrawer(rowId, colKey);
  }

  closeVerificationDrawer() {
    this.activeDrawerField = null;
    if (this._drawerViewer) {
      this._drawerViewer.destroy();
      this._drawerViewer = null;
    }
    const drawer = this._container?.querySelector('#verificationDrawer');
    const backdrop = this._container?.querySelector('#drawerBackdrop');
    if (drawer) {
      drawer.classList.remove('drawer-open');
      drawer.setAttribute('aria-hidden', 'true');
    }
    if (backdrop) {
      backdrop.classList.remove('backdrop-open');
    }
    if (this._lastFocusedElement) {
      try { this._lastFocusedElement.focus(); } catch {}
      this._lastFocusedElement = null;
    }
  }

  _renderDrawerFieldsForm(row, formMount) {
    const activeCols = this.getActiveColumns();
    const lowConfList = Array.isArray(row.lowConfidence) ? row.lowConfidence : [];

    formMount.innerHTML = `
      <div class="drawer-fields-grid" style="display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 16px;">
        ${activeCols.map(col => {
          const rawVal = row[col.key];
          const val = (rawVal === null || rawVal === undefined || rawVal === 'null' || rawVal === 'undefined') ? '' : String(rawVal);
          const isLowConf = lowConfList.includes(col.key);
          const err = row.errors[col.key];
          const warn = row.warnings[col.key];
          const tooltip = err || (isLowConf ? 'Low OCR confidence — please verify' : (warn || ''));

          let inputClass = 'kt-field-input';
          if (err) inputClass += ' is-error';
          else if (isLowConf || warn) inputClass += ' is-low-confidence';

          const showIcon = Boolean(err || isLowConf || warn);
          let controlHtml = '';

          if (col.type === 'select') {
            const opts = (col.options || []).map(opt => {
              const oVal = typeof opt === 'object' ? opt.value : opt;
              const oLbl = typeof opt === 'object' ? opt.label : opt;
              const sel = val.toUpperCase() === String(oVal).toUpperCase() ? 'selected' : '';
              return `<option value="${this._esc(oVal)}" ${sel}>${this._esc(oLbl)}</option>`;
            }).join('');
            controlHtml = `
              <select
                id="drw_${col.key}"
                class="${inputClass}"
                data-drawer-col="${col.key}"
                ${tooltip ? `title="${this._esc(tooltip)}"` : ''}
              >${opts}</select>
            `;
          } else {
            const isDate = col.type === 'date' || col.key.toLowerCase().includes('date') || col.key === 'dob';
            const inputVal = isDate ? (/^\d{4}-\d{2}-\d{2}$/.test(val.trim()) ? val.trim() : '') : val;
            controlHtml = `
              <input
                type="${isDate ? 'date' : 'text'}"
                id="drw_${col.key}"
                class="${inputClass}"
                data-drawer-col="${col.key}"
                value="${this._esc(inputVal)}"
                placeholder="${this._esc(col.placeholder || col.label)}"
                ${tooltip ? `title="${this._esc(tooltip)}"` : ''}
              />
            `;
          }

          return `
            <div class="field-group" style="${col.wide ? 'grid-column: 1 / -1;' : ''} min-width:0;">
              <label class="field-label" for="drw_${col.key}">
                <span>${this._esc(col.label)}${col.required ? ' *' : ''}</span>
              </label>
              <div class="kt-field-wrap ${showIcon ? 'has-warn-icon' : ''}" id="drwWrap_${col.key}">
                ${controlHtml}
                <span class="kt-field-warn-badge ${err ? 'kt-field-err-badge' : ''}" id="drwBadge_${col.key}" style="${showIcon ? '' : 'display:none;'}" title="${this._esc(tooltip)}">${err ? '!' : '⚠'}</span>
              </div>
              <div class="drawer-field-error" id="drwErr_${col.key}" role="alert" style="font-size:12px; color:#991b1b; margin-top:4px; ${err ? '' : 'display:none;'}">${err ? this._esc(err) : ''}</div>
            </div>
          `;
        }).join('')}
      </div>
    `;
  }

  _handleDrawerFieldInput(colKey, rawVal) {
    if (!this.activeDrawerField || !colKey) return;
    const row = this.rows.find(r => r.id === this.activeDrawerField.rowId);
    if (!row) return;

    row[colKey] = rawVal ?? '';
    if (Array.isArray(row.lowConfidence) && row.lowConfidence.includes(colKey)) {
      row.lowConfidence = row.lowConfidence.filter(k => k !== colKey);
    }

    this.validateAllRows();
    this._syncDrawerValidationUi(row);
    this._patchRowAndSummaryDom(row.id);

    const container = this._container;
    if (container) {
      container.querySelectorAll(`[data-row-id="${row.id}"][data-col="${colKey}"]`).forEach(cellEl => {
        if (cellEl.value !== row[colKey]) cellEl.value = row[colKey];
      });
    }
  }

  _syncDrawerValidationUi(row) {
    const drawer = this._container?.querySelector('#verificationDrawer');
    if (!drawer || !row) return;

    const expiryMount = drawer.querySelector('#drawerExpiryWarningMount');
    if (expiryMount) {
      expiryMount.innerHTML = this._getExpiryWarningHtml(row.expiryDate, this.tripDates?.tripEnd);
    }

    const lowConfList = Array.isArray(row.lowConfidence) ? row.lowConfidence : [];
    this.getActiveColumns().forEach(col => {
      const inputEl = drawer.querySelector(`[data-drawer-col="${col.key}"]`);
      const wrapEl = drawer.querySelector(`#drwWrap_${col.key}`);
      const badgeEl = drawer.querySelector(`#drwBadge_${col.key}`);
      const errEl = drawer.querySelector(`#drwErr_${col.key}`);
      const err = row.errors[col.key] || '';
      const isLowConf = lowConfList.includes(col.key);
      const warn = row.warnings[col.key] || '';
      const tooltip = err || (isLowConf ? 'Low OCR confidence — please verify' : warn);

      if (inputEl) {
        inputEl.classList.remove('is-error', 'is-low-confidence', 'is-warning');
        if (err) inputEl.classList.add('is-error');
        else if (isLowConf || warn) inputEl.classList.add('is-low-confidence');
        if (tooltip) inputEl.setAttribute('title', tooltip);
        else inputEl.removeAttribute('title');
      }

      const showIcon = Boolean(err || isLowConf || warn);
      if (wrapEl) wrapEl.classList.toggle('has-warn-icon', showIcon);
      if (badgeEl) {
        badgeEl.style.display = showIcon ? '' : 'none';
        badgeEl.classList.toggle('kt-field-err-badge', Boolean(err));
        badgeEl.textContent = err ? '!' : '⚠';
        if (tooltip) badgeEl.setAttribute('title', tooltip);
      }
      if (errEl) {
        errEl.textContent = err;
        errEl.style.display = err ? '' : 'none';
      }
    });

    const btnSave = drawer.querySelector('#btnDrawerSave');
    if (btnSave) {
      const errCount = Object.keys(row.errors).length;
      btnSave.disabled = errCount > 0;
      btnSave.title = errCount > 0 ? 'Fix required fields before verifying' : '';
    }
  }

  _flushDrawerInputsToRow(row) {
    const drawer = this._container?.querySelector('#verificationDrawer');
    if (!drawer || !row) return;
    drawer.querySelectorAll('[data-drawer-col]').forEach(input => {
      const colKey = input.getAttribute('data-drawer-col');
      if (colKey) {
        row[colKey] = String(input.value || '').trim();
      }
    });
  }

  saveVerificationDrawer() {
    if (!this.activeDrawerField) return;
    const { rowId } = this.activeDrawerField;
    const currentIdx = this.rows.findIndex(r => r.id === rowId);
    const row = currentIdx !== -1 ? this.rows[currentIdx] : null;
    if (!row) return;

    this._flushDrawerInputsToRow(row);
    this.validateAllRows();

    if (Object.keys(row.errors).length > 0) {
      this._syncDrawerValidationUi(row);
      const firstErrKey = Object.keys(row.errors)[0];
      const errField = this._container?.querySelector(`#drw_${firstErrKey}`);
      if (errField) errField.focus();
      return;
    }

    row.verified = true;
    row.lowConfidence = [];
    row.warnings = {};
    this.getActiveColumns().forEach(col => {
      row.checkedByAgent = { ...(row.checkedByAgent || {}), [col.key]: true };
    });

    this.validateAllRows();
    this._patchRowAndSummaryDom(row.id);
    this._refreshTravellersMountOnly();

    // Find next unverified traveller (searching ahead first, then wrapping around)
    const nextUnverified = this._findNextUnverifiedRow(currentIdx);
    if (nextUnverified) {
      this.openTravellerDrawer(nextUnverified.id);
      if (this.onShowToast) {
        this.onShowToast(`Verified — opened ${nextUnverified.givenNames || 'next traveller'}`, 'success');
      }
    } else {
      this.closeVerificationDrawer();
      this.updateDom();
      if (this.onShowToast) this.onShowToast('All travellers verified.', 'success');
    }
  }

  _findNextUnverifiedRow(currentIdx) {
    if (this.rows.length <= 1) return null;
    for (let offset = 1; offset < this.rows.length; offset++) {
      const candidate = this.rows[(currentIdx + offset) % this.rows.length];
      if (!candidate.verified || Object.keys(candidate.errors).length > 0) {
        return candidate;
      }
    }
    return null;
  }

  goToNextTravellerInDrawer() {
    if (!this.activeDrawerField || this.rows.length <= 1) return;
    const currentIdx = this.rows.findIndex(r => r.id === this.activeDrawerField.rowId);
    if (currentIdx === -1) return;
    const row = this.rows[currentIdx];
    this._flushDrawerInputsToRow(row);
    this.validateAllRows();
    this._patchRowAndSummaryDom(row.id);
    this._refreshTravellersMountOnly();
    const nextRow = this.rows[(currentIdx + 1) % this.rows.length];
    if (nextRow) this.openTravellerDrawer(nextRow.id);
  }

  _handleCellChange(rowId, colKey, val, inputEl) {
    const row = this.rows.find(r => r.id === rowId);
    if (!row) return;

    row[colKey] = (val === 'null' || val === 'undefined' || val === null || val === undefined) ? '' : val;

    if (row.lowConfidence && row.lowConfidence.includes(colKey)) {
      row.lowConfidence = row.lowConfidence.filter(k => k !== colKey);
    }

    if (colKey === 'city') {
      const cityStr = String(row.city || '');
      const pinMatch = cityStr.match(/\b([1-9]\d{5})\b/);
      if (pinMatch) {
        const foundPin = pinMatch[1];
        if (!row.pinCode) {
          row.pinCode = foundPin;
          row.pin = foundPin;
        }
        row.city = cleanCity(cityStr);
        if (inputEl) inputEl.value = row.city;
      } else {
        row.city = cleanCity(cityStr);
      }
    }

    if (colKey === 'pinCode' || colKey === 'pin') {
      row.pin = row[colKey];
      row.pinCode = row[colKey];
      const pinVal = String(row[colKey] || '').trim();
      if (/^\d{6}$/.test(pinVal)) {
        lookupPinCode(pinVal).then(info => {
          if (info) {
            let changed = false;
            if (!row.city && info.city) { row.city = info.city; changed = true; }
            if (!row.state && info.state) { row.state = info.state; changed = true; }
            if (changed) {
              this.validateAllRows();
              this._patchRowAndSummaryDom(rowId);
            }
          }
        }).catch(() => {});
      }
    }

    this.validateAllRows();
    this._patchRowAndSummaryDom(rowId);
  }

  _patchRowAndSummaryDom() {
    if (!this._container) return;
    const summary = this.getSummaryCounts();

    const sentenceEl = this._container.querySelector('#grpSummarySentence');
    if (sentenceEl) sentenceEl.textContent = this._buildSummarySentence(summary);

    const chipsEl = this._container.querySelector('#grpFilterChips');
    if (chipsEl) {
      chipsEl.innerHTML = this._renderFilterChipsHtml(summary);
    }

    this.rows.forEach(row => {
      this._container.querySelectorAll(`[data-row-id="${row.id}"] .td-status`).forEach(cell => {
        cell.innerHTML = this._getRowStatusChip(row);
      });
      this._container.querySelectorAll(`tr.grid-row[data-row-id="${row.id}"]`).forEach(tr => {
        tr.classList.remove('verified', 'to_verify', 'needs_fix', 'ready', 'check', 'error');
        tr.classList.add(row.status);
      });
    });
  }

  updateDom() {
    if (!this._container) return;
    const gridEl = this._container.querySelector('#groupGridContainer');
    if (gridEl) {
      gridEl.outerHTML = this.render();
      this.attachEvents(this._container);
    }
  }
}
