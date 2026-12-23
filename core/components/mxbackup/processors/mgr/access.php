<?php

/**
 * Право даётся только вошедшему в админку и только в её контексте: при пустых
 * правах другого контекста MODX считает разрешённым всё.
 */
final class mxBackupAccess
{
    public static function allowed(modX $modx, $permission)
    {
        /** @var modContext|null $context */
        $context = $modx->context;
        /** @var modUser|null $user */
        $user = $modx->user;

        return $context !== null && $context->get('key') === 'mgr'
            && $user !== null && $user->hasSessionContext('mgr')
            && $modx->hasPermission($permission);
    }
}
