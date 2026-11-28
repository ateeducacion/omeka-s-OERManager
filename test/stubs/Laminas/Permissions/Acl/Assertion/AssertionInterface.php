<?php

namespace Laminas\Permissions\Acl\Assertion;

interface AssertionInterface
{
    public function assert($acl, $role = null, $resource = null, $privilege = null);
}
