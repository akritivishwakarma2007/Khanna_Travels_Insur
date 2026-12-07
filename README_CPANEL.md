# KHANNA TRAVELS — CPANEL DEPLOYMENT & PRODUCTION GUIDE
**Stack:** PHP 8.2+ / MariaDB 10.11+ / Apache / Vanilla JS Frontend

This guide covers the deployment of the Khanna Travels Insurance Quotation Engine to standard cPanel shared hosting. The backend has been converted from Node.js/MongoDB to native PHP 8.2 + MariaDB, completely removing dependencies on Node, MongoDB, PM2, Sharp, Docker, and Redis.

---

## 1. Architecture & Folder Layout

For maximum security, code is strictly divided into two locations:
1. **Private Backend** (Outside Web Root): Sensitive configurations, API logic, routes, database credentials, encryption keys, and cron jobs.
2. **Public Web Root** (`public_html/quotation/` or `public_html/`): HTML, CSS, JavaScript, assets, `.htaccess`, and a thin front controller (`api/index.php`).

```
/home/USER/
├── quotation_app/                        <── PRIVATE (Outside web root, NOT web accessible)
│   ├── config.php                        <── Production config (DB, keys, credentials)
│   ├── src/                              <── Core services & PSR-4 style classes
│   │   ├── bootstrap.php
│   │   ├── Database.php
│   │   ├── Crypto.php
│   │   ├── Router.php
│   │   ├── Response.php
│   │   ├── Auth.php
│   │   ├── RateLimiter.php
│   │   └── Services/
│   │       ├── CompanyService.php
│   │       ├── RateCalculator.php
│   │       ├── CounterService.php
│   │       ├── AuditService.php
│   │       ├── RateDocExtractor.php
│   │       └── OCR/
│   │           ├── ImagePreprocessor.php
│   │           ├── MrzReader.php
│   │           ├── AddressParser.php
│   │           ├── PrintedFieldsReader.php
│   │           ├── Normalizer.php
│   │           └── OcrService.php
│   ├── routes/                           <── REST API route controllers
│   │   ├── health.php
│   │   ├── auth.php
│   │   ├── companies.php
│   │   ├── plans.php
│   │   ├── rates.php
│   │   ├── compare.php
│   │   ├── quotes.php
│   │   ├── saved_quotes.php
│   │   ├── policies.php
│   │   ├── passport.php
│   │   ├── visa_links.php
│   │   └── admin_health.php
│   ├── sql/                              <── DDL schema & import utilities
│   │   ├── schema.sql
│   │   ├── khanna-travels-seed-data.json
│   │   ├── visa-links.json
│   │   ├── import_seed.php
│   │   └── migrate_mongo.php
│   ├── cron/                             <── Standalone cPanel cron scripts
│   │   └── cleanup.php
│   └── tests/                            <── Automated CLI unit test suites
│
└── public_html/
    └── quotation/                        <── PUBLIC (Document root for quotation app)
        ├── .htaccess                     <── Authorization header passing & rewrites
        ├── index.html                    <── Single Page Application shell
        ├── logo.png                      <── App logo & branding
        ├── css/                          <── Application stylesheets
        ├── js/                           <── Application frontend JavaScript
        │   ├── vendor/                   <── Client libraries:
        │   │   ├── html2canvas.min.js
        │   │   ├── xlsx.full.min.js
        │   │   ├── pdf.min.js            <── Mozilla PDF.js (UMD)
        │   │   └── pdf.worker.min.js     <── Mozilla PDF.js Worker
        │   └── ...
        └── api/
            └── index.php                 <── Front Controller (bootstraps quotation_app)
```

---

## 2. Step-by-Step Deployment Instructions

### Step 1: Create Database & User in cPanel
1. Log in to your cPanel dashboard.
2. Click **MySQL Databases**.
3. Under **Create New Database**, create: `username_quotation` (e.g. `khanna_quotation`).
4. Under **MySQL Users**, create a new user: `username_quoteuser` with a strong password.
5. Under **Add User to Database**, select your user and database, click **Add**, check **ALL PRIVILEGES**, and click **Make Changes**.

### Step 2: Import MariaDB Schema
1. In cPanel, click **phpMyAdmin**.
2. Select your newly created database (`username_quotation`).
3. Click the **Import** tab at the top.
4. Click **Choose File** and select `quotation_app/sql/schema.sql`.
5. Click **Import** at the bottom.
   *(Alternatively, run via cPanel Terminal: `mysql -u username_quoteuser -p username_quotation < quotation_app/sql/schema.sql`).*

### Step 3: Upload the Private Backend
1. Using cPanel **File Manager** (or SFTP):
2. Navigate to your home directory (`/home/USER/`).
3. Upload the entire `quotation_app/` folder into `/home/USER/quotation_app/`.
4. Ensure `config.php` has permissions set to `0600` or `0640` (never readable by others).

### Step 4: Configure `config.php`
Edit `/home/USER/quotation_app/config.php` with your production values:

```php
<?php
return [
    'env' => 'production',

    'database' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'database' => 'username_quotation', // Your cPanel DB name
        'username' => 'username_quoteuser', // Your cPanel DB user
        'password' => 'YOUR_STRONG_DB_PASSWORD',
        'charset'  => 'utf8mb4',
    ],

    'auth' => [
        'admin_email'       => 'admin@khannatravels.com',
        'admin_password'    => 'YOUR_SECURE_ADMIN_PASSWORD',
        'jwt_secret'        => 'GENERATE_A_64_CHAR_RANDOM_HEX_STRING_HERE',
        'master_password'   => 'khanna2026',
        'strict_agent_auth' => true, // Enforces JWT authentication on PII endpoints
    ],

    'security' => [
        'data_encryption_key'   => 'GENERATE_ANOTHER_64_CHAR_RANDOM_KEY_HERE',
        'blind_index_key'       => 'GENERATE_A_THIRD_64_CHAR_RANDOM_KEY_HERE',
        'allow_saved_extension' => true,
        'policy_retention_years'=> 7,
    ],

    'api_keys' => [
        'ocr_api_url'    => 'https://ocr.azapi.ai/ind0005d',
        'ocr_api_key'    => 'YOUR_AZAPI_KEY_IF_AVAILABLE',
        'gemini_api_key' => 'YOUR_GOOGLE_GEMINI_API_KEY',
    ],

    'app' => [
        'store_kyc_documents' => false, // Memory-only processing (GDPR/privacy compliant)
        'ocr_timeout_ms'      => 25000,
    ]
];
```

> [!TIP]
> To generate random 64-character hex keys in the cPanel Terminal, run:
> `php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"`

### Step 5: Import Initial Seed Data
From the cPanel Terminal (or SSH):
```bash
cd /home/USER/quotation_app/sql
php import_seed.php
```
*This imports companies, insurance plans, standard rate slabs, and sets up atomic quote references in MariaDB.*

*(Optional) If you have existing MongoDB exports (`quotes.json`, `policies.json`, `visa-links.json`), migrate them by running:*
```bash
php migrate_mongo.php --dir=/path/to/exported_json_files
```

### Step 6: Upload the Public Frontend
1. In cPanel **File Manager**, navigate to `public_html/` (or `public_html/quotation/`).
2. Upload the frontend files:
   - `index.html`
   - `logo.png`
   - `.htaccess`
   - `css/` (entire folder)
   - `js/` (entire folder, including `js/vendor/pdf.min.js` and `js/vendor/pdf.worker.min.js`)
   - `api/index.php`

3. Verify that `.htaccess` exists in your web root and contains the rewrite rules:
```apache
RewriteEngine On
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]

RewriteCond %{REQUEST_FILENAME} !-f
RewriteCond %{REQUEST_FILENAME} !-d
RewriteRule ^api/(.*)$ api/index.php [QSA,L]
```

### Step 7: Configure the 15-Minute cPanel Cron Job
1. In cPanel, click **Cron Jobs**.
2. Under **Add New Cron Job**:
   - **Common Settings**: Select *Every 15 minutes* (`*/15 * * * *`).
   - **Command**:
     ```bash
     /usr/local/bin/php -d allow_url_fopen=On /home/USER/quotation_app/cron/cleanup.php >/dev/null 2>&1
     ```
     *(Replace `USER` with your cPanel username. To verify your PHP binary path, run `which php` in Terminal).*
3. Click **Add New Cron Job**.
   *This automatically cleans up expired draft quotes (24h TTL), clears stale rate limits, and applies policy retention rules.*

---

## 3. Production Verification & Test URLs

After deployment, verify that all systems are operational:

### 1. Public Health Check
Open in your browser:
```
https://yourdomain.com/quotation/api/health
```
**Expected Response:**
```json
{
  "status": "ok",
  "db": "connected",
  "time": "2026-11-24T18:15:00.123Z"
}
```

### 2. Admin Health & Diagnostics
Run via cURL or test in browser using the Admin token:
```bash
curl -X GET "https://yourdomain.com/quotation/api/admin/health" \
  -H "Authorization: Bearer <ADMIN_TOKEN>"
```
**Expected Response:**
`"status": "Everything is working"`, `"database": {"status": "connected"}`, `"hasMongoUri": true`, `"hasDbConfig": true`.

### 3. Quote Comparison Endpoint
```bash
curl -X POST "https://yourdomain.com/quotation/api/compare" \
  -H "Content-Type: application/json" \
  -d '{
    "destination": "Worldwide",
    "startDate": "2026-12-01",
    "endDate": "2026-12-15",
    "ages": [30]
  }'
```
**Expected Response:**
HTTP 200 with matching plans and rate calculations matching the golden datasets.

### 4. Automated PHP CLI Test Verification
From cPanel Terminal, run all unit test suites to confirm full parity:
```bash
php /home/USER/quotation_app/tests/test-auth.php
php /home/USER/quotation_app/tests/test-golden-compare.php
php /home/USER/quotation_app/tests/test-quotes-and-saved.php
php /home/USER/quotation_app/tests/test-policies.php
php /home/USER/quotation_app/tests/test-mrz-validation.php
php /home/USER/quotation_app/tests/test-ocr-normalizer.php
php /home/USER/quotation_app/tests/test-phase8.php
```
**Result:** All test suites should exit with code `0` and 100% passing assertions.

---

## 4. Troubleshooting & Maintenance

| Symptom | Cause | Solution |
| :--- | :--- | :--- |
| `{"error": "API endpoint not found"}` | Apache `mod_rewrite` not processing `.htaccess` | Check `.htaccess` in web root. Ensure `AllowOverride All` is active in Apache. |
| `{"error": "Unauthorized"}` on valid token | Apache stripping `Authorization` header | Ensure `RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]` is in `.htaccess`. |
| `{"db": "disconnected"}` in `/api/health` | Incorrect database credentials | Verify database name, username, and password in `/home/USER/quotation_app/config.php`. |
| `413 TOO_LARGE` on passport upload | PHP upload limit exceeded | In cPanel **MultiPHP INI Editor**, set `upload_max_filesize = 16M` and `post_max_size = 20M`. |
| PDF upload fails in older browsers | Browser lacks Canvas support | Mozilla PDF.js requires a modern ES6 browser; JPEG/PNG scans can still be uploaded directly. |
