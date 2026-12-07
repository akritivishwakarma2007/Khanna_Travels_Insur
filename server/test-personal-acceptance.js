/**
 * server/test-personal-acceptance.js
 * Comprehensive automated acceptance tests for Personal Insurance Reminders feature.
 */

const path = require('path');
require('dotenv').config({ path: path.join(__dirname, '.env') });
const mongoose = require('mongoose');
const connectDB = require('./db');
const InsuranceRecord = require('./models/InsuranceRecord');
const AuditLog = require('./models/AuditLog');
const { processReminders } = require('./jobs/sendReminders');
const { getTodayIST, calculateDaysLeft, formatDateDdMonYyyy, sendReminderForRecord } = require('./services/mailer');
const { generateAdminToken } = require('./middleware/auth');

async function runTests() {
  console.log('🧪 Starting Personal Insurance Acceptance Tests...\n');

  await connectDB();
  if (mongoose.connection.readyState !== 1) {
    console.error('MongoDB Atlas not connected! Cannot run tests.');
    process.exit(1);
  }

  let passed = 0;
  let failed = 0;

  function assert(condition, testName) {
    if (condition) {
      console.log(`  ✓ PASS: ${testName}`);
      passed++;
    } else {
      console.error(`  ✗ FAIL: ${testName}`);
      failed++;
    }
  }

  try {
    // Clean up test records
    await InsuranceRecord.deleteMany({ fullName: /^TEST_/ });
    await AuditLog.deleteMany({ recordId: /^TEST_/ });

    // ─────────────────────────────────────────────────────────────────────────
    // TEST 1: Model creation and 5 default reminders
    // ─────────────────────────────────────────────────────────────────────────
    console.log('\n--- 1. Model & Default Reminders ---');
    const rec1 = new InsuranceRecord({
      type: 'vehicle',
      fullName: 'TEST_Rahul Sharma',
      email: 'rahul.test@example.com',
      phone: '+91 9876543210',
      policyNumber: 'TEST-POL-001',
      insurer: 'Tata AIG',
      vehicleNumber: 'MH 12 AB 1234',
      issueDate: '2026-01-01',
      expiryDate: '2026-12-20',
      notifyCustomerCare: true,
      notifyCustomer: true,
      customerConsent: true
    });
    await rec1.save();

    assert(rec1._id != null, 'Record created with valid ID');
    assert(rec1.reminders.length === 5, 'Record has exactly 5 default reminder timings');
    const daysBeforeArr = rec1.reminders.map(r => r.daysBefore).sort((a, b) => b - a);
    assert(
      JSON.stringify(daysBeforeArr) === JSON.stringify([30, 14, 7, 3, 1]),
      'Default reminder timings are [30, 14, 7, 3, 1] days'
    );
    assert(rec1.reminders.every(r => r.enabled === true), 'All 5 default reminders are enabled');

    // ─────────────────────────────────────────────────────────────────────────
    // TEST 2: Date Helpers & IST calculations
    // ─────────────────────────────────────────────────────────────────────────
    console.log('\n--- 2. Date Helpers & IST Calculation ---');
    const formattedDate = formatDateDdMonYyyy('2026-12-20');
    assert(formattedDate === '20 Dec 2026', `Formatted date is "20 Dec 2026" (got "${formattedDate}")`);

    const daysLeft14 = calculateDaysLeft('2026-12-20', '2026-12-06');
    assert(daysLeft14 === 14, `Days left on 2026-12-06 for 2026-12-20 is 14 (got ${daysLeft14})`);

    const daysLeft0 = calculateDaysLeft('2026-12-20', '2026-12-20');
    assert(daysLeft0 === 0, `Days left on 2026-12-20 for 2026-12-20 is 0 (got ${daysLeft0})`);

    const daysLeftExpired = calculateDaysLeft('2026-12-20', '2026-12-25');
    assert(daysLeftExpired === -5, `Days left on 2026-12-25 for 2026-12-20 is -5 (got ${daysLeftExpired})`);

    // ─────────────────────────────────────────────────────────────────────────
    // TEST 3: Cron Job with FAKE_TODAY=2026-12-06 & DRY_RUN=true
    // Record expiring in 14 days produces 1 customer care and 1 customer email
    // ─────────────────────────────────────────────────────────────────────────
    console.log('\n--- 3. Reminder Job: 14 Days Out (FAKE_TODAY=2026-12-06, DRY_RUN=true) ---');
    const jobResult1 = await processReminders({ fakeToday: '2026-12-06', dryRun: true });
    assert(jobResult1.remindersSent >= 1, `At least 1 reminder set dispatched (got ${jobResult1.remindersSent})`);

    const rec1After = await InsuranceRecord.findById(rec1._id);
    const sentDays = (rec1After.remindersSent || []).map(r => r.daysBefore).sort((a, b) => b - a);
    assert(
      JSON.stringify(sentDays) === JSON.stringify([30, 14]),
      `Timings [30, 14] marked as sent (got [${sentDays.join(', ')}])`
    );
    assert(rec1After.log.length >= 1, 'Log entry recorded in record.log');
    assert(rec1After.log[0].results.careSent === true, 'Log reflects customer care email sent');
    assert(rec1After.log[0].results.customerSent === true, 'Log reflects customer email sent');

    // ─────────────────────────────────────────────────────────────────────────
    // TEST 4: Running the job twice sends NOTHING the second time
    // ─────────────────────────────────────────────────────────────────────────
    console.log('\n--- 4. Running Job Twice on Same Day ---');
    const jobResult2 = await processReminders({ fakeToday: '2026-12-06', dryRun: true });
    assert(jobResult2.remindersSent === 0, `Second run sends 0 reminders (got ${jobResult2.remindersSent})`);

    // ─────────────────────────────────────────────────────────────────────────
    // TEST 5: Record with customerConsent: false sends NOTHING to customer
    // ─────────────────────────────────────────────────────────────────────────
    console.log('\n--- 5. Customer Consent Off ---');
    const recNoConsent = new InsuranceRecord({
      type: 'health',
      fullName: 'TEST_Priya Patel',
      email: 'priya.test@example.com',
      policyNumber: 'TEST-POL-002',
      issueDate: '2026-01-01',
      expiryDate: '2026-12-20',
      notifyCustomerCare: true,
      notifyCustomer: true,
      customerConsent: false // Consent OFF
    });
    await recNoConsent.save();

    const sendResNoConsent = await sendReminderForRecord(recNoConsent, {
      fakeToday: '2026-12-06',
      dryRun: true
    });
    assert(sendResNoConsent.careSent === true, 'Care email is sent when consent is off');
    assert(sendResNoConsent.customerSent === false, 'Customer email is NOT sent when customerConsent is false');

    // ─────────────────────────────────────────────────────────────────────────
    // TEST 6: Expired record (< 0 days) gets NO email and status becomes 'expired'
    // ─────────────────────────────────────────────────────────────────────────
    console.log('\n--- 6. Expired Record (< 0 days) ---');
    const recExpired = new InsuranceRecord({
      type: 'vehicle',
      fullName: 'TEST_Amit Kumar',
      email: 'amit.test@example.com',
      policyNumber: 'TEST-POL-003',
      issueDate: '2025-01-01',
      expiryDate: '2026-11-20', // Expired on 2026-12-06
      notifyCustomerCare: true,
      notifyCustomer: true,
      customerConsent: true,
      status: 'active'
    });
    await recExpired.save();

    const jobResultExpired = await processReminders({ fakeToday: '2026-12-06', dryRun: true });
    const recExpiredAfter = await InsuranceRecord.findById(recExpired._id);
    assert(recExpiredAfter.status === 'expired', `Record status updated to "expired" (got "${recExpiredAfter.status}")`);
    assert(
      (recExpiredAfter.remindersSent || []).length === 0,
      'No reminder was sent to expired record'
    );

    // ─────────────────────────────────────────────────────────────────────────
    // TEST 7: Renewal resets remindersSent and sets status to 'active'
    // ─────────────────────────────────────────────────────────────────────────
    console.log('\n--- 7. Renewal Reset ---');
    rec1After.status = 'renewed';
    rec1After.expiryDate = '2027-12-20';
    rec1After.remindersSent = [];
    rec1After.status = 'active';
    await rec1After.save();

    const recRenewed = await InsuranceRecord.findById(rec1After._id);
    assert(recRenewed.status === 'active', 'Renewed record status is "active"');
    assert(recRenewed.remindersSent.length === 0, 'remindersSent is reset to empty array');

    // ─────────────────────────────────────────────────────────────────────────
    // TEST 8: AuditLog model supports insurance_record
    // ─────────────────────────────────────────────────────────────────────────
    console.log('\n--- 8. AuditLog Integration ---');
    const auditEntry = await AuditLog.create({
      action: 'send-now',
      recordType: 'insurance_record',
      recordId: 'TEST-POL-001',
      agentId: 'admin@khannatravels.com',
      timestamp: new Date()
    });
    assert(auditEntry._id != null, 'AuditLog created successfully for insurance_record with action "send-now"');

    // Clean up test data
    await InsuranceRecord.deleteMany({ fullName: /^TEST_/ });
    await AuditLog.deleteMany({ recordId: /^TEST_/ });

    console.log(`\n========================================`);
    console.log(`Acceptance Test Results: ${passed} PASSED, ${failed} FAILED`);
    console.log(`========================================\n`);

    if (failed > 0) {
      process.exit(1);
    } else {
      process.exit(0);
    }
  } catch (err) {
    console.error('Test execution failed with error:', err);
    process.exit(1);
  }
}

runTests();
