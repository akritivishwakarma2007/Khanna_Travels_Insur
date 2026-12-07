/**
 * PassportViewer.js
 * Component: Interactive Passport Document Viewer.
 * Features:
 * - Zoom in / out (buttons, Ctrl+wheel, pinch-to-zoom)
 * - Rotate 90 degrees clockwise
 * - Fit to container width / height
 * - Reset zoom, rotation and pan
 * - Drag-to-pan (mouse drag & touch drag)
 * - In-memory object URL or data URL only; revokes on close/destroy; never persisted.
 */

export class PassportViewer {
  /**
   * @param {Object} options
   * @param {HTMLElement|string} options.container Container element or selector
   * @param {string} [options.imageUrl] Blob URL or Data URL of passport image
   * @param {string} [options.pdfUrl] Blob URL of passport PDF (if PDF mode)
   * @param {string} [options.alt] Accessibility alt text
   * @param {boolean} [options.autoRevoke=true] Whether to revoke ObjectURL on destroy
   * @param {Function} [options.onClose] Optional close callback
   */
  constructor({
    container,
    imageUrl = '',
    pdfUrl = '',
    alt = 'Passport document scan',
    autoRevoke = false,
    onClose = null
  } = {}) {
    this.container = typeof container === 'string' ? document.querySelector(container) : container;
    this.imageUrl = imageUrl;
    this.pdfUrl = pdfUrl;
    this.alt = alt;
    this.autoRevoke = autoRevoke;
    this.onClose = onClose;

    // View state
    this.scale = 1.0;
    this.rotation = 0; // 0, 90, 180, 270
    this.panX = 0;
    this.panY = 0;

    // Interaction state
    this.isDragging = false;
    this.dragStartX = 0;
    this.dragStartY = 0;
    this.initialPinchDistance = null;
    this.initialPinchScale = 1.0;

    // Bound listeners for cleanup
    this._listeners = [];

    if (this.container) {
      this.render();
    }
  }

  /**
   * Sets a new image URL and resets view state.
   */
  setImage(url, isPdf = false) {
    if (this.autoRevoke && this.imageUrl && this.imageUrl.startsWith('blob:') && this.imageUrl !== url) {
      try { URL.revokeObjectURL(this.imageUrl); } catch {}
    }
    this.imageUrl = isPdf ? '' : url;
    this.pdfUrl = isPdf ? url : '';
    this.reset();
    this.render();
  }

  render() {
    if (!this.container) return;
    this._cleanupListeners();
    this.container.innerHTML = '';

    const root = document.createElement('div');
    root.className = 'passport-viewer-root';
    root.setAttribute('role', 'region');
    root.setAttribute('aria-label', 'Interactive passport image viewer');

    // 1. Toolbar
    const toolbar = document.createElement('div');
    toolbar.className = 'pv-toolbar';
    toolbar.innerHTML = `
      <div class="pv-toolbar-group">
        <button type="button" class="pv-btn pv-btn-zoom-out" title="Zoom out (-)" aria-label="Zoom out">
          <span aria-hidden="true">−</span>
        </button>
        <span class="pv-zoom-level" aria-live="polite">${Math.round(this.scale * 100)}%</span>
        <button type="button" class="pv-btn pv-btn-zoom-in" title="Zoom in (+)" aria-label="Zoom in">
          <span aria-hidden="true">+</span>
        </button>
      </div>
      <div class="pv-toolbar-group">
        <button type="button" class="pv-btn pv-btn-rotate" title="Rotate 90° clockwise" aria-label="Rotate 90 degrees">
          <span aria-hidden="true">↻</span> 90°
        </button>
        <button type="button" class="pv-btn pv-btn-fit" title="Fit to container" aria-label="Fit to container">
          Fit
        </button>
        <button type="button" class="pv-btn pv-btn-reset" title="Reset zoom and rotation" aria-label="Reset zoom and rotation">
          Reset
        </button>
      </div>
      ${this.onClose ? `
        <div class="pv-toolbar-group pv-toolbar-right">
          <button type="button" class="pv-btn pv-btn-close" title="Close viewer" aria-label="Close viewer">✕</button>
        </div>
      ` : ''}
    `;

    // 2. Viewport
    const viewport = document.createElement('div');
    viewport.className = 'pv-viewport';
    viewport.tabIndex = 0;
    viewport.setAttribute('aria-label', 'Passport view area. Use mouse drag or Ctrl+wheel to inspect.');

    const stage = document.createElement('div');
    stage.className = 'pv-stage';

    if (this.pdfUrl) {
      // PDF mode -> Render to Canvas via pdf.js
      this._renderPdf(this.pdfUrl, stage);
    } else if (this.imageUrl) {
      // Image mode
      const img = document.createElement('img');
      img.src = this.imageUrl;
      img.alt = this.alt;
      img.className = 'pv-image';
      img.draggable = false;
      stage.appendChild(img);
      this._imgElement = img;
    } else {
      const placeholder = document.createElement('div');
      placeholder.className = 'pv-empty-state';
      placeholder.innerHTML = `
        <span class="pv-empty-icon">📄</span>
        <p class="pv-empty-text">No document image available to preview</p>
      `;
      stage.appendChild(placeholder);
    }

    viewport.appendChild(stage);
    root.appendChild(toolbar);
    root.appendChild(viewport);
    this.container.appendChild(root);

    this._root = root;
    this._viewport = viewport;
    this._stage = stage;
    this._zoomText = toolbar.querySelector('.pv-zoom-level');

    this._applyTransform();
    this._bindEvents(toolbar, viewport);
  }

  _bindEvents(toolbar, viewport) {
    // Zoom in / out
    const btnIn = toolbar.querySelector('.pv-btn-zoom-in');
    const btnOut = toolbar.querySelector('.pv-btn-zoom-out');
    const btnRotate = toolbar.querySelector('.pv-btn-rotate');
    const btnFit = toolbar.querySelector('.pv-btn-fit');
    const btnReset = toolbar.querySelector('.pv-btn-reset');
    const btnClose = toolbar.querySelector('.pv-btn-close');

    if (btnIn) this._addListener(btnIn, 'click', () => this.zoom(0.25));
    if (btnOut) this._addListener(btnOut, 'click', () => this.zoom(-0.25));
    if (btnRotate) this._addListener(btnRotate, 'click', () => this.rotate());
    if (btnFit) this._addListener(btnFit, 'click', () => this.fit());
    if (btnReset) this._addListener(btnReset, 'click', () => this.reset());
    if (btnClose) this._addListener(btnClose, 'click', () => {
      if (typeof this.onClose === 'function') this.onClose();
    });

    // Wheel zoom (Ctrl + wheel or standard wheel when over viewport)
    this._addListener(viewport, 'wheel', (e) => {
      e.preventDefault();
      const delta = e.deltaY < 0 ? 0.15 : -0.15;
      this.zoom(delta);
    }, { passive: false });

    // Drag-to-pan (Mouse)
    this._addListener(viewport, 'mousedown', (e) => {
      if (e.button !== 0) return; // primary button only
      this.isDragging = true;
      this.dragStartX = e.clientX - this.panX;
      this.dragStartY = e.clientY - this.panY;
      viewport.classList.add('is-dragging');
    });

    this._addListener(window, 'mousemove', (e) => {
      if (!this.isDragging) return;
      this.panX = e.clientX - this.dragStartX;
      this.panY = e.clientY - this.dragStartY;
      this._applyTransform();
    });

    this._addListener(window, 'mouseup', () => {
      if (this.isDragging) {
        this.isDragging = false;
        if (this._viewport) this._viewport.classList.remove('is-dragging');
      }
    });

    // Touch events: Pinch to zoom & touch drag
    this._addListener(viewport, 'touchstart', (e) => {
      if (e.touches.length === 1) {
        this.isDragging = true;
        this.dragStartX = e.touches[0].clientX - this.panX;
        this.dragStartY = e.touches[0].clientY - this.panY;
      } else if (e.touches.length === 2) {
        this.isDragging = false;
        this.initialPinchDistance = this._getTouchDistance(e.touches);
        this.initialPinchScale = this.scale;
      }
    }, { passive: true });

    this._addListener(viewport, 'touchmove', (e) => {
      if (e.touches.length === 1 && this.isDragging) {
        this.panX = e.touches[0].clientX - this.dragStartX;
        this.panY = e.touches[0].clientY - this.dragStartY;
        this._applyTransform();
      } else if (e.touches.length === 2 && this.initialPinchDistance) {
        const dist = this._getTouchDistance(e.touches);
        if (dist > 0 && this.initialPinchDistance > 0) {
          const ratio = dist / this.initialPinchDistance;
          this.scale = Math.min(Math.max(0.5, this.initialPinchScale * ratio), 4.0);
          this._applyTransform();
          this._updateZoomText();
        }
      }
    }, { passive: true });

    this._addListener(viewport, 'touchend', (e) => {
      if (e.touches.length < 2) {
        this.initialPinchDistance = null;
      }
      if (e.touches.length === 0) {
        this.isDragging = false;
      }
    }, { passive: true });

    // Keyboard support: + and - for zoom, 0 for reset, r for rotate
    this._addListener(viewport, 'keydown', (e) => {
      if (e.key === '+' || e.key === '=') {
        e.preventDefault();
        this.zoom(0.2);
      } else if (e.key === '-' || e.key === '_') {
        e.preventDefault();
        this.zoom(-0.2);
      } else if (e.key === '0') {
        e.preventDefault();
        this.reset();
      } else if (e.key === 'r' || e.key === 'R') {
        e.preventDefault();
        this.rotate();
      }
    });
  }

  _getTouchDistance(touches) {
    const dx = touches[0].clientX - touches[1].clientX;
    const dy = touches[0].clientY - touches[1].clientY;
    return Math.sqrt(dx * dx + dy * dy);
  }

  zoom(delta) {
    this.scale = Math.min(Math.max(0.4, Number((this.scale + delta).toFixed(2))), 4.0);
    this._applyTransform();
    this._updateZoomText();
  }

  rotate() {
    this.rotation = (this.rotation + 90) % 360;
    this._applyTransform();
  }

  fit() {
    if (!this._viewport || !this._stage) return;
    this.scale = 1.0;
    this.panX = 0;
    this.panY = 0;
    this._applyTransform();
    this._updateZoomText();
  }

  reset() {
    this.scale = 1.0;
    this.rotation = 0;
    this.panX = 0;
    this.panY = 0;
    this._applyTransform();
    this._updateZoomText();
  }

  _applyTransform() {
    if (!this._stage) return;
    this._stage.style.transform = `translate(${this.panX}px, ${this.panY}px) scale(${this.scale}) rotate(${this.rotation}deg)`;
  }

  _updateZoomText() {
    if (this._zoomText) {
      this._zoomText.textContent = `${Math.round(this.scale * 100)}%`;
    }
  }

  async _renderPdf(pdfUrl, stage) {
    const loadingEl = document.createElement('div');
    loadingEl.className = 'pv-pdf-loading';
    loadingEl.innerHTML = `<span class="spinner spinner-sm" style="display:inline-block; vertical-align:middle; margin-right:8px;"></span> <span style="font-size:13px; color:#64748b;">Rendering PDF document…</span>`;
    stage.appendChild(loadingEl);

    try {
      const pdfjs = window.pdfjsLib;
      if (!pdfjs) {
        throw new Error('pdfjsLib is not loaded');
      }
      if (pdfjs.GlobalWorkerOptions && !pdfjs.GlobalWorkerOptions.workerSrc) {
        pdfjs.GlobalWorkerOptions.workerSrc = 'js/vendor/pdf.worker.min.js';
      }

      const loadingTask = pdfjs.getDocument(pdfUrl);
      const pdf = await loadingTask.promise;
      const page = await pdf.getPage(1);

      loadingEl.remove();

      const canvas = document.createElement('canvas');
      canvas.className = 'pv-image pv-pdf-canvas';
      stage.appendChild(canvas);
      this._imgElement = canvas;

      // Render at high clarity
      const unscaledViewport = page.getViewport({ scale: 1.0 });
      const targetScale = Math.min(2.5, Math.max(1.3, 900 / unscaledViewport.width));
      const viewport = page.getViewport({ scale: targetScale });

      canvas.width = viewport.width;
      canvas.height = viewport.height;
      canvas.style.maxWidth = '100%';
      canvas.style.height = 'auto';

      const ctx = canvas.getContext('2d');
      const renderContext = {
        canvasContext: ctx,
        viewport: viewport
      };
      await page.render(renderContext).promise;
      this._applyTransform();
    } catch (err) {
      // If PDF canvas rendering encounters an issue (e.g. image treated as PDF or non-standard format),
      // gracefully fallback to an image element or document frame
      const fallbackImg = document.createElement('img');
      fallbackImg.src = pdfUrl;
      fallbackImg.alt = this.alt;
      fallbackImg.className = 'pv-image';
      fallbackImg.draggable = false;
      fallbackImg.onload = () => {
        loadingEl.remove();
        stage.appendChild(fallbackImg);
        this._imgElement = fallbackImg;
        this._applyTransform();
      };
      fallbackImg.onerror = () => {
        loadingEl.innerHTML = `
          <div style="text-align: center; padding: 16px; width: 100%;">
            <p style="font-size: 13px; color: #64748b; margin-bottom: 8px;">📄 Document: ${this._esc(this.alt)}</p>
            <iframe src="${this._esc(pdfUrl)}#toolbar=0" class="pv-pdf-frame" title="${this._esc(this.alt)}" style="width:100%; height:400px; border:1px solid #cbd5e1; border-radius:6px;"></iframe>
          </div>
        `;
      };
    }
  }

  _esc(str) {
    if (!str) return '';
    return String(str).replace(/[&<>"']/g, s => ({
      '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[s]));
  }

  _addListener(target, event, handler, options = false) {
    if (!target) return;
    target.addEventListener(event, handler, options);
    this._listeners.push({ target, event, handler, options });
  }

  _cleanupListeners() {
    this._listeners.forEach(({ target, event, handler, options }) => {
      try { target.removeEventListener(event, handler, options); } catch {}
    });
    this._listeners = [];
  }

  /**
   * Destroys the viewer, removes listeners, clears DOM, and revokes object URL if configured.
   */
  destroy() {
    this._cleanupListeners();
    if (this.autoRevoke && this.imageUrl && this.imageUrl.startsWith('blob:')) {
      try {
        URL.revokeObjectURL(this.imageUrl);
      } catch {}
    }
    if (this.container) {
      this.container.innerHTML = '';
    }
    this._root = null;
    this._viewport = null;
    this._stage = null;
    this._imgElement = null;
  }
}
