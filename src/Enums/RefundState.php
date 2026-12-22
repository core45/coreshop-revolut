<?php

declare(strict_types=1);

namespace Core45\Revolut\Enums;

/**
 * What the shop knows about one refund.
 */
enum RefundState: string
{
    /** Saved before sending. Until this changes, the money may or may not be on its way. */
    case Requested = 'requested';

    /** Revolut has the refund and works on it, for up to 2 days. */
    case Processing = 'processing';

    case Completed = 'completed';

    /** No money was sent. */
    case Failed = 'failed';
}
