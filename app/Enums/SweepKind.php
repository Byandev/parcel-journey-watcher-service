<?php

namespace App\Enums;

enum SweepKind: string
{
    case Shipped = 'shipped';
    case Updated = 'updated';
    case Finished = 'finished';
}
