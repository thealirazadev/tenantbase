<?php

namespace App\Models;

use App\Exceptions\LastOwnerException;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use TenantBase\Tenancy\BelongsToTenant;
use TenantBase\Tenancy\UsageMeter;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $user_id
 * @property string $role
 */
class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use BelongsToTenant, HasFactory;

    /**
     * tenant_id is deliberately absent: it comes from the active context, never
     * from a request payload.
     */
    protected $fillable = ['user_id', 'role'];

    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }

    public const ROLES = ['owner', 'admin', 'member'];

    /** The user's role in the active workspace, or null when they are not a member. */
    public static function roleOf(User $user): ?string
    {
        return static::query()->where('user_id', $user->getKey())->value('role');
    }

    public function changeRole(string $role): void
    {
        if ($this->isOwner() && $role !== 'owner') {
            $this->assertAnotherOwner();
        }

        $this->role = $role;
        $this->save();
    }

    /**
     * Decides on the row as it is now, not on this copy: a second removal of
     * the same member (a double-clicked button) finds the row gone and hands
     * no slot back twice, and a member promoted to sole owner since this copy
     * was loaded is still protected by the last-owner rule.
     */
    public function removeFromWorkspace(): void
    {
        // The member gauge first, then the rows it pays for, the order every
        // metered write follows (see UsageMeter).
        app(UsageMeter::class)->lock('members');

        // This row and every owner row, locked in id order like
        // assertAnotherOwner(), so concurrent changes queue on the same locks.
        $locked = static::query()
            ->where(fn ($query) => $query->whereKey($this->getKey())->orWhere('role', 'owner'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $current = $locked->firstWhere('id', $this->getKey());

        if ($current === null) {
            return;
        }

        if ($current->isOwner() && $locked->where('role', 'owner')->count() < 2) {
            throw new LastOwnerException;
        }

        $this->delete();
        app(UsageMeter::class)->decrement('members');
    }

    /**
     * Locks this workspace's owner rows for the rest of the request transaction,
     * so two owners demoting each other at once cannot both pass the check.
     */
    private function assertAnotherOwner(): void
    {
        // Lock every owner row (this one included) in id order, so concurrent
        // changes queue on the same locks instead of deadlocking.
        $ownerIds = static::query()
            ->where('role', 'owner')
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        if ($ownerIds->reject(fn (int $id): bool => $id === $this->getKey())->isEmpty()) {
            throw new LastOwnerException;
        }
    }
}
