<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A phone that gets its owner's alerts, by the token Apple gave the app on
 * it. A phone belongs to one person: whoever is signed in to the app there.
 *
 * @property int $id
 * @property int $user_id
 * @property string $token_hash
 * @property string $token
 * @property string $app the app's bundle id
 * @property bool $sandbox
 * @property string|null $name
 * @property string|null $locale
 * @property CarbonImmutable|null $last_sent_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
class PushDevice extends Model
{
    protected $guarded = [];

    protected $hidden = ['token', 'token_hash'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'sandbox' => 'boolean',
            'last_sent_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
