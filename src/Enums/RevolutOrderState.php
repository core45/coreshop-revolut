<?php

declare(strict_types=1);

namespace Core45\Revolut\Enums;

enum RevolutOrderState: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Authorised = 'authorised';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Failed = 'failed';
}
