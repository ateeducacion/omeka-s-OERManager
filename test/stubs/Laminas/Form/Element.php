<?php

namespace Laminas\Form;

/** Host stand-in for a Laminas select: only what the module's forms call. */
class Element
{
    private array $valueOptions = [];
    public function setValueOptions(array $options)
    {
        $this->valueOptions = $options;
        return $this;
    }
    public function getValueOptions()
    {
        return $this->valueOptions;
    }
}
