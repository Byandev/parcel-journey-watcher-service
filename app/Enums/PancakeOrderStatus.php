<?php

namespace App\Enums;

enum PancakeOrderStatus: int
{
    case New = 0;
    case WaitingForConfirmation = 17;
    case Restocking = 11;
    case WaitForPrinting = 12;
    case Printed = 13;
    case Purchased = 20;
    case Confirmed = 1;
    case Packaging = 8;
    case WaitingForPickUp = 9;
    case Shipped = 2;
    case Received = 3;
    case CollectedMoney = 16;
    case Returning = 4;
    case PartialReturn = 15;
    case Returned = 5;
    case Canceled = 6;
    case Deleted = 7;

    /**
     * Statuses where the parcel is with the courier.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::WaitingForPickUp, self::Shipped, self::Returning];
    }

    /**
     * Statuses where the parcel journey has ended.
     *
     * @return list<self>
     */
    public static function finished(): array
    {
        return [self::Received, self::Returned, self::Canceled, self::PartialReturn, self::CollectedMoney];
    }

    public static function isOpenCode(int $code): bool
    {
        return in_array(self::tryFrom($code), self::open(), true);
    }

    public static function isFinishedCode(int $code): bool
    {
        return in_array(self::tryFrom($code), self::finished(), true);
    }

    /**
     * @param  list<self>  $statuses
     * @return list<int>
     */
    public static function codes(array $statuses): array
    {
        return array_map(fn (self $status): int => $status->value, $statuses);
    }
}
