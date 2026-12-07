const mongoose = require('mongoose');
const { Schema } = mongoose;

const DocumentSubSchema = new Schema(
  {
    originalName: { type: String, required: true },
    storedName: { type: String, required: true },
    mime: { type: String, required: true },
    size: { type: Number, required: true },
    uploadedAt: { type: Date, default: Date.now }
  },
  { _id: true }
);

const ReminderTimingSubSchema = new Schema(
  {
    daysBefore: { type: Number, required: true },
    enabled: { type: Boolean, default: true }
  },
  { _id: false }
);

const ReminderSentSubSchema = new Schema(
  {
    daysBefore: { type: Number, required: true },
    sentAt: { type: Date, default: Date.now }
  },
  { _id: false }
);

const ReminderLogSubSchema = new Schema(
  {
    at: { type: Date, default: Date.now },
    daysLeft: { type: Number, required: true },
    results: { type: Schema.Types.Mixed }
  },
  { _id: false }
);

const DEFAULT_REMINDERS = [
  { daysBefore: 30, enabled: true },
  { daysBefore: 14, enabled: true },
  { daysBefore: 7, enabled: true },
  { daysBefore: 3, enabled: true },
  { daysBefore: 1, enabled: true }
];

const InsuranceRecordSchema = new Schema(
  {
    type: {
      type: String,
      enum: ['vehicle', 'health', 'other'],
      required: true,
      index: true
    },
    fullName: {
      type: String,
      required: true,
      trim: true,
      index: true
    },
    email: {
      type: String,
      default: '',
      trim: true,
      lowercase: true
    },
    phone: {
      type: String,
      default: '',
      trim: true
    },
    policyNumber: {
      type: String,
      default: '',
      trim: true,
      index: true
    },
    insurer: {
      type: String,
      default: '',
      trim: true
    },
    vehicleNumber: {
      type: String,
      default: '',
      trim: true,
      uppercase: true
    },
    issueDate: {
      type: String, // 'YYYY-MM-DD'
      required: true
    },
    expiryDate: {
      type: String, // 'YYYY-MM-DD'
      required: true,
      index: true
    },
    reminders: {
      type: [ReminderTimingSubSchema],
      default: DEFAULT_REMINDERS
    },
    notifyCustomerCare: {
      type: Boolean,
      default: true
    },
    notifyCustomer: {
      type: Boolean,
      default: false
    },
    customerConsent: {
      type: Boolean,
      default: false
    },
    notes: {
      type: String,
      default: '',
      trim: true
    },
    details: {
      type: Schema.Types.Mixed,
      default: {}
    },
    documents: {
      type: [DocumentSubSchema],
      default: []
    },
    status: {
      type: String,
      enum: ['active', 'renewed', 'expired'],
      default: 'active',
      index: true
    },
    remindersSent: {
      type: [ReminderSentSubSchema],
      default: []
    },
    log: {
      type: [ReminderLogSubSchema],
      default: []
    },
    createdBy: {
      type: String,
      default: 'admin'
    },
    createdAt: {
      type: Date,
      default: Date.now,
      index: true
    },
    updatedAt: {
      type: Date,
      default: Date.now
    }
  },
  {
    timestamps: { createdAt: 'createdAt', updatedAt: 'updatedAt' }
  }
);

InsuranceRecordSchema.index({ type: 1, status: 1, expiryDate: 1 });
InsuranceRecordSchema.index({ fullName: 1, policyNumber: 1 });

module.exports = mongoose.models.InsuranceRecord || mongoose.model('InsuranceRecord', InsuranceRecordSchema);
