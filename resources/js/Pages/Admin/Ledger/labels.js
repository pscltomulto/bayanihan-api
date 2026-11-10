const types = {
    cash_in: 'Cash-in',
    escrow_lock: 'Escrow lock',
    escrow_release: 'Escrow release',
    task_payout: 'Task payout',
    platform_fee: 'Platform fee',
    refund: 'Refund',
    cash_out: 'Cash-out',
    cash_out_fee: 'Cash-out fee',
    cash_out_reversal: 'Cash-out reversal',
    adjustment: 'Adjustment',
};

const buckets = { available: 'Available', locked: 'Escrow', pending_cash_out: 'Cash-out pending' };

export const ledgerTypeLabel = (type) => types[type] ?? type.replaceAll('_', ' ');
export const bucketLabel = (bucket) => buckets[bucket] ?? bucket.replaceAll('_', ' ');
export const points = new Intl.NumberFormat('en-PH');
export const signed = (amount) => (amount > 0 ? `+${points.format(amount)}` : points.format(amount));
