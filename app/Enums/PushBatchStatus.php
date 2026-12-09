<?php

namespace App\Enums;

enum PushBatchStatus: string
{
    case Pending = 'pending';
    case Synced = 'synced';
}
