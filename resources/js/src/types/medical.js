/**
 * @typedef {Object} VitalSigns
 * @property {number} [temperature]
 * @property {number} [pulse]
 * @property {number} [systolic]
 * @property {number} [diastolic]
 * @property {number} [respiratory_rate]
 * @property {number} [spo2]
 * @property {number} [weight]
 * @property {number} [height]
 *
 * @typedef {Object} Diagnosis
 * @property {string} code
 * @property {string} description
 *
 * @typedef {Object} PrescriptionItem
 * @property {string} drug
 * @property {string} dose
 * @property {string} frequency
 * @property {string} duration
 * @property {number} quantity
 * @property {string} [instructions]
 *
 * @typedef {Object} LabTest
 * @property {number} id
 * @property {string} name
 * @property {string} code
 * @property {number} price
 *
 * @typedef {Object} LabResult
 * @property {number} id
 * @property {string} test_name
 * @property {string} value
 * @property {string} [unit]
 * @property {'normal'|'low'|'high'|'critical_low'|'critical_high'|'abnormal'} flag
 */
export {};
