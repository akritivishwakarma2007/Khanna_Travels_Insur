# KHANNA TRAVELS — MIGRATION NOTES & ARCHITECTURAL DECISIONS

## 1. Amendments Log (Incorporated into Phase 1)

1. **Region Field & Rates Unique Constraint**:
   - `region` in `rates` and `quotes` tables is configured as `VARCHAR(40)` rather than an ENUM to support future regions (e.g. `Schengen`, `Asia`, `Worldwide`) without schema migrations.
   - Added `UNIQUE KEY uk_rates_slab (plan_id, coverage, region, age_from, age_to, days_from, days_to)` to prevent duplicate rate slabs and ensure idempotent seed imports.

2. **Database Timezone & ISO Format**:
   - All MariaDB connections run `SET time_zone = '+00:00'`.
   - `Response::isoNow()` and `Response::formatIso()` produce ISO 8601 strings with milliseconds and UTC `Z` (e.g., `2026-11-24T10:14:32.456Z`), matching Node.js `new Date().toISOString()`.

3. **Numeric & JSON Column Sanitization**:
   - `Response::sanitizeRow()` automatically casts MariaDB `DECIMAL` strings (e.g. `"1250.00"`) to numbers (`1250`), decodes JSON columns (`quote_data`, `customer_data`, `traveller_summary`, `quote_details`), and maintains dual IDs (`id` and `_id`) for frontend backwards compatibility.

4. **Cryptographic Engine (`Crypto.php`)**:
   - Moved to foundational infrastructure. Ported with 100% binary parity to Node.js `server/utils/crypto.js`:
     - Algorithm: `aes-256-gcm`
     - Key derivation: SHA-256 binary digest of `DATA_ENCRYPTION_KEY`
     - IV: 12 bytes via `random_bytes(12)`
     - Authentication Tag: 16 bytes
     - Serialized string: `${ivHex}:${authTagHex}:${ciphertextHex}`
   - Any string encrypted in Node.js can be decrypted by PHP, and vice versa.

5. **Settings & Health Diagnostic Parity**:
   - `GET /api/admin/health` will return both `hasMongoUri` (set to `true` if MariaDB is configured, so frontend doesn't show missing config warnings) and `hasDbConfig`.
   - `POST /api/admin/health/sync-offline` is implemented as an immediate no-op success: `{ "success": true, "message": "Database is synchronized." }`.

6. **Persistent Rate Limiting (`rate_limits` table)**:
   - Added `rate_limits` table to `schema.sql`. Used for 30 requests/min passport OCR throttling and brute-force login protection without Redis or long-running processes.

7. **Protection on `/api/rates/extract-doc`**:
   - Document extraction route will be guarded by admin authentication and rate-limited.

8. **Passport Privacy & Search Analysis (Amendment 8)**:
   - **How `Policy.js` handled it in Node.js**:
     - Detailed passenger records were encrypted in `travellersEncrypted`.
     - However, `travellerSummary.passportNumber` stored the primary traveller's passport number unmasked (e.g. `M1234567`), which was displayed in the UI table list (`issuedPoliciesView.js` line 142) and searched via a case-insensitive regex `new RegExp(query, 'i')`.
   - **How MariaDB handles it**:
     - All sensitive traveller PII remains encrypted in `travellers_encrypted`.
     - `primary_passport` column stores the primary traveller passport for summary display and partial search (`LIKE :query%`), identical to Node.js behavior.
     - `passport_blind_index` (HMAC-SHA256) column is provided for exact hash matching if an agency requires masking `primary_passport` in strict privacy compliance modes.

9. **In-Browser PDF Rendering (`pdf.js`)**:
   - Up to 6 passport PDF pages will be rasterized to JPEG canvases in the browser using a pinned UMD build of `pdf.js` (`v3.11.174`), avoiding server-side Ghostscript/Dompdf dependencies.

10. **Agent Identity (`x-agent-id`) & Strict Auth (Amendment 10)**:
    - **Real Node.js Behavior**:
      - In `server/middleware/agentAuth.js`, `extractAgent` inspected `Authorization: Bearer <token>` or `x-admin-token`.
      - If the token was a valid admin token, `req.isAdmin = true`, `req.agentId = ADMIN_EMAIL`.
      - If NO admin token was present, it read `x-agent-id` header or `?agentId=...`. If missing, it defaulted to `agent_default` with `isAdmin = false`.
      - Consequently, endpoints like `POST /api/policy/issue` and `GET /api/quotes` could be called by anyone without authentication.
    - **Production Migration Decision**:
      - We have introduced `'strict_agent_auth' => true` in `config.php`.
      - When `strict_agent_auth` is `true`, requests without a valid admin token or registered `x-agent-id` are rejected with HTTP 401 on PII endpoints.
      - Can be set to `false` for development/staging environments mirroring legacy Node.js lax behavior.

---

## 2. Phase 1 Verification & Test Guide

### Local / cPanel Verification Steps for Phase 1

1. **Verify Files Created**:
   - `quotation_app/config.php`
   - `quotation_app/config.example.php`
   - `quotation_app/src/bootstrap.php`
   - `quotation_app/src/Database.php`
   - `quotation_app/src/Response.php`
   - `quotation_app/src/Router.php`
   - `quotation_app/src/Crypto.php`
   - `quotation_app/routes/health.php`
   - `quotation_app/sql/schema.sql`
   - `api/index.php`
   - `.htaccess`

2. **Test Scenario A: Testing with PHP Built-in Server (Local or cPanel Terminal)**
   From the project root:
   ```bash
   php -S 127.0.0.1:8000
   ```
   In a separate terminal or browser:
   ```bash
   curl -i http://127.0.0.1:8000/api/health
   ```
   **Expected Output**:
   ```http
   HTTP/1.1 200 OK
   Content-Type: application/json; charset=utf-8
   X-Content-Type-Options: nosniff

   {"status":"ok","db":"disconnected","time":"2026-11-24T10:15:30.123Z"}
   ```
   *(Shows `"db": "disconnected"` if MariaDB is not yet running, or `"db": "connected"` when MariaDB credentials in `config.php` are configured).*

3. **Test Scenario B: Testing 404 Route Handling**
   ```bash
   curl -i http://127.0.0.1:8000/api/nonexistent
   ```
   **Expected Output**:
   ```http
   HTTP/1.1 404 Not Found
   Content-Type: application/json; charset=utf-8

   {"error":"API endpoint not found"}
   ```

4. **Test Scenario C: Testing on cPanel (Apache + Passenger / FastCGI)**
   - Upload `quotation_app/` to `/home/USER/quotation_app/`.
   - Upload `index.html`, `css/`, `js/`, `logo.png`, `.htaccess`, and `api/` to `public_html/quotation/`.
   - Visit: `https://yourdomain.com/quotation/api/health`.
   - Output must return HTTP 200 with JSON matching Node.js `/api/health`.


---

## 3. Phase 7: Passport Pipeline & Client-Side PDF.js

### 1. In-Browser PDF Rendering via Mozilla PDF.js v3.11.174
- **Problem**: In shared cPanel hosting, neither `Ghostscript`, `ImageMagick`, nor `pdf-lib` (Node.js) are reliable or installed. Dompdf only generates PDFs, it cannot rasterize existing PDF pages to image bitmaps.
- **Solution**:
  - Vendored pinned Mozilla PDF.js UMD build (`js/vendor/pdf.min.js` and `js/vendor/pdf.worker.min.js`).
  - Added [pdfRenderer.js](file:///e:/quatation%20-%20Copy/js/issuePolicy/utils/pdfRenderer.js): renders each page of an uploaded PDF (up to 6 pages) onto an HTML `<canvas>` at a high resolution scale ($\ge 1200\text{ px}$ width).
  - Canvases are converted to JPEG blobs and forwarded to `/api/passport/extract` via FormData.
  - Multi-page PDFs (e.g. 2-page scans containing both front and back) are split directly in the browser into `front` and `back` image files.
  - `PassportDropzone.js` uses `renderPdfThumbnail` to render crisp instant page 1 thumbnails for PDF uploads.

### 2. Image Preprocessing with PHP GD & EXIF
- `ImagePreprocessor.php`:
  - Enforces minimum width $\ge 980\text{ px}$. Throws `IMAGE_TOO_SMALL` if below threshold.
  - EXIF orientation auto-rotation (orientations 3: 180°, 6: 90° CW, 8: 90° CCW).
  - Contrast boost (`IMG_FILTER_CONTRAST, -15`) and brightness tuning.
  - Bottom 25% MRZ zone crop with grayscale enhancement.

### 3. MRZ Reader & TD3 Check Digits
- `MrzReader.php`:
  - 100% exact mathematical parity with ICAO 9303 Part 4 (TD3: 2 lines of 44 characters) using 7-3-1 repeating weights.
  - Line 1 cleaner: handles OCR chevron misreads (`«`, `‹`, `(`, `[`, `{` $\to$ `<`), runs of `K`, separator `<<`, padding/trimming to 44 chars.
  - Line 2 validator: calculates and validates check digits for Passport Number, DOB, Expiry Date, and Composite checksum.
  - Name reconciliation: splits Line 1 into surname and given names, empty surname handling (`P<IND<<GIVEN`), and fuzzy name matching.

### 4. Indian Address Parser & PIN Code Deductions
- `AddressParser.php`:
  - 36 Indian states and union territories plus aliases (e.g., `AP`, `MH`, `DL`, `UP`, `WB`).
  - Automatic OCR character repair in 6-digit PIN candidates (`O` $\to$ `0`, `I`/`l`/`|` $\to$ `1`, `S` $\to$ `5`, `B` $\to$ `8`).
  - Offline local PIN map and 2-digit PIN prefix state deduction.
  - Remainder address line cleaning with punctuation normalization.

### 5. Multi-Provider OCR Orchestration
- `OcrService.php`:
  - Calls AZAPI.ai first with `CURLOPT_POSTFIELDS` multipart form data.
  - Automatic classification of responses into Data Page (front) vs Back Page.
  - Fallback and augmentation via Google Gemini Vision AI (`gemini-3.5-flash-lite`, `gemini-3.8-flash`) if MRZ or name separation is missing.
  - Attaches in-memory preview image data URL for side-panel verification.

### 6. Automated Verification Suites
- `test-mrz-validation.php`: 26 automated unit tests covering ICAO 9303 math, tamper detection, name matching, and row validation rules.
- `test-ocr-normalizer.php`: 63 automated unit tests covering date normalization, sex mapping, text cleaning, MRZ cleanup, side merging, and empty file validation.


---

## 4. Phase 8: Visa Links, Admin Health Diagnostic & Rate Document Importer

### 1. Visa Portal Directory (`/api/visa-links`)
- Full CRUD mounted at `/api/visa-links` (`GET`, `GET /:id`, `POST`, `PUT /:id`, `DELETE /:id`).
- On first query (`GET /api/visa-links`), if the `visa_links` table is empty ($count = 0$), it automatically seeds from `quotation_app/sql/visa-links.json` (idempotently checking by title and URL).
- Admin guard (`Auth::requireAdmin()`) protects write and delete operations.

### 2. Admin System Diagnostic (`GET /api/admin/health`)
- Authenticated endpoint providing real-time system diagnostics.
- Returns database ping latency (`dbPingMs`), connection status, table record counts (companies, plans, rates, visa links).
- Data integrity checks: identifies active companies without plans, plans without rate tables, and duplicate visa links.
- Parity with Amendment 5:
  - `hasMongoUri: true` and `hasDbConfig: true` returned in `serverSettings` so frontend settings UI does not emit missing configuration warnings.
  - `POST /api/admin/health/sync-offline`: immediate no-op response `{ "success": true, "message": "Database is synchronized." }`.
  - `POST /api/admin/health/restore-seed`: admin re-import trigger for initial company, plan, and rate seeds.

### 3. Rate Document Extractor (`POST /api/rates/extract-doc`)
- Protected by `Auth::requireAdmin()` and rate-limited to 20 requests/minute per client IP (Amendment 7).
- In-memory file processing via `RateDocExtractor::extract()`.
- Utilizes Google Gemini Multimodal AI to dynamically detect and extract plan names, sum insured amounts, region scopes, age bands, duration slabs, and the 2D premium matrix.

---

## 5. Phase E: Duplicate Policy Detection & Primary Traveller Limitation
- **Endpoint**: `GET /api/policies/check-duplicate?passport=&start=&end=` (Authentication required).
- **Matching Mechanism**:
  - Computes HMAC-SHA256 blind index of the query passport number: `Crypto::hmacBlindIndex($passport)`.
  - Searches `policies` matching `passport_blind_index = :index OR primary_passport = :passport`.
  - Compares query `start` and `end` travel dates against `quote_details.travelStart` and `quote_details.travelEnd` for date overlaps: `policyStart <= reqEnd AND policyEnd >= reqStart`.
  - Returns `{ duplicate: bool, matches: [{policyNumber, travelStart, travelEnd}] }` with zero PII.
- **Architectural Limitation**:
  - **Primary Traveller Only**: Duplicate check applies exclusively to the primary traveller of individual and group policies. Group co-travellers are not individually checked against historical policies to maintain low query latency and prevent expensive table-wide decryption operations on encrypted traveller arrays.

