# KHANNA TRAVELS — BACKEND MIGRATION PLAN
## Migration from Node.js / Express / MongoDB to PHP 8.2 + MariaDB (cPanel Shared Hosting)

> **Document Status**: DRAFT FOR USER REVIEW (STEP 0 — NO CODE CHANGES APPLIED YET)  
> **Target Environment**: Apache / PHP 8.2.36 / MariaDB 10.11.20 / cPanel / Composer 2.11.2  
> **Architectural Constraint**: Zero unnecessary frontend changes. Exact HTTP API request/response parity.

---

## 1. Executive Migration Architecture & Folder Layout

### 1.1 Physical File & Folder Structure on cPanel Host

```
/home/USER/
├── quotation_app/                          # PRIVATE APPLICATION ROOT (OUTSIDE web root / not web-accessible)
│   ├── config.php                         # Runtime configuration, DB credentials, encryption keys (NEVER COMMITTED)
│   ├── config.example.php                 # Safe template for version control
│   ├── cron/
│   │   └── cleanup.php                    # 15-minute cron: purge expired saved_quotes & policy retention
│   ├── sql/
│   │   ├── schema.sql                     # Full MariaDB DDL with utf8mb4 and composite indexes
│   │   ├── import_seed.php                # CLI seed importer from khanna-travels-seed-data.json
│   │   └── migrate_mongo.php              # Migration utility from MongoDB JSON exports to MariaDB
│   ├── src/
│   │   ├── Database.php                   # PDO singleton, persistent connection, prepared statements ONLY
│   │   ├── Router.php                     # Lightweight, high-performance regex-based REST router
│   │   ├── Auth.php                       # HMAC-SHA256 JWT generator/validator + credentials check
│   │   ├── Crypto.php                     # AES-256-GCM encryption/decryption (100% Node.js binary parity)
│   │   ├── Response.php                   # JSON responder with proper HTTP status codes & CORS
│   │   └── Services/
│   │       ├── OcrService.php             # AZAPI.ai cURL client + Google Gemini AI vision fallback
│   │       ├── ImagePreprocessor.php      # PHP GD + EXIF image normalizer (rotation, grayscale, contrast)
│   │       ├── MrzReader.php              # ICAO 9303 TD3 MRZ check digits (weights 7, 3, 1) & name parser
│   │       ├── AddressParser.php          # Indian address regex parser (PIN codes, states, cities)
│   │       ├── RateCalculator.php         # Actuarial comparison engine (age/days slabs, region, Best Price)
│   │       └── CounterService.php         # Atomic sequential quote reference generator (KT-YYYYMMDD-####)
│   ├── routes/
│   │   ├── auth.php                       # /api/auth/*
│   │   ├── companies.php                  # /api/companies/*
│   │   ├── plans.php                      # /api/companies/:id/plans/*
│   │   ├── rates.php                      # /api/companies/:id/plans/:id/rates/* and /api/rates/*
│   │   ├── compare.php                    # /api/compare and /api/quote/compare
│   │   ├── quotes.php                     # /api/quotes/*
│   │   ├── saved_quotes.php               # /api/quotes/saved/*
│   │   ├── policies.php                   # /api/policies/* and /api/policy/*
│   │   ├── passport.php                   # /api/passport/extract
│   │   ├── visa_links.php                 # /api/visa-links/*
│   │   └── admin_health.php               # /api/admin/health/*
│   ├── tests/
│   │   ├── test-mrz-validation.php        # Port of test-mrz-validation.js (26 CLI test cases)
│   │   ├── test-ocr-normalizer.php        # Port of test-ocr-normalizer.js (63 CLI test cases)
│   │   └── test-crypto-parity.php         # Verifies PHP openssl decrypts Node.js encrypted tokens
│   └── vendor/                            # Composer dependencies (dompdf, phpspreadsheet if needed)
│
└── public_html/
    └── quotation/                         # PUBLIC WEB ROOT (Serves frontend static assets + front controller)
        ├── index.html                     # SPA HTML shell (Unchanged)
        ├── logo.png                       # Branding logo
        ├── css/                           # All CSS stylesheets (Unchanged)
        ├── js/                            # All Frontend JavaScript modules (Unchanged except pdf.js integration)
        │   └── vendor/
        │       ├── pdf.min.js             # Vendored pdf.js for in-browser client PDF rendering
        │       └── pdf.worker.min.js      # Vendored pdf.js worker
        ├── .htaccess                      # Apache rewrite rules routing /api/* to api/index.php
        └── api/
            └── index.php                  # Thin front controller: requires /home/USER/quotation_app/src/bootstrap.php
```

---

## 2. Exhaustive API Route Catalog

The following is the complete inventory of all 48 endpoints currently present in `server/server.js` and `server/routes/`. Every single route, HTTP method, authentication requirement, request payload, response JSON shape, and HTTP status codes must be reproduced with 100% fidelity.

### 2.1 System Health
* **Route**: `GET /api/health`
* **Auth**: None (Public)
* **Request**: None
* **Success Status**: `200 OK`
* **Response Body**:
  ```json
  {
    "status": "ok",
    "db": "connected", // or "disconnected"
    "time": "2026-11-24T10:00:00.000Z"
  }
  ```

---

### 2.2 Authentication (`/api/auth`)
* **Route**: `POST /api/auth/login`
  * **Auth**: None
  * **Request Body**: `{ "email"?: "string", "password": "string" }`
  * **Status Codes**: `200 OK`, `400 Bad Request` (missing password), `401 Unauthorized` (invalid password)
  * **Success Response (`200 OK`)**:
    ```json
    {
      "success": true,
      "message": "Admin authenticated successfully",
      "token": "eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJlbWFpbCI6ImFkbWluQGtoYW5uYXRyYXZlbHMuY29tIiwicm9sZSI6ImFkbWluIiwiaWF0IjoxNzAwMDAwMDAwLCJleHAiOjE3MDAwODY0MDB9.SIGNATURE"
    }
    ```
  * **Failure Response (`401 Unauthorized`)**:
    ```json
    { "success": false, "error": "Invalid admin credentials" }
    ```

* **Route**: `GET /api/auth/verify`
  * **Auth**: Header `Authorization: Bearer <token>` or `x-admin-token: <token>`
  * **Status Code**: `200 OK`
  * **Success Response**:
    ```json
    { "authenticated": true }
    ```

* **Route**: `POST /api/auth/logout`
  * **Auth**: None
  * **Status Code**: `200 OK`
  * **Response**: `{ "success": true, "message": "Logged out successfully" }`

---

### 2.3 Rate Comparison Engine (`/api/compare` & `/api/quote/compare`)
* **Route**: `POST /api/compare` and `POST /api/quote/compare`
* **Auth**: None (Public for booking agents)
* **Request Body**:
  ```json
  {
    "dob": "1992-05-15",
    "departureDate": "2026-12-01",
    "returnDate": "2026-12-15",
    "region": "Excluding", // "Excluding" or "Including" (USA/Canada)
    "coverage": 100000,
    "customerName": "Aarav Sharma",
    "departureCountry": "India",
    "arrivalCountry": "United Kingdom",
    "travellingCountry": "United Kingdom",
    "medicalOption": "all", // "all", "with_medical", "without_medical"
    "durationOption": "all" // "all", "30_or_less", "more_than_30"
  }
  ```
  *(Alternative input format supported: `{ "age": 34, "travelDays": 15, "region": "Excluding", "coverage": 50000 }`)*
* **Status Codes**: `200 OK`, `400 Bad Request` (invalid dates, returnDate < depDate, missing age/days/region, days > 365), `500 Internal Server Error`
* **Success Response (`200 OK`)**:
  ```json
  {
    "customerName": "Aarav Sharma",
    "dob": "1992-05-15",
    "age": 34,
    "departureCountry": "India",
    "arrivalCountry": "United Kingdom",
    "travellingCountry": "United Kingdom",
    "departureDate": "2026-12-01",
    "returnDate": "2026-12-15",
    "travelDays": 15,
    "defaultActiveCoverage": 50000,
    "coverageRequested": 100000,
    "region": "Excluding",
    "medicalOption": "all",
    "durationOption": "all",
    "resultsSummary": {
      "totalCompaniesMatched": 4,
      "totalCompaniesAvailable": 4,
      "lowestPremium": 1250,
      "highestPremium": 4850,
      "averagePremium": 2650
    },
    "coverageStats": {
      "50000": { "matchedPlansCount": 6, "matchedCompaniesCount": 4, "unmatchedCompaniesCount": 0 },
      "100000": { "matchedPlansCount": 6, "matchedCompaniesCount": 4, "unmatchedCompaniesCount": 0 }
    },
    "groupedResults": {
      "50000": [
        {
          "companyId": "comp_1",
          "companyName": "Bajaj Allianz",
          "planId": "plan_1",
          "planName": "Travel Companion",
          "productLine": "Standard",
          "medicalCover": true,
          "coverage": 50000,
          "region": "Excluding",
          "premium": 1250,
          "currency": "INR",
          "ageFrom": 0,
          "ageTo": 40,
          "daysFrom": 11,
          "daysTo": 15,
          "travelDays": 15,
          "age": 34,
          "isBestPrice": true
        }
      ]
    },
    "results": [ /* same array as groupedResults[requestedCoverage] or first non-empty */ ]
  }
  ```

---

### 2.4 Historical Quotes (`/api/quotes`)
* **Route**: `GET /api/quotes`
  * **Auth**: None
  * **Query Params**: `?limit=50`
  * **Status Code**: `200 OK`
  * **Response**: Array of Quote objects sorted by `createdAt DESC`.
* **Route**: `GET /api/quotes/:ref`
  * **Auth**: None
  * **Path Params**: `:ref` (either `quoteReference` like `KT-20261124-0001` or string/numeric ID)
  * **Status Codes**: `200 OK`, `404 Not Found`
  * **Response**: Single Quote object.
* **Route**: `POST /api/quotes`
  * **Auth**: None
  * **Request Body**: Full quote payload (customerName, dob, departureDate, returnDate, region, coverageRequested, travelDays, age, resultsSummary, selectedPlan, selectedPlans).
  * **Status Codes**: `201 Created`, `400 Bad Request` (missing mandatory fields: dob, departureDate, returnDate, region)
  * **Response (`201 Created`)**:
    ```json
    {
      "_id": "67431234567890abcdef1234",
      "quoteReference": "KT-20261124-0001",
      "customerName": "Aarav Sharma",
      "dob": "1992-05-15",
      "age": 34,
      "departureDate": "2026-12-01",
      "returnDate": "2026-12-15",
      "travelDays": 15,
      "region": "Excluding",
      "coverageRequested": 100000,
      "status": "Compared",
      "createdAt": "2026-11-24T10:00:00.000Z"
    }
    ```
* **Route**: `PATCH /api/quotes/:ref/select`
  * **Auth**: None
  * **Request Body**: `{ "selectedPlan": { "companyName", "planName", "coverage", "region", "premium" } }`
  * **Status Codes**: `200 OK`, `404 Not Found`
  * **Response**: Updated Quote object with `status: "Selected"`.

---

### 2.5 24-Hour Saved Quote Drafts (`/api/quotes/saved` & `/api/saved`)
* **Route**: `GET /api/quotes/saved`
  * **Auth**: Identified by `x-agent-id` or Authorization Bearer header
  * **Query Params**: `?search=query`
  * **Status Code**: `200 OK`
  * **Response**:
    ```json
    {
      "success": true,
      "count": 1,
      "savedQuotes": [
        {
          "id": "sq_1",
          "quoteId": "SQ-20261124-ABCD",
          "customer": { "name": "Aarav Sharma", "dob": "1992-05-15", "mobile": "9876543210", "email": "aarav@example.com" },
          "quote": {
            "plan": "Travel Companion",
            "insurer": "Bajaj Allianz",
            "premium": 1250,
            "currency": "INR",
            "destination": "Worldwide",
            "travelStart": "2026-12-01",
            "travelEnd": "2026-12-15",
            "travellersCount": 1,
            "coverage": 50000,
            "coverageSummary": "$50,000",
            "isGroup": false
          },
          "status": "saved",
          "flowStep": "quotes",
          "hasPassportData": true,
          "extendedOnce": false,
          "createdAt": "2026-11-24T10:00:00.000Z",
          "expiresAt": "2026-11-25T10:00:00.000Z"
        }
      ]
    }
    ```

* **Route**: `POST /api/quotes/saved`
  * **Auth**: Identified by `x-agent-id` or Authorization Bearer header
  * **Request Body**:
    ```json
    {
      "quote": { "plan", "insurer", "premium", "currency", "destination", "travelStart", "travelEnd", "coverage", "travellersCount", "isGroup" },
      "customer": { "name", "dob", "mobile", "email" },
      "passport": { /* extracted passport fields to be AES-256-GCM encrypted */ },
      "groupTravellers": [ /* array of travellers to be AES-256-GCM encrypted */ ],
      "flowStep": "quotes"
    }
    ```
  * **Status Codes**: `201 Created`, `400 Bad Request` (missing required fields)
  * **Response**:
    ```json
    {
      "success": true,
      "quoteId": "SQ-20261124-ABCD",
      "expiresAt": "2026-11-25T10:00:00.000Z",
      "savedQuote": { "id": "sq_1", "quoteId": "SQ-20261124-ABCD", "status": "saved", "expiresAt": "..." }
    }
    ```

* **Route**: `GET /api/quotes/saved/:id/resume`
  * **Auth**: Identified by `x-agent-id` or Authorization Bearer header
  * **Status Codes**: `200 OK`, `404 Not Found` (or already expired), `403 Forbidden` (not owned by agent)
  * **Special Logic**: If travel start date has passed (`travelStart < now`), returns `{ success: true, code: "TRAVEL_DATE_PASSED", savedQuote: { travelDatePassed: true, ... } }`. If current plan rates changed in database, dynamically checks rates and returns `premiumCheck: { premiumChanged: true, savedPremium, latestPremium, message }`. Decrypts `passportEncrypted` and `groupTravellersEncrypted`.
  * **Response**:
    ```json
    {
      "success": true,
      "savedQuote": {
        "id": "sq_1",
        "quoteId": "SQ-20261124-ABCD",
        "flowStep": "quotes",
        "quote": { ... },
        "customer": { ... },
        "passport": { ...decrypted passport fields... },
        "hasPassportData": true,
        "groupTravellers": null,
        "expiresAt": "2026-11-25T10:00:00.000Z",
        "premiumCheck": {
          "premiumChanged": false,
          "savedPremium": 1250,
          "latestPremium": 1250,
          "message": "Premium unchanged"
        }
      }
    }
    ```

* **Route**: `DELETE /api/quotes/saved/:id`
  * **Auth**: Agent or Admin
  * **Status Codes**: `200 OK`, `404 Not Found`
  * **Response**: `{ "success": true, "message": "Saved quote permanently deleted." }`

* **Route**: `POST /api/quotes/saved/:id/extend` (also `PATCH /api/quotes/saved/:id/extend`)
  * **Auth**: Agent or Admin
  * **Status Codes**: `200 OK`, `400 Bad Request` (already extended once), `403 Forbidden` (ALLOW_SAVED_QUOTE_EXTENSION is false or unauthorized), `404 Not Found`
  * **Response**:
    ```json
    {
      "success": true,
      "message": "Quote extended by 24 hours.",
      "expiresAt": "2026-11-26T10:00:00.000Z"
    }
    ```

---

### 2.6 Policy Records (`/api/policies` & `/api/policy`)
* **Route**: `GET /api/policies` (and `GET /api/policy`)
  * **Auth**: Agent (sees own policies) or Admin (sees all policies)
  * **Query Params**: `?search=query` (searches policyNumber, primaryName, passportNumber, mobile)
  * **Status Code**: `200 OK`
  * **Response**: Array of policy summaries (does not decrypt full traveller array on list view for speed/security):
    ```json
    [
      {
        "_id": "pol_1",
        "policyNumber": "POL-IND-20261124-789456",
        "issuedAt": "2026-11-24T10:00:00.000Z",
        "agentId": "admin@khannatravels.com",
        "savedQuoteId": "SQ-20261124-ABCD",
        "quoteDetails": {
          "quoteId": "KT-20261124-0001",
          "plan": "Travel Companion",
          "insurer": "Bajaj Allianz",
          "premium": 1250,
          "currency": "INR",
          "destination": "United Kingdom",
          "travelStart": "2026-12-01",
          "travelEnd": "2026-12-15",
          "coverage": 50000,
          "isGroup": false
        },
        "travellerSummary": {
          "primaryName": "Aarav Sharma",
          "passportNumber": "M1234567",
          "count": 1
        },
        "contact": { "email": "aarav@example.com", "mobile": "9876543210" },
        "address": { "addressLine": "123 MG Road", "city": "Bengaluru", "state": "Karnataka", "pinCode": "560001", "country": "India" },
        "documentUrl": "https://policies.khannatravels.com/docs/POL-IND-20261124-789456.pdf"
      }
    ]
    ```

* **Route**: `GET /api/policies/:id` (and `GET /api/policy/:id`)
  * **Auth**: Agent or Admin
  * **Path Params**: `:id` (either `policyNumber` or ID)
  * **Status Codes**: `200 OK`, `403 Forbidden` (unauthorized agent), `404 Not Found`
  * **Response**: Full policy record with decrypted `travellers` array:
    ```json
    {
      "policyNumber": "POL-IND-20261124-789456",
      "issuedAt": "2026-11-24T10:00:00.000Z",
      "agentId": "admin@khannatravels.com",
      "quoteDetails": { ... },
      "travellers": [
        {
          "fullName": "Aarav Sharma",
          "givenNames": "Aarav",
          "surname": "Sharma",
          "passportNumber": "M1234567",
          "dob": "1992-05-15",
          "sex": "M",
          "nationality": "IND",
          "expiryDate": "2032-05-14",
          "dateOfIssue": "2022-05-15",
          "placeOfBirth": "Delhi",
          "placeOfIssue": "Delhi"
        }
      ],
      "proposer": { "name": "Aarav Sharma", "relationship": "Self" },
      "nominee": { "name": "Priya Sharma", "relationship": "Spouse" },
      "contact": { "email": "aarav@example.com", "mobile": "9876543210" },
      "address": { "addressLine": "123 MG Road", "city": "Bengaluru", "state": "Karnataka", "pinCode": "560001", "country": "India" },
      "documentUrl": "https://policies.khannatravels.com/docs/POL-IND-20261124-789456.pdf"
    }
    ```

* **Route**: `POST /api/policies` (also `/api/policy`, `/api/policy/issue`, `/api/policy/issue/individual`, `/api/policy/issue/group`)
  * **Auth**: Agent or Admin
  * **Request Body**: Full policy issuance payload with traveller details, proposer, nominee, contact, address, quoteDetails.
  * **Status Codes**: `201 Created`, `400 Bad Request` (missing mandatory data)
  * **Response (`201 Created`)**:
    ```json
    {
      "success": true,
      "policyNumber": "POL-IND-20261124-789456",
      "policy": { ... policy object ... },
      "message": "Policy issued successfully"
    }
    ```

* **Route**: `DELETE /api/policies/:id` (and `DELETE /api/policy/:id`)
  * **Auth**: Agent (own) or Admin (any)
  * **Status Codes**: `200 OK`, `403 Forbidden`, `404 Not Found`
  * **Response**: `{ "success": true, "message": "Policy record removed." }`

* **Route**: `POST /api/policies/retention/purge`
  * **Auth**: Admin Only (`requireAdminAuth`)
  * **Status Codes**: `200 OK`, `400 Bad Request` (retention disabled), `401 Unauthorized`
  * **Response**: `{ "success": true, "disabled": false, "retentionYears": 7, "purged": 12 }`

---

### 2.7 Passport OCR Extraction (`/api/passport/extract`)
* **Route**: `POST /api/passport/extract`
* **Auth**: Admin (`requireAdminAuth`)
* **Headers**: `Cache-Control: no-store`
* **Request Format**: `multipart/form-data` with single/multiple file uploads (`file`, `front`, `back`, etc., max 4 files, max 10MB each).
* **Allowed MIME types**: `image/jpeg`, `image/png`, `image/webp`, `application/pdf`.
* **Rate Limit**: 30 requests / minute per client.
* **Status Codes**: `200 OK`, `400 Bad Request` (no file, bad file format, image too small), `413 Payload Too Large` (> 10MB), `422 Unprocessable Entity` (no passport found), `502 Bad Gateway` (OCR/AI reader timeout or failed).
* **Success Response (`200 OK`)**:
  ```json
  {
    "givenNames": "AARAV",
    "surname": "SHARMA",
    "passportNumber": "M1234567",
    "dob": "1992-05-15",
    "sex": "M",
    "nationality": "IND",
    "expiryDate": "2032-05-14",
    "dateOfIssue": "2022-05-15",
    "placeOfBirth": "DELHI",
    "placeOfIssue": "DELHI",
    "addressLine": "FLAT 402, SUNSHINE APARTMENTS, INDIRANAGAR",
    "city": "BENGALURU",
    "state": "KARNATAKA",
    "pinCode": "560038",
    "fatherName": "RAMESH SHARMA",
    "motherName": "SUNITA SHARMA",
    "spouseName": "PRIYA SHARMA",
    "mrz": [
      "P<INDSHARMA<<AARAV<<<<<<<<<<<<<<<<<<<<<<<<<<",
      "M1234567<6IND9205152M3205149<<<<<<<<<<<<<<<6"
    ],
    "pagesFound": {
      "front": true,
      "back": true
    },
    "lowConfidence": [] // array of field names with low confidence if applicable
  }
  ```

---

### 2.8 Company, Plan & Rate Matrix Administration (`/api/companies`, `/api/plans`, `/api/rates`)

| Route | Method | Auth | Summary & Expected Response |
| :--- | :--- | :--- | :--- |
| `/api/companies` | `GET` | Public | Returns slim array of all companies with plans list: `[{ _id, companyName, isActive, createdAt, updatedAt, plans: [...] }]` |
| `/api/companies/:id` | `GET` | Public | Returns full company object including all rates for all plans |
| `/api/companies` | `POST` | Admin | Creates company. Body: `{ companyName, isActive? }`. Returns `201 Created` with company object. |
| `/api/companies/:id` | `PUT` | Admin | Updates company name/status. Body: `{ companyName?, isActive? }`. Returns updated company object. |
| `/api/companies/:id/status` | `PATCH` | Admin | Toggles active state. Body: `{ isActive? }`. Returns `{ _id, companyName, isActive }`. |
| `/api/companies/:id` | `DELETE` | Admin | Soft deactivates (`isActive = false`) or hard deletes if `?permanent=true`. |
| `/api/companies/:cid/plans` | `GET` | Public | Returns `{ companyId, companyName, plans: [{ _id, planName, productLine, medicalCover, isActive, rateCount, createdAt, updatedAt }] }` |
| `/api/companies/:cid/plans` | `POST` | Admin | Adds plan. Body: `{ planName, productLine?, region?, medicalCover?, isActive? }`. Returns `201 Created` plan object. |
| `/api/companies/:cid/plans/:pid` | `PUT` | Admin | Updates plan settings. Returns updated plan object. |
| `/api/companies/:cid/plans/:pid/status` | `PATCH` | Admin | Toggles plan `isActive`. Returns updated plan object. |
| `/api/companies/:cid/plans/:pid` | `DELETE` | Admin | Soft deactivates or hard deletes plan if `?permanent=true`. |
| `/api/companies/:cid/plans/:pid/rates` | `GET` | Public | Returns filtered array of rates. Query: `?coverage=100000&region=Excluding`. |
| `/api/companies/:cid/plans/:pid/rates` | `POST` | Admin | Upserts single rate slab. Body: `{ coverage, region, ageFrom, ageTo, daysFrom, daysTo, premium, currency }`. |
| `/api/companies/:cid/plans/:pid/rates/:rid` | `PUT` | Admin | Updates single rate row. Returns updated rate. |
| `/api/companies/:cid/plans/:pid/rates/:rid` | `DELETE` | Admin | Deletes single rate row. Returns `{ message: "Rate deleted", id: rid }`. |
| `/api/companies/:cid/plans/:pid/rates/grid` | `POST` | Admin | Saves full 2D matrix (Age Bands × Days Slabs) for Coverage + Region. Validates overlaps, warns on gaps. |
| `/api/companies/:cid/plans/:pid/rates/bulk-edit` | `POST` | Admin | Bulk percent/fixed adjustment. Body: `{ coverage?, region?, type: 'percent'\|'fixed', value, round? }`. |
| `/api/companies/:cid/plans/:pid/rates/export` | `GET` | Public | Streams CSV file download: `coverage,region,ageFrom,ageTo,daysFrom,daysTo,premium,currency`. |
| `/api/companies/:cid/plans/:pid/rates/import-csv` | `POST` | Admin | Multipart CSV upload. Parses lines, validates, upserts slabs, returns counts & error log. |
| `/api/rates/template` | `GET` | Public | Streams standard CSV template download with sample rows. |
| `/api/rates/extract-doc` | `POST` | Public/Agent | Multipart document upload (PDF, Excel, Word, Image). Gemini AI extracts rate grid. Returns `{ success: true, extraction: { planName, coverage, region, ageBands, daysSlabs, matrix } }`. |

---

### 2.9 Official Visa Links Directory (`/api/visa-links`)
* `GET /api/visa-links`: Lists all visa portal links sorted by country ASC, title ASC. Auto-seeds from `visa-links.json` on first run if database table is empty.
* `POST /api/visa-links` (Admin): Creates link. Body: `{ title, url, country?, category?, notes? }`. Normalizes URL scheme to `https://`.
* `PUT /api/visa-links/:id` (Admin): Updates link.
* `DELETE /api/visa-links/:id` (Admin): Deletes link.

---

### 2.10 Admin Diagnostics & DB Health (`/api/admin/health`)
* `GET /api/admin/health` (Admin):
  * Performs database ping and measures latency in milliseconds (`pingMs`).
  * Checks server configuration flags (`hasMongoUri` -> `hasDbConfig`, `hasAdminEmail`, `hasAdminPassword`).
  * Validates data integrity: detects active companies without plans, plans without rate tables, and duplicate visa links.
  * Returns counts of companies, active companies, plans, active plans, visa links.
  * Status evaluation: `'Everything is working'` or `'Needs attention'`.
* `POST /api/admin/health/sync-offline` (Admin): Synchronizes any offline cached quotes or drafts to the database.
* `POST /api/admin/health/restore-seed` (Admin): Re-imports the initial seed data.

---

## 3. MariaDB Relational Database Schema Design

In MongoDB, `Company` was a nested document (`Company -> plans [] -> rates []`). In MariaDB 10.11, this becomes three normalized tables with foreign keys and cascade deletions, plus a dedicated composite index specifically tuned for the `/api/compare` query.

### 3.1 DDL Specification (`sql/schema.sql`)

```sql
-- Character Set and Engine Configurations
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. COMPANIES TABLE
CREATE TABLE IF NOT EXISTS `companies` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `company_name` VARCHAR(150) NOT NULL UNIQUE,
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_companies_active_name` (`is_active`, `company_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. PLANS TABLE
CREATE TABLE IF NOT EXISTS `plans` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `company_id` INT UNSIGNED NOT NULL,
  `plan_name` VARCHAR(150) NOT NULL,
  `product_line` VARCHAR(100) NOT NULL DEFAULT 'Standard',
  `medical_cover` TINYINT(1) NOT NULL DEFAULT 0,
  `policy_type` VARCHAR(50) NOT NULL DEFAULT 'new',
  `is_active` TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY `uk_company_plan_name` (`company_id`, `plan_name`),
  INDEX `idx_plans_active_company` (`company_id`, `is_active`),
  CONSTRAINT `fk_plans_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. RATES TABLE (CRITICAL FOR COMPARE PERFORMANCE)
CREATE TABLE IF NOT EXISTS `rates` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `plan_id` INT UNSIGNED NOT NULL,
  `coverage` INT UNSIGNED NOT NULL,
  `region` ENUM('Excluding', 'Including') NOT NULL,
  `age_from` SMALLINT UNSIGNED NOT NULL,
  `age_to` SMALLINT UNSIGNED NOT NULL,
  `days_from` SMALLINT UNSIGNED NOT NULL,
  `days_to` SMALLINT UNSIGNED NOT NULL,
  `premium` DECIMAL(10, 2) NOT NULL,
  `currency` VARCHAR(10) NOT NULL DEFAULT 'INR',
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  -- Optimized composite index matching the exact compare query filters
  INDEX `idx_rates_compare` (`region`, `age_from`, `age_to`, `days_from`, `days_to`, `coverage`),
  INDEX `idx_rates_plan_cov` (`plan_id`, `coverage`, `region`),
  CONSTRAINT `fk_rates_plan` FOREIGN KEY (`plan_id`) REFERENCES `plans` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. ATOMIC QUOTE REFERENCE COUNTER
CREATE TABLE IF NOT EXISTS `quote_counters` (
  `date_key` VARCHAR(8) NOT NULL PRIMARY KEY, -- e.g., '20261124'
  `last_seq` INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5. HISTORICAL QUOTES TABLE
CREATE TABLE IF NOT EXISTS `quotes` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `quote_reference` VARCHAR(30) NOT NULL UNIQUE,
  `customer_name` VARCHAR(150) NOT NULL DEFAULT 'Customer',
  `dob` DATE NOT NULL,
  `age` SMALLINT UNSIGNED NOT NULL,
  `departure_country` VARCHAR(100) NOT NULL DEFAULT 'India',
  `arrival_country` VARCHAR(100) NOT NULL DEFAULT '',
  `travelling_country` VARCHAR(100) NOT NULL DEFAULT '',
  `departure_date` DATE NOT NULL,
  `return_date` DATE NOT NULL,
  `travel_days` SMALLINT UNSIGNED NOT NULL,
  `coverage_requested` INT UNSIGNED NOT NULL DEFAULT 50000,
  `region` ENUM('Excluding', 'Including') NOT NULL,
  `medical_option` VARCHAR(50) NOT NULL DEFAULT 'all',
  `duration_option` VARCHAR(50) NOT NULL DEFAULT 'all',
  `status` ENUM('Compared', 'Selected') NOT NULL DEFAULT 'Compared',
  `results_summary` JSON NULL,
  `selected_plan` JSON NULL,
  `selected_plans` JSON NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_quotes_created` (`created_at`),
  INDEX `idx_quotes_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. 24-HOUR SAVED QUOTE DRAFTS TABLE
CREATE TABLE IF NOT EXISTS `saved_quotes` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `quote_id` VARCHAR(50) NOT NULL UNIQUE,
  `agent_id` VARCHAR(150) NOT NULL,
  `status` ENUM('saved', 'applied') NOT NULL DEFAULT 'saved',
  `flow_step` VARCHAR(50) NOT NULL DEFAULT 'quotes',
  `extended_once` TINYINT(1) NOT NULL DEFAULT 0,
  `quote_data` JSON NOT NULL,
  `customer_data` JSON NOT NULL,
  `passport_encrypted` TEXT NULL,
  `group_travellers_encrypted` MEDIUMTEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME NOT NULL,
  INDEX `idx_saved_quotes_agent_exp` (`agent_id`, `expires_at`, `created_at`),
  INDEX `idx_saved_quotes_exp` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. ISSUED POLICIES TABLE (WITH BLIND INDEX FOR PASSPORT SEARCH)
CREATE TABLE IF NOT EXISTS `policies` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `policy_number` VARCHAR(60) NOT NULL UNIQUE,
  `agent_id` VARCHAR(150) NOT NULL,
  `saved_quote_id` VARCHAR(50) NULL,
  `quote_details` JSON NOT NULL,
  `traveller_summary` JSON NOT NULL,
  `proposer` JSON NULL,
  `nominee` JSON NULL,
  `contact` JSON NOT NULL,
  `address` JSON NOT NULL,
  `document_url` VARCHAR(500) NULL,
  `entry_method` ENUM('ocr', 'manual') NOT NULL DEFAULT 'ocr',
  `overrides` JSON NULL,
  `travellers_encrypted` MEDIUMTEXT NOT NULL,
  -- HMAC-SHA256 blind index for search by primary traveller passport number without decrypting all rows
  `passport_blind_index` CHAR(64) NULL,
  `mobile_search` VARCHAR(20) NULL,
  `issued_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_policies_agent_issued` (`agent_id`, `issued_at`),
  INDEX `idx_policies_blind_passport` (`passport_blind_index`),
  INDEX `idx_policies_mobile` (`mobile_search`),
  INDEX `idx_policies_issued_at` (`issued_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. OFFICIAL VISA LINKS TABLE
CREATE TABLE IF NOT EXISTS `visa_links` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `title` VARCHAR(255) NOT NULL,
  `url` VARCHAR(500) NOT NULL,
  `country` VARCHAR(100) NOT NULL DEFAULT '',
  `category` VARCHAR(100) NOT NULL DEFAULT 'Official Portal',
  `notes` TEXT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX `idx_visa_country_title` (`country`, `title`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. AUDIT LOGS TABLE
CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `action` VARCHAR(50) NOT NULL,
  `record_type` VARCHAR(50) NOT NULL,
  `record_id` VARCHAR(100) NOT NULL,
  `agent_id` VARCHAR(150) NOT NULL,
  `timestamp` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX `idx_audit_rec` (`record_type`, `record_id`, `timestamp`),
  INDEX `idx_audit_agent` (`agent_id`, `timestamp`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
```

---

## 4. Frontend Response Dependencies & Mapping

To guarantee that the frontend continues working with zero glitches, here is the exact mapping of frontend files to the API response properties they depend on:

| Frontend File | Function / Method Called | Endpoint | Exact Response Fields Read by Frontend |
| :--- | :--- | :--- | :--- |
| `js/api.js` | `healthCheck()` | `GET /api/health` | `status: "ok"`, `db: "connected"` or `"disconnected"`, `time` |
| `js/views/loginView.js` | `loginAdmin()` | `POST /api/auth/login` | `success`, `token`, `message`, `error` |
| `js/quoteView.js` | `compareQuotes()` | `POST /api/compare` | `age`, `travelDays`, `region`, `defaultActiveCoverage`, `resultsSummary: { totalCompaniesMatched, totalCompaniesAvailable, lowestPremium, highestPremium, averagePremium }`, `coverageStats: { [cov]: { matchedPlansCount, matchedCompaniesCount, unmatchedCompaniesCount } }`, `groupedResults: { [cov]: [ { companyId, companyName, planId, planName, productLine, medicalCover, coverage, region, premium, currency, ageFrom, ageTo, daysFrom, daysTo, isBestPrice } ] }`, `results` |
| `js/quoteView.js` | `saveQuote()` | `POST /api/quotes` | `quoteReference`, `_id`, `status` |
| `js/quoteView.js` | `saveDraftQuote()` | `POST /api/quotes/saved` | `success`, `quoteId`, `expiresAt`, `savedQuote: { id, quoteId, status, expiresAt }` |
| `js/quoteView.js` | `getSavedQuotes()` | `GET /api/quotes/saved` | `success`, `count`, `savedQuotes: [ { id, quoteId, customer: { name, dob, mobile, email }, quote: { plan, insurer, premium, currency, destination, travelStart, travelEnd, travellersCount, coverage, coverageSummary, isGroup }, status, flowStep, hasPassportData, extendedOnce, createdAt, expiresAt } ]` |
| `js/quoteView.js` | `resumeSavedQuote()` | `GET /api/quotes/saved/:id/resume` | `success`, `savedQuote: { id, quoteId, flowStep, quote: { ... }, customer: { ... }, passport: { ... }, hasPassportData: boolean, groupTravellers: array\|null, expiresAt, premiumCheck: { premiumChanged: boolean, savedPremium, latestPremium, message }, travelDatePassed?: boolean }` |
| `js/quoteView.js` | `deleteSavedQuote()` | `DELETE /api/quotes/saved/:id`| `success`, `message` |
| `js/quoteView.js` | `extendSavedQuote()` | `POST /api/quotes/saved/:id/extend`| `success`, `message`, `expiresAt` |
| `js/views/plansRatesView.js` | `getCompanies()` | `GET /api/companies` | Array of `[{ _id, companyName, isActive, createdAt, updatedAt, plans: [ { _id, planName, productLine, medicalCover, isActive, rates: [...] } ] }]` |
| `js/views/plansRatesView.js` | `getCompany()` | `GET /api/companies/:id` | Single company object with plans array and nested rates array |
| `js/views/plansRatesView.js` | `addCompany()`, `updateCompany()`, `renameCompany()`, `toggleCompanyStatus()`, `deleteCompany()` | `/api/companies/*` | Updated company object with `_id`, `companyName`, `isActive` or `{ message, id }` |
| `js/views/plansRatesView.js` | `addPlan()`, `updatePlan()`, `deletePlan()` | `/api/companies/:id/plans/*`| Plan object with `_id`, `planName`, `productLine`, `medicalCover`, `isActive`, `rates: []` |
| `js/views/plansRatesView.js` | `getRates()` | `GET /api/companies/:cid/plans/:pid/rates` | Array of `[{ _id, coverage, region, ageFrom, ageTo, daysFrom, daysTo, premium, currency, updatedAt }]` |
| `js/views/plansRatesView.js` | `saveRateGrid()` | `POST /api/companies/:cid/plans/:pid/rates/grid` | `{ message, coverage, region, savedRatesCount, warnings: [...] }` |
| `js/issuePolicy/services/passportService.js` | `passportService.extract()` | `POST /api/passport/extract` | `{ givenNames, surname, passportNumber, dob, sex, nationality, expiryDate, dateOfIssue, placeOfBirth, placeOfIssue, addressLine, city, state, pinCode, fatherName, motherName, spouseName, mrz: [line1, line2], pagesFound: { front, back }, lowConfidence: [...] }` |
| `js/issuePolicy/services/policyService.js` | `issuePolicyApi()` | `POST /api/policy/issue` | `{ success: true, policyNumber: "POL-...", policy: { ... }, message: "Policy issued successfully" }` |
| `js/views/issuedPoliciesView.js` | `getIssuedPolicies()` | `GET /api/policies` | Array of `[{ _id, policyNumber, issuedAt, agentId, savedQuoteId, quoteDetails: { plan, insurer, premium, destination, travelStart, travelEnd, coverage, isGroup }, travellerSummary: { primaryName, passportNumber, count }, contact: { mobile, email }, address, documentUrl }]` |
| `js/views/issuedPoliciesView.js` | `getPolicyDetails()` | `GET /api/policies/:id` | Single policy object with all list fields plus decrypted `travellers: [ { fullName, givenNames, surname, passportNumber, dob, sex, nationality, expiryDate, ... } ]`, `proposer`, `nominee` |
| `js/views/visaLinksView.js` | `getVisaLinks()`, `addVisaLink()`, `updateVisaLink()`, `deleteVisaLink()` | `/api/visa-links/*` | Array of `[{ _id, title, url, country, category, notes, createdAt, updatedAt }]` |
| `js/views/settingsView.js` | `getAdminHealth()` | `GET /api/admin/health` | `{ status, warningsCount, api: { status, responseMs }, database: { status: 'connected'\|'slow'\|'not_connected', pingMs, error, host }, auth: { tokenSigningConfigured, label }, serverSettings: { hasMongoUri, hasAdminEmail, hasAdminPassword, allSet, keysSet, missingKeys }, quoteEngine: { loadedFrom, plansCount, totalPlansCount }, counts: { companies, activeCompanies, plans, activePlans, visaLinks }, dataChecks: { companiesWithoutPlans, plansWithoutRates, duplicateVisaLinks }, timestamp }` |

> **Critical Parity Note**: In MongoDB, primary keys were returned as `_id`. In MariaDB, primary keys are numerical IDs (`id`). To avoid breaking any frontend code that reads `item._id` or passes `_id`, all PHP responses will output both `_id` and `id` (e.g. `'_id' => (string)$row['id'], 'id' => (int)$row['id']`).

---

## 5. Technical Mappings & Implementation Specifics

### 5.1 Cryptography (AES-256-GCM) Parity
* **Format**: `${ivHex}:${authTagHex}:${ciphertextHex}`
* **IV**: 12 random bytes (96 bits) via `random_bytes(12)`
* **Key Derivation**: SHA-256 binary hash of `DATA_ENCRYPTION_KEY` (`hash('sha256', $key, true)` = 32 bytes)
* **Tag Size**: 16 bytes (128 bits)
* **PHP Implementation**:
  ```php
  function encryptText(?string $text, string $key): ?string {
      if ($text === null) return null;
      $derivedKey = hash('sha256', $key, true);
      $iv = random_bytes(12);
      $tag = '';
      $cipher = openssl_encrypt($text, 'aes-256-gcm', $derivedKey, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
      return bin2hex($iv) . ':' . bin2hex($tag) . ':' . bin2hex($cipher);
  }

  function decryptText(?string $stored, string $key): ?string {
      if (!$stored || !is_string($stored)) return null;
      $parts = explode(':', $stored);
      if (count($parts) !== 3) return null;
      [$ivHex, $tagHex, $cipherHex] = $parts;
      $derivedKey = hash('sha256', $key, true);
      return openssl_decrypt(hex2bin($cipherHex), 'aes-256-gcm', $derivedKey, OPENSSL_RAW_DATA, hex2bin($ivHex), hex2bin($tagHex)) ?: null;
  }
  ```

### 5.2 PDF Parsing via Browser pdf.js (No Dompdf / No Ghostscript on Server)
* As specified in the instructions: **pdf-lib is NOT replaced by Dompdf**.
* Dompdf generates PDFs from HTML, but here the server needs to *rasterize incoming multi-page passport PDFs into image pages* for OCR.
* Ghostscript and Imagick are unverified on shared cPanel.
* **Solution**: Vendor `pdf.min.js` and `pdf.worker.min.js` in `js/vendor/`. When a user drops a PDF in `PassportDropzone.js`, `passportService.js` detects `application/pdf`, uses `pdf.js` to render Page 1 (front) and Page 2 (back) directly onto offscreen HTML5 canvases, converts them to JPEG blobs, and uploads the resulting images to `/api/passport/extract`.
* This keeps the backend 100% free of heavy binary PDF rendering dependencies and uses standard PHP GD.

### 5.3 Image Preprocessing with PHP GD & EXIF
* Auto-rotation using `exif_read_data()`: handles EXIF orientation flags (3 = 180°, 6 = 90° CW, 8 = 90° CCW).
* Grayscale conversion: `imagefilter($img, IMG_FILTER_GRAYSCALE)`.
* Contrast optimization: `imagefilter($img, IMG_FILTER_CONTRAST, -15)`.

### 5.4 Saved Quotes 15-Minute Expiration Cleanup
* In Node.js, this ran as an in-memory `setInterval` cron.
* In PHP/cPanel:
  1. Every query querying saved quotes adds an active condition: `AND expires_at > NOW()`.
  2. A cPanel cron job is set up to run every 15 minutes:
     ```bash
     */15 * * * * /usr/local/bin/php /home/USER/quotation_app/cron/cleanup.php >/dev/null 2>&1
     ```
  3. `cleanup.php` executes `DELETE FROM saved_quotes WHERE expires_at < NOW()`.

---

## 6. Security Analysis & Flags

### 6.1 Unauthenticated PII Endpoints (Flagged for Review)
In the current Node.js backend:
* `POST /api/policies`: Any client can post policy issuance payloads with passenger passport numbers, DOB, and addresses without admin authentication (`extractAgent` falls back to `agent_default`).
* `POST /api/passport/extract`: Protected by `requireAdminAuth`, but allows fallback if configured.
* `GET /api/quotes`: Lists historical customer names and trip dates publicly without authentication.

**Recommendation**: We will keep the exact current behavior to avoid breaking agent workflows, but provide an optional configuration switch in `config.php`:
`'strict_agent_auth' => false // set true to require valid JWT or API key on all PII endpoints`.

### 6.2 File Upload & MIME Verification
* In PHP, we will inspect the real magic bytes using PHP `fileinfo` (`finfo_open(FILEINFO_MIME_TYPE)`), never trusting `$_FILES['file']['type']` or file extensions.
* Uploads are read directly from `$_FILES['file']['tmp_name']` into memory and deleted; no raw passport photos are written to public folders.

---

## 7. Migration Work Order & Phased Execution Plan

The execution is strictly divided into the 9 sequential phases requested:

1. **Phase 1: Foundation & Base Infrastructure**:
   - Router class, Database PDO connection pool, `config.php`, Error handling, `.htaccess`, `GET /api/health`.
2. **Phase 2: Authentication & Guards**:
   - `POST /api/auth/login`, `GET /api/auth/verify`, `requireAdminAuth` and `extractAgent` middleware guards.
3. **Phase 3: Companies, Plans & Rates CRUD**:
   - Relational tables, CRUD routes, and `sql/import_seed.php` populating MariaDB from `khanna-travels-seed-data.json`.
4. **Phase 4: Compare Engine & Golden Tests**:
   - Actuarial slab calculation, age derivation, travel duration, USA/Canada region detection, Best Price logic. Verifying responses against `golden/` test files.
5. **Phase 5: Quotes, Saved Quotes & Cron Cleaner**:
   - Sequential atomic counter (`KT-YYYYMMDD-####`), 24h drafts, single extension, `cron/cleanup.php`.
6. **Phase 6: Cryptography Utility & Policies**:
   - Porting `server/utils/crypto.js` to `src/Crypto.php` (AES-256-GCM), HMAC blind-index for passport search, policy issuance and details endpoints.
7. **Phase 7: Passport OCR Pipeline**:
   - GD image preprocessor, MRZ check-digit engine, address parser, AZAPI cURL client with Gemini AI vision fallback, client-side `pdf.js` integration.
8. **Phase 8: Visa Links, Admin Health & Rate Importer**:
   - Visa links directory with auto-seeding, admin health metrics, Excel/CSV importer.
9. **Phase 9: Frontend Updates, Data Migration & cPanel Checklist**:
   - SettingsView database label alignment, data migration script, `README_CPANEL.md` with cPanel setup steps.

---

## 8. Wait for User Approval

> [!IMPORTANT]
> **No code has been modified or created yet.**  
> Please review this `MIGRATION_PLAN.md` specification. Once you approve, Phase 1 (Foundation, Router, Database, .htaccess, and Health Check) will begin.
