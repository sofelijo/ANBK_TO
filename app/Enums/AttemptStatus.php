<?php

namespace App\Enums;

enum AttemptStatus: string
{
    case InProgress = 'in_progress';
    case Processing = 'processing';
    case Submitted = 'submitted';
}
