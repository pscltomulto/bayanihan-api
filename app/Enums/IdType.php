<?php

namespace App\Enums;

enum IdType: string
{
    case Philsys = 'philsys';
    case DriversLicense = 'drivers_license';
    case Passport = 'passport';
    case Umid = 'umid';
    case Postal = 'postal';
    case Voters = 'voters';
    case Other = 'other';
}
