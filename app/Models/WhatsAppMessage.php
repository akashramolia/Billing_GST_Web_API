<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One WhatsApp message sent or received for a company (module 33), with its delivery status from Meta.
 *
 * @property string $direction out|in
 * @property string $kind
 * @property string $phone
 * @property string|null $wa_message_id
 * @property string $status
 * @property string|null $error
 * @property string|null $reminder_key
 */
class WhatsAppMessage extends Model
{
    use BelongsToCompany;

    public const KINDS = [
        'reminder' => 'Bill reminder', 'bill' => 'Bill', 'balance' => 'Balance', 'ledger' => 'Ledger statement',
        'reply' => 'Chat reply', 'chat' => 'Customer message', 'test' => 'Test message',
    ];

    public const STATUSES = [
        'sent' => 'Sent', 'delivered' => 'Delivered', 'read' => 'Read', 'failed' => 'Failed', 'skipped' => 'Not sent', 'received' => 'Received',
    ];

    /** Meta's statuses come in any order; a status never goes back to an earlier one, except failed. */
    public const ORDER = ['sent' => 1, 'delivered' => 2, 'read' => 3];

    protected $table = 'whatsapp_messages';

    protected $fillable = [
        'ledger_id', 'voucher_id', 'user_id', 'direction', 'kind', 'phone', 'wa_message_id', 'template', 'body', 'status', 'error',
        'reminder_key', 'delivered_at', 'read_at',
    ];

    protected function casts(): array
    {
        return ['delivered_at' => 'datetime', 'read_at' => 'datetime'];
    }

    /** @return BelongsTo<Ledger, $this> */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(Ledger::class)->withTrashed();
    }

    /** @return BelongsTo<Voucher, $this> */
    public function voucher(): BelongsTo
    {
        return $this->belongsTo(Voucher::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
