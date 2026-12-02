<?php

namespace App\Enums;

enum ConsentKind: string
{
    case Terms = 'terms';
    case Privacy = 'privacy';
    case IdImages = 'id_images';
}
