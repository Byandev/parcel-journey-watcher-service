<?php

namespace App\Enums;

enum SweepStatus: string
{
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
}
