const statuses = {
    awaiting_response: 'Awaiting answer',
    open: 'Ready to rule',
    resolved: 'Resolved',
};

const reasons = {
    not_done: 'Not done',
    poor_quality: 'Poor quality',
    no_show: 'No-show',
    wrong_task: 'Wrong task',
    unsafe: 'Unsafe',
    other: 'Other',
};

const outcomes = {
    release_worker: 'Release to worker',
    refund_poster: 'Refund poster',
    split: 'Split',
};

export function statusLabel(value) {
    return statuses[value] ?? value;
}

export function reasonLabel(value) {
    return reasons[value] ?? value;
}

export function outcomeLabel(value) {
    return outcomes[value] ?? value;
}
