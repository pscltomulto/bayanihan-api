<?php

namespace App\Enums;

enum TaskPhotoKind: string
{
    case Task = 'task';
    case Proof = 'proof';
    case Before = 'before';
}
