const idTypes = {
    philsys: 'PhilSys',
    drivers_license: "Driver's license",
    passport: 'Passport',
    umid: 'UMID',
    postal: 'Postal ID',
    voters: "Voter's ID",
    other: 'Other',
};

const rejectReasons = {
    blurry: 'Blurry',
    name_mismatch: 'Name mismatch',
    expired: 'Expired',
    underage: 'Underage',
    other: 'Other',
};

export function idTypeLabel(value) {
    return idTypes[value] ?? value;
}

export function rejectReasonLabel(value) {
    return rejectReasons[value] ?? value;
}
