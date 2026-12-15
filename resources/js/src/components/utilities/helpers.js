/** Misc shared utilities. */

export const initials = (name = '') =>
    name
        .split(' ')
        .map((p) => p[0])
        .filter(Boolean)
        .slice(0, 2)
        .join('')
        .toUpperCase();

export const truncate = (str = '', len = 50) =>
    str.length > len ? `${str.slice(0, len)}…` : str;

export const titleCase = (str = '') =>
    str.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());

export const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
