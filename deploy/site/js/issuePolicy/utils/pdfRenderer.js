/**
 * Client-Side PDF to Image Renderer using Mozilla PDF.js (UMD)
 * Renders all pages of a PDF (up to maxPages = 6) into crisp high-resolution JPEG images.
 * Completely eliminates server-side Ghostscript, pdf-lib, and Dompdf dependencies.
 */

export async function renderPdfPagesToImages(pdfFile, maxPages = 6) {
  if (typeof window === 'undefined') {
    return [pdfFile];
  }

  if (!window.pdfjsLib) {
    console.warn('[PDF Renderer] pdfjsLib not found on window, falling back to raw file.');
    return [pdfFile];
  }

  if (!window.pdfjsLib.GlobalWorkerOptions.workerSrc) {
    window.pdfjsLib.GlobalWorkerOptions.workerSrc = 'js/vendor/pdf.worker.min.js';
  }

  try {
    const arrayBuffer = await pdfFile.arrayBuffer();
    const loadingTask = window.pdfjsLib.getDocument({ data: arrayBuffer });
    const pdfDoc = await loadingTask.promise;
    const numPages = Math.min(pdfDoc.numPages, maxPages);
    const imageFiles = [];

    const baseName = pdfFile.name.replace(/\.[^/.]+$/, '');

    for (let pageNum = 1; pageNum <= numPages; pageNum++) {
      const page = await pdfDoc.getPage(pageNum);

      // Scale to guarantee width >= 1200px for OCR clarity (backend requires width >= 980px)
      const baseViewport = page.getViewport({ scale: 1.0 });
      const targetWidth = Math.max(1200, baseViewport.width * 1.5);
      const scale = targetWidth / baseViewport.width;
      const viewport = page.getViewport({ scale });

      const canvas = document.createElement('canvas');
      canvas.width = Math.floor(viewport.width);
      canvas.height = Math.floor(viewport.height);
      const ctx = canvas.getContext('2d');

      await page.render({
        canvasContext: ctx,
        viewport: viewport
      }).promise;

      const blob = await new Promise((resolve) => {
        canvas.toBlob((b) => resolve(b), 'image/jpeg', 0.92);
      });

      if (blob) {
        const imgFile = new File([blob], `${baseName}_page_${pageNum}.jpg`, {
          type: 'image/jpeg',
          lastModified: Date.now()
        });
        imageFiles.push(imgFile);
      }
    }

    return imageFiles.length > 0 ? imageFiles : [pdfFile];
  } catch (err) {
    console.error('[PDF Renderer] Failed to render PDF to images:', err);
    return [pdfFile];
  }
}

/**
 * Generates an instant thumbnail URL from the first page of a PDF file.
 */
export async function renderPdfThumbnail(pdfFile) {
  if (!window.pdfjsLib) return null;
  if (!window.pdfjsLib.GlobalWorkerOptions.workerSrc) {
    window.pdfjsLib.GlobalWorkerOptions.workerSrc = 'js/vendor/pdf.worker.min.js';
  }

  try {
    const arrayBuffer = await pdfFile.arrayBuffer();
    const loadingTask = window.pdfjsLib.getDocument({ data: arrayBuffer });
    const pdfDoc = await loadingTask.promise;
    if (pdfDoc.numPages < 1) return null;

    const page = await pdfDoc.getPage(1);
    const viewport = page.getViewport({ scale: 0.35 });

    const canvas = document.createElement('canvas');
    canvas.width = Math.floor(viewport.width);
    canvas.height = Math.floor(viewport.height);
    const ctx = canvas.getContext('2d');

    await page.render({ canvasContext: ctx, viewport }).promise;

    return canvas.toDataURL('image/jpeg', 0.7);
  } catch (err) {
    console.warn('[PDF Renderer] Thumbnail generation failed:', err);
    return null;
  }
}
