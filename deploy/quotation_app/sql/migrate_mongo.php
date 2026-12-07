<?php
/**
 * quotation_app/sql/migrate_mongo.php
 * CLI Data Migration Script: MongoDB Export JSON/JSONL -> MariaDB.
 * Handles BSON unwrapping ($oid, $date, $numberInt/Long), PII encryption,
 * blind index derivation, and atomic counter updates.
 *
 * Usage:
 *   php quotation_app/sql/migrate_mongo.php --dir=/path/to/mongoexport_folder
 *   php quotation_app/sql/migrate_mongo.php --quotes=quotes.json --policies=policies.json --visa-links=visa-links.json
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

function unwrapBson($val) {
    if (!is_array($val)) {
        return $val;
    }
    if (isset($val['$oid'])) {
        return $val['$oid'];
    }
    if (isset($val['$date'])) {
        if (is_array($val['$date']) && isset($val['$date']['$numberLong'])) {
            $ms = (int)$val['$date']['$numberLong'];
            return gmdate('Y-m-d H:i:s', (int)($ms / 1000));
        }
        $ts = strtotime($val['$date']);
        return $ts ? gmdate('Y-m-d H:i:s', $ts) : null;
    }
    if (isset($val['$numberInt'])) {
        return (int)$val['$numberInt'];
    }
    if (isset($val['$numberLong'])) {
        return (int)$val['$numberLong'];
    }
    if (isset($val['$numberDecimal'])) {
        return (float)$val['$numberDecimal'];
    }

    $out = [];
    foreach ($val as $k => $v) {
        $out[$k] = unwrapBson($v);
    }
    return $out;
}

function loadMongoJsonFile(string $filePath): array {
    if (!file_exists($filePath)) {
        return [];
    }

    $content = trim(file_get_contents($filePath));
    if ($content === '') {
        return [];
    }

    // Attempt 1: JSON array format
    if (str_starts_with($content, '[')) {
        $arr = json_decode($content, true);
        if (is_array($arr)) {
            return array_map('unwrapBson', $arr);
        }
    }

    // Attempt 2: JSON lines format (one object per line)
    $lines = preg_split('/\r?\n/', $content);
    $records = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        $obj = json_decode($line, true);
        if (is_array($obj)) {
            $records[] = unwrapBson($obj);
        }
    }
    return $records;
}

echo "======================================================\n";
echo "KHANNA TRAVELS — MONGODB -> MARIADB DATA MIGRATION\n";
echo "======================================================\n\n";

$options = getopt('', ['dir:', 'quotes:', 'policies:', 'visa-links:', 'saved-quotes:']);
$baseDir = $options['dir'] ?? null;

$quotesFile = $options['quotes'] ?? ($baseDir ? $baseDir . '/quotes.json' : null);
$policiesFile = $options['policies'] ?? ($baseDir ? $baseDir . '/policies.json' : null);
$visaLinksFile = $options['visa-links'] ?? ($baseDir ? $baseDir . '/visa-links.json' : null);
$savedQuotesFile = $options['saved-quotes'] ?? ($baseDir ? $baseDir . '/saved-quotes.json' : null);

$pdo = Database::getConnection();

// ── 1. Migrate Visa Links ────────────────────────────────────────────────────
if ($visaLinksFile && file_exists($visaLinksFile)) {
    echo "Migrating Visa Links from {$visaLinksFile}...\n";
    $links = loadMongoJsonFile($visaLinksFile);
    $stmt = $pdo->prepare("
        INSERT INTO visa_links (title, url, country, category, notes, created_at, updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE country = VALUES(country), category = VALUES(category), notes = VALUES(notes), updated_at = VALUES(updated_at)
    ");

    $migrated = 0;
    foreach ($links as $l) {
        $title = trim($l['title'] ?? '');
        $url = trim($l['url'] ?? '');
        if ($title === '' || $url === '') continue;

        $country = trim($l['country'] ?? '');
        $category = trim($l['category'] ?? ($l['type'] ?? 'Official Portal'));
        $notes = trim($l['notes'] ?? ($l['description'] ?? ''));
        $createdAt = !empty($l['createdAt']) ? $l['createdAt'] : gmdate('Y-m-d H:i:s');
        $updatedAt = !empty($l['updatedAt']) ? $l['updatedAt'] : $createdAt;

        $stmt->execute([$title, $url, $country, $category, $notes, $createdAt, $updatedAt]);
        $migrated++;
    }
    echo "✅ Successfully migrated {$migrated} visa links.\n\n";
}

// ── 2. Migrate Historical Quotes & Synchronize Atomic Counters ──────────────
if ($quotesFile && file_exists($quotesFile)) {
    echo "Migrating Quotes from {$quotesFile}...\n";
    $quotes = loadMongoJsonFile($quotesFile);
    $stmt = $pdo->prepare("
        INSERT INTO quotes (
            quote_reference, agent_id, destination, start_date, end_date, duration_days,
            traveller_count, primary_age, selected_plan_id, coverage, region, premium, currency,
            selected_at, quote_data, customer_data, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE premium = VALUES(premium), selected_at = VALUES(selected_at)
    ");

    $counterStmt = $pdo->prepare("
        INSERT INTO quote_counters (date_key, last_number)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE last_number = GREATEST(last_number, VALUES(last_number))
    ");

    $migrated = 0;
    $dateMaxCounters = [];

    foreach ($quotes as $q) {
        $ref = trim($q['quoteReference'] ?? ($q['quote_reference'] ?? ''));
        if ($ref === '') continue;

        $agentId = $q['agentId'] ?? ($q['agent_id'] ?? 'agent_default');
        $dest = $q['destination'] ?? 'Worldwide';
        $start = $q['startDate'] ?? ($q['start_date'] ?? null);
        $end = $q['endDate'] ?? ($q['end_date'] ?? null);
        $days = (int)($q['durationDays'] ?? ($q['duration_days'] ?? 1));
        $travellerCount = (int)($q['travellerCount'] ?? ($q['traveller_count'] ?? 1));
        $primaryAge = (int)($q['primaryAge'] ?? ($q['primary_age'] ?? 30));
        $selectedPlanId = !empty($q['selectedPlanId']) ? (int)$q['selectedPlanId'] : null;
        $coverage = (int)($q['coverage'] ?? 50000);
        $region = $q['region'] ?? 'Worldwide';
        $premium = (float)($q['premium'] ?? 0);
        $currency = $q['currency'] ?? 'INR';
        $selectedAt = $q['selectedAt'] ?? ($q['selected_at'] ?? null);
        $quoteData = !empty($q['quoteData']) ? json_encode($q['quoteData'], JSON_UNESCAPED_SLASHES) : null;
        $customerData = !empty($q['customerData']) ? json_encode($q['customerData'], JSON_UNESCAPED_SLASHES) : null;
        $createdAt = $q['createdAt'] ?? ($q['created_at'] ?? gmdate('Y-m-d H:i:s'));

        $stmt->execute([
            $ref, $agentId, $dest, $start, $end, $days, $travellerCount, $primaryAge,
            $selectedPlanId, $coverage, $region, $premium, $currency, $selectedAt,
            $quoteData, $customerData, $createdAt
        ]);
        $migrated++;

        // Track counters (KT-YYYYMMDD-####)
        if (preg_match('/^KT-(\d{8})-(\d{4})$/', $ref, $m)) {
            $dKey = $m[1];
            $num = (int)$m[2];
            $dateMaxCounters[$dKey] = max($dateMaxCounters[$dKey] ?? 0, $num);
        }
    }

    // Update quote_counters table with highest numbers found
    foreach ($dateMaxCounters as $dKey => $maxNum) {
        $counterStmt->execute([$dKey, $maxNum]);
    }

    echo "✅ Successfully migrated {$migrated} quotes and updated daily counters.\n\n";
}

// ── 3. Migrate Saved Quote Drafts ────────────────────────────────────────────
if ($savedQuotesFile && file_exists($savedQuotesFile)) {
    echo "Migrating Saved Quote Drafts from {$savedQuotesFile}...\n";
    $savedQuotes = loadMongoJsonFile($savedQuotesFile);
    $stmt = $pdo->prepare("
        INSERT INTO saved_quotes (
            quote_id, agent_id, expires_at, quote_payload, is_extended, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE expires_at = VALUES(expires_at), quote_payload = VALUES(quote_payload)
    ");

    $migrated = 0;
    foreach ($savedQuotes as $sq) {
        $qid = trim($sq['quoteId'] ?? ($sq['quote_id'] ?? ''));
        if ($qid === '') continue;

        $agentId = $sq['agentId'] ?? ($sq['agent_id'] ?? 'agent_default');
        $expiresAt = $sq['expiresAt'] ?? ($sq['expires_at'] ?? gmdate('Y-m-d H:i:s', time() + 86400));
        $isExtended = !empty($sq['isExtended']) || !empty($sq['is_extended']) ? 1 : 0;
        $createdAt = $sq['createdAt'] ?? ($sq['created_at'] ?? gmdate('Y-m-d H:i:s'));
        $updatedAt = $sq['updatedAt'] ?? ($sq['updated_at'] ?? $createdAt);

        // Encrypt payload if it was raw in MongoDB
        $payloadRaw = $sq['quotePayload'] ?? ($sq['quote_payload'] ?? ($sq['quoteDetails'] ?? []));
        $encryptedPayload = is_string($payloadRaw) && count(explode(':', $payloadRaw)) === 3
            ? $payloadRaw
            : Crypto::encryptJson($payloadRaw);

        $stmt->execute([$qid, $agentId, $expiresAt, $encryptedPayload, $isExtended, $createdAt, $updatedAt]);
        $migrated++;
    }
    echo "✅ Successfully migrated {$migrated} saved quotes.\n\n";
}

// ── 4. Migrate Policies (with AES-256-GCM & Blind Indexing) ───────────────────
if ($policiesFile && file_exists($policiesFile)) {
    echo "Migrating Policies from {$policiesFile}...\n";
    $policies = loadMongoJsonFile($policiesFile);
    $stmt = $pdo->prepare("
        INSERT INTO policies (
            policy_number, agent_id, saved_quote_id, quote_details, traveller_summary,
            proposer, nominee, contact, address, document_url,
            entry_method, overrides, travellers_encrypted,
            primary_passport, passport_blind_index, primary_name, mobile_search,
            issued_at, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE document_url = VALUES(document_url), updated_at = VALUES(updated_at)
    ");

    $migrated = 0;
    foreach ($policies as $p) {
        $pNum = trim($p['policyNumber'] ?? ($p['policy_number'] ?? ''));
        if ($pNum === '') continue;

        $agentId = $p['agentId'] ?? ($p['agent_id'] ?? 'agent_default');
        $savedQuoteId = $p['savedQuoteId'] ?? ($p['saved_quote_id'] ?? null);

        $quoteDetails = json_encode($p['quoteDetails'] ?? ($p['quote_details'] ?? []), JSON_UNESCAPED_SLASHES);
        $travellerSummary = json_encode($p['travellerSummary'] ?? ($p['traveller_summary'] ?? []), JSON_UNESCAPED_SLASHES);
        $proposer = !empty($p['proposer']) ? json_encode($p['proposer'], JSON_UNESCAPED_SLASHES) : null;
        $nominee = !empty($p['nominee']) ? json_encode($p['nominee'], JSON_UNESCAPED_SLASHES) : null;
        $contact = json_encode($p['contact'] ?? [], JSON_UNESCAPED_SLASHES);
        $address = json_encode($p['address'] ?? [], JSON_UNESCAPED_SLASHES);
        $documentUrl = $p['documentUrl'] ?? ($p['document_url'] ?? null);
        $entryMethod = $p['entryMethod'] ?? ($p['entry_method'] ?? 'ocr');
        $overrides = !empty($p['overrides']) ? json_encode($p['overrides'], JSON_UNESCAPED_SLASHES) : null;

        // Decrypt / Encrypt Travellers PII
        $rawTravellers = $p['travellers'] ?? [];
        $travEnc = $p['travellersEncrypted'] ?? ($p['travellers_encrypted'] ?? null);
        if ($travEnc && is_string($travEnc) && count(explode(':', $travEnc)) === 3) {
            $travellersEncrypted = $travEnc;
        } else {
            $travellersEncrypted = Crypto::encryptJson($rawTravellers);
        }

        $primaryPassport = $p['travellerSummary']['passportNumber'] ?? ($p['primaryPassport'] ?? ($p['primary_passport'] ?? ''));
        $passportBlindIndex = $primaryPassport ? Crypto::hmacBlindIndex($primaryPassport) : null;
        $primaryName = $p['travellerSummary']['primaryName'] ?? ($p['primaryName'] ?? ($p['primary_name'] ?? 'Traveller'));
        $mobileSearch = $p['contact']['mobile'] ?? ($p['mobileSearch'] ?? ($p['mobile_search'] ?? ''));

        $issuedAt = $p['issuedAt'] ?? ($p['issued_at'] ?? gmdate('Y-m-d H:i:s'));
        $createdAt = $p['createdAt'] ?? ($p['created_at'] ?? $issuedAt);
        $updatedAt = $p['updatedAt'] ?? ($p['updated_at'] ?? $createdAt);

        $stmt->execute([
            $pNum, $agentId, $savedQuoteId, $quoteDetails, $travellerSummary,
            $proposer, $nominee, $contact, $address, $documentUrl,
            $entryMethod, $overrides, $travellersEncrypted,
            $primaryPassport, $passportBlindIndex, $primaryName, $mobileSearch,
            $issuedAt, $createdAt, $updatedAt
        ]);
        $migrated++;
    }
    echo "✅ Successfully migrated {$migrated} policies.\n\n";
}

echo "======================================================\n";
echo "MIGRATION COMPLETE!\n";
echo "======================================================\n";
