<?php

namespace App\Models;

use App\Exceptions\LastOwnerException;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Collection;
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

    /**
     * Decides on the row as it is now, like removeFromWorkspace(): a copy
     * loaded before another request promoted this member to sole owner must
     * not demote them past the last-owner rule, and the new role is written
     * even when the stale copy already shows it.
     */
    public function changeRole(string $role): void
    {
        $locked = $this->lockSelfAndOwners();
        $current = $locked->firstWhere('id', $this->getKey());

        if ($current === null) {
            return;
        }

        if ($current->isOwner() && $role !== 'owner' && $locked->where('role', 'owner')->count() < 2) {
            throw new LastOwnerException;
        }

        $current->role = $role;
        $current->save();
        $this->setRawAttributes($current->getAttributes(), true);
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

        $locked = $this->lockSelfAndOwners();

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
     * This row and every owner row, locked in id order for the rest of the
     * request transaction, so two owners demoting or removing each other at
     * once queue on the same locks instead of both passing the last-owner
     * check (or deadlocking).
     *
     * @return Collection<int, static>
     */
    private function lockSelfAndOwners(): Collection
    {
        return static::query()
            ->where(fn ($query) => $query->whereKey($this->getKey())->orWhere('role', 'owner'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }
}
