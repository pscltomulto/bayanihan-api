<?php

namespace App\Enums;

/**
 * Language of a moderation word list (decision 0001 #10). The app UI language
 * (Language) stays en/fil; Cebuano is only a moderation list.
 */
enum ModerationLanguage: string
{
    case En = 'en';
    case Fil = 'fil';
    case Ceb = 'ceb';
}
