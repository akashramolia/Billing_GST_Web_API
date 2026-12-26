<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A chat with one WhatsApp user on one number (module 33). On the shared number a person can be a customer of
 * several businesses; the one they picked is kept here. Read and written only while a webhook is handled.
 *
 * @property string $phone_number_id
 * @property string $wa_id
 * @property int|null $company_id
 * @property int|null $ledger_id
 * @property list<array{company_id: int, ledger_id: int}>|null $choices
 */
class WhatsAppConversation extends Model
{
    protected $table = 'whatsapp_conversations';

    protected $fillable = ['phone_number_id', 'wa_id', 'company_id', 'ledger_id', 'choices', 'last_inbound_at'];

    protected function casts(): array
    {
        return ['choices' => 'array', 'last_inbound_at' => 'datetime'];
    }
}
