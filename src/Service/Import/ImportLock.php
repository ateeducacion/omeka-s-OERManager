<?php

declare(strict_types=1);

namespace OERManager\Service\Import;

/**
 * TASK-118 (ADR-0054): one import writes at a time, from the administration or from the console. Two at once
 * would each miss what the other is creating. The lock belongs to the database session, so it disappears with
 * a process that is killed.
 */
final class ImportLock
{
    private const NAME = "CONCAT('oermanager-import-', MD5(DATABASE()))";
    private const NO_LOCK = 'OERManager import: the database gave no lock. Nothing was imported.';

    /**
     * Runs $import with the lock. Without the lock nothing runs: GET_LOCK answers 0 when another import has it
     * and NULL on an error. Only SQLite (development), which has no such function, goes on without it.
     *
     * @template T
     * @param callable():T $import
     * @return T
     */
    public static function during(object $connection, callable $import): mixed
    {
        try {
            $answer = $connection->fetchOne('SELECT GET_LOCK(' . self::NAME . ', 0)');
        } catch (\Throwable $e) {
            if (!str_contains($e->getMessage(), 'no such function')) {
                throw new \RuntimeException(self::NO_LOCK, 0, $e);
            }
            return $import();
        }
        if ('0' === (string) $answer) {
            throw new \RuntimeException('OERManager import: another import is running. Nothing was imported.');
        }
        if ('1' !== (string) $answer) {
            throw new \RuntimeException(self::NO_LOCK);
        }
        try {
            return $import();
        } finally {
            try {
                $connection->fetchOne('SELECT RELEASE_LOCK(' . self::NAME . ')');
            } catch (\Throwable $e) {
                // The session ends with the process, and the lock with it.
            }
        }
    }
}
