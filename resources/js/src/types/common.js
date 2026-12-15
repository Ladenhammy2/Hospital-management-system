/**
 * @typedef {Object} Company
 * @property {number} id
 * @property {string} name
 * @property {string} code
 * @property {boolean} is_active
 *
 * @typedef {Object} Branch
 * @property {number} id
 * @property {number} company_id
 * @property {string} name
 * @property {string} code
 * @property {boolean} is_main
 *
 * @typedef {Object} PaginatedResponse<T>
 * @property {T[]} data
 * @property {number} current_page
 * @property {number} last_page
 * @property {number} per_page
 * @property {number} total
 *
 * @typedef {Object} SystemSettings
 * @property {string} currency
 * @property {string} currency_symbol
 * @property {number} decimal_precision
 * @property {string} timezone
 * @property {string} date_format
 * @property {string} datetime_format
 * @property {string} time_format
 */
export {};
