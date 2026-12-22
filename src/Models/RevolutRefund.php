<?php

declare(strict_types=1);

namespace Core45\Revolut\Models;

use App\Models\Order;
use Carbon\CarbonImmutable;
use Core45\Revolut\Enums\RefundState;
use Illuminate\Database\Eloquent\Model;

/**
 * One refund of a Revolut Pay payment.
 *
 * @property int $id
 * @property int $order_id
 * @property string $payment_id the Revolut order the money goes back from
 * @property string|null $refund_id the Revolut order of the refund, null until Revolut named it
 * @property string $idempotency_key
 * @property int $amount in minor units of $currency
 * @property string $currency
 * @property bool $is_full
 * @property bool $sandbox
 * @property RefundState $state
 * @property string|null $reason
 * @property bool $was_unknown
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable|null $resolved_at
 * @property CarbonImmutable|null $reported_at when the log asked a person to look for this refund
 */
final class RevolutRefund extends Model
{
    protected $table = 'revolut_refunds';

    /** @var list<string> */
    protected $fillable = [
        'order_id',
        'payment_id',
        'refund_id',
        'idempotency_key',
        'amount',
        'currency',
        'is_full',
        'sandbox',
        'state',
        'reason',
        'was_unknown',
        'sent_at',
        'resolved_at',
        'reported_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'order_id' => 'integer',
            'amount' => 'integer',
            'is_full' => 'boolean',
            'sandbox' => 'boolean',
            'state' => RefundState::class,
            'was_unknown' => 'boolean',
            'sent_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
            'reported_at' => 'immutable_datetime',
        ];
    }

    /**
     * How people name the order. An order deleted for good has only its id left.
     */
    public function orderNumber(): string
    {
        $uuid = Order::query()->withTrashed()->whereKey($this->order_id)->value('uuid');

        return is_string($uuid) ? $uuid : '#'.$this->order_id;
    }

    public function isOlderThanHours(int $hours): bool
    {
        return $this->sent_at->addHours($hours)->isPast();
    }

    /**
     * For people, for example `250,00 PLN`.
     */
    public static function formatAmount(int $amount, string $currency): string
    {
        return number_format($amount / 100, 2, ',', ' ').' '.$currency;
    }

    public function formattedAmount(): string
    {
        return self::formatAmount($this->amount, $this->currency);
    }
}
