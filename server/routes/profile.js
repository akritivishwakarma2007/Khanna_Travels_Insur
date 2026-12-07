const express = require('express');
const router = express.Router();
const fs = require('fs');
const path = require('path');
const mongoose = require('mongoose');

const AgencyProfile = require('../models/AgencyProfile');
const { requireAdminAuth } = require('../middleware/auth');
const { extractAgent, recordAuditLog } = require('../middleware/agentAuth');

const OFFLINE_PROFILE_FILE = path.join(__dirname, '..', 'agency-profile.json');

function isDbConnected() {
  return mongoose.connection && mongoose.connection.readyState === 1;
}

function readOfflineProfile() {
  try {
    if (fs.existsSync(OFFLINE_PROFILE_FILE)) {
      const parsed = JSON.parse(fs.readFileSync(OFFLINE_PROFILE_FILE, 'utf8'));
      return {
        contactNumber: String(parsed.contactNumber || '').trim(),
        email: String(parsed.email || '').trim(),
        address: String(parsed.address || '').trim(),
        updatedAt: parsed.updatedAt || null
      };
    }
  } catch (err) {
    console.warn('[ProfileRoute] Failed reading offline profile:', err.message);
  }
  return { contactNumber: '', email: '', address: '', updatedAt: null };
}

function writeOfflineProfile(profile) {
  try {
    fs.writeFileSync(OFFLINE_PROFILE_FILE, JSON.stringify(profile, null, 2), 'utf8');
  } catch (err) {
    console.warn('[ProfileRoute] Failed writing offline profile:', err.message);
  }
}

router.get('/', async (req, res) => {
  try {
    if (isDbConnected()) {
      const doc = await AgencyProfile.findOne({ key: 'default' }).lean();
      if (doc) {
        return res.json({
          success: true,
          profile: {
            contactNumber: doc.contactNumber || '',
            email: doc.email || '',
            address: doc.address || '',
            updatedAt: doc.updatedAt || null
          }
        });
      }
    }
    return res.json({
      success: true,
      profile: readOfflineProfile()
    });
  } catch (err) {
    return res.status(500).json({ error: err.message || 'Failed to load profile' });
  }
});

async function handleSaveProfile(req, res) {
  try {
    const contactNumber = String(req.body.contactNumber || '').trim();
    const email = String(req.body.email || '').trim();
    const address = String(req.body.address || '').trim();

    if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) {
      return res.status(400).json({ error: 'Please enter a valid email address.' });
    }

    const savedData = {
      contactNumber,
      email,
      address,
      updatedAt: new Date().toISOString()
    };

    writeOfflineProfile(savedData);

    if (isDbConnected()) {
      const doc = await AgencyProfile.findOneAndUpdate(
        { key: 'default' },
        { $set: { contactNumber, email, address } },
        { upsert: true, new: true }
      ).lean();

      await recordAuditLog('edit', 'agency_profile', 'default', req.agentId || 'admin');
      return res.json({
        success: true,
        message: 'Profile saved successfully.',
        profile: {
          contactNumber: doc.contactNumber || '',
          email: doc.email || '',
          address: doc.address || '',
          updatedAt: doc.updatedAt || savedData.updatedAt
        }
      });
    }

    return res.json({
      success: true,
      message: 'Profile saved successfully.',
      profile: savedData
    });
  } catch (err) {
    return res.status(500).json({ error: err.message || 'Failed to save profile' });
  }
}

router.put('/', requireAdminAuth, extractAgent, handleSaveProfile);
router.post('/', requireAdminAuth, extractAgent, handleSaveProfile);

module.exports = router;
module.exports.readOfflineProfile = readOfflineProfile;
