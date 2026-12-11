<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $remote_id
 * @property string $mailbox_email
 * @property string $email
 * @property string $configuration_key
 * @property string|null $token_cipher
 * @property int $expires_at
 */
final class AgendaMicrosoftConnection extends Model
{
    protected $table = 'ec_agenda_microsoft_connections';

    protected $guarded = ['id'];

    protected $hidden = ['token_cipher'];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return ['expires_at' => 'integer'];
    }
}
