<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * WhatsApp settings of one company (module 33): which number sends, and the reminder and chat reply rules.
 * The access token and app secret are encrypted and never sent to a screen, the API or a log.
 *
 * @property string $channel shared|own
 * @property string|null $phone_number_id
 * @property string|null $waba_id
 * @property string|null $display_phone
 * @property string|null $access_token
 * @property string|null $app_secret
 * @property string|null $verify_token
 * @property string|null $webhook_key
 * @property bool $reminders_auto
 * @property int|null $remind_before_days
 * @property bool $remind_on_due
 * @property int|null $remind_after_days
 * @property bool $bot_enabled
 */
class WhatsAppSetting extends Model
{
    use BelongsToCompany;

    public const CHANNELS = ['shared' => 'Aristo\'s WhatsApp number', 'own' => 'Our own WhatsApp number'];

    protected $table = 'whatsapp_settings';

    protected $attributes = ['channel' => 'shared', 'reminders_auto' => false, 'remind_on_due' => true, 'bot_enabled' => false];

    protected $fillable = [
        'channel', 'phone_number_id', 'waba_id', 'display_phone', 'access_token', 'app_secret', 'verify_token', 'webhook_key',
        'reminders_auto', 'remind_before_days', 'remind_on_due', 'remind_after_days', 'bot_enabled',
    ];

    protected $hidden = ['access_token', 'app_secret', 'verify_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'app_secret' => 'encrypted',
            'reminders_auto' => 'boolean',
            'remind_on_due' => 'boolean',
            'bot_enabled' => 'boolean',
            'remind_before_days' => 'integer',
            'remind_after_days' => 'integer',
        ];
    }

    public function usesOwnNumber(): bool
    {
        return $this->channel === 'own';
    }
}
