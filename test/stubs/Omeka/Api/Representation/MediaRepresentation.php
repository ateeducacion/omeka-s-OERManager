<?php

namespace Omeka\Api\Representation;

class MediaRepresentation extends AbstractResourceEntityRepresentation
{
    public function mediaType()
    {
        return "";
    }

    public function originalUrl()
    {
        return "";
    }

    public function storageId()
    {
        return "";
    }

    public function extension()
    {
        return "";
    }

    public function source()
    {
        return "";
    }

    public function filename()
    {
        return "";
    }

    public function size()
    {
        return 0;
    }

    public function ingester()
    {
        return "";
    }
    public function hasOriginal()
    {
        return false;
    }
    public function render()
    {
        return "";
    }
}
