const nodemailer = require('nodemailer');
const path = require('path');
const mongoose = require('mongoose');
require('dotenv').config({ path: path.join(__dirname, '..', '.env') });

async function getAgencyProfile() {
  try {
    if (mongoose.connection && mongoose.connection.readyState === 1) {
      const AgencyProfile = require('../models/AgencyProfile');
      const doc = await AgencyProfile.findOne({ key: 'default' }).lean();
      if (doc) {
        return {
          contactNumber: String(doc.contactNumber || '').trim(),
          email: String(doc.email || '').trim(),
          address: String(doc.address || '').trim()
        };
      }
    }
  } catch {}

  try {
    const { readOfflineProfile } = require('../routes/profile');
    return readOfflineProfile();
  } catch {}

  return { contactNumber: '', email: '', address: '' };
}

/**
 * Returns today's date formatted as YYYY-MM-DD in Asia/Kolkata (IST).
 * Respects FAKE_TODAY environment variable or argument for deterministic testing.
 */
function getTodayIST(fakeToday = null) {
  const envFake = fakeToday || process.env.FAKE_TODAY;
  if (envFake && /^\d{4}-\d{2}-\d{2}$/.test(envFake.trim())) {
    return envFake.trim();
  }
  const now = new Date();
  const istFormatter = new Intl.DateTimeFormat('en-CA', {
    timeZone: 'Asia/Kolkata',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit'
  });
  return istFormatter.format(now);
}

/**
 * Calculates days left from today (IST) until expiryDateStr ('YYYY-MM-DD').
 */
function calculateDaysLeft(expiryDateStr, todayStr = getTodayIST()) {
  if (!expiryDateStr) return 0;
  const [ey, em, ed] = expiryDateStr.split('-').map(Number);
  const [ty, tm, td] = todayStr.split('-').map(Number);
  const expiryUtc = Date.UTC(ey, em - 1, ed);
  const todayUtc = Date.UTC(ty, tm - 1, td);
  const diffMs = expiryUtc - todayUtc;
  return Math.round(diffMs / (24 * 60 * 60 * 1000));
}

/**
 * Formats YYYY-MM-DD to "dd Mon yyyy" (e.g. "20 Dec 2026").
 */
function formatDateDdMonYyyy(dateStr) {
  if (!dateStr || !/^\d{4}-\d{2}-\d{2}$/.test(dateStr.trim())) return dateStr || '';
  const [y, m, d] = dateStr.trim().split('-').map(Number);
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  const dayStr = String(d).padStart(2, '0');
  const monStr = months[m - 1] || '';
  return `${dayStr} ${monStr} ${y}`;
}

/**
 * Creates Nodemailer transporter from environment variables.
 */
function createTransporter() {
  const host = process.env.SMTP_HOST;
  const port = parseInt(process.env.SMTP_PORT || '587', 10);
  const user = process.env.SMTP_USER;
  const pass = process.env.SMTP_PASS;

  if (!host || !user || !pass) {
    return null;
  }

  return nodemailer.createTransport({
    host,
    port,
    secure: port === 465,
    auth: {
      user,
      pass
    }
  });
}

/**
 * Sends insurance reminder emails for an InsuranceRecord.
 * Sends at most ONE set (one to customer care, and one to customer if eligible).
 *
 * @param {Object} record - The InsuranceRecord instance or plain object
 * @param {Object} [options]
 * @param {boolean} [options.dryRun] - If true, logs email instead of network send
 * @param {string} [options.todayStr] - Override today (YYYY-MM-DD)
 * @returns {Promise<{ success: boolean, careSent: boolean, customerSent: boolean, details: Object }>}
 */
async function sendReminderForRecord(record, options = {}) {
  const isDryRun = options.dryRun !== undefined
    ? Boolean(options.dryRun)
    : (process.env.DRY_RUN === 'true' || process.env.DRY_RUN === '1');

  const todayStr = options.todayStr || getTodayIST(options.fakeToday);
  const daysLeft = calculateDaysLeft(record.expiryDate, todayStr);
  const formattedExpiry = formatDateDdMonYyyy(record.expiryDate);
  const typeDisplay = record.type === 'vehicle'
    ? 'Vehicle'
    : (record.type === 'health' ? 'Health' : ((record.details && record.details.otherType) ? String(record.details.otherType).trim() : 'Other'));

  let daysLeftText = '';
  if (daysLeft > 1) {
    daysLeftText = `in ${daysLeft} days`;
  } else if (daysLeft === 1) {
    daysLeftText = 'in 1 day (tomorrow)';
  } else if (daysLeft === 0) {
    daysLeftText = 'today';
  } else {
    daysLeftText = `${Math.abs(daysLeft)} days ago`;
  }

  const profile = options.profile || await getAgencyProfile();
  const profileEmail = (profile.email || '').trim();
  const profilePhone = (profile.contactNumber || '').trim();
  const profileAddress = (profile.address || '').trim();

  const customerCareEmail = profileEmail || process.env.CUSTOMER_CARE_EMAIL || '';
  const mailFrom = process.env.MAIL_FROM || (profileEmail ? `Khanna Travels <${profileEmail}>` : (process.env.SMTP_USER || ''));
  const replyToEmail = profileEmail || customerCareEmail || undefined;

  const results = {
    at: new Date().toISOString(),
    daysLeft,
    todayStr,
    careSent: false,
    customerSent: false,
    careError: null,
    customerError: null,
    dryRun: isDryRun
  };

  const transporter = createTransporter();

  // 1. Send to Customer Care (if notifyCustomerCare is true and destination email is configured)
  if (record.notifyCustomerCare !== false && customerCareEmail) {
    const careSubject = `Insurance expiry reminder: ${record.fullName} - ${typeDisplay} insurance expires on ${formattedExpiry}`;
    const careText = [
      `INSURANCE EXPIRY REMINDER`,
      `----------------------------------------`,
      `Customer: ${record.fullName}`,
      `Insurance type: ${typeDisplay} insurance`,
      `Expiry date: ${formattedExpiry} (${daysLeftText})`,
      `Policy number: ${record.policyNumber || 'Not specified'}`,
      `Insurer: ${record.insurer || 'Not specified'}`,
      record.type === 'vehicle' && record.vehicleNumber ? `Vehicle number: ${record.vehicleNumber}` : null,
      `Customer email: ${record.email || 'Not provided'}`,
      `Phone: ${record.phone || 'Not provided'}`,
      record.notes ? `Notes: ${record.notes}` : null,
      `----------------------------------------`,
      `Khanna Travels Automation System`
    ].filter(Boolean).join('\n');

    if (isDryRun || !transporter) {
      console.log(`\n[DRY_RUN / LOCAL] Customer Care Email:\nTo: ${customerCareEmail}\nSubject: ${careSubject}\nBody:\n${careText}\n`);
      results.careSent = true;
    } else {
      try {
        await transporter.sendMail({
          from: mailFrom,
          replyTo: replyToEmail,
          to: customerCareEmail,
          subject: careSubject,
          text: careText
        });
        results.careSent = true;
      } catch (err) {
        console.error('[Mailer] Failed to send customer care email:', err.message);
        results.careError = err.message;
      }
    }
  }

  // 2. Send to Customer (only if notifyCustomer is true, consent is given, and valid email exists)
  const canNotifyCustomer = Boolean(
    record.notifyCustomer &&
    record.customerConsent &&
    record.email &&
    /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(record.email.trim())
  );

  if (canNotifyCustomer) {
    const custSubject = `Your ${typeDisplay.toLowerCase()} insurance expires on ${formattedExpiry}`;
    const contactLines = [];
    if (profileEmail) contactLines.push(`• Email: ${profileEmail}`);
    if (profilePhone) contactLines.push(`• Phone: ${profilePhone}`);
    if (profileAddress) contactLines.push(`• Address: ${profileAddress}`);
    contactLines.push(`• Website: https://khannatravels.com`);

    const custText = [
      `Dear ${record.fullName},`,
      ``,
      `This is a friendly reminder from Khanna Travels that your ${typeDisplay.toLowerCase()} insurance policy (${record.policyNumber || 'Policy'}) is due to expire on ${formattedExpiry} (${daysLeftText}).`,
      ``,
      `To ensure uninterrupted coverage, please reach out to us to renew your policy or compare updated rates:`,
      ...contactLines,
      ``,
      `If you do not want these reminders, reply to this email.`,
      ``,
      `Warm regards,`,
      `Khanna Travels Team`,
      `Holidays Redefined`
    ].join('\n');

    if (isDryRun || !transporter) {
      console.log(`\n[DRY_RUN / LOCAL] Customer Email:\nTo: ${record.email}\nSubject: ${custSubject}\nBody:\n${custText}\n`);
      results.customerSent = true;
    } else {
      try {
        await transporter.sendMail({
          from: mailFrom,
          replyTo: replyToEmail,
          to: record.email.trim(),
          subject: custSubject,
          text: custText
        });
        results.customerSent = true;
      } catch (err) {
        console.error('[Mailer] Failed to send customer email:', err.message);
        results.customerError = err.message;
      }
    }
  }

  const success = (!record.notifyCustomerCare || !customerCareEmail || results.careSent) &&
                  (!canNotifyCustomer || results.customerSent);

  return {
    success,
    careSent: results.careSent,
    customerSent: results.customerSent,
    details: results
  };
}

/**
 * Sends a single test email to the configured Profile / CUSTOMER_CARE_EMAIL.
 */
async function sendTestEmail() {
  const profile = await getAgencyProfile();
  const profileEmail = (profile.email || '').trim();
  const customerCareEmail = profileEmail || process.env.CUSTOMER_CARE_EMAIL || '';
  if (!customerCareEmail) {
    return {
      success: false,
      dryRun: process.env.DRY_RUN === 'true',
      message: 'Please set your Default Email in Profile before sending a test email.'
    };
  }
  const mailFrom = process.env.MAIL_FROM || `Khanna Travels <${customerCareEmail}>`;
  const isDryRun = process.env.DRY_RUN === 'true';

  const transporter = createTransporter();
  const subject = `Test Email from Khanna Travels Admin (${new Date().toLocaleString('en-IN', { timeZone: 'Asia/Kolkata' })} IST)`;
  const text = `This is a test email sent from the Khanna Travels Admin Settings panel.\n\nSMTP Host: ${process.env.SMTP_HOST || 'Not set'}\nCustomer Care: ${customerCareEmail}\nStatus: Operational.`;

  if (isDryRun || !transporter) {
    console.log(`\n[DRY_RUN / LOCAL] Test Email to ${customerCareEmail}:\nSubject: ${subject}\nBody:\n${text}\n`);
    return {
      success: true,
      dryRun: true,
      message: `Test email logged in console (Dry run / No SMTP server configured). Recipient: ${customerCareEmail}`
    };
  }

  await transporter.sendMail({
    from: mailFrom,
    replyTo: customerCareEmail,
    to: customerCareEmail,
    subject,
    text
  });

  return {
    success: true,
    dryRun: false,
    message: `Test email dispatched successfully to ${customerCareEmail}`
  };
}

module.exports = {
  getTodayIST,
  calculateDaysLeft,
  formatDateDdMonYyyy,
  sendReminderForRecord,
  sendTestEmail
};
