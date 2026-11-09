const reasons = {
    prohibited: 'Prohibited',
    scam: 'Scam',
    harassment: 'Harassment',
    fake: 'Fake',
    spam: 'Spam',
    unsafe: 'Unsafe',
    other: 'Other',
};

const actions = {
    hidden: 'Task hidden',
    warned: 'User warned',
    suspended: 'User suspended',
    none: 'No action',
};

export const tabs = [
    { key: 'task', label: 'Tasks' },
    { key: 'user', label: 'Users' },
    { key: 'chat_message', label: 'Chat' },
    { key: 'rating', label: 'Ratings' },
    { key: 'held', label: 'Held tasks' },
];

export const reasonLabel = (reason) => reasons[reason] ?? reason;
export const actionLabel = (action) => actions[action] ?? action;
