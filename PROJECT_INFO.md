# Khanna Travels — Travel Insurance Quotation Engine & Policy Issuance System
## Complete System Information, Technical Stack, Architecture, Hardware/Software Specs & Setup Guide

---

## 1. Executive Project Overview

The **Khanna Travels Travel Insurance Quotation Engine & Policy Issuance System** is an enterprise-grade web application engineered for travel advisors, booking agents, and administrative staff at Khanna Travels. 

### Core Purpose
Travel insurance pricing in India involves complex multi-tiered actuarial tables where premiums fluctuate based on:
- **Passenger Age**: Child, Adult, Senior (60–70), and Super Senior (70+ with or without medical examination).
- **Travel Duration**: 1 to 180+ days slabs.
- **Geographical Scope**: Worldwide Excluding USA/Canada vs Worldwide Including USA/Canada, Schengen, Asia, etc.
- **Sum Insured / Coverage Tiers**: $50,000 to $1,000,000 (USD) coverage levels.
- **Multiple Underwriters**: Bajaj Allianz, Asego, ICICI Lombard, Tata AIG, Care Health, etc.

Manually looking up PDF rate sheets across 5+ insurers while a customer is on the phone or on WhatsApp is slow, error-prone, and leads to lost bookings. This platform automates the entire lifecycle:
1. **Instant Multi-Insurer Quoting**: An agent inputs passenger DOB and travel dates; the engine matches rates across all insurers in < 150 milliseconds.
2. **One-Click Client Sharing**: Generates high-resolution, company-separated quotation cards directly copied as PNG images to the agent's clipboard for instant `Ctrl + V` pasting into WhatsApp, Telegram, or Email.
3. **24-Hour Saved Quote Drafts**: Holds customer quotes for 24 hours with one-click extension and automated background expiration.
4. **AI-Powered Passport OCR**: Ingests single/double-page passport scans or PDFs, preprocesses images with `sharp`, extracts fields via AZAPI OCR and Google Gemini Vision AI, validates ICAO 9303 TD3 MRZ check digits, and parses Indian addresses down to PIN codes and states.
5. **Group Policy Issuance**: A spreadsheet-style review grid allowing fast batch corrections and instant policy generation.
6. **Offline-First Resilience**: If MongoDB Atlas or internet connectivity drops, the system seamlessly falls back to local seed data and offline stores without crashing.

---

## 2. Complete Technical Stack

| Layer | Technology | Version | Purpose / Role |
| :--- | :--- | :--- | :--- |
| **Frontend Language** | Vanilla ECMAScript (ES6+) | Modern Standard | Native ES modules (`type="module"`). Zero build step, instant reloads, no Webpack/Vite compilation delay. |
| **Frontend Styling** | Modern CSS3 | Custom Design System | Modular stylesheets, CSS Custom Properties (Design Tokens), Flexbox, CSS Grid, `@media print` rules. |
| **DOM to Canvas / Image**| `html2canvas` | v1.4.1 (Local Vendor) | Client-side DOM rasterization to generate high-DPI quotation PNG images copied directly to clipboard. |
| **Client Spreadsheet Parser**| `xlsx` (SheetJS) | v0.18.5 (Local Vendor) | Client-side Excel parsing for rate matrix bulk preview and validation. |
| **Backend Runtime** | Node.js | v18.x / v20.x / v22.x LTS | High-performance asynchronous JavaScript server execution environment. |
| **Backend Web Framework**| Express.js | v4.19.2 | RESTful API routing, middleware pipeline, static frontend file serving, and error trapping. |
| **Database Engine** | MongoDB (Atlas / Community) | v6.x / v7.x / v8.x | Document-oriented NoSQL database with nested rate schemas and TTL indexes. |
| **Database ODM** | Mongoose | v8.5.0 | Object Data Modeling (ODM) with strict schemas, validation, and auto-indexing. |
| **Image Preprocessing** | `sharp` | v0.35.5 | C-based `libvips` wrapper for high-speed image rotation, grayscaling, thresholding, and contrast normalization. |
| **PDF Manipulation** | `pdf-lib` | v1.17.1 | Pure JS PDF parser to split multi-page passport PDFs into high-resolution single-page image buffers. |
| **Server Spreadsheet Parser**| `xlsx` | v0.18.5 | Server-side Excel import and tabular rate extraction. |
| **File Multipart Uploads** | `multer` | v1.4.5-lts.1 | In-memory multipart/form-data handler (`memoryStorage`). Passport scans never touch disk unencrypted. |
| **Security & Cryptography** | Node.js native `crypto` | Built-in | AES-256-GCM authenticated encryption at rest for traveller PII and passport data; HMAC-SHA256 JWT tokens. |
| **Primary Passport OCR** | AZAPI.ai Live Endpoint | `ind0005d` | Dedicated Indian passport OCR parser extracting visual fields, MRZ lines, and booklet back addresses. |
| **Multi-Modal AI Vision** | Google Gemini API | `gemini-3.5-flash-lite`<br>`gemini-3.8-flash`<br>`gemini-flash-latest` | Fallback and augmentation AI engine to accurately read rotated, skewed, or degraded passport pages & MRZ. |
| **CORS Middleware** | `cors` | v2.8.5 | Secure cross-origin control supporting Localhost, private LAN IPs, Vercel, and Render deployments. |
| **Environment Config** | `dotenv` | v16.4.5 | Manages runtime configuration from `server/.env`. |
| **Development Daemon** | `nodemon` | v3.1.4 | Automatic server restart upon backend code changes. |
| **Fonts & Icons** | Google Fonts & Inline SVGs | Inter / Manrope | High-legibility typography and lightweight, crisp vector iconography. |

---

## 3. Detailed Project Directory & File Structure

```
quatation/
├── index.html                               # Single Page Application root document & viewport shell
├── logo.png                                 # Khanna Travels official branding banner (PNG)
├── .gitignore                               # Git ignore list (node_modules, .env, temp files)
├── PROJECT_INFO.md                          # THIS MASTER SYSTEM SPECIFICATION FILE
├── PROJECT_DOCUMENTATION.md                 # Technical architecture manual
├── README.md                                # Quick-start guide for developers
├── CPANEL_DEPLOYMENT_CHECKLIST.txt          # cPanel / Apache / Passenger deployment validation guide
│
├── css/                                     # Modular Design System & Stylesheets
│   ├── main.css                             # Global CSS tokens, typography, resets, navigation, badges & toasts
│   ├── quote.css                            # Quote generation forms, comparison tables, filter bars & bottom dock
│   ├── admin.css                            # Admin dashboard layout, company cards, plan tables, rate grids & modals
│   ├── issuePolicy.css                      # Instant policy issuance stepper, passport dropzone, MRZ preview & review grid
│   ├── savedQuotesAndPolicies.css           # 24h saved quote drafts drawer & issued policy records table styling
│   └── print.css                            # Clean A4 print rules, hiding interactive UI during PDF export
│
├── js/                                      # Client-Side Application Modules (Native ES Modules)
│   ├── app.js                               # Application bootstrap, client routing, view manager & toast notifications
│   ├── api.js                               # Centralized REST client communicating with Express backend & offline fallback
│   ├── quoteView.js                         # Quote engine UI: date handling, age calculation, comparison table & card generator
│   ├── data.js                              # Country metadata, ISO codes, and region classification logic
│   ├── storage.js                           # LocalStorage state management, recent search history, agent preferences
│   ├── rateImport.js                        # Client-side rate table importer logic
│   ├── rateImportModal.js                   # Interactive modal for previewing and mapping imported rate sheets
│   ├── pdf-export.js                        # Document printing and PDF download trigger utilities
│   │
│   ├── vendor/                              # Self-Hosted Offline Vendor Libraries
│   │   ├── html2canvas.min.js               # Client DOM-to-canvas rendering library
│   │   └── xlsx.full.min.js                 # SheetJS library for in-browser Excel file reading
│   │
│   ├── issuePolicy/                         # Policy Issuance Specialized Sub-Modules
│   │   ├── config.js                        # Issuance workflow configuration, step definitions, field mappings
│   │   ├── addressUtils.js                  # Indian address validation, PIN code resolution, state formatting
│   │   ├── mrzUtils.js                      # Client-side ICAO 9303 TD3 MRZ checksum calculation & parser
│   │   │
│   │   ├── components/                      # Modular UI Components
│   │   │   ├── DynamicForm.js               # Dynamic multi-step traveller & proposer data entry form
│   │   │   ├── GroupReviewGrid.js           # Spreadsheet-like review grid for group travel verifications
│   │   │   └── PassportDropzone.js          # Drag-and-drop file upload zone for single/dual passport images & PDFs
│   │   │
│   │   └── services/                        # Service Connectors
│   │       ├── passportService.js           # Sends passport uploads to `/api/passport/extract`
│   │       ├── policyService.js             # Calls `/api/policies` to persist issued policies
│   │       └── quoteService.js              # Bridges quotation selection data into policy issuance
│   │
│   └── views/                               # View Controllers (SPA Pages)
│       ├── plansRatesView.js                # Unified admin portal: manage companies, plans, and rate grids
│       ├── settingsView.js                  # System settings, MongoDB connection health, cache reset
│       ├── visaLinksView.js                 # Official visa submission links directory
│       ├── issuePolicyView.js               # Main multi-step policy issuance flow controller
│       ├── issuedPoliciesView.js            # Policy management view: search, filter, and view issued policies
│       ├── documentDetailsView.js           # Document requirements and checklist viewer
│       ├── billingView.js                   # Invoicing and billing records view
│       └── loginView.js                     # Admin credential login modal and session validator
│
└── server/                                  # Backend Node.js / Express Server
    ├── server.js                            # Express server entry point, static asset hosting, routes & error handling
    ├── db.js                                # Mongoose database connection manager with resilient retry logic
    ├── package.json                         # Node.js dependencies, scripts (`start`, `dev`, `seed`)
    ├── package-lock.json                    # Deterministic dependency lockfile
    ├── .env                                 # Active server environment variables (Private)
    ├── .env.example                         # Environment template with dummy keys for safe onboarding
    ├── seed.js                              # Database seeding script (`node seed.js [--force]`)
    ├── khanna-travels-seed-data.json        # Comprehensive actuarial seed data (Insurers, plans, rates)
    ├── offline-quotes.json                  # Local JSON cache of generated quotes when MongoDB is offline
    ├── offline-saved-quotes.json            # Local JSON cache of 24h saved drafts for offline resilience
    ├── visa-links.json                      # Seed repository of official visa application websites
    ├── test-mrz-validation.js               # Automated unit tests for ICAO TD3 MRZ check-digit verification
    ├── test-ocr-normalizer.js               # Automated tests for passport name and field normalization
    ├── test-passport-route.js               # End-to-end testing script for passport OCR route
    │
    ├── middleware/                          # Express Middleware
    │   └── auth.js                          # HMAC-SHA256 JWT admin authentication and endpoint guards
    │
    ├── models/                              # Mongoose Database Models
    │   ├── Company.js                       # Hierarchical schema: Company -> Plans [] -> Rates []
    │   ├── Quote.js                         # Saved historical quotes with reference format `KT-YYYYMMDD-####`
    │   ├── SavedQuote.js                    # 24-hour temporary draft quotes with TTL auto-expiration index
    │   ├── Policy.js                        # Issued policy records with encrypted traveller PII and audit links
    │   ├── AuditLog.js                      # Administrative change tracking log
    │   └── VisaLink.js                      # Official visa application link records
    │
    ├── routes/                              # Express REST API Routes
    │   ├── compare.js                       # POST `/api/compare` (Rate calculation engine)
    │   ├── quotes.js                        # GET/POST `/api/quotes` (Historical quote records)
    │   ├── savedQuotes.js                   # GET/POST/PATCH/DELETE `/api/quotes/saved` (24h drafts)
    │   ├── policies.js                      # GET/POST `/api/policies` (Policy issuance & search)
    │   ├── companies.js                     # CRUD `/api/companies` (Insurance company management)
    │   ├── plans.js                         # CRUD `/api/companies/:companyId/plans`
    │   ├── rates.js                         # CRUD `/api/companies/:companyId/plans/:planId/rates`
    │   ├── passport.js                      # POST `/api/passport/extract` (OCR & AI processing)
    │   ├── visaLinks.js                     # GET/POST/PUT/DELETE `/api/visa-links` (Visa directory)
    │   ├── auth.js                          # POST `/api/auth/login`, GET `/api/auth/verify`
    │   └── adminHealth.js                   # GET `/api/admin/health` (DB metrics & backup sync)
    │
    ├── services/                            # Backend Domain Services
    │   ├── rateDocExtractor.js              # Server-side extraction of rates from Excel & PDF files
    │   ├── savedQuoteCleaner.js             # 15-minute background cron for expired draft quote deletion
    │   │
    │   └── ocr/                             # High-Accuracy Passport OCR Subsystem
    │       ├── index.js                     # Main OCR orchestrator (AZAPI + Gemini AI fallback)
    │       ├── imagePreprocessor.js         # Image cleaning & normalization via `sharp`
    │       ├── mrzReader.js                 # ICAO 9303 TD3 MRZ checksum validation & reconciliation
    │       ├── printedFieldsReader.js       # Visual text extractor from passport data page
    │       ├── addressParser.js             # Indian address regex engine (PIN, District, State)
    │       └── normalizer.js                # Field merger and standardizer across multi-page scans
    │
    └── utils/                               # Shared Server Utilities
        └── crypto.js                        # AES-256-GCM encryption/decryption utilities for sensitive PII
```

---

## 4. Hardware Requirements & Sizing

### A. Server Specifications

#### Minimum Hardware (Development / Small Travel Office: 1–15 concurrent agents)
- **CPU**: 1 Core (2.0 GHz+ x86_64 or ARM64 / Apple Silicon / AWS Graviton).
- **RAM**: 1 GB to 2 GB physical RAM. (Note: `sharp` image manipulation operates comfortably within ~512 MB heap).
- **Storage**: 5 GB available SSD storage (Application + Node modules ~250 MB; remaining space for temporary buffer files and MongoDB local storage).
- **Network**: 10 Mbps broadband internet connection with outbound HTTPS access to MongoDB Atlas, Google Gemini API, and AZAPI.

#### Recommended Hardware (Production / Agency Hub: 50–200+ concurrent agents)
- **CPU**: 2 to 4 vCPUs (Intel Xeon, AMD EPYC, or modern ARM64).
- **RAM**: 4 GB to 8 GB RAM (Allows multiple concurrent PDF parsing and `sharp` image transformations).
- **Storage**: 20 GB to 40 GB NVMe SSD.
- **Network**: 100 Mbps high-speed, low-latency connection (ensures sub-100ms API round trips and fast image downloads).

### B. Client / Agent Device Specifications

#### Desktop / Laptop (Travel Advisors & Admins)
- **Processor**: Any modern dual-core or quad-core processor (Intel Core i3/i5/i7, AMD Ryzen, Apple M-Series).
- **RAM**: 4 GB minimum (8 GB recommended for heavy browser tab usage).
- **Display Resolution**: 
  - Recommended: 1920 × 1080 (Full HD) for optimal side-by-side comparison tables.
  - Supported: 1366 × 768 minimum desktop resolution.
- **Input**: Mouse, trackpad, and keyboard (`Ctrl + V` clipboard paste for WhatsApp Web).

#### Mobile / Tablet (Agents on the Field)
- **iOS Devices**: iPhone 8 or newer, iPad 5th Gen or newer, running iOS 14.0+.
- **Android Devices**: Any Android smartphone running Android 10.0+ with 2 GB+ RAM.
- **Display**: Fully responsive down to 360px screen width with dedicated touch-friendly bottom navigation.

### C. Network Connectivity & Firewall Rules
The server requires outbound network access on **Port 443 (HTTPS)** to:
- `*.mongodb.net` (MongoDB Atlas cluster communication).
- `generativelanguage.googleapis.com` (Google Gemini AI API).
- `ocr.azapi.ai` (AZAPI Indian Passport OCR service).
- `fonts.googleapis.com` and `fonts.gstatic.com` (Typography).

---

## 5. Software Requirements & Prerequisites

### A. Host Operating Systems
- **Windows**: Windows 10, Windows 11, Windows Server 2016 / 2019 / 2022.
- **Linux**: Ubuntu 20.04 / 22.04 / 24.04 LTS, Debian 11 / 12, CentOS 7 / 8, Rocky Linux, AlmaLinux, CloudLinux (cPanel).
- **macOS**: macOS Monterey (12.x), Ventura (13.x), Sonoma (14.x), Sequoia (15.x).

### B. Runtimes & Package Managers
- **Node.js**:
  - **Recommended**: Node.js **v20.x LTS** or **v22.x LTS**.
  - **Minimum Supported**: Node.js **v18.12.0 LTS**.
- **npm**: v9.x or v10.x (bundled with Node.js).
- **Optional Process Managers**: PM2 (`npm install -g pm2`) for production daemon management.

### C. Database Engines
- **MongoDB Atlas**: Managed MongoDB cluster (M0 Free Tier, M2/M5 Shared, or M10+ Dedicated).
- **OR Local MongoDB**: MongoDB Community Server version **6.0, 7.0, or 8.0** with MongoDB Compass GUI for visual administration.

### D. Native Build Tools (Optional)
`sharp` (v0.35.5) ships with precompiled binaries for Windows (x64/ia32), macOS (x64/arm64), and Linux (glibc/musl x64/arm64). A C++ compiler is **only** required if installing on non-standard architectures:
- Ubuntu/Debian: `sudo apt-get install -y build-essential python3`
- Windows: `npm install --global --production windows-build-tools` (only if native build is needed)

### E. Supported Web Browsers (Client-Side)
- **Google Chrome**: Version 90+ (Recommended for best `html2canvas` and clipboard API support).
- **Microsoft Edge**: Version 90+.
- **Mozilla Firefox**: Version 90+.
- **Apple Safari**: Version 15+ (macOS & iOS).
- **Chromium-based mobile browsers**: Samsung Internet, Opera, Brave.

---

## 6. Environment Variables Configuration (`server/.env`)

Create or update the file `server/.env` based on the template below:

```ini
# ── Server & Port Configuration ──────────────────────────────────────────────
PORT=3000
NODE_ENV=production

# ── Database Connection ───────────────────────────────────────────────────────
# MongoDB Atlas connection string (or local: mongodb://localhost:27017/quotation_db)
MONGODB_URI=mongodb+srv://<username>:<password>@<cluster>.mongodb.net/quotation_db?retryWrites=true&w=majority

# ── Admin Authentication Credentials ─────────────────────────────────────────
ADMIN_EMAIL=admin@khannatravels.com
ADMIN_PASSWORD=khanna2026
TOKEN_SECRET=your_super_secret_jwt_hmac_key_2026

# ── Passport OCR API Configuration ────────────────────────────────────────────
# Primary OCR API endpoint (AZAPI Indian Passport endpoint)
OCR_API_URL=https://ocr.azapi.ai/ind0005d
OCR_API_KEY=your_azapi_ocr_api_key_here
OCR_TIMEOUT_MS=25000

# ── Google Gemini AI Vision (Fallback & MRZ Augmentation) ─────────────────────
# Used when passport image is skewed, degraded, or AZAPI key is absent
GEMINI_API_KEY=your_google_gemini_api_key_here

# ── Security & Data Encryption at Rest ───────────────────────────────────────
# 32-byte hex or alphanumeric string used for AES-256-GCM encryption of traveller PII
DATA_ENCRYPTION_KEY=e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855

# ── Storage & Retention Policies ─────────────────────────────────────────────
# Set true only if regulatory compliance mandates keeping raw passport images
STORE_KYC_DOCUMENTS=false

# Auto-purge issued policies older than X years (Leave blank to disable policy purge)
POLICY_RETENTION_YEARS=

# Allow travel agents to extend 24-hour saved quote drafts once by another 24 hours
ALLOW_SAVED_QUOTE_EXTENSION=true

# Optional: Restrict CORS to a specific frontend URL (if frontend is hosted on a separate domain)
FRONTEND_URL=
```

### Explanation of Sensitive Keys
- **`DATA_ENCRYPTION_KEY`**: 32-byte key used by `server/utils/crypto.js` to perform AES-256-GCM encryption. Traveller passport numbers, dates of birth, and home addresses are encrypted before saving to MongoDB and decrypted only when requested by authenticated agents.
- **`STORE_KYC_DOCUMENTS`**: Default is `false`. The application operates on a **zero-disk-leak** architecture: uploaded passport images are processed strictly in memory buffers and immediately garbage-collected after field extraction.
- **`GEMINI_API_KEY`**: Powers the multi-modal fallback pipeline. If AZAPI fails, or if an old Indian passport with handwritten endorsements or faint MRZ lines cannot be read, Gemini Vision (`gemini-3.5-flash-lite` / `gemini-3.8-flash`) extracts the exact data.

---

## 7. Step-by-Step Setup & Installation Guide

### Step 1: Verify System Prerequisites
Open your terminal (PowerShell on Windows, or Bash on Linux/macOS) and verify that Node.js and npm are installed:

```bash
node -v   # Should output v18.12.0 or higher (e.g., v20.18.0)
npm -v    # Should output v9.x or v10.x
```

### Step 2: Navigate to Project Directory
```bash
cd "E:\quatation - Copy"
```

### Step 3: Install Server Dependencies
All dependencies are cleanly encapsulated inside the `server/` directory:

```bash
cd server
npm install
```
*This installs `express`, `mongoose`, `sharp`, `pdf-lib`, `xlsx`, `multer`, `cors`, `dotenv`, and `nodemon`.*

### Step 4: Configure Environment Variables
Copy the example environment file to `.env`:

```bash
# On Windows PowerShell:
Copy-Item .env.example .env

# On Linux / macOS:
cp .env.example .env
```
Open `server/.env` in any text editor and supply your **`MONGODB_URI`**, **`GEMINI_API_KEY`**, and **`ADMIN_PASSWORD`**.

### Step 5: Seed the Database
Populate the database with the pre-compiled actuarial rate slabs for all major insurers (Bajaj Allianz, Asego, Tata AIG, ICICI, etc.):

```bash
npm run seed -- --force
```
*Expected Output:*
```
Connected to MongoDB Atlas: quotation_db
Seeding 4 insurance companies...
  -> Bajaj Allianz: 6 plans, 1,420 rates inserted.
  -> Asego Insurance: 4 plans, 980 rates inserted.
Database seeding completed successfully!
```

---

## 8. How to Run the Application (All Environments)

### Mode 1: Local Development (With Auto-Reload)
Runs with `nodemon`, which automatically restarts the server when any backend file changes:

```bash
cd server
npm run dev
```
Open your browser to: **`http://localhost:3000`**

### Mode 2: Standard Production Run
Starts the optimized Node.js process:

```bash
cd server
npm start
```

### Mode 3: Production Background Daemon with PM2 (Linux / Windows VPS)
PM2 ensures the server runs continuously in the background, restarts automatically on unexpected errors, and boots on server reboot:

```bash
# Install PM2 globally (one time)
npm install -g pm2

# Start the application from the server directory
cd server
pm2 start server.js --name "khanna-quotation"

# Save PM2 process list so it restarts on system reboot
pm2 save
pm2 startup
```

Useful PM2 commands:
```bash
pm2 status                  # View status of running processes
pm2 logs khanna-quotation   # Stream live application logs
pm2 restart khanna-quotation # Zero-downtime restart
pm2 stop khanna-quotation    # Stop the server
```

### Mode 4: Docker & Containerized Deployment
If you prefer running in a Docker container, use the following production setup:

**`Dockerfile`** (Place in project root):
```dockerfile
FROM node:20-alpine
WORKDIR /app

# Install native dependencies required by sharp/libvips
RUN apk add --no-cache vips-dev fftw-dev build-base python3

# Copy package manifests and install
COPY server/package*.json ./server/
WORKDIR /app/server
RUN npm ci --only=production

# Copy all application files
WORKDIR /app
COPY . .

WORKDIR /app/server
EXPOSE 3000
CMD ["node", "server.js"]
```

**`docker-compose.yml`**:
```yaml
version: '3.8'
services:
  quotation-app:
    build: .
    container_name: khanna_quotation_app
    restart: always
    ports:
      - "3000:3000"
    environment:
      - PORT=3000
      - NODE_ENV=production
      - MONGODB_URI=mongodb+srv://<user>:<pwd>@cluster.mongodb.net/quotation_db?retryWrites=true&w=majority
      - ADMIN_PASSWORD=khanna2026
      - GEMINI_API_KEY=your_key
      - OCR_API_KEY=your_key
```
Run with:
```bash
docker compose up -d --build
```

### Mode 5: cPanel / CloudLinux Deployment (Phusion Passenger)
Many agencies host on shared cPanel hosting with "Setup Node.js App":
1. Compress and upload all project files to `public_html/quotation` or a subdomain folder.
2. In cPanel, navigate to **Setup Node.js App**.
3. Click **Create Application**:
   - **Node.js version**: Choose `20.x` or `18.x`.
   - **Application mode**: `Production`.
   - **Application root**: `quotation/server` (or `public_html/server`).
   - **Application startup file**: `server.js`.
4. Add Environment Variables under **Application Configuration** (`MONGODB_URI`, `ADMIN_PASSWORD`, etc.).
5. Click **Run NPM Install** from the cPanel interface.
6. Click **Restart Application**.

---

## 9. Core Functional Workflows & Modules

```mermaid
flowchart TD
    subgraph AgentClient [Client Layer - Browser SPA]
        A1[Trip & Passenger Form] -->|Dates, Age, Destination| A2[Quotation Engine]
        A2 -->|Results Table| A3[Company Quick Selector]
        A3 -->|Selected Plans| A4[Floating Dock]
        A4 -->|html2canvas| A5[Direct Clipboard PNG Image]
        A4 -->|Save Draft| A6[24h Saved Quotes Drawer]
        A4 -->|Proceed| A7[Instant Policy Stepper]
        A7 -->|Drop Passport PDF/Image| A8[Passport Dropzone]
    end

    subgraph BackendAPI [Express.js Server]
        B1[/api/compare]
        B2[/api/quotes/saved]
        B3[/api/passport/extract]
        B4[/api/policies]
        B5[AES-256-GCM Encryption Engine]
        B6[15-min Background Cleaner Cron]
    end

    subgraph ExternalServices [External Integrations]
        C1[(MongoDB Atlas Database)]
        C2[AZAPI.ai Indian Passport OCR]
        C3[Google Gemini Vision AI]
    end

    A2 -->|POST /api/compare| B1
    B1 -->|Query Rates Grid| C1
    A6 -->|POST /api/quotes/saved| B2
    B2 -->|Store Encrypted Draft| C1
    A8 -->|POST /api/passport/extract| B3
    B3 -->|1. Primary Extract| C2
    B3 -->|2. Fallback / Augment| C3
    B3 -->|3. Check Digit & Address Parse| B3
    A7 -->|POST /api/policies| B4
    B4 -->|Encrypt PII via B5| C1
    B6 -->|Auto-Purge Expired Drafts| C1
```

### 1. Actuarial Rate Comparison Engine
- The client passes passenger `dob`, `departureDate`, `returnDate`, and destination.
- The server computes exact age and travel duration in days.
- It determines geographical scope: if the country is USA or Canada, it enforces `Including` USA/Canada; otherwise `Excluding`.
- Rates matching age slab (`ageFrom <= age <= ageTo`) and duration slab (`daysFrom <= days <= daysTo`) are pulled from MongoDB across all active insurers.
- Results are organized by Sum Insured ($50k, $100k, $250k, $500k, $1M) with automatic "Best Price" calculations.

### 2. WhatsApp Card Generator & Direct Clipboard Copying
- Rather than forcing agents to download a PDF, re-find it in downloads, and drag it into WhatsApp, the system uses `html2canvas` directly inside the browser.
- It snapshots the selected company's quotation card with branding, sums insured, benefits, and final premium.
- Using `navigator.clipboard.write([new ClipboardItem({'image/png': blob})])`, it writes the PNG binary directly into the operating system clipboard.
- The travel advisor simply switches to WhatsApp Web and presses **`Ctrl + V`**.

### 3. High-Accuracy Passport OCR & MRZ Pipeline
The system handles real-world travel agency documents:
- **Formats**: Single JPG/PNG, dual-page side-by-side scans, two separate files (front page and back page uploaded in any order), or a multi-page PDF.
- **Image Preprocessing**: `sharp` auto-rotates via EXIF, converts to grayscale, and optimizes contrast to ensure low-resolution phone photos can be parsed.
- **PDF Decomposition**: Multi-page passport PDFs are decomposed using `pdf-lib` without writing to disk.
- **Dual Engine Execution**: 
  - Submits candidate pages to AZAPI.ai.
  - If AZAPI returns an error or fails to separate given names and surnames, it automatically delegates to **Google Gemini Vision AI** (`gemini-3.5-flash-lite` / `gemini-3.8-flash`).
- **ICAO 9303 TD3 MRZ Verification**: 
  - Validates check digits for passport number, date of birth, and expiry date using weights `[7, 3, 1]`.
  - Reconciles MRZ surname and given names against visual printed fields.
- **Indian Address Extraction**:
  - Automatically identifies father/spouse name and full address from the booklet back page.
  - Parses 6-digit PIN codes, matches against all 28 Indian States and 8 Union Territories, and isolates City/District.

### 4. Application-Level Security & AES-256-GCM Encryption
- Passport details and passenger PII are encrypted at rest using AES-256-GCM with unique 96-bit random initialization vectors (IV) for every record.
- Uploaded passport documents are never retained on disk (`multer.memoryStorage()`).

### 5. 24-Hour Saved Quote Drafts & Automated Cleaner
- Agents can save a quote draft with a single click.
- A MongoDB TTL index (`expiresAt: { $lt: now }`) automatically cleans expired drafts.
- In addition, an Express background timer (`savedQuoteCleaner.js`) executes every 15 minutes to guarantee that offline JSON files and database stores remain clean.

---

## 10. Complete REST API Reference

All endpoints are prefixed with `/api`.

| Method | Endpoint | Description | Auth Required |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/health` | System health check & MongoDB connection status | No |
| `POST`| `/api/compare` | Calculates matching quotes for age, duration & region | No |
| `GET` | `/api/quotes` | Retrieves historical generated quotes | No |
| `POST`| `/api/quotes` | Saves a finalized quote with `KT-YYYYMMDD-####` reference | No |
| `GET` | `/api/quotes/saved` | Lists all active 24-hour saved quote drafts for current agent | No |
| `POST`| `/api/quotes/saved` | Creates a new 24-hour saved quote draft | No |
| `PATCH`| `/api/quotes/saved/:id/extend` | Extends a saved quote draft by an additional 24 hours | No |
| `DELETE`| `/api/quotes/saved/:id` | Deletes a saved quote draft | No |
| `POST`| `/api/passport/extract` | Uploads single/dual passport images or PDF; returns parsed data | No |
| `GET` | `/api/policies` | Searches and retrieves issued policy records | No |
| `POST`| `/api/policies` | Creates a new issued policy record (PII encrypted) | No |
| `POST`| `/api/auth/login` | Admin login; returns signed HMAC-SHA256 JWT token | No |
| `GET` | `/api/auth/verify` | Validates active admin session token | No |
| `GET` | `/api/companies` | Lists all insurance companies, plans, and rate grids | No |
| `POST`| `/api/companies` | Adds a new insurance company | **Admin** |
| `PUT` | `/api/companies/:id` | Updates an insurance company | **Admin** |
| `DELETE`| `/api/companies/:id` | Deactivates/removes an insurance company | **Admin** |
| `POST`| `/api/companies/:id/plans` | Adds a new plan under a company | **Admin** |
| `POST`| `/api/rates` | Updates or creates a rate slab entry | **Admin** |
| `GET` | `/api/visa-links` | Lists all country official visa application portal links | No |
| `POST`| `/api/visa-links` | Adds a new visa link | **Admin** |
| `GET` | `/api/admin/health` | Database statistics, count of rates, and health diagnostics | **Admin** |

---

## 11. Maintenance, Troubleshooting & FAQs

### Issue 1: Port 3000 is already in use (`EADDRINUSE`)
**Cause**: A previously started Node or Express process was not cleanly closed.  
**Fix (Windows PowerShell)**:
```powershell
Stop-Process -Id (Get-NetTCPConnection -LocalPort 3000).OwningProcess -Force
```
**Fix (Linux / macOS)**:
```bash
kill -9 $(lsof -t -i:3000)
```

### Issue 2: MongoDB Atlas connection error (`MongoServerError: IP not whitelisted`)
**Cause**: MongoDB Atlas Network Access rules do not allow the current server or office IP address.  
**Fix**:
1. Log into your MongoDB Atlas Console (`cloud.mongodb.com`).
2. Go to **Security** -> **Network Access**.
3. Click **Add IP Address**.
4. Choose **Allow Access From Anywhere** (`0.0.0.0/0`) or enter your static server IP address.
5. Save changes; connection will establish within 30 seconds.

### Issue 3: Sharp libvips platform binary mismatch
**Cause**: `node_modules` was copied directly between different operating systems (e.g. from Windows to Linux, or Mac to Linux).  
**Fix**:
Reinstall sharp for the target operating system:
```bash
cd server
npm rebuild sharp
# Or clean install:
rm -rf node_modules package-lock.json && npm install
```

### Issue 4: Passport OCR returns empty or inaccurate names
**Cause**: The passport scan is blurry, reflections cover the MRZ strip, or the passport photo is upside-down.  
**Fix**:
1. Ensure `GEMINI_API_KEY` is configured in `server/.env`.
2. When Gemini AI fallback is active, the system handles rotated and skewed camera photos automatically.
3. If an upload cannot be parsed by either engine, the UI prompts the agent with an inline manual override mode.

### Issue 5: How to reset the Admin Password
Edit `server/.env` and update:
```ini
ADMIN_PASSWORD=your_new_secure_password
```
Restart the server. All subsequent admin logins will authenticate against the new password immediately.

---

## 12. Verification & Integrity Checklist

To ensure your installation is 100% functional, run these three quick commands:

```bash
cd server

# 1. Test ICAO 9303 TD3 MRZ check-digit verification algorithms:
node test-mrz-validation.js

# 2. Test passport OCR normalization & name reconciliation:
node test-ocr-normalizer.js

# 3. Check live server startup:
node server.js
```

When you see:
```
🚀  Khanna Travels API running at http://localhost:3000
    Frontend  → http://localhost:3000
    API health → http://localhost:3000/api/health
```
The application is fully operational and ready for production use!
