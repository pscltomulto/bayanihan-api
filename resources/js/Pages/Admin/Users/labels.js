const bands = { 2: 'Good', 1: 'Fair', 0: 'Low' };

const actions = {
    user_warn: 'Warned',
    user_suspend: 'Suspended',
    user_reinstate: 'Reinstated',
    user_tier_reset: 'Tier reset',
    verify_approve: 'ID approved',
    verify_reject: 'ID rejected',
    report_dismiss: 'Reports dismissed',
    cash_out_freeze: 'Cash-out frozen',
    cash_out_unfreeze: 'Cash-out unfrozen',
    adjustment: 'Adjustment',
};

export const statusTone = { active: 'green', suspended: 'red', closed: 'grey' };
export const bandTone = { 2: 'green', 1: 'amber', 0: 'red' };
export const bandLabel = (band) => bands[band] ?? band;
export const logActionLabel = (action) => actions[action] ?? action.replaceAll('_', ' ');
