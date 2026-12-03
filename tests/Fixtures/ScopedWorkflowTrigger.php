<?php

namespace Packstub\Flow\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Packstub\Flow\Models\WorkflowTrigger;

/**
 * A trigger model an app scoped to the tenant of the current request, the way
 * a panel scopes its own tables. Outside a request (a queue worker, a console
 * command) no team is set and the scope adds nothing.
 */
class ScopedWorkflowTrigger extends WorkflowTrigger
{
    public static ?Team $currentTeam = null;

    protected static function booted(): void
    {
        static::addGlobalScope('team', function (Builder $query): void {
            if (static::$currentTeam) {
                $query->whereHas('workflow', fn (Builder $workflow) => $workflow->withoutGlobalScopes()
                    ->where('tenant_type', static::$currentTeam->getMorphClass())
                    ->where('tenant_id', (string) static::$currentTeam->getKey()));
            }
        });
    }
}
