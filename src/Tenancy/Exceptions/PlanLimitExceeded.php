<?php

namespace TenantBase\Tenancy\Exceptions;

use Illuminate\Support\Str;

/**
 * A guarded gauge increment found no room: the plan limit is reached (or the
 * counter row is missing, which fails closed the same way).
 */
class PlanLimitExceeded extends TenancyHttpException
{
    public function __construct(public readonly string $resource, public readonly ?int $limit)
    {
        parent::__construct(422, 'plan_limit_reached', self::describe($resource, $limit));
    }

    private static function describe(string $resource, ?int $limit): string
    {
        if ($limit === null) {
            return "Your workspace cannot add more {$resource} right now. Contact your administrator.";
        }

        $noun = Str::plural(Str::singular($resource), $limit);
        $action = $resource === 'members' ? 'Remove one or upgrade to add more.' : 'Delete one or upgrade to create more.';

        return "Your plan allows {$limit} {$noun}. {$action}";
    }
}
