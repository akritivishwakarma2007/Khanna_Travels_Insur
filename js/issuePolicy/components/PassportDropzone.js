/**
 * Unified Passport Dropzone Component (shared by Individual and Group upload steps).
 * Renders a compact dashed dropzone (~150px), compact file status chips with progress,
 * green tick / red cross + Retry, and a single concise consent footnote.
 */
import { ISSUE_POLICY_CONFIG } from '../config.js';
import { renderPdfThumbnail } from '../utils/pdfRenderer.js';

function escapeHtml(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export class PassportDropzone {
  /**
   * @param {Object} options
   * @param {'single'|'multiple'} [options.mode]
   * @param {boolean} [options.compact]
   * @param {Array<Object>} [options.initialFiles]
   * @param {Object|null} [options.initialBackFile]
   * @param {Function|null} [options.onFilesChanged]
   * @param {Function|null} [options.onExtractRequested]
   * @param {Function|null} [options.onRetryRequested]
   */
  constructor({
    mode = 'single',
    compact = false,
    initialFiles = [],
    initialBackFile = null,
    onFilesChanged = null,
    onExtractRequested = null,
    onRetryRequested = null
  } = {}) {
    this.mode = mode;
    this.compact = Boolean(compact);
    this.files = [...initialFiles];
    this.backFile = initialBackFile;
    this.onFilesChanged = onFilesChanged;
    this.onExtractRequested = onExtractRequested;
    this.onRetryRequested = onRetryRequested;
    this.isExtracting = false;
    this._container = null;
    this._createdUrls = [];
  }

  destroy() {
    this._createdUrls.forEach(url => URL.revokeObjectURL(url));
    this._createdUrls = [];
  }

  /**
   * Validates a single file against configuration rules.
   * @param {File} file
   * @returns {{ valid: boolean, reason?: string }}
   */
  validateFile(file) {
    const { acceptedMimeTypes, acceptedExtensions, maxSizeBytes, maxSizeMB } = ISSUE_POLICY_CONFIG.FILES;

    if (file.size > maxSizeBytes) {
      return {
        valid: false,
        reason: `Exceeds ${maxSizeMB} MB limit (${(file.size / (1024 * 1024)).toFixed(1)} MB)`
      };
    }

    const ext = '.' + String(file.name || '').split('.').pop().toLowerCase();
    const typeValid = acceptedMimeTypes.includes(file.type) || acceptedExtensions.includes(ext);

    if (!typeValid) {
      return {
        valid: false,
        reason: `Unsupported format (${ext || file.type}). Use JPG, PNG, or PDF`
      };
    }

    return { valid: true };
  }

  /**
   * Adds new files from drag-drop or file input.
   * In single/individual mode, accepts up to 2 files total (front + back).
   * @param {FileList|File[]} newFileList
   * @returns {{ accepted: number, skipped: Array<{ name: string, reason: string }>, addedIds: string[] }}
   */
  addFiles(newFileList) {
    const skipped = [];
    const addedIds = [];
    let acceptedCount = 0;
    const fileArray = Array.from(newFileList || []);

    for (const file of fileArray) {
      if (this.mode === 'single' && this.files.length >= 2) {
        skipped.push({ name: file.name, reason: 'Maximum 2 files allowed (front + back)' });
        continue;
      }

      const val = this.validateFile(file);
      if (!val.valid) {
        skipped.push({ name: file.name, reason: val.reason });
        continue;
      }

      const thumb = file.type && file.type.startsWith('image/') ? URL.createObjectURL(file) : null;
      if (thumb) this._createdUrls.push(thumb);

      const id = 'file-' + Date.now() + '-' + Math.random().toString(36).slice(2, 7);
      const fileRecord = {
        id,
        file,
        name: file.name,
        size: file.size,
        type: file.type,
        thumbnail: thumb,
        back: null,
        status: 'ready',
        stage: 'Queued…',
        percent: 0,
        error: null,
        data: null
      };

      if (!thumb && (file.type === 'application/pdf' || String(file.name || '').toLowerCase().endsWith('.pdf'))) {
        renderPdfThumbnail(file).then(thumbUrl => {
          if (thumbUrl) {
            fileRecord.thumbnail = thumbUrl;
            this.updateDom();
          }
        }).catch(() => {});
      }

      this.files.push(fileRecord);
      addedIds.push(id);
      acceptedCount++;
    }

    this._notifyChange(skipped, addedIds);
    this.updateDom();
    return { accepted: acceptedCount, skipped, addedIds };
  }

  removeFile(fileId) {
    const idx = this.files.findIndex(f => f.id === fileId);
    if (idx !== -1) {
      if (this.files[idx].thumbnail) URL.revokeObjectURL(this.files[idx].thumbnail);
      if (this.files[idx].back?.thumbnail) URL.revokeObjectURL(this.files[idx].back.thumbnail);
      this.files.splice(idx, 1);
      this._notifyChange([], []);
      this.updateDom();
    }
  }

  updateFileStatus(indexOrId, updates) {
    const item = typeof indexOrId === 'number'
      ? this.files[indexOrId]
      : this.files.find(f => f.id === indexOrId);
    if (!item) return;
    Object.assign(item, updates);
    this.updateDom();
  }

  _notifyChange(skipped = [], addedIds = []) {
    if (typeof this.onFilesChanged === 'function') {
      this.onFilesChanged(this.files, skipped, this.backFile, addedIds);
    }
  }

  render() {
    const acceptStr = ISSUE_POLICY_CONFIG.FILES.acceptedExtensions.join(',');
    const maxSizeStr = ISSUE_POLICY_CONFIG.FILES.maxSizeMB;
    const consentText = ISSUE_POLICY_CONFIG.CONSENT_TEXT;

    return `
      <div class="dropzone-wrapper" id="dropzoneWrapper">
        <div
          class="dz-drop-box${this.isExtracting ? ' is-busy' : ''}"
          id="dropArea"
          tabindex="0"
          role="button"
          aria-label="Drop passport here or browse files"
        >
          <input
            type="file"
            id="filePickerInput"
            class="dropzone-hidden-input"
            accept="${acceptStr}"
            multiple
            tabindex="-1"
          />
          <div class="dz-drop-icon" aria-hidden="true">
            <svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
              <path d="M4 14.899A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.242" />
              <path d="M12 12v9" />
              <path d="m8 16 4-4 4 4" />
            </svg>
          </div>
          <p class="dz-primary-line">
            Drop passport here or <button type="button" class="dz-browse-link" id="btnChooseFiles">Browse</button>
          </p>
          <p class="dz-secondary-line">JPG, PNG, PDF &middot; up to ${maxSizeStr} MB each</p>
        </div>

        ${this.files.length > 0 ? this._renderFileChips() : ''}

        <p class="dz-consent-footnote" role="note">${escapeHtml(consentText)}</p>
      </div>
    `;
  }

  _renderFileChips() {
    const chipsHtml = this.files.map((fileObj) => {
      const safeName = escapeHtml(fileObj.name);
      const safeError = fileObj.error ? escapeHtml(fileObj.error) : "Couldn't read passport";
      const pct = Math.max(0, Math.min(100, Math.round(Number(fileObj.percent) || 0)));

      let statusEl = '';
      if (fileObj.status === 'reading') {
        statusEl = `
          <span class="dz-chip-status is-reading" aria-label="Extracting ${pct}%">
            <span class="spinner-inline" aria-hidden="true"></span>
            <span>${pct > 0 ? `${pct}%` : 'Reading…'}</span>
          </span>
        `;
      } else if (fileObj.status === 'extracted') {
        statusEl = `<span class="dz-chip-status is-ok" aria-label="Extracted" title="Extracted">✓</span>`;
      } else if (fileObj.status === 'failed') {
        statusEl = `
          <span class="dz-chip-status is-failed" title="${safeError}" aria-label="Failed: ${safeError}">✕</span>
          <button
            type="button"
            class="dz-chip-retry"
            data-action="retry-file"
            data-id="${escapeHtml(fileObj.id)}"
            title="${safeError}"
          >Retry</button>
        `;
      } else {
        statusEl = `<span class="dz-chip-status is-ready">Queued</span>`;
      }

      return `
        <div
          class="dz-file-chip ${escapeHtml(fileObj.status || 'ready')}"
          id="chip-${escapeHtml(fileObj.id)}"
          ${fileObj.status === 'failed' ? `title="${safeError}"` : ''}
        >
          <span class="dz-chip-name" title="${safeName}">${safeName}</span>
          ${statusEl}
          <button
            type="button"
            class="dz-chip-remove"
            data-action="remove-file"
            data-id="${escapeHtml(fileObj.id)}"
            aria-label="Remove ${safeName}"
            title="Remove"
          >×</button>
        </div>
      `;
    }).join('');

    const failedItems = this.files.filter(f => f.status === 'failed' && f.error);
    const errorNotesHtml = failedItems.length > 0
      ? `<div class="dz-chip-errors" role="alert">
          ${failedItems.map(f => `<div class="dz-chip-error-line"><strong>${escapeHtml(f.name)}:</strong> ${escapeHtml(f.error)}</div>`).join('')}
        </div>`
      : '';

    return `
      <div class="dz-file-chips-wrap" aria-live="polite">
        <div class="dz-file-chips">
          ${chipsHtml}
        </div>
        ${errorNotesHtml}
      </div>
    `;
  }

  attachEvents(container) {
    this._container = container;
    const wrapper = container.querySelector('#dropzoneWrapper');
    if (!wrapper) return;

    const dropArea = wrapper.querySelector('#dropArea');
    const fileInput = wrapper.querySelector('#filePickerInput');
    const btnChoose = wrapper.querySelector('#btnChooseFiles');

    if (dropArea && fileInput) {
      dropArea.addEventListener('click', (e) => {
        if (!e.target.closest('button') || e.target.closest('#btnChooseFiles')) {
          fileInput.click();
        }
      });

      if (btnChoose) {
        btnChoose.addEventListener('click', (e) => {
          e.preventDefault();
          e.stopPropagation();
          fileInput.click();
        });
      }

      dropArea.addEventListener('keydown', (e) => {
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          fileInput.click();
        }
      });

      fileInput.addEventListener('change', (e) => {
        if (e.target.files && e.target.files.length > 0) {
          this.addFiles(e.target.files);
          fileInput.value = '';
        }
      });

      ['dragenter', 'dragover'].forEach(name => {
        dropArea.addEventListener(name, (e) => {
          e.preventDefault();
          e.stopPropagation();
          dropArea.classList.add('drag-active');
        });
      });

      ['dragleave', 'drop'].forEach(name => {
        dropArea.addEventListener(name, (e) => {
          e.preventDefault();
          e.stopPropagation();
          dropArea.classList.remove('drag-active');
        });
      });

      dropArea.addEventListener('drop', (e) => {
        const dt = e.dataTransfer;
        if (dt && dt.files && dt.files.length > 0) {
          this.addFiles(dt.files);
        }
      });
    }

    wrapper.querySelectorAll('[data-action="remove-file"]').forEach(btn => {
      btn.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        const id = btn.dataset.id;
        if (id) this.removeFile(id);
      });
    });

    wrapper.querySelectorAll('[data-action="retry-file"]').forEach(btn => {
      btn.addEventListener('click', (e) => {
        e.preventDefault();
        e.stopPropagation();
        const id = btn.dataset.id;
        const target = this.files.find(f => f.id === id);
        if (!target) return;
        target.status = 'ready';
        target.error = null;
        target.percent = 0;
        target.stage = 'Retrying…';
        this.updateDom();
        if (typeof this.onRetryRequested === 'function') {
          this.onRetryRequested(target, this);
        } else if (typeof this.onExtractRequested === 'function') {
          this.onExtractRequested(target, this);
        }
      });
    });
  }

  updateDom() {
    if (this._container) {
      this._container.innerHTML = this.render();
      this.attachEvents(this._container);
    }
  }
}
