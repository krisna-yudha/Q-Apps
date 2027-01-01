const ICRM_WORD_BLOCKLIST = new Set([
  'RELOKASI', 'RESPONSE', 'RESPONDE', 'REQUEST', 'REQUESTS', 'REGISTER', 'REGISTRASI',
  'RESTART', 'RESTARTS', 'ROUTER', 'ROUTING', 'RESOLVE', 'RESOLVED', 'RESOLVES', 'RESOLUSI',
  'REKOMENDASI', 'REPORT', 'REPORTED', 'REKAP', 'REVIEW', 'REVIEWED', 'RETENTION', 'REKENING',
  'REGIONAL', 'REACTIVE', 'RECOVERY', 'RECEIVED', 'RECEIVER', 'REFERRAL', 'REFUNDED',
  'REJECTED', 'RELEASED', 'REMAINED', 'REMEMBER', 'REMINDER', 'REMOVING', 'REOPENED',
  'REPEATED', 'REPLYING', 'REQUIRED', 'REQUIRES', 'RESOURCE', 'RESTORED', 'RETRIEVE',
  'RESEARCH', 'RESELLER', 'RESERVED', 'RESIDENT', 'RETESTED', 'RETAINED', 'RETURNED',
  'REVERSED', 'REVISION', 'RESCHEDULE', 'RESOLUTION', 'REKONFIRMASI', 'RUMAHNYA',
  'RUSAKNYA', 'RUTINNYA', 'REDUNDAN', 'REPUBLIC', 'REVERSAL', 'ROTATION',
  'KENDALA', 'KELUHAN', 'GANGGUAN', 'INFORMASI', 'PERMOHONAN'
]);

/**
 * Validate iCRM ticket identifier while rejecting pure chat IDs, system prefixes,
 * and uppercase prose words, yet accepting valid 8-char pure-alpha iCRM IDs (e.g., RPHJGAZD).
 */
export function isValidIcrm(val) {
  if (!val) return false;
  const s = String(val).trim().toUpperCase();
  if (!s || s === '-' || s === 'NULL' || s === 'UNDEFINED') return false;
  if (/^\d+$/.test(s)) return false;
  if (ICRM_WORD_BLOCKLIST.has(s)) return false;
  if (s.startsWith('CA-') || s.startsWith('TCK-') || s.startsWith('DIG-') || s.startsWith('ICHAT_') || s.startsWith('A14')) return false;

  // Standard alphanumeric iCRM / ticket format with at least one letter & one digit
  if (/^[A-Z0-9_\-]{5,35}$/.test(s) && /[A-Z]/.test(s) && /\d/.test(s)) {
    return true;
  }

  // Pure-alpha 8-char iCRM code starting with R (e.g. RPHJGAZD, RPHJGCBX, RULWVNEU), excluding prose suffixes
  if (/^R[A-Z]{7}$/.test(s) && !/(NYA|KAN|LAH|PUN|ING|TION|MENT|ABLE|ENCE|ANCE|NESS|LESS|SHIP|SION)$/.test(s)) {
    return true;
  }

  return false;
}
