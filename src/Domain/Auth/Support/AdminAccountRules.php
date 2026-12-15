<?php

namespace Domain\Auth\Support;

final class AdminAccountRules
{
    /**
     * Un administrador no puede quitarse su propio rol administrador ni
     * desactivarse a sí mismo. Devuelve el mensaje de error o null si la
     * operación es válida.
     *
     * @param  list<string>  $nextRoleNames  roles resultantes del usuario objetivo
     */
    public static function selfLockoutViolation(int $actorId, int $targetId, array $nextRoleNames, bool $nextIsActive): ?string
    {
        if ($actorId !== $targetId) {
            return null;
        }

        if (! $nextIsActive) {
            return 'No puede desactivar su propia cuenta.';
        }

        if (! in_array(RoleCatalog::ADMINISTRADOR, RoleCatalog::canonicalizeMany($nextRoleNames), true)) {
            return 'No puede quitarse su propio rol de administrador.';
        }

        return null;
    }

    /**
     * @param  list<string>  $currentRoleNames
     */
    public static function cannotAssignMessage(array $currentRoleNames, array $nextRoleNames): ?string
    {
        return RoleCatalog::canAssign($currentRoleNames, $nextRoleNames)
            ? null
            : 'Un mecánico puro no puede recibir el rol de conductor.';
    }
}
