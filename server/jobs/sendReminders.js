/**
 * server/jobs/sendReminders.js
 * Daily insurance expiry reminder job.
 * Runs once a day at 09:00 IST (via cPanel cron job or node server daemon).
 *
 * Supports:
 * - FAKE_TODAY=YYYY-MM-DD for deterministic simulation
 * - DRY_RUN=true for logging emails instead of sending
 */

const path = require('path');
require('dotenv').config({ path: path.join(__dirname, '..', '.env') });
const mongoose = require('mongoose');
const connectDB = require('../db');
const InsuranceRecord = require('../models/InsuranceRecord');
const { getTodayIST, calculateDaysLeft, sendReminderForRecord } = require('../services/mailer');

/**
 * Main reminder processing function.
 * @param {Object} [opts]
 * @param {string} [opts.fakeToday]
 * @param {boolean} [opts.dryRun]
 * @returns {Promise<{ totalProcessed: number, remindersSent: number, expiredCount: number, errors: number }>}
 */
async function processReminders(opts = {}) {
  const fakeToday = opts.fakeToday || process.env.FAKE_TODAY || null;
  const dryRun = opts.dryRun !== undefined
    ? Boolean(opts.dryRun)
    : (process.env.DRY_RUN === 'true' || process.env.DRY_RUN === '1');

  const todayStr = getTodayIST(fakeToday);
  console.log(`\n========================================`);
  console.log(`[ReminderJob] Starting run for IST Date: ${todayStr} (DryRun: ${dryRun})`);
  console.log(`========================================`);

  // Ensure DB connected
  if (mongoose.connection.readyState !== 1) {
    await connectDB();
  }

  // Find all active insurance records
  const activeRecords = await InsuranceRecord.find({ status: 'active' });
  console.log(`[ReminderJob] Found ${activeRecords.length} active records to check.`);

  const summary = {
    totalProcessed: 0,
    remindersSent: 0,
    expiredCount: 0,
    errors: 0
  };

  for (const record of activeRecords) {
    summary.totalProcessed++;
    const daysLeft = calculateDaysLeft(record.expiryDate, todayStr);

    // Rule 1: If days left < 0, mark expired, send no email
    if (daysLeft < 0) {
      record.status = 'expired';
      record.log.push({
        at: new Date(),
        daysLeft,
        results: { action: 'marked_expired', todayStr }
      });
      await record.save();
      summary.expiredCount++;
      console.log(`[ReminderJob] Record "${record.fullName}" (${record.policyNumber || record._id}) is EXPIRED (${daysLeft} days). Status set to expired.`);
      continue;
    }

    // Rule 2: Find enabled timings where daysLeft <= daysBefore that are not in remindersSent
    const alreadySentDays = new Set((record.remindersSent || []).map(r => Number(r.daysBefore)));
    const enabledTimings = (record.reminders || []).filter(r => r.enabled);

    const dueTimings = enabledTimings.filter(t => {
      const daysBefore = Number(t.daysBefore);
      return daysLeft <= daysBefore && !alreadySentDays.has(daysBefore);
    });

    if (dueTimings.length === 0) {
      // Nothing due today for this record
      continue;
    }

    console.log(`[ReminderJob] Record "${record.fullName}" has ${dueTimings.length} timing(s) due: [${dueTimings.map(t => t.daysBefore).join(', ')}] (daysLeft: ${daysLeft})`);

    // Send ONE email set for this record
    try {
      const sendResult = await sendReminderForRecord(record, {
        dryRun,
        todayStr
      });

      if (sendResult.success) {
        // Mark all due timings as sent
        const now = new Date();
        dueTimings.forEach(t => {
          record.remindersSent.push({
            daysBefore: Number(t.daysBefore),
            sentAt: now
          });
        });

        record.log.push({
          at: now,
          daysLeft,
          results: {
            action: 'reminders_sent',
            timingsSent: dueTimings.map(t => t.daysBefore),
            careSent: sendResult.careSent,
            customerSent: sendResult.customerSent,
            dryRun
          }
        });

        await record.save();
        summary.remindersSent++;
        console.log(`[ReminderJob] ✓ Sent reminder set for "${record.fullName}" (marked timings: ${dueTimings.map(t => t.daysBefore).join(', ')})`);
      } else {
        // Send failed — do NOT mark as sent so it retries on next run
        summary.errors++;
        record.log.push({
          at: new Date(),
          daysLeft,
          results: {
            action: 'send_failed',
            error: sendResult.details?.careError || sendResult.details?.customerError || 'Unknown send failure',
            dryRun
          }
        });
        await record.save();
        console.error(`[ReminderJob] ✗ Send failed for "${record.fullName}". Will retry on next run.`);
      }
    } catch (err) {
      summary.errors++;
      console.error(`[ReminderJob] Error processing record "${record.fullName}":`, err.message);
    }
  }

  console.log(`\n========================================`);
  console.log(`[ReminderJob] Finished run.`);
  console.log(`Total: ${summary.totalProcessed} | Sent: ${summary.remindersSent} | Expired: ${summary.expiredCount} | Errors: ${summary.errors}`);
  console.log(`========================================\n`);

  return summary;
}

let reminderSchedulerInterval = null;

/**
 * Starts background daily reminder scheduler inside the Node.js server.
 * Checks every 30 minutes; triggers processReminders() once a day at/after 09:00 AM IST.
 */
function startReminderScheduler() {
  if (reminderSchedulerInterval) return;

  let lastRunDate = null;

  async function checkAndRun() {
    try {
      const now = new Date();
      const istDateStr = getTodayIST();
      const istHours = new Date(now.toLocaleString('en-US', { timeZone: 'Asia/Kolkata' })).getHours();

      // Trigger daily reminder run at or after 09:00 AM IST
      if (istHours >= 9 && lastRunDate !== istDateStr) {
        lastRunDate = istDateStr;
        console.log(`[ReminderScheduler] Automatically running daily insurance reminder job for IST Date: ${istDateStr} (IST Hour: ${istHours})`);
        await processReminders();
      }
    } catch (err) {
      console.error('[ReminderScheduler] Error in scheduled reminder check:', err.message);
    }
  }

  // Periodic check every 30 minutes
  reminderSchedulerInterval = setInterval(checkAndRun, 30 * 60 * 1000);

  // Initial check 8 seconds after server startup
  setTimeout(checkAndRun, 8000);
}

// If run directly from CLI (e.g. cPanel cron: `node server/jobs/sendReminders.js`):
if (require.main === module) {
  processReminders()
    .then(() => {
      process.exit(0);
    })
    .catch(err => {
      console.error('[ReminderJob] Fatal error during reminder execution:', err);
      process.exit(1);
    });
}

module.exports = {
  processReminders,
  startReminderScheduler
};
