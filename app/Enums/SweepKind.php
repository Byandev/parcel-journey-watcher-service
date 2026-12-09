<?php

namespace App\Enums;

enum SweepKind: string
{
    case Shipped = 'shipped';
    case Finished = 'finished';
}
