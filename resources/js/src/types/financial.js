/**
 * @typedef {Object} Invoice
 * @property {number} id
 * @property {string} invoice_number
 * @property {number} patient_id
 * @property {number} subtotal
 * @property {number} tax
 * @property {number} total
 * @property {number} paid
 * @property {'pending'|'partial'|'paid'|'overdue'|'refunded'|'cancelled'} status
 *
 * @typedef {Object} Payment
 * @property {number} id
 * @property {number} invoice_id
 * @property {number} amount
 * @property {'cash'|'card'|'mpesa'|'insurance'|'bank'} method
 * @property {string} [reference]
 * @property {string} paid_at
 */
export {};
