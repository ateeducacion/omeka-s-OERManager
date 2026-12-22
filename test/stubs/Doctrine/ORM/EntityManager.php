<?php

namespace Doctrine\ORM;

/** Minimal stub for host tests (TASK-072): only what OmekaLotFetcher calls. */
class EntityManager
{
    public function getReference($class, $id)
    {
        return null;
    }

    public function persist($entity)
    {
    }

    public function flush()
    {
    }
}
