<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Запись бюджета в базе. Содержимое зашифровано: читать и менять его можно только через BudgetVault.
 *
 * @property string $id
 * @property string $user_id
 * @property string $wrapped_key
 * @property int $key_version
 * @property int $state_version
 * @property string $state
 */
class Budget extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'key_version' => 'integer',
            'state_version' => 'integer',
        ];
    }
}
