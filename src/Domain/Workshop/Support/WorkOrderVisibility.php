<?php

namespace Domain\Workshop\Support;

use Domain\Auth\Models\User;
use Domain\Auth\Support\PermissionCatalog;
use Domain\Workshop\Models\WorkshopWorkOrder;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filtro central de órdenes de taller: quien gestiona taller sin gestionar
 * hojas de ruta (mecánico) solo ve y cierra las órdenes asignadas a él.
 */
final class WorkOrderVisibility
{
    public static function restrictsToAssigned(User $user): bool
    {
        return $user->hasPermission(PermissionCatalog::TALLERES_GESTIONAR)
            && ! $user->hasPermission(PermissionCatalog::HOJAS_RUTA_GESTIONAR);
    }

    /**
     * @param  Builder<WorkshopWorkOrder>  $query
     * @return Builder<WorkshopWorkOrder>
     */
    public static function scopeFor(Builder $query, User $user): Builder
    {
        return self::restrictsToAssigned($user)
            ? $query->where('responsible_mechanic_id', $user->id)
            : $query;
    }

    public static function canAccess(User $user, int $workOrderId): bool
    {
        return ! self::restrictsToAssigned($user)
            || self::scopeFor(WorkshopWorkOrder::query()->whereKey($workOrderId), $user)->exists();
    }
}
