const express = require('express');
const router = express.Router();
const path = require('path');
const fs = require('fs');
const crypto = require('crypto');
const multer = require('multer');

const InsuranceRecord = require('../models/InsuranceRecord');
const { requireAdminAuth } = require('../middleware/auth');
const { extractAgent, recordAuditLog } = require('../middleware/agentAuth');
const { sendReminderForRecord, sendTestEmail, calculateDaysLeft, getTodayIST } = require('../services/mailer');

// ── Secure Uploads Directory Configuration ─────────────────────────────────────
// Stored outside public web folder, with random filenames, zero direct web access
const UPLOADS_DIR = path.join(__dirname, '..', 'uploads_secure');
if (!fs.existsSync(UPLOADS_DIR)) {
  fs.mkdirSync(UPLOADS_DIR, { recursive: true });
}

// ── Multer Storage & Validation Configuration ──────────────────────────────────
const storage = multer.diskStorage({
  destination: function (req, file, cb) {
    cb(null, UPLOADS_DIR);
  },
  filename: function (req, file, cb) {
    const ext = path.extname(file.originalname).toLowerCase();
    const randomName = crypto.randomBytes(16).toString('hex') + ext;
    cb(null, randomName);
  }
});

const fileFilter = function (req, file, cb) {
  const allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
  const ext = path.extname(file.originalname).toLowerCase();
  const allowedExts = ['.pdf', '.jpg', '.jpeg', '.png'];

  if (allowedMimes.includes(file.mimetype) && allowedExts.includes(ext)) {
    cb(null, true);
  } else {
    cb(new Error('Invalid file type. Only PDF, JPG, and PNG files are allowed.'));
  }
};

const upload = multer({
  storage,
  fileFilter,
  limits: {
    fileSize: 10 * 1024 * 1024, // 10 MB per file
    files: 10 // Up to 10 files
  }
});

// All insurance endpoints require Admin authentication & Agent extraction
router.use(requireAdminAuth);
router.use(extractAgent);

/**
 * GET /api/insurance/check-duplicate
 * Checks if a record with the same full name and policy number already exists.
 */
router.get('/check-duplicate', async (req, res) => {
  try {
    const { fullName, policyNumber, excludeId } = req.query;
    if (!fullName || !policyNumber) {
      return res.json({ isDuplicate: false });
    }

    const query = {
      fullName: new RegExp(`^${fullName.trim()}$`, 'i'),
      policyNumber: new RegExp(`^${policyNumber.trim()}$`, 'i')
    };

    if (excludeId) {
      query._id = { $ne: excludeId };
    }

    const match = await InsuranceRecord.findOne(query);
    return res.json({
      isDuplicate: Boolean(match),
      duplicateRecord: match ? { id: match._id, fullName: match.fullName, policyNumber: match.policyNumber } : null
    });
  } catch (err) {
    return res.status(500).json({ error: err.message });
  }
});

/**
 * POST /api/insurance/test-email
 * Sends a test email to CUSTOMER_CARE_EMAIL (for Settings view)
 */
router.post('/test-email', async (req, res) => {
  try {
    const result = await sendTestEmail();
    return res.json(result);
  } catch (err) {
    return res.status(500).json({ error: err.message || 'Failed to send test email' });
  }
});

/**
 * GET /api/insurance
 * Filters: ?type=vehicle|health&status=active|renewed|expired&search=...
 */
router.get('/', async (req, res) => {
  try {
    const { type, status, search } = req.query;
    const query = {};

    if (type && ['vehicle', 'health', 'other'].includes(type.toLowerCase())) {
      query.type = type.toLowerCase();
    }

    if (status && ['active', 'renewed', 'expired'].includes(status.toLowerCase())) {
      query.status = status.toLowerCase();
    }

    if (search && search.trim()) {
      const term = search.trim();
      const regex = new RegExp(term, 'i');
      query.$or = [
        { fullName: regex },
        { policyNumber: regex },
        { vehicleNumber: regex },
        { insurer: regex },
        { phone: regex },
        { email: regex },
        { 'details.otherType': regex },
        { 'details.makeModel': regex }
      ];
    }

    const records = await InsuranceRecord.find(query).sort({ expiryDate: 1, createdAt: -1 });
    return res.json(records);
  } catch (err) {
    console.error('[InsuranceRoute] Error fetching records:', err);
    return res.status(500).json({ error: err.message || 'Failed to fetch insurance records' });
  }
});

/**
 * POST /api/insurance
 * Creates a new InsuranceRecord.
 */
router.post('/', async (req, res) => {
  try {
    const {
      type,
      fullName,
      email,
      phone,
      policyNumber,
      insurer,
      vehicleNumber,
      issueDate,
      expiryDate,
      reminders,
      notifyCustomerCare,
      notifyCustomer,
      customerConsent,
      notes,
      details
    } = req.body;

    // Required field validation
    if (!type || !['vehicle', 'health', 'other'].includes(type.toLowerCase())) {
      return res.status(400).json({ error: 'Valid insurance type ("vehicle", "health", or "other") is required.' });
    }

    if (!fullName || !fullName.trim()) {
      return res.status(400).json({ error: 'Full name is required.' });
    }

    if (!issueDate || !/^\d{4}-\d{2}-\d{2}$/.test(issueDate)) {
      return res.status(400).json({ error: 'Valid issue date (YYYY-MM-DD) is required.' });
    }

    if (!expiryDate || !/^\d{4}-\d{2}-\d{2}$/.test(expiryDate)) {
      return res.status(400).json({ error: 'Valid expiry date (YYYY-MM-DD) is required.' });
    }

    if (expiryDate <= issueDate) {
      return res.status(400).json({ error: 'Expiry date must be after the issue date.' });
    }

    // Customer email validation if notifyCustomer is true
    const willNotifyCustomer = Boolean(notifyCustomer);
    if (willNotifyCustomer) {
      if (!email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email.trim())) {
        return res.status(400).json({ error: 'A valid customer email is required when "Customer email" reminder is enabled.' });
      }
      if (!customerConsent) {
        return res.status(400).json({ error: 'Customer agreement checkbox is required to send reminders to customer email.' });
      }
    }

    // Duplicate check
    let duplicateWarning = null;
    if (policyNumber && policyNumber.trim()) {
      const existing = await InsuranceRecord.findOne({
        fullName: new RegExp(`^${fullName.trim()}$`, 'i'),
        policyNumber: new RegExp(`^${policyNumber.trim()}$`, 'i'),
        status: { $ne: 'expired' }
      });
      if (existing) {
        duplicateWarning = `Note: An existing record for "${fullName}" with policy number "${policyNumber}" was found.`;
      }
    }

    // Normalize default reminders if not provided
    const defaultReminders = [
      { daysBefore: 30, enabled: true },
      { daysBefore: 14, enabled: true },
      { daysBefore: 7, enabled: true },
      { daysBefore: 3, enabled: true },
      { daysBefore: 1, enabled: true }
    ];

    let cleanReminders = defaultReminders;
    if (Array.isArray(reminders) && reminders.length > 0) {
      cleanReminders = reminders.map(r => ({
        daysBefore: parseInt(r.daysBefore, 10),
        enabled: Boolean(r.enabled)
      }));
    }

    const newRecord = new InsuranceRecord({
      type: type.toLowerCase(),
      fullName: fullName.trim(),
      email: email ? email.trim() : '',
      phone: phone ? phone.trim() : '',
      policyNumber: policyNumber ? policyNumber.trim() : '',
      insurer: insurer ? insurer.trim() : '',
      vehicleNumber: vehicleNumber ? vehicleNumber.trim() : '',
      issueDate: issueDate.trim(),
      expiryDate: expiryDate.trim(),
      reminders: cleanReminders,
      notifyCustomerCare: notifyCustomerCare !== false,
      notifyCustomer: willNotifyCustomer,
      customerConsent: Boolean(customerConsent),
      notes: notes ? notes.trim() : '',
      details: details && typeof details === 'object' ? details : {},
      documents: [],
      status: 'active',
      remindersSent: [],
      log: [],
      createdBy: req.agentId || 'admin'
    });

    const saved = await newRecord.save();

    // Write AuditLog
    await recordAuditLog('create', 'insurance_record', saved._id, req.agentId || 'admin');

    return res.status(201).json({
      success: true,
      record: saved,
      warning: duplicateWarning
    });
  } catch (err) {
    console.error('[InsuranceRoute] Error creating record:', err);
    return res.status(500).json({ error: err.message || 'Failed to create insurance record' });
  }
});

/**
 * PUT /api/insurance/:id
 * Updates an existing InsuranceRecord.
 */
router.put('/:id', async (req, res) => {
  try {
    const { id } = req.params;
    const record = await InsuranceRecord.findById(id);
    if (!record) {
      return res.status(404).json({ error: 'Insurance record not found' });
    }

    const {
      type,
      fullName,
      email,
      phone,
      policyNumber,
      insurer,
      vehicleNumber,
      issueDate,
      expiryDate,
      reminders,
      notifyCustomerCare,
      notifyCustomer,
      customerConsent,
      notes,
      status,
      details
    } = req.body;

    if (fullName) record.fullName = fullName.trim();
    if (type && ['vehicle', 'health', 'other'].includes(type.toLowerCase())) record.type = type.toLowerCase();
    if (email !== undefined) record.email = email ? email.trim() : '';
    if (phone !== undefined) record.phone = phone ? phone.trim() : '';
    if (policyNumber !== undefined) record.policyNumber = policyNumber ? policyNumber.trim() : '';
    if (insurer !== undefined) record.insurer = insurer ? insurer.trim() : '';
    if (vehicleNumber !== undefined) record.vehicleNumber = vehicleNumber ? vehicleNumber.trim() : '';
    if (notes !== undefined) record.notes = notes ? notes.trim() : '';
    if (details && typeof details === 'object') {
      record.details = { ...(record.details || {}), ...details };
    }
    if (status && ['active', 'renewed', 'expired'].includes(status)) record.status = status;

    if (issueDate) record.issueDate = issueDate.trim();
    if (expiryDate) record.expiryDate = expiryDate.trim();

    if (record.expiryDate <= record.issueDate) {
      return res.status(400).json({ error: 'Expiry date must be after the issue date.' });
    }

    if (notifyCustomerCare !== undefined) record.notifyCustomerCare = Boolean(notifyCustomerCare);
    if (notifyCustomer !== undefined) record.notifyCustomer = Boolean(notifyCustomer);
    if (customerConsent !== undefined) record.customerConsent = Boolean(customerConsent);

    if (record.notifyCustomer) {
      if (!record.email || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(record.email.trim())) {
        return res.status(400).json({ error: 'A valid customer email is required when customer email notification is on.' });
      }
      if (!record.customerConsent) {
        return res.status(400).json({ error: 'Customer agreement checkbox is required to send reminders to customer email.' });
      }
    }

    if (Array.isArray(reminders)) {
      record.reminders = reminders.map(r => ({
        daysBefore: parseInt(r.daysBefore, 10),
        enabled: Boolean(r.enabled)
      }));
    }

    const updated = await record.save();

    // Write AuditLog
    await recordAuditLog('edit', 'insurance_record', updated._id, req.agentId || 'admin');

    return res.json({
      success: true,
      record: updated
    });
  } catch (err) {
    console.error('[InsuranceRoute] Error updating record:', err);
    return res.status(500).json({ error: err.message || 'Failed to update insurance record' });
  }
});

/**
 * DELETE /api/insurance/:id
 * Deletes an InsuranceRecord and all associated physical document files.
 */
router.delete('/:id', async (req, res) => {
  try {
    const { id } = req.params;
    const record = await InsuranceRecord.findById(id);
    if (!record) {
      return res.status(404).json({ error: 'Insurance record not found' });
    }

    // Delete associated files from storage
    if (Array.isArray(record.documents)) {
      for (const doc of record.documents) {
        if (doc.storedName) {
          const filePath = path.join(UPLOADS_DIR, doc.storedName);
          if (fs.existsSync(filePath)) {
            try {
              fs.unlinkSync(filePath);
            } catch (unlinkErr) {
              console.warn('[InsuranceRoute] Error deleting document file:', unlinkErr.message);
            }
          }
        }
      }
    }

    await InsuranceRecord.findByIdAndDelete(id);

    // Write AuditLog
    await recordAuditLog('delete', 'insurance_record', id, req.agentId || 'admin');

    return res.json({ success: true, message: 'Record deleted successfully' });
  } catch (err) {
    console.error('[InsuranceRoute] Error deleting record:', err);
    return res.status(500).json({ error: err.message || 'Failed to delete insurance record' });
  }
});

/**
 * POST /api/insurance/:id/documents
 * Uploads up to 10 files (PDF, JPG, PNG, up to 10MB each) using Multer.
 */
router.post('/:id/documents', (req, res) => {
  upload.array('documents', 10)(req, res, async (err) => {
    if (err) {
      return res.status(400).json({ error: err.message || 'File upload failed' });
    }

    try {
      const { id } = req.params;
      const record = await InsuranceRecord.findById(id);
      if (!record) {
        // Clean up any uploaded files if record doesn't exist
        if (req.files) {
          req.files.forEach(f => {
            const p = path.join(UPLOADS_DIR, f.filename);
            if (fs.existsSync(p)) fs.unlinkSync(p);
          });
        }
        return res.status(404).json({ error: 'Insurance record not found' });
      }

      if (!req.files || req.files.length === 0) {
        return res.status(400).json({ error: 'No files were uploaded.' });
      }

      // Check max documents limit (10 total)
      const currentCount = record.documents ? record.documents.length : 0;
      if (currentCount + req.files.length > 10) {
        // Remove just-uploaded files
        req.files.forEach(f => {
          const p = path.join(UPLOADS_DIR, f.filename);
          if (fs.existsSync(p)) fs.unlinkSync(p);
        });
        return res.status(400).json({ error: `Cannot upload. A record can have at most 10 documents (currently has ${currentCount}).` });
      }

      // Add to record.documents
      req.files.forEach(f => {
        record.documents.push({
          originalName: f.originalname,
          storedName: f.filename,
          mime: f.mimetype,
          size: f.size,
          uploadedAt: new Date()
        });
      });

      await record.save();

      return res.json({
        success: true,
        message: `${req.files.length} document(s) uploaded successfully`,
        documents: record.documents
      });
    } catch (saveErr) {
      console.error('[InsuranceRoute] Error saving uploaded documents:', saveErr);
      return res.status(500).json({ error: saveErr.message || 'Failed to save documents' });
    }
  });
});

/**
 * GET /api/insurance/:id/documents/:docId
 * Protected download endpoint for documents.
 */
router.get('/:id/documents/:docId', async (req, res) => {
  try {
    const { id, docId } = req.params;
    const record = await InsuranceRecord.findById(id);
    if (!record) {
      return res.status(404).json({ error: 'Insurance record not found' });
    }

    const doc = record.documents.id(docId) || record.documents.find(d => String(d._id) === String(docId));
    if (!doc) {
      return res.status(404).json({ error: 'Document not found' });
    }

    const filePath = path.join(UPLOADS_DIR, doc.storedName);
    if (!fs.existsSync(filePath)) {
      return res.status(404).json({ error: 'File not found on storage disk' });
    }

    res.setHeader('Content-Type', doc.mime || 'application/octet-stream');
    return res.download(filePath, doc.originalName);
  } catch (err) {
    console.error('[InsuranceRoute] Error downloading document:', err);
    return res.status(500).json({ error: err.message || 'Failed to download document' });
  }
});

/**
 * DELETE /api/insurance/:id/documents/:docId
 * Removes a document from the record and deletes the physical file.
 */
router.delete('/:id/documents/:docId', async (req, res) => {
  try {
    const { id, docId } = req.params;
    const record = await InsuranceRecord.findById(id);
    if (!record) {
      return res.status(404).json({ error: 'Insurance record not found' });
    }

    const docIndex = record.documents.findIndex(d => String(d._id) === String(docId));
    if (docIndex === -1) {
      return res.status(404).json({ error: 'Document not found' });
    }

    const [doc] = record.documents.splice(docIndex, 1);
    if (doc && doc.storedName) {
      const filePath = path.join(UPLOADS_DIR, doc.storedName);
      if (fs.existsSync(filePath)) {
        try {
          fs.unlinkSync(filePath);
        } catch (unlinkErr) {
          console.warn('[InsuranceRoute] Error deleting document file:', unlinkErr.message);
        }
      }
    }

    await record.save();

    return res.json({
      success: true,
      message: 'Document removed successfully',
      documents: record.documents
    });
  } catch (err) {
    console.error('[InsuranceRoute] Error deleting document:', err);
    return res.status(500).json({ error: err.message || 'Failed to delete document' });
  }
});

/**
 * POST /api/insurance/:id/send-reminder-now
 * Immediately sends the reminder email set, writes to log, and writes AuditLog.
 */
router.post('/:id/send-reminder-now', async (req, res) => {
  try {
    const { id } = req.params;
    const record = await InsuranceRecord.findById(id);
    if (!record) {
      return res.status(404).json({ error: 'Insurance record not found' });
    }

    const sendResult = await sendReminderForRecord(record);
    const daysLeft = calculateDaysLeft(record.expiryDate);

    record.log.push({
      at: new Date(),
      daysLeft,
      results: {
        action: 'manual_send_now',
        careSent: sendResult.careSent,
        customerSent: sendResult.customerSent,
        details: sendResult.details
      }
    });

    await record.save();

    // Write AuditLog
    await recordAuditLog('send-now', 'insurance_record', id, req.agentId || 'admin');

    return res.json({
      success: sendResult.success,
      careSent: sendResult.careSent,
      customerSent: sendResult.customerSent,
      details: sendResult.details
    });
  } catch (err) {
    console.error('[InsuranceRoute] Error sending reminder now:', err);
    return res.status(500).json({ error: err.message || 'Failed to send reminder' });
  }
});

/**
 * POST /api/insurance/:id/renew
 * Renews an insurance record with a new expiry date, resets remindersSent, sets status active.
 */
router.post('/:id/renew', async (req, res) => {
  try {
    const { id } = req.params;
    const { newExpiryDate, newIssueDate } = req.body;

    if (!newExpiryDate || !/^\d{4}-\d{2}-\d{2}$/.test(newExpiryDate)) {
      return res.status(400).json({ error: 'Valid new expiry date (YYYY-MM-DD) is required.' });
    }

    const record = await InsuranceRecord.findById(id);
    if (!record) {
      return res.status(404).json({ error: 'Insurance record not found' });
    }

    if (newIssueDate && /^\d{4}-\d{2}-\d{2}$/.test(newIssueDate)) {
      record.issueDate = newIssueDate;
    }

    if (newExpiryDate <= record.issueDate) {
      return res.status(400).json({ error: 'New expiry date must be after the issue date.' });
    }

    record.expiryDate = newExpiryDate;
    record.status = 'active';
    record.remindersSent = []; // Reset remindersSent for the new policy cycle

    const daysLeft = calculateDaysLeft(newExpiryDate);
    record.log.push({
      at: new Date(),
      daysLeft,
      results: {
        action: 'renewed',
        newExpiryDate,
        newIssueDate: record.issueDate
      }
    });

    const updated = await record.save();

    // Write AuditLog
    await recordAuditLog('renew', 'insurance_record', id, req.agentId || 'admin');

    return res.json({
      success: true,
      message: 'Policy renewed successfully',
      record: updated
    });
  } catch (err) {
    console.error('[InsuranceRoute] Error renewing record:', err);
    return res.status(500).json({ error: err.message || 'Failed to renew insurance record' });
  }
});

module.exports = router;
