<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * The tenant's default owner and, until the owner changes it, the generated first-admin
 * password encrypted with the app key. The tenant database only ever holds the hash.
 */
class TenantOwnerCredential extends Model
{
    use CentralConnection;

    /**
     * @var array<int, string>
     */
    protected $fillable = [];

    /**
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tenant_user_id' => 'integer',
            'password' => 'encrypted',
        ];
    }

    public function hasPassword(): bool
    {
        return $this->getRawOriginal('password') !== null;
    }

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
