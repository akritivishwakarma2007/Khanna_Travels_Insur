const mongoose = require('mongoose');
const { Schema } = mongoose;

const AgencyProfileSchema = new Schema(
  {
    key: {
      type: String,
      default: 'default',
      unique: true,
      index: true
    },
    contactNumber: {
      type: String,
      default: '',
      trim: true
    },
    email: {
      type: String,
      default: '',
      trim: true
    },
    address: {
      type: String,
      default: '',
      trim: true
    }
  },
  {
    timestamps: { createdAt: 'createdAt', updatedAt: 'updatedAt' }
  }
);

module.exports = mongoose.models.AgencyProfile || mongoose.model('AgencyProfile', AgencyProfileSchema);
